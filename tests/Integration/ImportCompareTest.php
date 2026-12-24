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
use Dotify\Lumos\Import\Compare;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Comparing an imported page with the old one, and signing it off. */
#[RunTestsInSeparateProcesses]
final class ImportCompareTest extends DatabaseTestCase
{
    private App $app;

    /** @var list<int> the three imported entries, then one made by hand */
    private array $ids = [];

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        // Which old pages the old site lets be framed: the first only.
        $this->app->frameable = static fn (string $url): bool => str_ends_with($url, '/0/');
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $locale = $this->app->contentLocales()[0];
        foreach (['O nas', 'Kontakt', 'Blog'] as $title) {
            $this->ids[] = $this->app->entries()->create('page', $locale, ['title' => $title, 'status' => Entries::PUBLISHED], null)->id;
        }
        $by = ['title' => 'Napisana ręcznie', 'status' => Entries::PUBLISHED];
        $this->ids[] = $this->app->entries()->create('page', $locale, $by, null)->id;
        foreach (array_slice($this->ids, 0, 3) as $n => $id) {
            $this->map('old.example.com', $n + 1, $id, 'https://old.example.com/' . $n . '/');
        }
        // A dry run keeps its own keys: nothing it names exists.
        $this->map('dry:old.example.com', 9, $this->ids[3], 'https://old.example.com/dry/');
    }

    public function testEveryImportedPageIsListedWithItsOldAndNewAddress(): void
    {
        $this->signIn('editor');
        $page = $this->get('/admin/import/compare');
        self::assertSame(200, $page->status);
        foreach (['O nas', 'Kontakt', 'Blog', 'old.example.com/0', 'Not checked'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        self::assertStringNotContainsString('Napisana', $page->body, 'A page nobody imported is not compared.');
        self::assertStringContainsString('0 of 3 signed off', $page->body);
        self::assertStringContainsString('href="/admin/import/compare/' . $this->ids[0] . '"', $page->body);
    }

    public function testASignOffRecordsWhoWhenAndANoteAndIsAudited(): void
    {
        $user = $this->signIn('editor');
        $show = $this->get('/admin/import/compare/' . $this->ids[0]);
        self::assertSame(200, $show->status);
        self::assertStringContainsString('src="https://old.example.com/0/"', $show->body);
        self::assertStringContainsString('frame-src \'self\'', (string) $show->header('Content-Security-Policy'));
        self::assertStringContainsString('https://old.example.com', (string) $show->header('Content-Security-Policy'));

        $saved = $this->post('/admin/import/compare/' . $this->ids[0], ['state' => 'needs_work', 'note' => '  Brak zdjęcia  ']);
        self::assertSame(302, $saved->status);
        self::assertSame('/admin/import/compare/' . $this->ids[1], $saved->header('Location'), 'On to the next one not looked at.');
        $row = self::$db->one('SELECT * FROM import_checks WHERE content_id = ?', [$this->ids[0]]) ?? self::fail('Not kept.');
        self::assertSame(['needs_work', 'Brak zdjęcia', $user], [$row['state'], $row['note'], (int) $row['user_id']]);
        self::assertNotEmpty($row['updated_at']);
        $audit = self::$db->one("SELECT user_id, subject FROM audit_log WHERE action = 'import.compared'") ?? self::fail('Not audited.');
        self::assertSame([$user, 'entry:' . $this->ids[0]], [(int) $audit['user_id'], $audit['subject']]);

        // A later look replaces the earlier one: one row for each entry.
        $this->post('/admin/import/compare/' . $this->ids[0], ['state' => 'matches', 'note' => '']);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM import_checks'));
        self::assertSame('matches', self::$db->value('SELECT state FROM import_checks'));
        self::assertStringContainsString('Editor', $this->get('/admin/import/compare/' . $this->ids[0])->body);
    }

    public function testAnOldPageThatForbidsFramingIsOpenedInATabInstead(): void
    {
        $this->signIn('editor');
        $framed = $this->get('/admin/import/compare/' . $this->ids[0])->body;
        self::assertSame(2, substr_count($framed, '<iframe'));
        self::assertSame(2, substr_count($framed, 'data-blocked hidden'));
        $refused = $this->get('/admin/import/compare/' . $this->ids[1])->body;
        self::assertSame(1, substr_count($refused, '<iframe'), 'Only the new page is framed.');
        self::assertSame(1, substr_count($refused, 'data-blocked hidden'), 'The old pane shows the way to the tab.');
        self::assertStringContainsString('href="https://old.example.com/1/" target="_blank" rel="noopener noreferrer"', $refused);
        self::assertStringContainsString('name="state" value="matches"', $refused, 'The page can still be marked as checked.');
    }

    public function testOnlyMatchesOrNeedsWorkIsKept(): void
    {
        $this->signIn('editor');
        self::assertSame(422, $this->post('/admin/import/compare/' . $this->ids[0], ['state' => 'done'])->status);
        self::assertSame(404, $this->post('/admin/import/compare/' . $this->ids[3], ['state' => 'matches'])->status, 'Not imported.');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM import_checks'));
    }

    public function testTheListFiltersByStateAndCountsWhatIsSignedOff(): void
    {
        $this->signIn('editor');
        $this->post('/admin/import/compare/' . $this->ids[0], ['state' => 'matches', 'note' => '']);
        $this->post('/admin/import/compare/' . $this->ids[1], ['state' => 'needs_work', 'note' => 'Za wąskie']);

        $matches = $this->get('/admin/import/compare', ['state' => 'matches'])->body;
        self::assertStringContainsString('O nas', $matches);
        self::assertStringNotContainsString('Kontakt', $matches);
        $work = $this->get('/admin/import/compare', ['state' => 'needs_work'])->body;
        self::assertStringContainsString('Kontakt', $work);
        self::assertStringContainsString('Za wąskie', $work);
        self::assertStringNotContainsString('O nas', $work);
        $open = $this->get('/admin/import/compare', ['state' => 'open'])->body;
        self::assertStringContainsString('Blog', $open);
        self::assertStringNotContainsString('Kontakt', $open);
        self::assertStringContainsString('1 of 3 signed off', $this->get('/admin/import/compare')->body);
        self::assertSame(['total' => 3, 'signed_off' => 1, 'needs_work' => 1], (new Compare(self::$db))->counts());
    }

    public function testItNeedsSignInAndTheRightToPublish(): void
    {
        self::assertSame(302, $this->get('/admin/import/compare')->status);
        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/import/compare')->status);
        self::assertSame(403, $this->get('/admin/import/compare/' . $this->ids[0])->status);
        self::assertSame(403, $this->post('/admin/import/compare/' . $this->ids[0], ['state' => 'matches'])->status);
    }

    public function testAStateChangeWithoutTheTokenIsRefused(): void
    {
        $this->signIn('editor');
        $response = $this->app->handle(new Request('POST', '/admin/import/compare/' . $this->ids[0], '', body: ['state' => 'matches']));
        self::assertGreaterThanOrEqual(400, $response->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM import_checks'));
    }

    private function map(string $site, int $source, int $target, string $address): void
    {
        self::$db->run(
            "INSERT INTO import_map (site, kind, source_id, target_id, data, imported_at) VALUES (?, 'page', ?, ?, ?, ?)",
            [$site, $source, $target, json_encode(['id' => $source, 'address' => $address]), Database::now()],
        );
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', $query));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    private function signIn(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        // The session belongs to a request, so open the sign-in page first, as a browser would.
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        return $id;
    }
}
