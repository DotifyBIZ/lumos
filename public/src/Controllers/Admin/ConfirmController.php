<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\WebAuthn\WebAuthnException;

/**
 * "Confirm it is you" before a sensitive change, when the last confirmation is
 * older than Auth::CONFIRM_SECONDS. The change the user was making is kept and
 * offered again once they have confirmed.
 */
final class ConfirmController extends Controller
{
    public function form(Request $request): Response
    {
        $user = $this->user();
        $return = $request->query['return'] ?? null;
        if (is_string($return)) {
            $this->app->session()->set('confirm.return', self::safeAdminPath($return));
        }
        if ($this->app->auth()->confirmedRecently()) {
            return $this->next();
        }

        return $this->formPage(null);
    }

    public function confirm(Request $request): Response
    {
        $user = $this->user();
        $password = $request->input('password');
        $code = (string) preg_replace('/\s+/', '', $request->input('code'));
        $valid = ($password !== '' && $user->passwordHash !== null && password_verify($password, $user->passwordHash))
            || (preg_match('/^\d{6}$/', $code) === 1 && $this->twoFactor()->verifyTotp($user, $code));
        if (!$valid) {
            $throttle = $this->throttle();
            $throttle->record($user->email, $request->ip(), false);
            if ($throttle->isBlocked($user->email, $request->ip())) {
                $this->app->auth()->logout();

                return $this->redirectWith('/admin/login', 'danger', $this->t('Too many attempts. Wait 15 minutes and try again.'));
            }

            return $this->formPage($this->t('That did not match. Try again.'), 422);
        }
        $this->app->auth()->markConfirmed();

        return $this->next();
    }

    public function passkeyOptions(): Response
    {
        $challenge = Crypto::randomToken(32);
        $this->app->session()->set('webauthn.confirm', $challenge);

        return Response::json($this->app->webAuthn()->authenticationOptions(
            $challenge,
            $this->passkeys()->credentialIds($this->user()->id),
        ));
    }

    public function passkey(Request $request): Response
    {
        $user = $this->user();
        $challenge = $this->app->session()->pull('webauthn.confirm');
        $passkey = $this->passkeys()->findByCredentialId($request->input('rawId', $request->input('id')));
        $failure = Response::jsonError(422, 'passkey_failed', $this->t('This passkey did not work here. Try again or use your password.'));
        if (!is_string($challenge) || $passkey === null || $passkey['user_id'] !== $user->id) {
            return $failure;
        }
        try {
            $count = $this->app->webAuthn()->verifyAuthentication(
                $request->body,
                $challenge,
                $passkey['public_key'],
                $passkey['sign_count'],
                false,
            );
        } catch (WebAuthnException $exception) {
            $this->app->log->info('Passkey confirmation refused', ['reason' => $exception->getMessage(), 'user' => $user->id]);

            return $failure;
        }
        $this->passkeys()->recordUse($passkey['id'], $count);
        $this->app->auth()->markConfirmed();

        return Response::json(['redirect' => $this->app->url('/admin/confirm')]);
    }

    /** Offers the change that was waiting, or goes back where the user came from. */
    private function next(): Response
    {
        $session = $this->app->session();
        $pending = $session->pull('confirm.pending');
        if (is_array($pending) && is_string($pending['path'] ?? null) && is_array($pending['body'] ?? null)) {
            return $this->page('auth/continue', [
                'path' => self::safeAdminPath($pending['path']),
                'fields' => self::flatten($pending['body']),
            ]);
        }

        return $this->app->redirect(self::safeAdminPath($session->pull('confirm.return')));
    }

    private function formPage(?string $error, int $status = 200): Response
    {
        $user = $this->user();

        return $this->page('auth/confirm', [
            'error' => $error,
            'hasPassword' => $user->passwordHash !== null,
            'hasTotp' => $user->hasTotp,
            'hasPasskeys' => $this->passkeys()->credentialIds($user->id) !== [],
        ], $status);
    }

    /**
     * Form fields as name and value pairs, so nested arrays post back the same.
     *
     * @param array<mixed> $values
     * @return list<array{string, string}>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                array_push($fields, ...self::flatten($value, $name));
            } elseif (is_scalar($value)) {
                $fields[] = [$name, (string) $value];
            }
        }

        return $fields;
    }
}
