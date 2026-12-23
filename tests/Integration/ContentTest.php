<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Types;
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

    public function testRenamingAPageMovesOnlyItsOwnChildrenNotATypeSharingItsAddress(): void
    {
        $events = $this->page('Wydarzenia', ['status' => Entries::PUBLISHED]);
        $child = $this->page('Archiwum', ['parent_id' => $events->id, 'status' => Entries::PUBLISHED]);
        $grandchild = $this->page('Rok', ['parent_id' => $child->id, 'status' => Entries::PUBLISHED]);
        $type = ['name' => 'Wydarzenie', 'plural' => 'Wydarzenia', 'base' => 'wydarzenia', 'public' => true];
        Types::save($this->app->settings(), null, $type, false, ['pl', 'en']);
        $zlot = $this->entries()->create('wydarzenie', 'pl', ['title' => 'Zlot', 'status' => Entries::PUBLISHED], null);
        self::assertSame('/wydarzenia/zlot', $zlot->path);

        $this->entries()->update($events, ['slug' => 'imprezy']);

        self::assertSame('/imprezy/archiwum', $this->reload($child)->path);
        self::assertSame('/imprezy/archiwum/rok', $this->reload($grandchild)->path);
        self::assertSame('/wydarzenia/zlot', $this->reload($zlot)->path, 'Another type keeps its address.');
        $redirects = $this->app->redirects();
        self::assertSame($child->id, $redirects->find('pl', '/wydarzenia/archiwum')['content_id'] ?? null);
        self::assertSame($grandchild->id, $redirects->find('pl', '/wydarzenia/archiwum/rok')['content_id'] ?? null);
        self::assertNull($redirects->find('pl', '/wydarzenia/zlot'), 'Nothing moved, so nothing redirects.');
    }

    public function testAnEntryCannotGoUnderItself(): void
    {
        $about = $this->page('O firmie');
        $team = $this->page('Zespół', ['parent_id' => $about->id]);

        $this->assertRefused('parent_id', fn () => $this->entries()->update($about, ['parent_id' => $team->id]));
        $this->assertRefused('parent_id', fn () => $this->entries()->update($about, ['parent_id' => $about->id]));
    }

    public function testAStaleCopyCannotBreakTheTree(): void
    {
        $a = $this->page('A');
        $x = $this->page('X', ['parent_id' => $a->id]);
        $c = $this->page('C', ['parent_id' => $x->id]);
        $this->entries()->update($a, ['slug' => 'b']);
        $this->assertRefused('parent_id', fn () => $this->entries()->update($x, ['parent_id' => $c->id]), 'The copy of X still says /a/x.');

        $p = $this->page('P');
        $q = $this->page('Q', ['parent_id' => $p->id]);
        $r = $this->page('R', ['parent_id' => $q->id]);
        $this->entries()->update($p, ['parent_id' => $this->page('T')->id]);
        $this->entries()->update($q, ['parent_id' => $this->page('U')->id]);
        self::assertSame('/u/q/r', $this->reload($r)->path, 'Moving a stale copy of Q still takes its children along.');
    }

    public function testASaveWaitsWhileTheParentIsBeingChanged(): void
    {
        $about = $this->page('O firmie');
        $team = $this->page('Zespół', ['parent_id' => $about->id]);
        $this->app->db()->run('SET SESSION innodb_lock_wait_timeout = 1');
        self::$db->pdo()->beginTransaction();
        self::$db->run('SELECT id FROM content WHERE id = :id FOR UPDATE', ['id' => $about->id]);
        try {
            // A rename keeps parent_id, so no foreign key check waits for the parent: only the locking read does.
            $this->entries()->update($team, ['title' => 'Nasz zespół']);
            self::fail('The save read its parent without waiting, so it could build on an address that is about to change.');
        } catch (\PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null, 'Lock wait timeout exceeded.');
        } finally {
            self::$db->pdo()->rollBack();
        }
    }

    public function testAMoveCannotPushAddressesPastTheLimit(): void
    {
        $top = $this->page(str_repeat('a', 80));
        $deepest = $top;
        for ($level = 1; $level < 8; $level++) {
            $deepest = $this->page(str_repeat('b', 79) . $level, ['parent_id' => $deepest->id]);
        }
        self::assertSame(648, strlen($deepest->path));

        $this->assertRefused('slug', fn () => $this->entries()->update($top, ['parent_id' => $this->page(str_repeat('c', 80))->id]));
        self::assertSame(648, strlen($this->reload($deepest)->path), 'Nothing moved.');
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
        $this->page('Usługi', ['status' => Entries::PUBLISHED, 'body' => self::body([
            ['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>Wsparcie <b>24/7</b></p><script>alert(1)</script>']],
        ])]);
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

        foreach (['/kariera', '/wkrotce', '/nie-ma', '/zażółć', '/café'] as $path) {
            $missing = $this->get($path);
            self::assertSame(404, $missing->status, $path);
            self::assertStringContainsString('Nie znaleziono strony', $missing->body, $path);
        }
        self::assertSame(404, $this->get('/en/zażółć')->status);
    }

    public function testTheFrontPageLivesAtTheRoot(): void
    {
        self::assertStringContainsString('Twoja witryna jest gotowa', $this->get('/')->body, 'A new site welcomes its owner.');
        $english = $this->get('/en');
        self::assertSame(200, $english->status, 'In every language.');
        self::assertStringContainsString('<html lang="en">', $english->body);

        $home = $this->page('Strona główna', ['status' => Entries::PUBLISHED]);
        $this->app->settings()->set('site.front_page', $home->id);
        self::assertStringContainsString('Strona główna', $this->get('/')->body);
        self::assertSame(404, $this->get('/en')->status, 'A front page without an English translation leaves English without a home.');

        $own = $this->get('/strona-glowna');
        self::assertSame(301, $own->status);
        self::assertSame('/', $own->header('Location'));
        self::assertSame('max-age=3600', $own->header('Cache-Control'), 'Browsers must not keep it for good: the front page can change.');

        $draft = $this->page('Nowa główna');
        $this->app->settings()->set('site.front_page', $draft->id);
        self::assertSame(404, $this->get('/nowa-glowna')->status, 'A draft front page is hidden like any draft.');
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

        // Decoded from /%2561dmin/users/ and /cennik%3Fpromo=1/: redirecting them would decode them a second time.
        foreach (['/%61dmin/users/', '/cennik?promo=1/'] as $path) {
            self::assertSame(404, $this->get($path)->status, $path);
        }
    }

    public function testModulePostRoutesKeepTheir405(): void
    {
        $this->app->events->on('routes.register', static function (array $payload): void {
            $payload['router']->post('/kontakt/wyslij', static fn (): Response => Response::html('Wysłano'));
        });

        $page = $this->get('/kontakt/wyslij');
        self::assertSame(405, $page->status);
        self::assertSame('POST', $page->header('Allow'));
    }

    public function testOnlyARealThemeFolderIsUsed(): void
    {
        foreach (['../config', 'nie-ma'] as $theme) {
            $this->app->settings()->set('site.theme', $theme);
            self::assertSame('default', $this->app->theme(), $theme);
        }
    }

    public function testTheActiveThemeNamesTheOriginsItsPagesLoadFrom(): void
    {
        $theme = LUMOS_ROOT . '/themes/zrodla-test';
        mkdir($theme);
        try {
            foreach (['layout.php', 'page.php', 'post.php', 'welcome.php', '404.php'] as $file) {
                copy(LUMOS_ROOT . '/themes/default/' . $file, $theme . '/' . $file);
            }
            file_put_contents($theme . '/theme.json', (string) json_encode(['sources' => [
                'style-src' => ['https://repo.dotify.biz'], 'script-src' => ['https://repo.dotify.biz', "'unsafe-inline'"],
                'base-uri' => ['https://repo.dotify.biz'],
            ]]));
            $this->app->settings()->set('site.theme', 'zrodla-test');
            $this->page('Źródła', ['status' => Entries::PUBLISHED]);

            $csp = (string) $this->get('/zrodla')->header('Content-Security-Policy');
            self::assertStringContainsString("style-src 'self' https://repo.dotify.biz;", $csp);
            self::assertStringContainsString("script-src 'self' https://repo.dotify.biz;", $csp, 'A keyword that weakens it is dropped.');
            self::assertStringContainsString("base-uri 'self';", $csp);
            self::assertStringNotContainsString('repo.dotify.biz', (string) $this->get('/admin/login')->header('Content-Security-Policy'));
        } finally {
            array_map('unlink', glob($theme . '/*') ?: []);
            rmdir($theme);
        }
    }

    public function testTheAdminKeepsItsOwnNotFoundPage(): void
    {
        $page = $this->get('/admin/nothing-here');
        self::assertSame(404, $page->status);
        self::assertStringContainsString('auth__card', $page->body);
        self::assertSame(404, $this->app->handle(new Request('GET', '/api/v1/nothing', ''))->status);
    }

    public function testAPublishedNotFoundTemplateShowsAtMissingAddresses(): void
    {
        $template = $this->entries()->create('template', 'pl', [
            'title' => 'Zgubiłeś się', 'slug' => ltrim(Entries::NOT_FOUND, '/'), 'show_title' => false,
            'body' => self::body([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Nie ma tu nic']]]),
        ], null);
        self::assertStringNotContainsString('Nie ma tu nic', $this->get('/nie-ma')->body, 'A draft waits.');

        $this->entries()->update($template, ['status' => Entries::PUBLISHED], null, null);
        foreach (['/nie-ma', '/en/nothing', Entries::NOT_FOUND] as $path) {
            $missing = $this->get($path);
            self::assertSame(404, $missing->status, $path);
            self::assertStringContainsString('Nie ma tu nic', $missing->body, 'In the first language when there is none in this: ' . $path);
        }

        $this->get('/admin/login');
        $this->signIn('designer@example.com', (int) (new Roles(self::$db))->idOf('admin'));
        $editor = $this->get(Entries::NOT_FOUND, ['editor' => '1', 'template' => (string) $template->id]);
        self::assertSame([200, 'no-store'], [$editor->status, $editor->header('Cache-Control')], 'The editor shows it to work on.');
        self::assertStringContainsString('data-l-body', $editor->body);
    }

    public function testEditorsPreviewDrafts(): void
    {
        $this->page('Kariera');
        self::assertSame(404, $this->get('/kariera', ['preview' => '1'])->status, 'Visitors cannot preview.');
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'A visitor gets no cookie, which would tell a draft from nothing.');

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

    public function testALayoutBringsOnlyTheStyleAndScriptsItNeeds(): void
    {
        $this->page('Liczby', ['status' => Entries::PUBLISHED, 'body' => self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Liczby'], 'style' => ['desktop' => ['title.color' => '#b4610e']]],
            ['id' => 'n1', 'type' => 'counter', 'content' => ['end' => 30, 'suffix' => '+', 'title' => 'klientów']],
        ])]);
        $this->page('Pusta', ['status' => Entries::PUBLISHED]);

        $page = $this->get('/liczby');
        $css = preg_match('#<style>([^<]+)</style>#', $page->body, $style) === 1 ? $style[1] : self::fail('No inline style');
        self::assertStringContainsString('.l-n-h1 .l-heading__title{color:#b4610e}', $css);
        self::assertStringContainsString(
            "style-src 'self' 'sha256-" . base64_encode(hash('sha256', $css, true)) . "';",
            (string) $page->header('Content-Security-Policy'),
            'Only this style is allowed inline.',
        );
        self::assertSame(1, preg_match('#<script src="/assets/blocks/counter\.js(\?v=[^"]+)?" defer></script>#', $page->body));

        $empty = $this->get('/pusta');
        self::assertStringNotContainsString('<style>', $empty->body);
        // Data, the site's own visit counter and the theme's menu button: no block's script.
        $allowed = ' type="application/ld\+json"| src="/assets/stats\.js| src="/themes/default/assets/menu\.js';
        self::assertSame(0, preg_match('#<script(?!' . $allowed . ')#', $empty->body));
        self::assertStringContainsString("style-src 'self';", (string) $empty->header('Content-Security-Policy'));
    }

    /** @param array{slug?: string, parent_id?: int|null, body?: array<string, mixed>, status?: string} $input */
    private function page(string $title, array $input = []): Entry
    {
        return $this->entries()->create('page', 'pl', ['title' => $title] + $input, null);
    }

    /**
     * A body of one section with one column holding these blocks.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private static function body(array $blocks): array
    {
        $column = ['id' => 'c1', 'type' => 'column', 'children' => $blocks];

        return Layout::clean(
            ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [$column]]]],
            null,
            true,
            true,
            static fn (int $id): ?array => null,
        );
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

    /**
     * Sends the session cookie once there is a session, as a browser would.
     *
     * @param array<string, string> $query
     */
    private function get(string $path, array $query = []): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;
        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $cookies));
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
