<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\Totp;
use Dotify\Lumos\Security\WebAuthn\WebAuthnException;
use Dotify\Lumos\Translator;

/** The signed-in user's own account: profile, password, second factors and sessions. */
final class AccountController extends Controller
{
    public function show(): Response
    {
        return $this->accountPage([]);
    }

    public function saveProfile(Request $request): Response
    {
        $user = $this->user();
        $locale = $request->input('locale');
        $locales = Translator::available($this->app->languageDirectories());
        try {
            $this->app->users()->updateProfile(
                $user->id,
                $request->input('name'),
                $request->input('email'),
                array_key_exists($locale, $locales) ? $locale : null,
            );
            $picture = (int) $request->input('picture');
            $this->app->users()->updateAbout($user->id, $request->input('bio'), $picture > 0 ? $picture : null, $this->app->media());
        } catch (ValidationException $exception) {
            return $this->accountPage($this->translateErrors($exception->errors), 422);
        }
        $this->audit('user.profile_changed', 'user:' . $user->id);

        return $this->redirectWith('/admin/account', 'success', $this->t('Your profile is saved.'));
    }

    /**
     * The admin's language, from the account menu: only the user's own language changes, so no confirmation is asked
     * for. Back to the screen it was chosen on.
     */
    public function saveLanguage(Request $request): Response
    {
        $locale = $request->input('locale');
        $locales = Translator::available($this->app->languageDirectories());
        $this->app->users()->setLocale($this->user()->id, array_key_exists($locale, $locales) ? $locale : null);
        $back = $request->input('back');

        return Response::redirect($this->app->url(preg_match('~^/admin(/[A-Za-z0-9/_-]*)?$~', $back) === 1 ? $back : '/admin'));
    }

    public function changePassword(Request $request): Response
    {
        $user = $this->user();
        // An account without a password (Microsoft, Nox support) gets its first one only from a link an administrator
        // gives: a session someone took over must not become a password of its own.
        if ($user->passwordHash === null) {
            return $this->accountPage(['new_password' => $this->t('Ask an administrator for a link to set your password.')], 403);
        }
        if (!password_verify($request->input('current_password'), $user->passwordHash)) {
            return $this->failedAttempt($user, $request)
                ?? $this->accountPage(['current_password' => $this->t('Your current password is not right.')], 422);
        }
        try {
            $this->app->users()->setPassword($user->id, $request->input('new_password'), $user->email);
        } catch (ValidationException $exception) {
            return $this->accountPage(['new_password' => $this->t($exception->first())], 422);
        }
        $this->app->auth()->revokeAll($user->id, true);
        $this->audit('user.password_changed', 'user:' . $user->id);

        return $this->redirectWith('/admin/account', 'success', $this->t('Your password is changed. Other browsers were signed out.'));
    }

    public function totpSetup(): Response
    {
        $user = $this->user();
        if ($user->hasTotp) {
            return $this->app->redirect('/admin/account');
        }
        $secret = Totp::generateSecret();
        $this->app->session()->set('totp.setup', $secret);

        return $this->page('admin/two-factor', [
            'secret' => $secret,
            'uri' => Totp::uri($secret, $user->email, $this->app->settings()->string('site.name', 'Lumos')),
            'error' => null,
        ]);
    }

    public function enableTotp(Request $request): Response
    {
        $user = $this->user();
        $secret = $this->app->session()->get('totp.setup');
        if (!is_string($secret) || $user->hasTotp) {
            return $this->app->redirect('/admin/account/two-factor');
        }
        $twoFactor = $this->twoFactor();
        if (!$twoFactor->enableTotp($user, $secret, (string) preg_replace('/\s+/', '', $request->input('code')))) {
            return $this->page('admin/two-factor', [
                'secret' => $secret,
                'uri' => Totp::uri($secret, $user->email, $this->app->settings()->string('site.name', 'Lumos')),
                'error' => $this->t('That code is not right. Check the time on your phone and try again.'),
            ], 422);
        }
        $this->app->session()->remove('totp.setup');
        $this->audit('user.totp_enabled', 'user:' . $user->id);
        if ($twoFactor->remainingRecoveryCodes($user) === 0) {
            return $this->page('admin/recovery-codes', ['codes' => $twoFactor->newRecoveryCodes($user), 'first' => true]);
        }

        return $this->redirectWith('/admin/account', 'success', $this->t('Your authenticator app is set up.'));
    }

    public function disableTotp(): Response
    {
        $user = $this->user();
        $this->twoFactor()->disableTotp($user);
        $this->audit('user.totp_disabled', 'user:' . $user->id);

        return $this->redirectWith('/admin/account', 'success', $this->t('The authenticator app is removed from your account.'));
    }

    public function recoveryCodes(): Response
    {
        $user = $this->user();
        $codes = $this->twoFactor()->newRecoveryCodes($user);
        $this->audit('user.recovery_codes_created', 'user:' . $user->id);

        return $this->page('admin/recovery-codes', ['codes' => $codes, 'first' => false]);
    }

    public function passkeyOptions(): Response
    {
        $user = $this->user();
        $challenge = Crypto::randomToken(32);
        $this->app->session()->set('webauthn.register', $challenge);
        $handle = $this->passkeyHandle($user);

        return Response::json($this->app->webAuthn()->registrationOptions(
            $handle,
            $user->email,
            $user->name,
            $challenge,
            $this->passkeys()->credentialIds($user->id),
        ));
    }

    public function addPasskey(Request $request): Response
    {
        $user = $this->user();
        $challenge = $this->app->session()->pull('webauthn.register');
        if (!is_string($challenge)) {
            return Response::jsonError(422, 'passkey_failed', $this->t('Adding the passkey took too long. Try again.'));
        }
        try {
            $credential = $this->app->webAuthn()->verifyRegistration($request->body, $challenge, false);
        } catch (WebAuthnException $exception) {
            $this->app->log->info('Passkey registration refused', ['reason' => $exception->getMessage(), 'user' => $user->id]);

            return Response::jsonError(422, 'passkey_failed', $this->t('This passkey could not be added. Try again.'));
        }
        if ($this->passkeys()->findByCredentialId($credential->id) !== null) {
            return Response::jsonError(422, 'passkey_exists', $this->t('This passkey is already added.'));
        }
        $name = trim($request->input('name')) ?: $this->t('Passkey');
        $this->passkeys()->add($user->id, $credential, $name);
        $this->audit('user.passkey_added', 'user:' . $user->id, ['name' => $name]);
        $this->app->session()->flash('success', $this->t('Your passkey is added. Use it the next time you sign in.'));

        return Response::json(['redirect' => $this->app->url('/admin/account')]);
    }

    /** @param array<string, string> $params */
    public function deletePasskey(Request $request, array $params): Response
    {
        $user = $this->user();
        if ($this->passkeys()->delete($user->id, (int) $params['id'])) {
            $this->audit('user.passkey_removed', 'user:' . $user->id, ['passkey' => (int) $params['id']]);
        }

        return $this->redirectWith('/admin/account', 'success', $this->t('The passkey is removed.'));
    }

    /** @param array<string, string> $params */
    public function revokeSession(Request $request, array $params): Response
    {
        $user = $this->user();
        $this->app->auth()->revokeSession($user, $params['id']);
        $this->audit('user.session_ended', 'user:' . $user->id);

        return $this->redirectWith('/admin/account', 'success', $this->t('That browser is signed out.'));
    }

    /**
     * The picture on the form: the one just chosen when the page comes back with errors, else the saved one.
     *
     * @return array{id: int, src: string}|null
     */
    private function picture(?int $saved, mixed $sent): ?array
    {
        $id = is_numeric($sent) ? (int) $sent : (int) $saved;
        $image = $id > 0 ? $this->app->media()->image($id) : null;

        return $image === null ? null : ['id' => $id, 'src' => $image['src']];
    }

    /** @param array<string, string> $errors already translated */
    private function accountPage(array $errors, int $status = 200): Response
    {
        $user = $this->user();
        $request = $this->app->request();

        return $this->page('admin/account', [
            'errors' => $errors,
            'old' => $request->body,
            'picture' => $this->picture($user->pictureId, $request->body['picture'] ?? null),
            'locales' => Translator::available($this->app->languageDirectories()),
            'passkeys' => $this->passkeys()->forUser($user->id),
            'recoveryCodesLeft' => $this->twoFactor()->remainingRecoveryCodes($user),
            'sessions' => $this->app->auth()->sessions($user),
            // Adding a passkey runs in the browser, so it cannot stop to confirm: confirm first.
            'confirmed' => $this->app->auth()->confirmedRecently(),
        ], $status);
    }
}
