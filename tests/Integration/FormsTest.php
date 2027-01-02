<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Forms;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Security\Spam;

/** A form block on a page: what visitors send through it is checked, kept for the admin and sent on. */
final class FormsTest extends DatabaseTestCase
{
    private App $app;

    /** @var list<array<string, mixed>> the messages Microsoft was asked to send */
    private array $sent = [];

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $settings = $this->app->settings();
        $settings->set('site.name', 'Kawiarnia');
        $settings->set('site.locale', 'pl');
        $settings->set('content.locales', ['pl']);
        $settings->set('mail.transport', 'graph');
        $settings->set('mail.from', 'strona@example.com');
        $settings->set('mail.graph_tenant', 'example.onmicrosoft.com');
        $settings->set('mail.graph_client', '0b6f1e2a-3c4d-4e5f-8a9b-0c1d2e3f4a5b');
        $settings->setSecret('mail.graph_secret', 'sekret');
        $this->app->mailer()->post = function (string $url, array $headers, string $body): array {
            if (str_contains($url, '/token')) {
                return [200, '{"access_token":"t"}'];
            }
            $this->sent[] = (array) json_decode($body, true)['message'];

            return [202, ''];
        };
    }

    public function testAVisitorsMessageIsCheckedKeptAndSentOn(): void
    {
        $page = $this->contact();
        $html = $this->get('/kontakt')->body;
        self::assertStringContainsString('<form class="l-form__form" id="form-f1" method="post" action="/forms">', $html);
        self::assertStringContainsString('name="f[email]" type="email"', $html);
        self::assertStringContainsString('<option>Rezerwacja</option>', $html);
        self::assertMatchesRegularExpression('/name="token" value="[^"]+"/', $html);
        self::assertStringContainsString('for="form-f1-imie">Imię *</label>', $html, 'Required fields are marked unless turned off.');
        self::assertStringContainsString('name="f[wiadomosc]" rows="5"', $html);

        $answers = [
            'imie' => 'Anna', 'email' => 'anna@example.com', 'temat' => 'Rezerwacja', 'wiadomosc' => "Stolik\r\nna 4", 'zgoda' => '1',
        ];
        $sent = $this->send($page, $answers);
        self::assertSame([303, '/kontakt?form=f1%3Asent#form-f1'], [$sent->status, $sent->header('Location')]);
        $list = $this->app->forms()->listing(1)['items'];
        self::assertCount(1, $list);
        self::assertSame(['Kontakt', 'Kontakt'], [$list[0]['form'], $list[0]['page']]);
        self::assertSame(
            [
                ['Imię', 'Anna'], ['E-mail', 'anna@example.com'], ['Temat', 'Rezerwacja'], ['Wiadomość', "Stolik\nna 4"],
                ['Zgadzam się', '✓'],
            ],
            array_map(static fn (array $answer): array => [$answer['label'], $answer['value']], $list[0]['data']),
        );
        $to = array_map(static fn (array $message): mixed => $message['toRecipients'][0]['emailAddress']['address'] ?? null, $this->sent);
        self::assertSame(['biuro@example.com', 'szef@example.com'], $to, 'Each of the form\'s addresses.');
        $message = $this->sent[0];
        self::assertSame('Nowa rezerwacja', $message['subject'] ?? null);
        self::assertSame('anna@example.com', $message['replyTo'][0]['emailAddress']['address'] ?? null, 'Replying answers Anna.');
        self::assertStringContainsString("Wiadomość:\nStolik\nna 4", $message['body']['content'] ?? '');
        self::assertStringContainsString('Dziękujemy, odezwiemy się.', $this->get('/kontakt', ['form' => 'f1:sent'])->body);
    }

    public function testWhatIsWrongOrFromAScriptIsNotKept(): void
    {
        $page = $this->contact();
        $valid = ['imie' => 'Anna', 'email' => 'anna@example.com', 'temat' => 'Rezerwacja', 'wiadomosc' => 'Stolik', 'zgoda' => '1'];
        $cases = [
            'invalid' => [['email' => 'nie-adres'] + $valid, []],
            'invalid ' => [['temat' => 'Coś innego'] + $valid, []],
            'invalid  ' => [array_diff_key($valid, ['zgoda' => 1]), []],
            'sent' => [$valid, ['website' => 'http://spam.example.com']],
        ];
        foreach ($cases as $result => [$answers, $extra]) {
            $response = $this->send($page, $answers, $extra);
            self::assertSame('/kontakt?form=f1%3A' . trim($result) . '#form-f1', $response->header('Location'), $result);
        }
        $tooSoon = $this->send($page, $valid, [], time());
        self::assertStringContainsString('f1%3Aexpired', (string) $tooSoon->header('Location'));
        self::assertSame(404, $this->send($page, $valid, ['token' => 'zmyslony.token'])->status);
        self::assertSame([], $this->app->forms()->listing(1)['items']);
        self::assertSame([], $this->sent);

        $this->app->entries()->update($page, ['status' => Entries::DRAFT], null, null);
        self::assertSame(404, $this->send($page, $valid)->status, 'A page taken down takes no more messages.');
    }

    public function testOneAddressSendsOnlyAFewAndLinkMarkupIsNotKept(): void
    {
        $page = $this->contact();
        $valid = ['imie' => 'Anna', 'email' => 'anna@example.com', 'temat' => 'Rezerwacja', 'wiadomosc' => 'Stolik', 'zgoda' => '1'];
        $linked = $this->send($page, ['wiadomosc' => 'Tanio <a href="https://spam.example">tutaj</a>'] + $valid);
        self::assertStringContainsString('f1%3Asent', (string) $linked->header('Location'), 'A script learns nothing.');
        for ($i = 1; $i <= Spam::MAX_SENT; $i++) {
            self::assertStringContainsString('f1%3Asent', (string) $this->send($page, $valid)->header('Location'));
        }
        $busy = $this->send($page, $valid);
        self::assertStringContainsString('f1%3Abusy', (string) $busy->header('Location'));
        self::assertCount(Spam::MAX_SENT, $this->app->forms()->listing(1)['items'], 'Not the linking one or the one too many.');
        self::assertCount(Spam::MAX_SENT * 2, $this->sent, 'To each of its two addresses.');
        $shown = $this->get('/kontakt', ['form' => 'f1:busy'])->body;
        self::assertStringContainsString('Wysłano stąd zbyt wiele wiadomości', $shown);

        $elsewhere = $this->send($page, $valid, ip: '203.0.113.9');
        self::assertStringContainsString('f1%3Asent', (string) $elsewhere->header('Location'), 'Someone else still gets through.');
    }

    public function testTheAdminReadsAndDeletesWhatWasSent(): void
    {
        $page = $this->contact();
        $answers = ['imie' => 'Anna', 'email' => 'anna@example.com', 'temat' => 'Opinia', 'wiadomosc' => '<b>Pyszne</b>'];
        $this->send($page, $answers + ['zgoda' => '1']);
        $this->signIn('editor');
        $list = $this->get('/admin/submissions')->body;
        self::assertStringContainsString('&lt;b&gt;Pyszne&lt;/b&gt;', $list);
        $id = (int) self::$db->value('SELECT id FROM form_submissions');
        self::assertSame(302, $this->post('/admin/submissions/' . $id . '/delete')->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM form_submissions'));
        self::assertSame('submission.deleted', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/submissions')->status);
    }

    public function testAFormMayLeaveRequiredFieldsUnmarkedAndSizeItsTextArea(): void
    {
        $content = Forms::clean(['mark' => false, 'fields' => [
            ['id' => 'a', 'type' => 'textarea', 'label' => 'Wiadomość', 'required' => true, 'rows' => 4],
            ['id' => 'b', 'type' => 'textarea', 'label' => 'Długa', 'rows' => 99],
            ['id' => 'c', 'type' => 'text', 'label' => 'Imię', 'rows' => 4],
        ]]);
        self::assertFalse($content['mark']);
        self::assertSame([4, 20], [$content['fields'][0]['rows'] ?? null, $content['fields'][1]['rows'] ?? null], 'Within bounds.');
        self::assertArrayNotHasKey('rows', $content['fields'][2], 'Only a text area has rows.');
        self::assertTrue(Forms::clean([])['mark'], 'Marked by default.');
    }

    /** A published contact page with one form, as an editor would build it. */
    private function contact(): Entry
    {
        $form = ['id' => 'f1', 'type' => 'form', 'content' => [
            'name' => 'Kontakt', 'button' => 'Wyślij', 'success' => 'Dziękujemy, odezwiemy się.',
            'email' => 'biuro@example.com, szef@example.com', 'subject' => 'Nowa rezerwacja', 'labels' => true, 'redirect' => '',
            'fields' => [
                ['id' => 'imie', 'type' => 'text', 'label' => 'Imię', 'required' => true, 'width' => 50],
                ['id' => 'email', 'type' => 'email', 'label' => 'E-mail', 'required' => true, 'width' => 50],
                ['id' => 'temat', 'type' => 'select', 'label' => 'Temat', 'options' => ['Rezerwacja', 'Opinia']],
                ['id' => 'wiadomosc', 'type' => 'textarea', 'label' => 'Wiadomość', 'required' => true],
                ['id' => 'zgoda', 'type' => 'acceptance', 'label' => 'Zgadzam się', 'required' => true],
            ],
        ]];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$form]],
        ]]]];

        $body = Layout::clean($body, null, false, false, static fn (int $id): ?array => null);

        return $this->app->entries()->create('page', 'pl', ['title' => 'Kontakt', 'body' => $body, 'status' => Entries::PUBLISHED], null);
    }

    /**
     * Sends the form as a visitor at one address whose page was drawn a minute ago, unless said otherwise.
     *
     * @param array<string, string> $answers
     * @param array<string, string> $extra
     */
    private function send(Entry $page, array $answers, array $extra = [], ?int $drawn = null, string $ip = '127.0.0.1'): Response
    {
        $drawing = ['owner' => $page->id, 'block' => 'f1', 'at' => $drawn ?? time() - 60, 'back' => '/kontakt'];
        $token = $this->app->crypto()->sign('form', $drawing, 86400);

        $body = $extra + ['token' => $token, 'website' => '', 'f' => $answers];

        return $this->app->handle(new Request('POST', '/forms', '', body: $body, remoteAddr: $ip));
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;
        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $cookies));
    }

    private function post(string $path): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()]));
    }
}
