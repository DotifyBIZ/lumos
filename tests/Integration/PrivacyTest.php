<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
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

    public function testAPrivacyPolicyIsDraftedFromWhatTheSiteDoes(): void
    {
        $this->signIn();
        $this->app->settings()->set('comments.enabled', true);
        $this->app->settings()->set('site.contact', ['company' => 'Kawiarnia sp. z o.o.', 'address' => "ul. Długa 1\n00-001 Warszawa",
            'email' => 'dane@kawiarnia.pl', 'tax_id' => '1234567890']);
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '12345678']);
        $entry = $this->draft(['document' => 'privacy']);
        self::assertSame(['Polityka prywatności', Entries::DRAFT, 'pl'], [$entry->title, $entry->status, $entry->locale]);
        $text = $this->text($entry);
        self::assertStringContainsString(
            'Administratorem Twoich danych osobowych jest Kawiarnia sp. z o.o., ul. Długa 1<br>00-001 Warszawa, NIP 1234567890.',
            $text,
        );
        self::assertStringContainsString('napisz na dane@kawiarnia.pl', $text);
        self::assertStringContainsString('po 90 dniach', $text);
        self::assertStringContainsString('<h2>Komentarze</h2>', $text);
        self::assertStringContainsString('narzędzia statystyczne: Google Analytics,', $text);
        self::assertStringContainsString('narzędzia marketingowe: Meta Pixel,', $text);
        self::assertStringContainsString('<h2>Zgody na pliki cookie</h2>', $text);
        foreach (['<h2>Konto na stronie</h2>', '<h2>Formularze</h2>', '<h2>Filmy i mapy</h2>'] as $absent) {
            self::assertStringNotContainsString($absent, $text, 'Only what this site does.');
        }
        $blocks = $entry->body['sections'][0]['children'][0]['children'] ?? [];
        self::assertGreaterThan(5, count($blocks), 'A text block for each part, to move or drop in the editor.');
        self::assertStringStartsWith('<h2>Administrator danych</h2>', $blocks[1]['content']['html'] ?? '');

        $this->app->entries()->create('page', 'pl', ['title' => 'Kontakt', 'body' => ['v' => 1, 'sections' => [[
            'id' => 's', 'type' => 'section', 'children' => [['id' => 'c', 'type' => 'column', 'children' => [
                ['id' => 'f', 'type' => 'form', 'content' => []],
            ]]],
        ]]]], null);
        $this->app->settings()->set('comments.enabled', false);
        $text = $this->text($this->draft(['document' => 'privacy']));
        self::assertStringContainsString('<h2>Formularze</h2>', $text);
        self::assertStringContainsString('po 24 miesiącach', $text);
        self::assertStringNotContainsString('<h2>Komentarze</h2>', $text);
    }

    public function testADraftNeverReplacesAPageAlreadyThere(): void
    {
        $this->signIn();
        $imported = $this->app->entries()->create('page', 'pl', ['title' => 'Polityka prywatności', 'status' => Entries::PUBLISHED], null);
        $first = $this->draft(['document' => 'privacy']);
        $second = $this->draft(['document' => 'privacy']);
        self::assertSame(['/polityka-prywatnosci-2', '/polityka-prywatnosci-3'], [$first->path, $second->path]);
        $kept = $this->app->entries()->find($imported->id) ?? self::fail();
        self::assertSame([Entries::PUBLISHED, $imported->body], [$kept->status, $kept->body]);
    }

    public function testACookiePolicyAndAnAccessibilityStatementAreDraftedInTheChosenLanguage(): void
    {
        $this->signIn();
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $cookies = $this->draft(['document' => 'cookies', 'locale' => 'en']);
        self::assertSame(['Cookie policy', 'en'], [$cookies->title, $cookies->locale]);
        $text = $this->text($cookies);
        self::assertMatchesRegularExpression('#<strong>(__Host-)?lumos-[0-9a-f]{8}</strong>#', $text, 'The session cookie, by its name.');
        self::assertStringContainsString('The site uses no marketing or statistics cookies.', $text);
        self::assertStringNotContainsString('lumos-consent', $text, 'No banner, no choice to remember.');

        $this->app->consent()->save([
            'ga4' => '', 'gtm' => '', 'matomo_url' => 'https://stats.example.com', 'matomo_site' => '3', 'pixel' => '',
        ]);
        $text = $this->text($this->draft(['document' => 'cookies', 'locale' => 'pl']));
        self::assertStringContainsString('<strong>Matomo</strong> (stats.example.com)', $text);
        self::assertStringContainsString('<a href=\"#cookie-settings\">', $text);
        self::assertStringContainsString('Strona nie używa plików cookie marketingowych.', $text);

        // Google Analytics alone is statistics: no Google Ads is assumed.
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        $text = $this->text($this->draft(['document' => 'cookies', 'locale' => 'en']));
        self::assertStringContainsString('The site uses no marketing cookies.', $text);
        self::assertStringNotContainsString('Google Ads', $text);

        // The site's own code is listed by its name, under its category.
        $linkedin = ['name' => 'LinkedIn Insight Tag', 'category' => 'marketing', 'code' => 'window.li = 1;', 'addresses' => []];
        $this->app->consent()->saveSnippets([$linkedin]);
        $text = $this->text($this->draft(['document' => 'cookies', 'locale' => 'en']));
        self::assertStringContainsString('<h2>Marketing</h2>', $text);
        self::assertStringContainsString('<strong>LinkedIn Insight Tag</strong>: [its cookies and how long they last].', $text);
        $this->app->consent()->saveSnippets([]);

        $statement = $this->draft(['document' => 'accessibility']);
        self::assertSame('Deklaracja dostępności', $statement->title);
        $text = $this->text($statement);
        self::assertStringContainsString('[nazwa podmiotu] zobowiązuje się zapewnić dostępność', $text);
        self::assertStringContainsString('<h2>Informacje zwrotne i dane kontaktowe</h2>', $text);
        self::assertStringContainsString('Data sporządzenia deklaracji: ' . gmdate('Y-m-d'), $text);
        self::assertSame(['Privacy policy', 'Accessibility statement'], [
            $this->draft(['document' => 'privacy', 'locale' => 'en'])->title,
            $this->draft(['document' => 'accessibility', 'locale' => 'en'])->title,
        ]);
    }

    public function testOnlyOwnersDraftThemAndOnlyWithTheFormsToken(): void
    {
        $this->signIn();
        self::assertSame(422, $this->post('/admin/privacy/page', ['document' => 'terms'])->status);
        self::assertSame(422, $this->post('/admin/privacy/page', ['document' => 'privacy', 'locale' => 'de'])->status);
        $forged = $this->app->handle(new Request('POST', '/admin/privacy/page', '', body: ['document' => 'privacy']));
        self::assertSame(419, $forged->status);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE type = 'page'"));

        $this->app->auth()->logout();
        $this->signIn('admin');
        self::assertSame(403, $this->post('/admin/privacy/page', ['document' => 'privacy'])->status);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE type = 'page'"));
    }

    public function testOnlyOwnersSeeIt(): void
    {
        $this->signIn('admin');
        self::assertSame(403, $this->get('/admin/privacy')->status);
    }

    /** @param array<string, string> $body */
    private function draft(array $body): Entry
    {
        $made = $this->post('/admin/privacy/page', $body);
        self::assertSame(303, $made->status);

        return $this->app->entries()->find((int) basename((string) $made->header('Location'))) ?? self::fail();
    }

    private function text(Entry $entry): string
    {
        return (string) json_encode($entry->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
