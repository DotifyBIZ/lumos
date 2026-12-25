<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;

final class PrivacyTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Kawiarnia');
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testWhatIsKeptTooLongIsDeletedDaily(): void
    {
        $now = time();
        $ago = static fn (int $days): string => gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $this->submission('stara@example.com', $ago(800));
        $this->submission('nowa@example.com', $ago(10));
        self::$db->insert('audit_log', ['action' => 'x', 'ip' => '203.0.113.7', 'created_at' => $ago(100)]);
        self::$db->insert('audit_log', ['action' => 'y', 'ip' => '203.0.113.8', 'created_at' => $ago(5)]);
        self::$db->insert('login_attempts', [
            'email_hash' => str_repeat('a', 64), 'ip' => '203.0.113.7', 'succeeded' => 0, 'created_at' => $ago(100),
        ]);
        $old = $this->app->members()->register('zapomniany@example.com', 'Ktoś', 'correct horse battery staple') ?? self::fail();
        self::$db->run('UPDATE members SET created_at = ? WHERE id = ?', [$ago(8), $old]);
        $this->app->members()->register('swiezy@example.com', 'Ktoś', 'correct horse battery staple');
        $logs = LUMOS_ROOT . '/storage/logs';
        is_dir($logs) || mkdir($logs, 0750, true);
        $stale = $logs . '/lumos-' . gmdate('Y-m-d', $now - 100 * 86400) . '.log';
        file_put_contents($stale, "{}\n");

        $editor = (int) (new Roles(self::$db))->idOf('editor');
        $user = $this->app->users()->create('anna@example.com', 'Anna', $editor, 'correct horse battery staple');
        $old = $this->app->entries()->create('page', 'pl', ['title' => 'Kawa'], null)->id;
        $fresh = $this->app->entries()->create('page', 'pl', ['title' => 'Herbata'], null)->id;
        $this->app->drafts()->keep($old, $user, ['page' => 'old']);
        $this->app->drafts()->keep($fresh, $user, ['page' => 'fresh']);
        self::$db->run('UPDATE content_drafts SET saved_at = ? WHERE content_id = ?', [$ago(31), $old]);
        self::assertNull($this->app->drafts()->find($old, $user), 'An unsaved copy is kept for 30 days.');

        $this->app->privacy()->prune($now);

        self::assertSame(['nowa@example.com'], array_map(
            static fn (array $row): string => (string) json_decode((string) $row['data'], true)[0]['value'],
            self::$db->all('SELECT data FROM form_submissions'),
        ));
        self::assertSame(['', '203.0.113.8'], array_column(self::$db->all('SELECT ip FROM audit_log ORDER BY id'), 'ip'));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
        self::assertSame((string) $fresh, (string) self::$db->value('SELECT GROUP_CONCAT(content_id) FROM content_drafts'));
        self::assertSame(['swiezy@example.com'], array_column(self::$db->all('SELECT email FROM members'), 'email'));
        self::assertFileDoesNotExist($stale);

        $this->app->settings()->set('privacy.submissions_months', 1);
        $this->app->privacy()->prune($now + 40 * 86400);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM form_submissions'), 'The admin chooses how long.');
    }

    public function testOnePersonsDataIsExportedAndErased(): void
    {
        $this->signIn();
        $post = $this->app->entries()->create('post', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        $this->app->members()->register('anna@example.com', 'Anna', 'correct horse battery staple');
        self::$db->insert('comments', [
            'content_id' => $post->id, 'name' => 'Anna', 'email' => 'anna@example.com', 'body' => 'Pyszna!', 'status' => 'approved',
            'created_at' => Database::now(),
        ]);
        $this->submission('Anna@Example.com', Database::now());
        $this->submission('ewa@example.com', Database::now(), 'Polecam anna@example.com');

        $page = $this->get('/admin/privacy', ['email' => 'anna@example.com']);
        self::assertStringContainsString('A visitor account', $page->body);
        $export = $this->post('/admin/privacy/export', ['email' => 'anna@example.com']);
        self::assertStringContainsString('attachment; filename="data-', (string) $export->header('Content-Disposition'));
        $data = json_decode($export->body, true);
        self::assertSame('Anna', $data['account']['name'] ?? null);
        self::assertSame('Kawa', $data['comments'][0]['post'] ?? null);
        self::assertCount(1, $data['submissions'], 'Not a message that only mentions the address.');

        $erased = $this->post('/admin/privacy/erase', ['email' => 'anna@example.com']);
        self::assertSame(302, $erased->status);
        self::assertNull($this->app->members()->byEmail('anna@example.com'));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM comments'));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM form_submissions'));
        $logged = (string) self::$db->value("SELECT details FROM audit_log WHERE action = 'privacy.erased'");
        self::assertStringNotContainsString('anna@example.com', $logged, 'The address is not kept in the log.');
    }

    public function testAPrivacyPageIsDraftedFromWhatTheSiteKeeps(): void
    {
        $this->signIn();
        $this->app->settings()->set('comments.enabled', true);
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '12345678']);
        $made = $this->post('/admin/privacy/page', []);
        self::assertSame(303, $made->status);
        $entry = $this->app->entries()->find((int) basename((string) $made->header('Location'))) ?? self::fail();
        self::assertSame(['Polityka prywatności', Entries::DRAFT], [$entry->title, $entry->status]);
        $text = json_encode($entry->body, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Tę stronę prowadzi Kawiarnia.', (string) $text);
        self::assertStringContainsString('przez 24 mies.', (string) $text);
        self::assertStringContainsString('Gdy komentujesz', (string) $text);
        self::assertStringContainsString('wczytuje też Google Analytics, Meta Pixel', (string) $text);
        self::assertStringNotContainsString('Gdy zakładasz konto', (string) $text, 'Only what this site does.');
    }

    public function testOnlyOwnersSeeIt(): void
    {
        $this->signIn('admin');
        self::assertSame(403, $this->get('/admin/privacy')->status);
    }

    private function submission(string $email, string $at, string $message = 'Dzień dobry'): void
    {
        self::$db->insert('form_submissions', [
            'block' => 'f1', 'form' => 'Kontakt', 'page' => 'Kontakt', 'created_at' => $at,
            'data' => json_encode([['label' => 'E-mail', 'value' => $email], ['label' => 'Wiadomość', 'value' => $message]]),
        ]);
    }

    private function signIn(string $role = 'owner'): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }
}
