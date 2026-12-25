<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Tests\Unit\LegacyHashTest;

/** Accounts an import brought from a WordPress site, signing in for the first time. */
final class ImportedAccountsTest extends DatabaseTestCase
{
    private const WELCOME = 'Your account moved here from the old site, and your password works as before.';

    private const SENT = 'If an account uses this address, we sent it a link to set a new password.';

    private App $app;

    /** @var list<array<string, mixed>> the messages Microsoft was asked to send */
    private array $sent = [];

    protected function setUp(): void
    {
        self::dropAllTables();
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $settings = $this->app->settings();
        $settings->set('site.name', 'Kawiarnia');
        $settings->set('site.url', 'https://example.com');
        $settings->set('site.locale', 'en');
        $settings->set('content.locales', ['en']);
        $settings->set('mail.transport', 'graph');
        $settings->set('mail.from', 'strona@example.com');
        $settings->set('mail.graph_tenant', 'example.onmicrosoft.com');
        $settings->set('mail.graph_client', '0b6f1e2a-3c4d-4e5f-8a9b-0c1d2e3f4a5b');
        $settings->setSecret('mail.graph_secret', 'sekret');
        $this->app->mailer()->post = function (string $url, array $headers, string $body): array {
            if (!str_contains($url, '/token')) {
                $this->sent[] = (array) json_decode($body, true)['message'];
            }

            return str_contains($url, '/token') ? [200, '{"access_token":"t"}'] : [202, ''];
        };
        $this->get('/admin/login');
    }

    public function testAUserSignsInWithTheirWordPressPasswordOnceAndThenWithTheirOwn(): void
    {
        $id = $this->user('ania@example.com', LegacyHashTest::WORDPRESS);

        $wrong = $this->post('/admin/login', ['email' => 'ania@example.com', 'password' => 'nowe hasło wp']);
        self::assertSame(422, $wrong->status);
        self::assertNotNull(self::$db->value('SELECT legacy_hash FROM users WHERE id = ?', [$id]));

        $in = $this->post('/admin/login', ['email' => 'ania@example.com', 'password' => 'nowe hasło WP']);
        self::assertSame('/admin/account', $in->header('Location'));
        self::assertStringContainsString(self::WELCOME, $this->get('/admin/account')->body);
        $row = self::$db->one('SELECT password_hash, legacy_hash, welcome FROM users WHERE id = ?', [$id]) ?? self::fail();
        self::assertNull($row['legacy_hash'], 'The old hash is forgotten.');
        self::assertTrue(password_verify('nowe hasło WP', (string) $row['password_hash']), 'Lumos keeps its own.');
        self::assertSame(0, (int) $row['welcome']);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.password_imported'"));
        self::assertStringNotContainsString('$wp$', (string) self::$db->value('SELECT GROUP_CONCAT(details) FROM audit_log'));

        $this->post('/admin/logout', []);
        $again = $this->post('/admin/login', ['email' => 'ania@example.com', 'password' => 'nowe hasło WP']);
        self::assertSame('/admin', $again->header('Location'), 'The welcome comes once.');
        self::assertStringNotContainsString('moved here from the old site', $this->get('/admin')->body);
    }

    public function testAShortWordPressPasswordLetsThemInAndAsksForALongerOne(): void
    {
        $this->user('kot@example.com', '$P$B5kmlbtMpEbB8ISDLY9v8tUV8a4pAF1');

        $in = $this->post('/admin/login', ['email' => 'kot@example.com', 'password' => 'kot123']);
        self::assertSame('/admin/account', $in->header('Location'));
        self::assertStringContainsString('Choose a new password of at least 12 characters.', $this->get('/admin/account')->body);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM user_sessions'));
    }

    public function testAUserWithoutAPasswordFromTheOldSiteIsMailedALinkToSetOne(): void
    {
        $id = $this->user('bez@example.com', null);

        $asked = $this->post('/admin/login', ['email' => 'bez@example.com', 'password' => 'cokolwiek']);
        self::assertSame('/admin/login', $asked->header('Location'));
        self::assertStringContainsString(self::SENT, $this->get('/admin/login')->body);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM user_sessions'));
        self::assertCount(1, $this->sent);
        self::assertSame('Set your password at Kawiarnia', $this->sent[0]['subject'] ?? null);
        $text = (string) ($this->sent[0]['body']['content'] ?? '');
        self::assertSame(1, preg_match('#https://example\.com(/admin/password/\S+)#', $text, $link), $text);

        $this->post((string) ($link[1] ?? ''), ['password' => 'moje nowe długie hasło']);
        self::assertSame(0, (int) self::$db->value('SELECT welcome FROM users WHERE id = ?', [$id]), 'Set by the link: no welcome after.');
        $in = $this->post('/admin/login', ['email' => 'bez@example.com', 'password' => 'moje nowe długie hasło']);
        self::assertSame('/admin', $in->header('Location'));

        // Someone who was invited and never set a password is told what anyone with a wrong password is told.
        $this->app->users()->create('zaproszony@example.com', 'Zaproszony', (int) (new Roles(self::$db))->idOf('author'));
        self::assertSame(422, $this->post('/admin/login', ['email' => 'zaproszony@example.com', 'password' => 'cokolwiek'])->status);
        self::assertCount(1, $this->sent);
    }

    public function testAMemberSignsInWithTheirWordPressPasswordOnce(): void
    {
        $members = $this->app->members();
        $id = $members->import('Czytelnik@Example.com', 'Czytelnik', LegacyHashTest::PHPASS);
        $this->get('/account/sign-in');

        self::assertSame(422, $this->post('/account/sign-in', ['email' => 'czytelnik@example.com', 'password' => 'stare hasło 2'])->status);
        $in = $this->post('/account/sign-in', ['email' => 'czytelnik@example.com', 'password' => 'stare hasło 1']);
        self::assertSame('/account', $in->header('Location'));
        self::assertStringContainsString(self::WELCOME, $this->get('/account')->body);
        $row = self::$db->one('SELECT password_hash, legacy_hash, welcome FROM members WHERE id = ?', [$id]) ?? self::fail();
        self::assertNull($row['legacy_hash']);
        self::assertTrue(password_verify('stare hasło 1', (string) $row['password_hash']));
        self::assertSame(0, (int) $row['welcome']);

        $this->post('/account/sign-out', []);
        $again = $this->post('/account/sign-in', ['email' => 'czytelnik@example.com', 'password' => 'stare hasło 1', 'back' => '/kawa']);
        self::assertSame('/kawa', $again->header('Location'), 'The welcome comes once.');
    }

    public function testAMemberWithoutAPasswordFromTheOldSiteIsMailedALink(): void
    {
        $this->app->members()->import('nowy@example.com', 'Nowy', 'not a hash we know');
        $this->get('/account/sign-in');

        $asked = $this->post('/account/sign-in', ['email' => 'nowy@example.com', 'password' => 'cokolwiek']);
        self::assertStringContainsString(self::SENT, $asked->body);
        self::assertNull($this->app->member());
        self::assertSame('Set a new password at Kawiarnia', $this->sent[0]['subject'] ?? null);
    }

    private function user(string $email, ?string $hash): int
    {
        $users = $this->app->users();
        $id = $users->create($email, 'Ania', (int) (new Roles(self::$db))->idOf('editor'));
        $users->markImported($id, $hash, false);

        return $id;
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $this->cookies()));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(
            new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body, cookies: $this->cookies()),
        );
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        return session_status() === PHP_SESSION_ACTIVE ? [$this->app->session()->cookieName() => $this->app->session()->id()] : [];
    }
}
