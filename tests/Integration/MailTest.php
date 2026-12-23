<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** How the site sends mail, through each transport, and the admin's test message. */
#[RunTestsInSeparateProcesses]
final class MailTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Kawiarnia');
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testTheAdminSetsSmtpAndTheTestMessageGoesThroughIt(): void
    {
        $this->signIn('admin');
        self::assertSame(200, $this->get('/admin/mail')->status);
        $saved = $this->post('/admin/mail', [
            'transport' => 'smtp', 'from' => 'strona@example.com', 'from_name' => 'Kawiarnia, Kraków', 'smtp_host' => 'mail.example.com',
            'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'strona', 'smtp_password' => 'tajne-haslo',
        ]);
        self::assertSame(302, $saved->status);
        $settings = $this->app->settings();
        self::assertSame('tajne-haslo', $settings->secret('mail.smtp_password'));
        self::assertStringNotContainsString('tajne-haslo', json_encode($settings->get('mail.smtp_password'), JSON_THROW_ON_ERROR));
        $page = $this->get('/admin/mail')->body;
        self::assertStringNotContainsString('tajne-haslo', $page);
        self::assertStringContainsString('placeholder="••••••••"', $page, 'Stored, and kept when the field is left empty.');
        $this->post('/admin/mail', [
            'transport' => 'smtp', 'from' => 'strona@example.com', 'from_name' => 'Kawiarnia, Kraków', 'smtp_host' => 'mail.example.com',
            'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'strona', 'smtp_password' => '',
        ]);
        self::assertSame('tajne-haslo', $settings->secret('mail.smtp_password'));

        $server = $this->smtp(['250 queued']);
        self::assertSame(302, $this->post('/admin/mail/test', ['to' => 'anna@example.com'])->status);
        $said = $this->heard($server);
        self::assertStringContainsString("EHLO ", $said);
        self::assertStringContainsString("AUTH LOGIN\r\n" . base64_encode('strona') . "\r\n" . base64_encode('tajne-haslo'), $said);
        self::assertStringContainsString("MAIL FROM:<strona@example.com>\r\nRCPT TO:<anna@example.com>\r\nDATA\r\n", $said);
        self::assertStringContainsString("From: =?UTF-8?B?" . base64_encode('Kawiarnia, Kraków') . "?= <strona@example.com>\r\n", $said);
        self::assertStringContainsString("Subject: =?UTF-8?B?" . base64_encode('Wiadomość testowa z Kawiarnia') . "?=\r\n", $said);
        self::assertStringEndsWith("\r\n.\r\nQUIT\r\n", $said);
        preg_match("/\r\n\r\n(.+)\r\n\\.\r\n/s", $said, $body);
        $text = base64_decode(str_replace("\r\n", '', $body[1] ?? ''));
        self::assertSame('Ta wiadomość pokazuje, że Kawiarnia może wysyłać pocztę.', $text);
        self::assertStringContainsString('anna@example.com', $this->get('/admin/mail')->body, 'It says where it went.');

        $refusing = $this->smtp(['550 5.7.1 Relay denied']);
        $this->post('/admin/mail/test', ['to' => 'anna@example.com']);
        $page = $this->get('/admin/mail')->body;
        self::assertStringContainsString('The SMTP server answered the message with: 550 5.7.1 Relay denied', $page);
        fclose($refusing);
    }

    public function testTheStoredPasswordGoesOnlyToItsServer(): void
    {
        $this->signIn('admin');
        $form = [
            'transport' => 'smtp', 'from' => 'strona@example.com', 'from_name' => 'Kawiarnia', 'smtp_host' => 'mail.example.com',
            'smtp_port' => '587', 'smtp_security' => 'tls', 'smtp_user' => 'strona', 'smtp_password' => 'tajne-haslo',
        ];
        self::assertSame(302, $this->post('/admin/mail', $form)->status);
        $form['smtp_password'] = '';
        $renamed = $this->post('/admin/mail', ['from_name' => 'Kawiarnia na rogu'] + $form);
        self::assertSame(302, $renamed->status, 'The same server keeps it.');
        $moves = ['smtp_host' => 'mail.attacker.example', 'smtp_port' => '2525', 'smtp_security' => 'ssl', 'smtp_user' => 'ktos'];
        foreach ($moves as $field => $value) {
            $refused = $this->post('/admin/mail', [$field => $value] + $form);
            self::assertSame(422, $refused->status, $field);
            self::assertStringContainsString('Wpisz hasło ponownie dla zmienionego serwera.', $refused->body, $field);
        }
        self::assertSame('mail.example.com', $this->app->settings()->string('mail.smtp_host'));
        $moved = $this->post('/admin/mail', ['smtp_host' => 'smtp.example.org', 'smtp_password' => 'nowe-haslo'] + $form);
        self::assertSame(302, $moved->status);
        self::assertSame('nowe-haslo', $this->app->settings()->secret('mail.smtp_password'));

        $plain = $this->post('/admin/mail', ['smtp_security' => 'none', 'smtp_password' => 'nowe-haslo'] + $form);
        self::assertSame(422, $plain->status);
        self::assertStringContainsString('Wybierz STARTTLS lub SSL/TLS: hasło nigdy nie jest wysyłane bez szyfrowania.', $plain->body);
    }

    public function testNothingAMessageCarriesCanAddAHeader(): void
    {
        $this->app->settings()->set('mail.transport', 'smtp');
        $this->app->settings()->set('mail.from', 'strona@example.com');
        $this->app->settings()->set('mail.smtp_host', 'mail.example.com');
        $this->app->settings()->set('mail.smtp_security', 'none');
        $server = $this->smtp(['250 queued']);
        $this->app->mailer()->send('anna@example.com', "Hej\r\nBcc: wszyscy@example.com", "Tekst.\n.\nKoniec.");
        $said = $this->heard($server);
        self::assertStringContainsString("Subject: Hej Bcc: wszyscy@example.com\r\n", $said);
        self::assertStringNotContainsString("\r\nBcc:", $said);

        $this->expectException(LumosException::class);
        $this->app->mailer()->send("anna@example.com>\r\nRCPT TO:<x@example.com", 'Hej', 'Tekst.');
    }

    public function testMicrosoft365SendsThroughGraphWithTheEntraApp(): void
    {
        $this->signIn('admin');
        $refused = $this->post('/admin/mail', [
            'transport' => 'graph', 'from' => 'biuro@example.com', 'smtp_port' => '587', 'graph_client' => 'nope',
        ]);
        self::assertSame(422, $refused->status);
        foreach (['graph_tenant', 'graph_client', 'graph_secret'] as $field) {
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        $this->post('/admin/mail', [
            'transport' => 'graph', 'from' => 'biuro@example.com', 'smtp_port' => '587', 'graph_tenant' => 'example.onmicrosoft.com',
            'graph_client' => '0b6f1e2a-3c4d-4e5f-8a9b-0c1d2e3f4a5b', 'graph_secret' => 'sekret',
        ]);

        $calls = [];
        $answers = [[200, '{"access_token":"t0k3n"}'], [202, '']];
        $this->app->mailer()->post = static function (string $url, array $headers, string $body) use (&$calls, &$answers): array {
            $calls[] = [$url, $headers, $body];

            return array_shift($answers) ?? [500, ''];
        };
        $this->post('/admin/mail/test', ['to' => 'anna@example.com']);
        self::assertSame('https://login.microsoftonline.com/example.onmicrosoft.com/oauth2/v2.0/token', $calls[0][0]);
        parse_str($calls[0][2], $form);
        self::assertSame(['0b6f1e2a-3c4d-4e5f-8a9b-0c1d2e3f4a5b', 'sekret', 'client_credentials'], [
            $form['client_id'] ?? null, $form['client_secret'] ?? null, $form['grant_type'] ?? null,
        ]);
        self::assertSame('https://graph.microsoft.com/v1.0/users/biuro%40example.com/sendMail', $calls[1][0]);
        self::assertContains('Authorization: Bearer t0k3n', $calls[1][1]);
        $sent = json_decode($calls[1][2], true);
        self::assertSame('anna@example.com', $sent['message']['toRecipients'][0]['emailAddress']['address'] ?? null);
        self::assertSame('Wiadomość testowa z Kawiarnia', $sent['message']['subject'] ?? null);

        $answers = [[401, '{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret.\r\nTrace ID: 1"}']];
        $this->post('/admin/mail/test', ['to' => 'anna@example.com']);
        $page = $this->get('/admin/mail')->body;
        self::assertStringContainsString('Microsoft refused the Entra app: AADSTS7000215: Invalid client secret.', $page);
    }

    public function testOnlyThoseWhoManageSettingsSetMail(): void
    {
        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/mail')->status);
        self::assertSame(403, $this->post('/admin/mail/test', ['to' => 'anna@example.com'])->status);
    }

    /**
     * An SMTP server that greets, takes the sign-in and the message, and answers it with the last of its answers.
     *
     * @param list<string> $end what it answers the message with
     * @return resource the server's end, to hear what it was told
     */
    private function smtp(array $end)
    {
        // Windows has no Unix sockets; Linux pairs only them.
        $family = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: self::fail('No socket pair.');
        [$client, $server] = $pair;
        $answers = ['220 mail.example.com', '250-mail.example.com', '250 AUTH LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 OK'];
        $flow = ['250 sender OK', '250 recipient OK', '354 go on', ...$end, '221 bye'];
        $user = $this->app->settings()->string('mail.smtp_user');
        fwrite($server, implode("\r\n", [...($user === '' ? array_slice($answers, 0, 3) : $answers), ...$flow]) . "\r\n");
        $this->app->mailer()->connect = static fn (): mixed => $client;

        return $server;
    }

    /** @param resource $server */
    private function heard($server): string
    {
        stream_set_blocking($server, false);

        return (string) stream_get_contents($server);
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function get(string $path): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', cookies: $cookies));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }
}
