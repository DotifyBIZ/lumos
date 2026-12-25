<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Members;
use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Spam;

/**
 * Visitors' own accounts on the site (Members): register when the admin allows it (members.registration), confirm
 * the address by the link mailed to it, sign in, set a new password by mail, and change or delete the account.
 * Answers in the theme's layout (views/account.php). Whether an address has an account is never told: registering
 * it again mails its owner a link to set a new password instead.
 */
final class AccountController
{
    private const CONFIRM_SECONDS = 2 * 86400;
    private const RESET_SECONDS = 3600;

    public function __construct(private readonly App $app)
    {
        // Its pages and mail are in the site's first language.
        $app->setLocale($app->contentLocales()[0]);
    }

    public function show(Request $request): Response
    {
        $member = $this->app->member();
        if ($member === null) {
            return Response::redirect($this->app->url('/account/sign-in', ['back' => '/account']), 303);
        }

        return $this->screen('profile', ['member' => $member, 'notice' => $this->flash()]);
    }

    public function update(Request $request): Response
    {
        $member = $this->app->member() ?? throw HttpException::forbidden('Sign in first.');
        $errors = [];
        try {
            $this->app->members()->rename($member['id'], $request->input('name'));
        } catch (ValidationException $exception) {
            $errors += $exception->errors;
        }
        if ($request->input('password') !== '') {
            if (!password_verify($request->input('current'), $member['password_hash'])) {
                $errors['current'] = 'Your current password is not right.';
            } else {
                try {
                    $this->app->members()->setPassword($member['id'], $request->input('password'), $member['email']);
                    // Other browsers are signed out by the new password; this one stays.
                    $this->enter($member['id']);
                } catch (ValidationException $exception) {
                    $errors += $exception->errors;
                }
            }
        }
        if ($errors !== []) {
            return $this->screen('profile', ['member' => $member, 'errors' => $this->said($errors)], 422);
        }

        return $this->done('/account', 'Your account is saved.');
    }

    public function delete(Request $request): Response
    {
        $member = $this->app->member() ?? throw HttpException::forbidden('Sign in first.');
        if (!password_verify($request->input('delete'), $member['password_hash'])) {
            return $this->screen('profile', [
                'member' => $member,
                'errors' => $this->said(['delete' => 'Your current password is not right.']),
            ], 422);
        }
        $this->app->members()->delete($member['id']);
        $this->app->session()->remove('member');
        $this->app->session()->regenerate();

        return $this->screen('notice', ['notice' => $this->t('Your account is deleted.')]);
    }

    public function signInForm(Request $request): Response
    {
        if ($this->app->member() !== null) {
            return Response::redirect($this->app->url($this->back($request)), 303);
        }

        return $this->screen('sign-in', ['back' => $this->back($request), 'notice' => $this->flash()]);
    }

    public function signIn(Request $request): Response
    {
        $email = $request->input('email');
        $back = $this->back($request);
        $throttle = new Throttle($this->app->db(), $this->app->crypto(), $this->app->log);
        // Kept apart from the admin's attempts, so failing here never locks someone out of the admin. Counted against the
        // stored address, which the database also finds by variants of it, such as surrounding spaces.
        $key = 'member:' . ($this->app->members()->byEmail($email)['email'] ?? Users::normaliseEmail($email));
        if ($throttle->isBlocked($key, $request->ip())) {
            return $this->screen('sign-in', ['back' => $back, 'email' => $email, 'errors' => $this->said([
                'email' => 'Too many attempts. Try again in a few minutes.',
            ])], 429);
        }
        $members = $this->app->members();
        $member = $members->check($email, $request->input('password'));
        $throttle->record($key, $request->ip(), $member !== null);
        $waiting = $member === null ? $members->byEmail($email) : null;
        if ($waiting !== null && $members->awaitsPassword($waiting)) {
            // Imported with no password from the old site: told as "forgot your password" tells it, and throttled the same.
            return $this->forgot($request);
        }
        if ($member === null) {
            return $this->screen('sign-in', ['back' => $back, 'email' => $email, 'errors' => $this->said([
                'email' => 'The email or password is not right.',
            ])], 422);
        }
        if ($member['confirmed_at'] === null) {
            $this->mailConfirmation($member);

            return $this->screen('notice', ['notice' => $this->t('Confirm your address first: we sent you the link again.')]);
        }
        $this->enter($member['id']);
        if ($members->welcomed($member['id'])) {
            try {
                $this->app->users()->assertPassword($request->input('password'), $member['email']);
                $welcome = 'Welcome! Your account moved here from the old site, and your password works as before.';
            } catch (ValidationException) {
                $welcome = 'Welcome! Your account moved here from the old site. Choose a new password of at least 12 characters.';
            }

            return $this->done('/account', $welcome);
        }

        return Response::redirect($this->app->url($back), 303);
    }

    public function signOut(Request $request): Response
    {
        $this->app->session()->remove('member');
        $this->app->session()->regenerate();

        return Response::redirect($this->app->url('/'), 303);
    }

    public function registerForm(Request $request): Response
    {
        $this->assertOpen();

        return $this->screen('register', []);
    }

    public function register(Request $request): Response
    {
        $this->assertOpen();
        $sent = $this->screen('notice', ['notice' => $this->t('Check your inbox: we sent you a link to confirm your address.')]);
        if ($request->input('website') !== '') {
            // Filled in by a script: it is told the link is sent, and nothing is kept.
            return $sent;
        }
        if ($this->spam()->busy('account', $request->ip())) {
            return $this->screen('register', ['old' => $this->old($request), 'errors' => $this->said([
                'email' => 'Too many attempts. Try again in a few minutes.',
            ])], 429);
        }
        try {
            $id = $this->app->members()->register($request->input('email'), $request->input('name'), $request->input('password'));
        } catch (ValidationException $exception) {
            return $this->screen('register', ['old' => $this->old($request), 'errors' => $this->said($exception->errors)], 422);
        }
        $this->spam()->sent('account', $request->ip());
        $member = $id === null
            ? $this->app->members()->byEmail($request->input('email'))
            : $this->app->members()->find($id);
        if ($member !== null) {
            // An address that has an account already is told how to get back in, not that it has one.
            $id === null ? $this->mailReset($member) : $this->mailConfirmation($member);
        }

        return $sent;
    }

    public function confirm(Request $request): Response
    {
        $token = $this->app->crypto()->verify('member.confirm', $request->queryString('t'));
        $member = is_int($token['id'] ?? null) ? $this->app->members()->find($token['id']) : null;
        if ($member === null) {
            return $this->screen('notice', ['notice' => $this->t('This link has expired. Sign in to get a new one.')], 400);
        }
        $this->app->members()->confirm($member['id']);
        $this->app->session()->set('account.notice', 'Your address is confirmed. You can sign in now.');

        return Response::redirect($this->app->url('/account/sign-in'), 303);
    }

    public function forgotForm(Request $request): Response
    {
        return $this->screen('forgot', []);
    }

    public function forgot(Request $request): Response
    {
        $sent = $this->screen('notice', [
            'notice' => $this->t('If an account uses this address, we sent it a link to set a new password.'),
        ]);
        if ($request->input('website') !== '') {
            return $sent;
        }
        if ($this->spam()->busy('account', $request->ip())) {
            return $this->screen('forgot', ['errors' => $this->said(['email' => 'Too many attempts. Try again in a few minutes.'])], 429);
        }
        $this->spam()->sent('account', $request->ip());
        $member = $this->app->members()->byEmail($request->input('email'));
        if ($member !== null) {
            $this->mailReset($member);
        }

        return $sent;
    }

    public function resetForm(Request $request): Response
    {
        if ($this->resetting($request->queryString('t')) === null) {
            return $this->screen('notice', ['notice' => $this->t('This link has expired. Ask for a new one.')], 400);
        }

        return $this->screen('reset', ['token' => $request->queryString('t')]);
    }

    public function reset(Request $request): Response
    {
        $member = $this->resetting($request->input('t'));
        if ($member === null) {
            return $this->screen('notice', ['notice' => $this->t('This link has expired. Ask for a new one.')], 400);
        }
        try {
            $this->app->members()->setPassword($member['id'], $request->input('password'), $member['email']);
        } catch (ValidationException $exception) {
            return $this->screen('reset', ['token' => $request->input('t'), 'errors' => $this->said($exception->errors)], 422);
        }
        // The link came to the address, so it is confirmed too.
        $this->app->members()->confirm($member['id']);
        $this->enter($member['id']);

        return $this->done('/account', 'Your new password is set.');
    }

    /**
     * Signs this browser in, with the account's password as it is now.
     */
    private function enter(int $id): void
    {
        $this->app->session()->regenerate();
        $member = $this->app->members()->find($id);
        if ($member !== null) {
            $this->app->session()->set('member', ['id' => $id, 'print' => Members::fingerprint($member)]);
            $this->app->members()->signedIn($id);
        }
    }

    /** @return array{id: int, email: string, name: string, password_hash: string, confirmed_at: string|null, created_at: string, last_login_at: string|null}|null */
    private function resetting(string $token): ?array
    {
        $payload = $this->app->crypto()->verify('member.reset', $token);
        $member = is_int($payload['id'] ?? null) ? $this->app->members()->find($payload['id']) : null;

        // Once the password changes, the link no longer works.
        return $member !== null && hash_equals(Members::fingerprint($member), (string) ($payload['print'] ?? '')) ? $member : null;
    }

    /** @param array{id: int, email: string, name: string} $member */
    private function mailConfirmation(array $member): void
    {
        $token = $this->app->crypto()->sign('member.confirm', ['id' => $member['id']], self::CONFIRM_SECONDS);
        $link = $this->link('/account/confirm', $token);
        $this->mail($member['email'], $this->t('Confirm your address at %s', $this->site()), $this->t(
            "Hello %s,\n\nopen this link to confirm your address and finish registering at %s:\n\n%s\n\n"
            . "The link works for two days. If you did not register, ignore this message.",
            $member['name'],
            $this->site(),
            $link,
        ));
    }

    /** @param array{id: int, email: string, name: string, password_hash: string} $member */
    private function mailReset(array $member): void
    {
        $payload = ['id' => $member['id'], 'print' => Members::fingerprint($member)];
        $token = $this->app->crypto()->sign('member.reset', $payload, self::RESET_SECONDS);
        $this->mail($member['email'], $this->t('Set a new password at %s', $this->site()), $this->t(
            "Hello %s,\n\nopen this link to set a new password for your account at %s:\n\n%s\n\n"
            . "The link works for an hour. If you did not ask for it, ignore this message: your password stays as it is.",
            $member['name'],
            $this->site(),
            $this->link('/account/reset', $token),
        ));
    }

    /** Sent once the page has gone, so how long the answer takes never tells whether an account has this address. */
    private function mail(string $to, string $subject, string $text): void
    {
        $this->app->afterResponse(function () use ($to, $subject, $text): void {
            try {
                $this->app->mailer()->send($to, $subject, $text);
            } catch (LumosException $exception) {
                // The visitor is told the same either way; the admin finds it in the log.
                $this->app->log->error('A visitor account message could not be sent', ['message' => $exception->getMessage()]);
            }
        });
    }

    private function link(string $path, string $token): string
    {
        $site = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/');

        return $site . $path . '?t=' . rawurlencode($token);
    }

    private function site(): string
    {
        return $this->app->settings()->string('site.name', 'Lumos');
    }

    private function assertOpen(): void
    {
        if (!$this->app->settings()->bool('members.registration')) {
            throw HttpException::notFound();
        }
    }

    /** Where to go after signing in: a path on this site, or the account. */
    private function back(Request $request): string
    {
        $back = $request->input('back', $request->queryString('back'));

        return preg_match('#^/(?![/\\\\])[^\s]*$#', $back) === 1 ? $back : '/account';
    }

    private function done(string $path, string $notice): Response
    {
        $this->app->session()->set('account.notice', $notice);

        return Response::redirect($this->app->url($path), 303);
    }

    private function flash(): ?string
    {
        $notice = $this->app->session()->get('account.notice');
        $this->app->session()->remove('account.notice');

        return is_string($notice) ? $this->t($notice) : null;
    }

    /**
     * @param array<string, string> $errors English messages
     * @return array<string, string>
     */
    private function said(array $errors): array
    {
        return array_map(fn (string $message): string => $this->t($message), $errors);
    }

    private function t(string $text, string|int ...$values): string
    {
        return $this->app->translator()->t($text, ...$values);
    }

    /** @return array{email: string, name: string} what is shown again: never the password */
    private function old(Request $request): array
    {
        return ['email' => $request->input('email'), 'name' => $request->input('name')];
    }

    private function spam(): Spam
    {
        return new Spam($this->app->db(), $this->app->crypto(), $this->app->log);
    }

    /** @param array<string, mixed> $data */
    private function screen(string $screen, array $data, int $status = 200): Response
    {
        $data += ['screen' => $screen, 'errors' => [], 'old' => [], 'notice' => null, 'back' => '/account', 'email' => '', 'token' => ''];
        $data['open'] = $this->app->settings()->bool('members.registration');

        return (new SiteController($this->app))->themed('account', $data, $status);
    }
}
