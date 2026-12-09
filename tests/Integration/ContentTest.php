<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Entries, their addresses, and the public site that shows them. Previews use a session, so each test has its own process. */
#[RunTestsInSeparateProcesses]
final class ContentTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Dotify');
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl', 'en']);
    }

    public function testAddressesFollowTheParent(): void
    {
        $about = $this->page('O firmie');
        $team = $this->page('Zespół', ['parent_id' => $about->id]);
        $anna = $this->page('Anna', ['parent_id' => $team->id]);
        self::assertSame('/o-firmie/zespol/anna', $anna->path);

        $this->entries()->update($about, ['slug' => 'kim-jestesmy']);
        self::assertSame('/kim-jestesmy/zespol/anna', $this->entries()->find($anna->id)?->path);

        $team = $this->entries()->update($this->reload($team), ['parent_id' => null]);
        self::assertSame('/zespol', $team->path);
        self::assertSame('/zespol/anna', $this->entries()->find($anna->id)?->path);
        self::assertSame('/kim-jestesmy', $this->entries()->find($about->id)?->path, 'Only the moved branch changes.');
    }

    public function testAnEntryCannotGoUnderItself(): void
    {
        $about = $this->page('O firmie');
        $team = $this->page('Zespół', ['parent_id' => $about->id]);

        $this->assertRefused('parent_id', fn () => $this->entries()->update($about, ['parent_id' => $team->id]));
        $this->assertRefused('parent_id', fn () => $this->entries()->update($about, ['parent_id' => $about->id]));
    }

    public function testAddressesStayFreeAndUnique(): void
    {
        $this->page('Kontakt');
        $this->assertRefused('slug', fn () => $this->page('Kontakt'));
        $this->assertRefused('slug', fn () => $this->page('Admin'));
        $this->assertRefused('slug', fn () => $this->page('EN'), 'A language code would hide the English site.');
        $this->assertRefused('title', fn () => $this->page(' '));
        $this->assertRefused('locale', fn () => $this->entries()->create('page', 'de', ['title' => 'Hallo'], null));

        $contact = $this->entries()->findByPath('pl', '/kontakt');
        self::assertSame('/kontakt/admin', $this->page('Admin', ['parent_id' => $contact?->id])->path);
        $english = $this->entries()->create('page', 'en', ['title' => 'Kontakt'], null);
        self::assertSame('/kontakt', $english->path, 'Each language has its own addresses.');
    }

    public function testVisitorsSeePublishedEntriesOnly(): void
    {
        $this->page('Usługi', ['status' => Entries::PUBLISHED, 'blocks' => Blocks::clean([
            ['type' => 'paragraph', 'html' => 'Wsparcie <b>24/7</b><script>alert(1)</script>'],
        ], null)]);
        $this->page('Kariera');
        $later = $this->page('Wkrótce', ['status' => Entries::PUBLISHED]);
        self::$db->run("UPDATE content SET published_at = '2999-01-01 00:00:00' WHERE id = :id", ['id' => $later->id]);

        $page = $this->get('/uslugi');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('<h1 class="entry__title">Usługi</h1>', $page->body);
        self::assertStringContainsString('<p>Wsparcie <strong>24/7</strong></p>', $page->body);
        self::assertStringContainsString('<title>Usługi · Dotify</title>', $page->body);
        self::assertStringContainsString('<html lang="pl">', $page->body);
        self::assertStringNotContainsString('alert(1)', $page->body);

        foreach (['/kariera', '/wkrotce', '/nie-ma'] as $path) {
            $missing = $this->get($path);
            self::assertSame(404, $missing->status, $path);
            self::assertStringContainsString('Nie znaleziono strony', $missing->body, $path);
        }
    }

    public function testTheFrontPageLivesAtTheRoot(): void
    {
        self::assertStringContainsString('Twoja witryna jest gotowa', $this->get('/')->body, 'A new site welcomes its owner.');

        $home = $this->page('Strona główna', ['status' => Entries::PUBLISHED]);
        $this->app->settings()->set('site.front_page', $home->id);
        self::assertStringContainsString('Strona główna', $this->get('/')->body);

        $own = $this->get('/strona-glowna');
        self::assertSame(301, $own->status);
        self::assertSame('/', $own->header('Location'));
    }

    public function testOtherLanguagesLiveBelowTheirCode(): void
    {
        $home = $this->page('Strona główna', ['status' => Entries::PUBLISHED]);
        $english = $this->entries()->create('page', 'en', ['title' => 'Home', 'status' => Entries::PUBLISHED], null);
        $this->entries()->create('page', 'en', ['title' => 'About us', 'status' => Entries::PUBLISHED], null);
        self::$db->run(
            'UPDATE content SET translation_group = :group WHERE id IN (:pl, :en)',
            ['group' => $home->id, 'pl' => $home->id, 'en' => $english->id],
        );
        $this->app->settings()->set('site.front_page', $home->id);

        $page = $this->get('/en/about-us');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('<html lang="en">', $page->body);
        self::assertStringContainsString('href="/en"', $page->body, 'The site name leads to the English home.');
        self::assertStringContainsString('About us', $page->body);
        self::assertStringContainsString('<h1 class="entry__title">Home</h1>', $this->get('/en')->body);
        self::assertSame(404, $this->get('/about-us')->status, 'English addresses need their prefix.');
        self::assertSame(404, $this->get('/pl/strona-glowna')->status, 'The default language has no prefix.');
    }

    public function testOldAddressesWithASlashMoveToTheBareOne(): void
    {
        $this->page('O nas', ['status' => Entries::PUBLISHED]);

        $old = $this->get('/o-nas/', ['utm_source' => 'x']);
        self::assertSame(301, $old->status);
        self::assertSame('/o-nas?utm_source=x', $old->header('Location'));
    }

    public function testTheAdminKeepsItsOwnNotFoundPage(): void
    {
        $page = $this->get('/admin/nothing-here');
        self::assertSame(404, $page->status);
        self::assertStringContainsString('auth__card', $page->body);
        self::assertSame(404, $this->app->handle(new Request('GET', '/api/v1/nothing', ''))->status);
    }

    public function testEditorsPreviewDrafts(): void
    {
        $this->page('Kariera');
        self::assertSame(404, $this->get('/kariera', ['preview' => '1'])->status, 'Visitors cannot preview.');

        $roles = new Roles(self::$db);
        $this->get('/admin/login');
        $this->signIn('guest@example.com', $roles->create('Guest', '', []));
        self::assertSame(404, $this->get('/kariera', ['preview' => '1'])->status, 'Being signed in is not enough.');

        $this->signIn('viewer@example.com', (int) $roles->idOf('viewer'));
        $preview = $this->get('/kariera', ['preview' => '1']);
        self::assertSame(200, $preview->status);
        self::assertSame('no-store', $preview->header('Cache-Control'));
        self::assertSame('noindex', $preview->header('X-Robots-Tag'));
        self::assertSame(404, $this->get('/kariera')->status, 'Without asking for a preview, a draft stays hidden.');
    }

    /** @param array{slug?: string, parent_id?: int|null, blocks?: list<array<string, mixed>>, status?: string} $input */
    private function page(string $title, array $input = []): Entry
    {
        return $this->entries()->create('page', 'pl', ['title' => $title] + $input, null);
    }

    private function signIn(string $email, int $roleId): void
    {
        $id = $this->app->users()->create($email, 'Someone', $roleId, 'correct horse battery staple');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function reload(Entry $entry): Entry
    {
        return $this->entries()->find($entry->id) ?? self::fail('Gone: ' . $entry->id);
    }

    private function entries(): Entries
    {
        return $this->app->entries();
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query));
    }

    private function assertRefused(string $field, callable $change, string $message = ''): void
    {
        try {
            $change();
            self::fail('Accepted. ' . $message);
        } catch (ValidationException $exception) {
            self::assertArrayHasKey($field, $exception->errors, $message);
        }
    }
}
