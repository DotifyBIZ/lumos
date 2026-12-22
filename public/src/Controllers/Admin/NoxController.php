<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Nox (owners): the key this site shares with Nox. A new key is shown once, to paste into Nox; it replaces the one
 * before. Disconnecting removes it, and Nox's requests are refused.
 *
 * GET /admin/nox/support?email=…&name=…&time=…&nonce=…&signature=…: Dotify support signs in from a link Nox made
 * (Nox::verifyLink), which works once and for five minutes. Each support person gets an administrator account of
 * their own, made on their first sign-in, with no password; an address that belongs to anyone else is refused.
 */
final class NoxController extends Controller
{
    /** The accounts made for Dotify support. */
    private const SUPPORT = 'nox.support_users';

    public function index(Request $request): Response
    {
        return $this->screen(null);
    }

    public function connect(Request $request): Response
    {
        $key = $this->app->nox()->connect(time());
        $this->audit('nox.connected', 'settings');

        return $this->screen($key)->withHeader('Cache-Control', 'no-store');
    }

    public function disconnect(Request $request): Response
    {
        $this->app->nox()->disconnect();
        $this->audit('nox.disconnected', 'settings');

        return $this->redirectWith('/admin/nox', 'success', $this->t('Nox is disconnected.'));
    }

    public function support(Request $request): Response
    {
        $this->app->nox()->verifyLink($request, time());
        $email = is_string($request->query['email'] ?? null) ? $request->query['email'] : '';
        $name = is_string($request->query['name'] ?? null) ? $request->query['name'] : '';
        $users = $this->app->users();
        $support = array_map('intval', $this->app->settings()->list(self::SUPPORT));
        $user = $users->findByEmail($email);
        if ($user === null) {
            try {
                $id = $users->create($email, $name, (int) (new Roles($this->app->db()))->idOf(Roles::ADMIN));
            } catch (ValidationException) {
                throw new HttpException(400, 'The link does not say who signs in.');
            }
            $this->app->settings()->set(self::SUPPORT, [...$support, $id]);
            $user = $users->find($id) ?? throw HttpException::notFound();
        } elseif (!in_array($user->id, $support, true)) {
            throw HttpException::forbidden('This address belongs to someone who is not Dotify support.');
        }
        if (!$user->isActive()) {
            throw HttpException::forbidden('This support account is turned off.');
        }
        $this->app->auth()->login($user, 'nox');
        $this->audit('nox.support_signed_in', 'user:' . $user->id, ['email' => $user->email]);

        return $this->app->redirect('/admin');
    }

    private function screen(?string $key): Response
    {
        return $this->page('admin/nox', [
            'connected' => $this->app->nox()->connected(),
            'since' => $this->app->settings()->string('nox.connected_at'),
            'key' => $key,
            'address' => rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/') . '/api/nox/v1',
        ]);
    }
}
