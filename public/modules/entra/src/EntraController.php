<?php

declare(strict_types=1);

namespace Dotify\Lumos\Entra;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Controllers\Admin\Controller;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Sign-in with Microsoft: its settings (owners), the start, which sends the browser to Entra, and the callback, which
 * signs the person in with the role of their group. An account is made the first time; an owner keeps their role.
 * Passwords and passkeys keep working.
 */
final class EntraController extends Controller
{
    public const SETTINGS = 'entra.settings';
    public const SECRET = 'entra.client_secret';

    public function edit(): Response
    {
        return $this->screen([], []);
    }

    public function update(Request $request): Response
    {
        $tenant = strtolower(trim($request->input('tenant')));
        $client = strtolower(trim($request->input('client')));
        $secret = trim($request->input('secret'));
        $mapText = str_replace("\r\n", "\n", trim($request->input('map')));
        $errors = [];
        if ($tenant !== '' && !Entra::isId($tenant)) {
            $errors['tenant'] = $this->t('Paste the Directory (tenant) ID from Entra.');
        }
        if ($client !== '' && !Entra::isId($client)) {
            $errors['client'] = $this->t('Paste the Application (client) ID from Entra.');
        }
        $map = Entra::parseMap($mapText, $this->roles());
        if (is_int($map)) {
            $errors['map'] = $this->t('Line %d is not "group ID = role".', $map);
        }
        if ($errors !== []) {
            return $this->screen($this->translateErrors($errors), $request->body, 422);
        }

        $this->app->settings()->set(self::SETTINGS, ['tenant' => $tenant, 'client' => $client, 'map' => $mapText]);
        if ($secret !== '') {
            $this->app->settings()->setSecret(self::SECRET, $secret);
        }
        $this->audit('entra.updated', 'settings', ['tenant' => $tenant, 'client' => $client, 'map' => $mapText]);

        return $this->redirectWith('/admin/entra', 'success', $this->t('Settings saved.'));
    }

    public function start(): Response
    {
        $entra = $this->entra();
        if ($entra === null) {
            return $this->app->redirect('/admin/login');
        }
        $session = $this->app->session();
        $sign = ['state' => Entra::base64url(random_bytes(24)), 'nonce' => Entra::base64url(random_bytes(24)),
            'verifier' => Entra::base64url(random_bytes(48))];
        $session->set('entra.pending', $sign);

        return Response::redirect($entra->authorizeUrl($this->returnUrl(), $sign['state'], $sign['nonce'], $sign['verifier']));
    }

    public function callback(Request $request): Response
    {
        $pending = $this->app->session()->pull('entra.pending');
        $entra = $this->entra();
        $state = $request->queryString('state', '');
        $code = $request->queryString('code', '');
        if (
            $entra === null || !is_array($pending) || !is_string($pending['state'] ?? null) || $state === ''
            || !hash_equals($pending['state'], $state) || $code === ''
        ) {
            return $this->refuse('The sign-in with Microsoft expired. Try again.');
        }
        try {
            $person = $entra->signIn($code, $this->returnUrl(), (string) $pending['verifier'], (string) $pending['nonce'], time());
        } catch (EntraException $exception) {
            return $this->refuse($exception->getMessage());
        }

        $users = $this->app->users();
        $roleId = (new Roles($this->app->db()))->idOf($person['role']);
        $user = $users->findByEmail($person['email']);
        if ($roleId === null) {
            return $this->refuse('Your Microsoft account is in no group that may use this admin.');
        }
        if ($user === null) {
            try {
                $user = $users->find($users->create($person['email'], mb_substr($person['name'], 0, 190), $roleId));
            } catch (ValidationException) {
                $user = null;
            }
        } elseif (!$user->isOwner() && $user->roleId !== $roleId) {
            $users->setRoleAndStatus($user->id, $roleId, $user->isActive());
            $user = $users->find($user->id);
        }
        if ($user === null || !$user->isActive()) {
            return $this->refuse('This account is turned off. Ask an administrator.');
        }
        $this->app->auth()->login($user, 'entra');

        return $this->app->redirect('/admin');
    }

    /** Ready once the tenant, the app and its secret are set. */
    public function entra(): ?Entra
    {
        $settings = $this->app->settings()->get(self::SETTINGS);
        $secret = $this->app->settings()->secret(self::SECRET);
        $tenant = is_array($settings) && is_string($settings['tenant'] ?? null) ? $settings['tenant'] : '';
        $client = is_array($settings) && is_string($settings['client'] ?? null) ? $settings['client'] : '';
        if (!Entra::isId($tenant) || !Entra::isId($client) || $secret === null) {
            return null;
        }
        $map = Entra::parseMap(is_string($settings['map'] ?? null) ? $settings['map'] : '', $this->roles());
        // Tests answer for Microsoft through this filter.
        $http = $this->app->events->filter('entra.http', Entra::curl());

        return new Entra($http instanceof \Closure ? $http : Entra::curl(), $tenant, $client, $secret, is_int($map) ? [] : $map);
    }

    /**
     * Roles a group may give: all but the owner's, which is given by hand.
     *
     * @return list<string>
     */
    private function roles(): array
    {
        $roles = array_map(static fn (array $role): string => (string) $role['slug'], (new Roles($this->app->db()))->all());

        return array_values(array_filter($roles, static fn (string $slug): bool => $slug !== Roles::OWNER));
    }

    private function returnUrl(): string
    {
        return rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/') . '/admin/login/entra/callback';
    }

    private function refuse(string $message): Response
    {
        $this->app->log->warning('A sign-in with Microsoft was refused', ['reason' => $message, 'ip' => $this->app->request()->ip()]);

        return $this->page('auth/login', ['email' => '', 'error' => $this->t($message)], 403);
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function screen(array $errors, array $old, int $status = 200): Response
    {
        $settings = $this->app->settings()->get(self::SETTINGS);
        $saved = is_array($settings) ? $settings : [];
        $value = static fn (string $key): string => is_string($old[$key] ?? null)
            ? $old[$key]
            : (is_string($saved[$key] ?? null) ? $saved[$key] : '');

        return Response::html($this->app->view([dirname(__DIR__) . '/views'])->render('settings', [
            'values' => ['tenant' => $value('tenant'), 'client' => $value('client'), 'map' => $value('map')],
            'hasSecret' => $this->app->settings()->hasSecret(self::SECRET),
            'callback' => $this->returnUrl(),
            'roles' => $this->roles(),
            'errors' => $errors,
        ]), $status);
    }
}
