<?php

declare(strict_types=1);

namespace Dotify\Lumos\Entra;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Controllers\Admin\Controller;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Sign-in with Microsoft: its settings (owners), the start, which sends the browser to Entra, and the callback, which
 * signs the person in with the role of their group. The Microsoft account (tenant and object id) finds the user, never
 * the email: an account is made the first time, unless the email is taken, as an existing account is connected only
 * by its holder, signed in to it. Owners neither connect nor sign in this way, so their second step stays.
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
        return $this->begin(null);
    }

    /** The signed-in user connects their Microsoft account, after confirming it is them, as for a passkey. */
    public function connect(): Response
    {
        $user = $this->user();
        if ($user->isOwner()) {
            return $this->redirectWith('/admin/account', 'danger', $this->t('An owner signs in with their password.'));
        }
        if (!$this->app->auth()->confirmedRecently()) {
            return Response::redirect($this->app->url('/admin/confirm', ['return' => '/admin/account/entra']));
        }

        return $this->begin($user->id);
    }

    /** @param int|null $link the user to connect the Microsoft account to, or null to sign in */
    private function begin(?int $link): Response
    {
        $entra = $this->entra();
        if ($entra === null) {
            return $this->app->redirect($link === null ? '/admin/login' : '/admin/account');
        }
        $session = $this->app->session();
        $sign = ['state' => Entra::base64url(random_bytes(24)), 'nonce' => Entra::base64url(random_bytes(24)),
            'verifier' => Entra::base64url(random_bytes(48)), 'link' => $link];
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
        $link = is_int($pending['link'] ?? null) ? $pending['link'] : null;
        try {
            $person = $entra->signIn($code, $this->returnUrl(), (string) $pending['verifier'], (string) $pending['nonce'], time());
        } catch (EntraException $exception) {
            return $this->refuse($exception->getMessage(), $link !== null);
        }
        if ($link !== null) {
            return $this->link($link, $person['tid'], $person['oid']);
        }

        $users = $this->app->users();
        $roleId = (new Roles($this->app->db()))->idOf($person['role']);
        if ($roleId === null) {
            return $this->refuse('Your Microsoft account is in no group that may use this admin.');
        }
        $user = $users->find($this->linkedUser($person['tid'], $person['oid']) ?? 0);
        $claimed = $user === null ? $this->claim($person) : null;
        if ($claimed !== null) {
            $user = $claimed;
        } elseif ($user === null) {
            if ($users->findByEmail($person['email']) !== null) {
                return $this->refuse(
                    'An account with your email address already exists. Sign in to it and connect Microsoft under Your account.'
                );
            }
            try {
                $user = $users->find($users->create($person['email'], mb_substr($person['name'], 0, 190), $roleId));
            } catch (ValidationException) {
                $user = null;
            }
            if ($user !== null) {
                $this->remember($user->id, $person['tid'], $person['oid']);
            }
        } elseif ($user->isOwner()) {
            return $this->refuse('An owner signs in with their password.');
        }
        if ($user === null || !$user->isActive()) {
            return $this->refuse('This account is turned off. Ask an administrator.');
        }
        if ($user->roleId !== $roleId) {
            $users->setRoleAndStatus($user->id, $roleId, true);
            $this->app->audit()->record($user->id, 'entra.role_changed', 'user:' . $user->id, $this->app->request()->ip(), [
                'from' => $user->roleSlug, 'to' => $person['role'],
            ]);
            $user = $users->find($user->id) ?? $user;
        }
        $this->app->auth()->login($user, 'entra');
        if ($users->welcomed($user->id)) {
            $this->app->session()->flash('success', $this->t('Welcome! Your account moved here from the old site.'));
        }

        return $this->app->redirect('/admin');
    }

    /**
     * An imported account waiting for its first Microsoft sign-in (Importer): the account with its email in this
     * tenant, which Entra checked, takes it over, once, and only while nobody has signed in to it. Every other
     * account with the email stays refused (#263).
     *
     * @param array{email: string, tid: string, oid: string} $person
     */
    private function claim(array $person): ?User
    {
        $users = $this->app->users();
        $user = $users->findByEmail($person['email']);
        if (
            $user === null || !$user->entraClaim || $user->lastLoginAt !== null || !$user->isActive() || $user->isOwner()
            || $this->app->db()->value('SELECT 1 FROM entra_accounts WHERE user_id = ?', [$user->id]) !== null
            || !$users->takeEntraClaim($user->id)
        ) {
            return null;
        }
        $this->remember($user->id, $person['tid'], $person['oid']);
        $this->app->audit()->record($user->id, 'user.entra_claimed', 'user:' . $user->id, $this->app->request()->ip());

        return $users->find($user->id);
    }

    /** Connects the Microsoft account to the user who started it, if they are still the one signed in. */
    private function link(int $userId, string $tid, string $oid): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null || $user->id !== $userId || $user->isOwner()) {
            return $this->refuse('The sign-in with Microsoft expired. Try again.');
        }
        $holder = $this->linkedUser($tid, $oid);
        if ($holder !== null && $holder !== $user->id) {
            return $this->refuse('This Microsoft account is connected to another user.', true);
        }
        if ($holder === null) {
            $this->app->db()->delete('entra_accounts', ['user_id' => $user->id]);
            $this->remember($user->id, $tid, $oid);
            $this->audit('entra.connected', 'user:' . $user->id);
        }

        return $this->redirectWith('/admin/account', 'success', $this->t('Your Microsoft account is connected.'));
    }

    /** The user this Microsoft account signs in as, if any. */
    private function linkedUser(string $tid, string $oid): ?int
    {
        $id = $this->app->db()->value('SELECT user_id FROM entra_accounts WHERE tenant_id = ? AND object_id = ?', [$tid, $oid]);

        return $id === null ? null : (int) $id;
    }

    private function remember(int $userId, string $tid, string $oid): void
    {
        $this->app->db()->insert('entra_accounts', [
            'tenant_id' => $tid, 'object_id' => $oid, 'user_id' => $userId, 'created_at' => Database::now(),
        ]);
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

    /** @param bool $connecting back to the account page of the signed-in user, not the sign-in page */
    private function refuse(string $message, bool $connecting = false): Response
    {
        $this->app->log->warning('A sign-in with Microsoft was refused', ['reason' => $message, 'ip' => $this->app->request()->ip()]);

        return $connecting
            ? $this->redirectWith('/admin/account', 'danger', $this->t($message))
            : $this->page('auth/login', ['email' => '', 'error' => $this->t($message)], 403);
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
