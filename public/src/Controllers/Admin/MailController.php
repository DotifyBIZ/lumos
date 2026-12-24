<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Mailer;
use Dotify\Lumos\SiteHealth;

/**
 * How the site sends mail (Mailer), and a test message to see that it arrives. Secrets typed here are stored
 * encrypted and never shown again; an empty field keeps the one stored.
 */
final class MailController extends Controller
{
    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const HOST = '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/iD';

    public function edit(): Response
    {
        return $this->form([], []);
    }

    public function update(Request $request): Response
    {
        $transport = in_array($request->input('transport'), Mailer::TRANSPORTS, true) ? $request->input('transport') : 'mail';
        $from = trim($request->input('from'));
        $name = trim((string) preg_replace('/\s+/u', ' ', $request->input('from_name')));
        $host = strtolower(trim($request->input('smtp_host')));
        $port = (int) $request->input('smtp_port');
        $security = in_array($request->input('smtp_security'), Mailer::SECURITY, true) ? $request->input('smtp_security') : 'tls';
        $user = trim($request->input('smtp_user'));
        $tenant = strtolower(trim($request->input('graph_tenant')));
        $client = strtolower(trim($request->input('graph_client')));

        $settings = $this->app->settings();
        $errors = [];
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || mb_strlen($from) > 190) {
            $errors['from'] = 'Enter the address the site sends from.';
        }
        if (mb_strlen($name) > 190) {
            $errors['from_name'] = 'Keep the name to 190 characters.';
        }
        if (($transport === 'smtp' || $host !== '') && preg_match(self::HOST, $host) !== 1) {
            $errors['smtp_host'] = 'Enter the SMTP server\'s name, such as smtp.example.com.';
        }
        if ($port < 1 || $port > 65535) {
            $errors['smtp_port'] = 'Enter a port from 1 to 65535.';
        }
        if (mb_strlen($user) > 190 || preg_match('/[\x00-\x1f]/', $user) === 1) {
            $errors['smtp_user'] = 'Keep the user name to 190 characters.';
        }
        if ($security === 'none' && $user !== '') {
            $errors['smtp_security'] = 'Choose STARTTLS or SSL/TLS: a password is never sent unencrypted.';
        }
        // The stored password goes only to the server it was given for: another server, port, user or security needs it
        // again.
        $server = [
            $settings->string('mail.smtp_host'),
            $settings->int('mail.smtp_port', 587),
            $settings->string('mail.smtp_security', 'tls'),
            $settings->string('mail.smtp_user'),
        ];
        $moved = $server !== [$host, $port, $security, $user];
        if ($moved && $request->input('smtp_password') === '' && $settings->hasSecret('mail.smtp_password')) {
            $errors['smtp_password'] = 'Enter the password again for the changed server.';
        }
        if (($transport === 'graph' || $tenant !== '') && preg_match(self::GUID, $tenant) !== 1 && preg_match(self::HOST, $tenant) !== 1) {
            $errors['graph_tenant'] = 'Enter the tenant\'s ID or its domain.';
        }
        if (($transport === 'graph' || $client !== '') && preg_match(self::GUID, $client) !== 1) {
            $errors['graph_client'] = 'Enter the app\'s client ID, as Entra shows it.';
        }
        if ($transport === 'graph' && $request->input('graph_secret') === '' && !$settings->hasSecret('mail.graph_secret')) {
            $errors['graph_secret'] = 'Enter the app\'s client secret.';
        }
        if ($errors !== []) {
            return $this->form($this->translateErrors($errors), $request->body, 422);
        }

        $settings->set('mail.transport', $transport);
        $settings->set('mail.from', $from);
        $settings->set('mail.from_name', $name);
        $settings->set('mail.smtp_host', $host);
        $settings->set('mail.smtp_port', $port);
        $settings->set('mail.smtp_security', $security);
        $settings->set('mail.smtp_user', $user);
        $settings->set('mail.graph_tenant', $tenant);
        $settings->set('mail.graph_client', $client);
        foreach (['smtp_password', 'graph_secret'] as $secret) {
            if ($request->input($secret) !== '') {
                $settings->setSecret('mail.' . $secret, $request->input($secret));
            }
        }
        $this->audit('mail.updated', 'settings', ['transport' => $transport]);

        return $this->redirectWith('/admin/mail', 'success', $this->t('Settings saved.'));
    }

    public function test(Request $request): Response
    {
        $to = trim($request->input('to'));
        $site = $this->app->settings()->string('site.name', 'Lumos');
        try {
            $this->app->mailer()->send(
                $to,
                $this->t('Test message from %s', $site),
                $this->t('This message shows that %s can send mail.', $site),
            );
        } catch (LumosException $exception) {
            $this->app->settings()->set(SiteHealth::MAIL_TESTED, ['at' => time(), 'ok' => false]);

            return $this->redirectWith('/admin/mail', 'danger', $this->t('The test message was not sent: %s', $exception->getMessage()));
        }
        $this->app->settings()->set(SiteHealth::MAIL_TESTED, ['at' => time(), 'ok' => true]);
        $this->audit('mail.tested', 'settings', ['to' => $to]);

        return $this->redirectWith('/admin/mail', 'success', $this->t('The test message is sent to %s.', $to));
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function form(array $errors, array $old, int $status = 200): Response
    {
        $settings = $this->app->settings();

        return $this->page('admin/mail', [
            'errors' => $errors,
            'old' => $old,
            'values' => [
                'transport' => $settings->string('mail.transport', 'mail'),
                'from' => $settings->string('mail.from'),
                'from_name' => $settings->string('mail.from_name', $settings->string('site.name')),
                'smtp_host' => $settings->string('mail.smtp_host'),
                'smtp_port' => (string) $settings->int('mail.smtp_port', 587),
                'smtp_security' => $settings->string('mail.smtp_security', 'tls'),
                'smtp_user' => $settings->string('mail.smtp_user'),
                'graph_tenant' => $settings->string('mail.graph_tenant'),
                'graph_client' => $settings->string('mail.graph_client'),
            ],
            'secrets' => [
                'smtp_password' => $settings->hasSecret('mail.smtp_password'),
                'graph_secret' => $settings->hasSecret('mail.graph_secret'),
            ],
            'me' => $this->user()->email,
        ], $status);
    }
}
