<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\LegacyHash;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\Spam;
use Dotify\Lumos\Security\WebAuthn\WebAuthnException;
use Dotify\Lumos\Utils\Base64Url;

/**
 * Signing in: a password and then a second step when the account has one, or
 * a passkey on its own. Every failure gives the same answer, whether or not
 * the account exists.
 */
final class LoginController extends Controller
{
    /** How long a set-password link from an invitation works. */
    public const LINK_SECONDS = 7 * 86400;

    public function form(): Response
    {
        if ($this->app->auth()->user() !== null) {
            return $this->app->redirect('/admin');
        }

        return $this->page('auth/login', ['email' => '', 'error' => null]);
    }

    public function password(Request $request): Response
    {
        $email = trim($request->input('email'));
        $password = $request->input('password');
        $ip = $request->ip();
        $user = $email === '' ? null : $this->app->users()->findByEmail($email);
        // Attempts count against the stored address: the database also matches variants of it, such as accents or invisible characters.
        $key = $user->email ?? $email;
        $throttle = $this->throttle();
        if ($throttle->isBlocked($key, $ip)) {
            return $this->page('auth/login', [
                'email' => $email,
                'error' => $this->t('Too many attempts. Wait 15 minutes and try again.'),
            ], 429);
        }

        $users = $this->app->users();
        $valid = password_verify($password, $user->passwordHash ?? Users::dummyHash());
        // An imported account without a password here yet: the old site's, checked after the same wait (LegacyHash).
        $legacy = $user === null ? null : $users->legacyHash($user);
        if ($legacy !== null) {
            $valid = LegacyHash::verify($password, $legacy);
        }
        if (!$valid || $user === null || !$user->isActive()) {
            $throttle->record($key, $ip, false);
            if ($user !== null && $user->isActive() && $user->welcome && $user->passwordHash === null && $legacy === null) {
                return $this->mailPasswordLink($user, $email);
            }

            return $this->page('auth/login', [
                'email' => $email,
                'error' => $this->t('That email and password do not match an account.'),
            ], 422);
        }
        if ($legacy !== null) {
            $users->adoptLegacy($user->id, $password);
            $this->app->audit()->record($user->id, 'user.password_imported', 'user:' . $user->id, $ip);
            $user = $users->find($user->id) ?? $user;
        }
        $users->rehashIfNeeded($user, $password);

        if ($this->twoFactor()->isEnabled($user)) {
            $this->app->auth()->beginSecondStep($user);

            return $this->app->redirect('/admin/login/verify');
        }
        $throttle->record($key, $ip, true);
        $signedIn = $this->signIn($user, 'password');
        if (!$users->welcomed($user->id)) {
            return $signedIn;
        }
        try {
            $users->assertPassword($password, $user->email);
            $welcome = ['success', 'Welcome! Your account moved here from the old site, and your password works as before.'];
        } catch (ValidationException) {
            $welcome = ['warning', 'Welcome! Your account moved here from the old site. Choose a new password of at least 12 characters.'];
        }

        return $this->redirectWith('/admin/account', $welcome[0], $this->t($welcome[1]));
    }

    /**
     * An imported account with no password from the old site gets a link to set one, by mail, as it asks; what the
     * page says is what the members' "forgot your password" says, whether or not anything was sent.
     */
    private function mailPasswordLink(User $user, string $email): Response
    {
        $spam = new Spam($this->app->db(), $this->app->crypto(), $this->app->log);
        $ip = $this->app->request()->ip();
        if (!$spam->busy('password-link', $ip)) {
            $spam->sent('password-link', $ip);
            $site = $this->app->settings()->string('site.name', 'Lumos');
            $link = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/')
                . self::passwordLink($this->app->crypto(), $user, $user);
            $subject = $this->t('Set your password at %s', $site);
            $text = $this->t(
                "Hello %s,\n\nyour account moved to the new %s site. Open this link to set your password:\n\n%s\n\n"
                . "The link works for 7 days. If you did not try to sign in, ignore this message.",
                $user->name,
                $site,
                $link,
            );
            // Sent once the page has gone, so how long the answer takes tells nothing.
            $this->app->afterResponse(function () use ($user, $subject, $text): void {
                try {
                    $this->app->mailer()->send($user->email, $subject, $text);
                } catch (LumosException $exception) {
                    $this->app->log->error('A set-password link could not be sent', ['message' => $exception->getMessage()]);
                }
            });
        }

        $sent = $this->t('If an account uses this address, we sent it a link to set a new password.');

        return $this->redirectWith('/admin/login', 'info', $sent);
    }

    public function secondStep(): Response
    {
        $user = $this->app->auth()->pendingUser();
        if ($user === null) {
            return $this->app->redirect('/admin/login');
        }

        return $this->verifyPage($user, null);
    }

    public function verifyCode(Request $request): Response
    {
        $auth = $this->app->auth();
        $user = $auth->pendingUser();
        if ($user === null) {
            return $this->redirectWith('/admin/login', 'warning', $this->t('Your sign-in took too long. Enter your password again.'));
        }
        // Wrong codes count for the account, not only for this browser, so opening more sign-ins gives no more guesses.
        if ($this->throttle()->isBlocked($user->email, $request->ip())) {
            $this->app->session()->remove('auth.pending');

            return $this->redirectWith('/admin/login', 'danger', $this->t('Too many attempts. Wait 15 minutes and try again.'));
        }

        $code = (string) preg_replace('/[\s-]+/', '', $request->input('code'));
        $twoFactor = $this->twoFactor();
        $isTotp = preg_match('/^\d{6}$/', $code) === 1;
        $valid = $isTotp ? $twoFactor->verifyTotp($user, $code) : $twoFactor->useRecoveryCode($user, $code);
        if (!$valid) {
            $this->throttle()->record($user->email, $request->ip(), false);
            if (!$auth->failSecondStep()) {
                return $this->redirectWith('/admin/login', 'danger', $this->t('Too many wrong codes. Sign in again.'));
            }

            return $this->verifyPage($user, $this->t('That code is not right. Check it and try again.'), 422);
        }

        $this->throttle()->record($user->email, $request->ip(), true);
        if (!$isTotp) {
            $left = $twoFactor->remainingRecoveryCodes($user);
            $this->app->session()->flash('warning', $this->app->translator()->plural(
                'You used a recovery code. %d code is left; make new ones in your account.',
                'You used a recovery code. %d codes are left; make new ones in your account.',
                $left,
            ));
        }

        return $this->signIn($user, $isTotp ? 'totp' : 'recovery-code');
    }

    public function passkeyOptions(): Response
    {
        $challenge = Crypto::randomToken(32);
        $this->app->session()->set('webauthn.login', $challenge);
        $pending = $this->app->auth()->pendingUser();
        $allowed = $pending === null ? [] : $this->passkeys()->credentialIds($pending->id);

        // On its own the passkey must verify the user, so the browser asks for the PIN or fingerprint up front.
        $verification = $pending === null ? 'required' : 'preferred';

        return Response::json($this->app->webAuthn()->authenticationOptions($challenge, $allowed, $verification));
    }

    public function passkey(Request $request): Response
    {
        $challenge = $this->app->session()->pull('webauthn.login');
        $credentialId = $request->input('rawId', $request->input('id'));
        $passkey = $credentialId === '' ? null : $this->passkeys()->findByCredentialId($credentialId);
        $pending = $this->app->auth()->pendingUser();
        $user = $passkey === null ? null : $this->app->users()->find($passkey['user_id']);
        $failure = Response::jsonError(422, 'passkey_failed', $this->t('This passkey did not work here. Try again or use your password.'));
        if (!is_string($challenge) || $passkey === null || $user === null || !$user->isActive()) {
            return $failure;
        }
        // After a password, only that user's passkeys count. A handle the authenticator gives must name the same user.
        $response = $request->body['response'] ?? null;
        $handle = is_array($response) ? ($response['userHandle'] ?? null) : null;
        if (
            ($pending !== null && $pending->id !== $user->id)
            || (is_string($handle) && $handle !== '' && !hash_equals(Base64Url::encode($this->passkeyHandle($user)), $handle))
        ) {
            return $failure;
        }

        try {
            // On its own a passkey must prove who is holding it; after a password it is the second factor.
            $count = $this->app->webAuthn()->verifyAuthentication(
                $request->body,
                $challenge,
                $passkey['public_key'],
                $passkey['sign_count'],
                $pending === null,
            );
        } catch (WebAuthnException $exception) {
            $this->app->log->info('Passkey sign-in refused', ['reason' => $exception->getMessage(), 'user' => $user->id]);
            $this->throttle()->record($user->email, $request->ip(), false);

            return $failure;
        }
        $this->passkeys()->recordUse($passkey['id'], $count);
        $this->throttle()->record($user->email, $request->ip(), true);
        $this->signIn($user, 'passkey');

        return Response::json(['redirect' => $this->app->url($this->intended())]);
    }

    public function logout(): Response
    {
        $this->app->auth()->logout();

        return $this->redirectWith('/admin/login', 'success', $this->t('You are signed out.'));
    }

    /** @param array<string, string> $params */
    public function setPasswordForm(Request $request, array $params): Response
    {
        $user = $this->userForLink($params['token'] ?? '');
        if ($user === null) {
            return $this->redirectWith('/admin/login', 'danger', $this->t('This link has expired or was already used. Ask for a new one.'));
        }

        return $this->page('auth/password', ['user' => $user, 'error' => null]);
    }

    /** @param array<string, string> $params */
    public function setPassword(Request $request, array $params): Response
    {
        $user = $this->userForLink($params['token'] ?? '');
        if ($user === null) {
            return $this->redirectWith('/admin/login', 'danger', $this->t('This link has expired or was already used. Ask for a new one.'));
        }
        try {
            $this->app->users()->setPassword($user->id, $request->input('password'), $user->email);
        } catch (ValidationException $exception) {
            return $this->page('auth/password', ['user' => $user, 'error' => $this->t($exception->first())], 422);
        }
        $this->app->auth()->revokeAll($user->id);
        $this->app->audit()->record($user->id, 'user.password_set', 'user:' . $user->id, $request->ip());

        return $this->redirectWith('/admin/login', 'success', $this->t('Your password is set. Sign in with it now.'));
    }

    /**
     * A link that lets a user set their password until they do, for seven
     * days, and only while whoever made it could still manage them.
     */
    public static function passwordLink(Crypto $crypto, User $user, User $issuer): string
    {
        return '/admin/password/' . $crypto->sign('set-password', [
            'u' => $user->id,
            'c' => $user->passwordChangedAt ?? '',
            'by' => $issuer->id,
        ], self::LINK_SECONDS);
    }

    private function userForLink(string $token): ?User
    {
        $payload = $this->app->crypto()->verify('set-password', $token);
        $users = $this->app->users();
        $user = is_int($payload['u'] ?? null) ? $users->find($payload['u']) : null;
        $issuer = is_int($payload['by'] ?? null) ? $users->find($payload['by']) : null;
        if ($user === null || !$user->isActive() || ($payload['c'] ?? null) !== ($user->passwordChangedAt ?? '')) {
            return null;
        }
        // Promoted since, or the issuer turned off: the link would now hand out more than its issuer may.
        if ($issuer === null || !$issuer->isActive() || !$issuer->mayManage($user)) {
            return null;
        }

        return $user;
    }

    private function verifyPage(User $user, ?string $error, int $status = 200): Response
    {
        return $this->page('auth/verify', [
            'error' => $error,
            'hasTotp' => $user->hasTotp,
            'hasPasskeys' => $this->passkeys()->credentialIds($user->id) !== [],
        ], $status);
    }

    private function signIn(User $user, string $method): Response
    {
        $this->app->auth()->login($user, $method);

        return $this->app->redirect($this->intended());
    }

    private function intended(): string
    {
        return self::safeAdminPath($this->app->session()->pull('auth.intended'));
    }
}
