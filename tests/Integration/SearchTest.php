<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Search;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The site's own search index: words found plainly, in other forms and with a typo, best first. */
#[RunTestsInSeparateProcesses]
final class SearchTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl', 'en']);
    }

    public function testWordsAreFoundPlainlyInOtherFormsAndWithATypoBestFirst(): void
    {
        $turtle = $this->page('pl', 'Żółw błotny', [
            ['type' => 'heading', 'content' => ['html' => 'Gdzie żyje żółw?', 'tag' => 'h2']],
            ['type' => 'text', 'content' => ['html' => '<p>Żółwie lubią <b>stawy</b>.</p><script>ukryte()</script>']],
            ['type' => 'accordion', 'content' => ['items' => [['title' => 'Pokarm', 'text' => '<p>Ślimaki i dżdżownice</p>']]]],
            ['type' => 'button', 'content' => ['label' => 'Adoptuj', 'url' => '/adopcja-zwierzat']],
        ]);
        $coffee = $this->page('pl', 'Kawiarnia', [['type' => 'text', 'content' => ['html' => '<p>Parzymy kawę, a żółw patrzy.</p>']]]);
        $english = $this->page('en', 'Coffees', [['type' => 'text', 'content' => ['html' => '<p>We brew coffee in 2024.</p>']]]);
        $search = $this->app->search();
        $find = fn (string $query, string $locale = 'pl'): array => array_column($search->site($query, $locale, ['page']), 'id');

        self::assertSame([$turtle->id, $coffee->id], $find('zolw'), 'Polish letters read plainly; the title counts most.');
        self::assertSame([$turtle->id], $find('ŻÓŁW BŁOTNY'), 'Every word must be there.');
        self::assertSame([$coffee->id], $find('kawa'), 'Another form of the word.');
        self::assertSame([$coffee->id], $find('kawiarnai'), 'A typo.');
        self::assertSame([$turtle->id], $find('dzdzownice'), 'Inside an accordion.');
        self::assertSame([$turtle->id], $find('adoptuj'), 'A button.');
        self::assertSame([], $find('ukryte'), 'Not what a script says.');
        self::assertSame([], $find('adopcja'), 'Not an address.');
        self::assertSame([$english->id], $find('coffee', 'en'), 'In its own language only.');
        self::assertSame([], $find('coffee'));
        self::assertSame([$english->id], $find('2024', 'en'));
        self::assertSame([], $find('2025', 'en'), 'A number is only itself.');
        self::assertSame([], $find('x'));

        $this->app->entries()->update($coffee, ['title' => 'Herbaciarnia', 'status' => Entries::PUBLISHED]);
        self::assertSame([], $find('kawiarnia'), 'A changed entry is read again.');
        self::assertSame([$coffee->id], $find('herbaciarnia'));
        $this->app->entries()->update($turtle, ['status' => Entries::DRAFT]);
        self::assertSame([$coffee->id], $find('zolw'), 'A draft is not found.');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM search_postings WHERE content_id = ?', [$turtle->id]));
        $this->app->entries()->update($english, ['seo' => ['noindex' => true]]);
        self::assertSame([], $find('coffee', 'en'), 'Nor what search engines may not index.');
    }

    public function testVisitorsSearchAtTheHomeAndSeeTheFirstResultsAsTheyType(): void
    {
        $box = ['type' => 'search', 'content' => ['placeholder' => 'Czego szukasz?', 'live' => true]];
        $turtle = $this->page('pl', 'Żółw błotny', [$box]);
        $this->page('pl', 'Kawiarnia', [['type' => 'text', 'content' => ['html' => '<p>Żółw patrzy na kawę.</p>']]]);
        $this->page('en', 'Turtle', [['type' => 'text', 'content' => ['html' => '<p>Żółw in English.</p>']]]);

        $found = $this->app->handle(new Request('GET', '/', '', ['s' => 'zolw']));
        self::assertSame(200, $found->status);
        self::assertSame('noindex', $found->header('X-Robots-Tag'));
        self::assertStringContainsString('2 wyniki dla „zolw”', $found->body);
        self::assertLessThan(strpos($found->body, 'Kawiarnia'), strpos($found->body, 'Żółw błotny'), 'Best first.');
        self::assertStringNotContainsString('Turtle', $found->body, 'In the language searched only.');
        self::assertStringContainsString('value="zolw"', $found->body);

        $english = $this->app->handle(new Request('GET', '/en', '', ['s' => 'zolw']));
        self::assertStringContainsString('Turtle', $english->body);
        $none = $this->app->handle(new Request('GET', '/', '', ['s' => 'słoń']))->body;
        self::assertStringContainsString('Nie znaleziono niczego dla „słoń”.', $none);
        self::assertStringNotContainsString('search__count', $this->app->handle(new Request('GET', '/', '', ['s' => '']))->body);

        $typed = $this->app->handle(new Request('GET', '/', '', ['s' => 'zol', 'suggest' => '1']));
        $suggested = [['title' => 'Żółw błotny', 'url' => '/zolw-blotny'], ['title' => 'Kawiarnia', 'url' => '/kawiarnia']];
        self::assertSame($suggested, json_decode($typed->body, true));

        $page = $this->app->handle(new Request('GET', $turtle->path, ''))->body;
        self::assertStringContainsString('action="/"', $page);
        self::assertStringContainsString('placeholder="Czego szukasz?"', $page);
        self::assertStringContainsString('data-l-search', $page);
    }

    public function testAdminsPinResultsAndSetSynonymsAndVisitorsNarrowTheResults(): void
    {
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $cafe = $this->page('pl', 'Kawiarnia', [['type' => 'text', 'content' => ['html' => '<p>Parzymy kawę.</p>']]]);
        $about = $this->page('pl', 'O nas', [['type' => 'text', 'content' => ['html' => '<p>Jesteśmy rodzinną firmą.</p>']]]);
        $news = $this->app->entries()->create('post', 'pl', ['title' => 'Nowa kawa', 'status' => Entries::PUBLISHED], null);
        $old = $this->app->entries()->create('post', 'pl', ['title' => 'Stara kawa', 'status' => Entries::PUBLISHED], null);
        self::$db->run("UPDATE content SET published_at = '2020-01-01 00:00:00' WHERE id = ?", [$old->id]);
        $term = self::$db->insert('terms', ['taxonomy' => 'category', 'locale' => 'pl', 'name' => 'Nowości', 'slug' => 'nowosci']);
        self::$db->insert('content_terms', ['content_id' => $news->id, 'term_id' => $term]);
        $ids = fn (string $query): array => array_column($this->app->search()->site($query, 'pl', ['page', 'post']), 'id');

        self::assertSame([['kawa', 'espresso'], ['herbata', 'czaj']], Search::synonyms("Kawa, ESPRESSO, kawa\nherbata ,czaj,\n jedno\n"));
        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/search')->status, 'Tuning search changes what visitors reach.');
        $this->signIn('editor');
        self::assertSame(200, $this->get('/admin/search')->status);
        self::assertSame(302, $this->post('/admin/search/synonyms', ['synonyms' => "kawa, espresso"])->status);
        self::assertContains($cafe->id, $ids('espresso'), 'A word that means the same.');

        self::assertSame([], $ids('rodzinna kawa'));
        $wrong = $this->post('/admin/search/pinned', ['query' => 'Kawa', 'address' => '/nie-ma']);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('Żadna strona ani wpis nie ma tego adresu.', $wrong->body);
        self::assertSame(302, $this->post('/admin/search/pinned', ['query' => 'KAWA', 'address' => 'https://example.com/o-nas/'])->status);
        self::assertSame($about->id, $ids('kawa')[0], 'A pinned result comes first for its query.');
        self::assertSame($about->id, $ids('Kawa')[0]);
        self::assertNotContains($about->id, $ids('kawa parzymy'), 'For that query only.');
        self::assertStringContainsString('O nas', $this->get('/admin/search')->body);
        $this->post('/admin/search/pinned/0/delete');
        self::assertNotContains($about->id, $ids('kawa'));

        $results = fn (array $query): string => $this->app->handle(new Request('GET', '/', '', ['s' => 'kawa'] + $query))->body;
        self::assertStringContainsString('3 wyniki', $results([]));
        self::assertStringContainsString('2 wyniki', $results(['type' => 'post']));
        self::assertStringContainsString('1 wynik ', $results(['category' => 'nowosci']));
        self::assertStringContainsString('2 wyniki', $results(['period' => 'year']), 'Not the post from 2020.');
        self::assertStringContainsString('3 wyniki', $results(['type' => 'nieznany']), 'A filter it does not know is no filter.');
        self::assertStringContainsString('<option value="post" selected>Wpisy</option>', $results(['type' => 'post']));
    }

    public function testTheAdminSeesWhatVisitorsSearchForAndWhatFoundNothing(): void
    {
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->page('pl', 'Kawiarnia', [['type' => 'text', 'content' => ['html' => '<p>Parzymy kawę.</p>']]]);
        $search = fn (array $query): int => $this->app->handle(new Request('GET', '/', '', $query))->status;
        $search(['s' => 'kawa']);
        $search(['s' => 'Kawa ']);
        $search(['s' => 'Słoń']);
        $search(['s' => 'słoń']);
        $search(['s' => 'kawa', 'page' => '2']);
        $search(['s' => 'kaw', 'suggest' => '1']);
        $search(['s' => '']);

        $terms = $this->app->search()->terms();
        $counts = static fn (array $list): array => array_map(
            static fn (array $term): array => [$term['shown'], $term['searches'], $term['results']],
            $list,
        );
        self::assertSame([['słoń', 2, 0]], $counts($terms['empty']), 'As last typed, in lower case.');
        // The latest first on a tie; not a further page of results, nor what the box suggests as the visitor types.
        self::assertSame([['słoń', 2, 0], ['kawa', 2, 1]], $counts($terms['top']));

        $this->signIn('editor');
        $admin = $this->get('/admin/search')->body;
        self::assertStringContainsString('Wyszukiwania bez wyników', $admin);
        self::assertStringContainsString('query=s%C5%82o%C5%84', $admin, 'A click from pinning a result for it.');
        self::assertSame(302, $this->post('/admin/search/terms/' . $terms['empty'][0]['id'] . '/forget')->status);
        self::assertSame([], $this->app->search()->terms()['empty']);

        for ($i = 0; $i < Search::TERMS_KEPT; $i++) {
            $old = 'stare ' . $i;
            self::$db->insert('search_terms', [
                'locale' => 'pl', 'query' => $old, 'shown' => $old, 'results' => 0, 'last_at' => '2020-01-01 00:00:00',
            ]);
        }
        $search(['s' => 'nowe']);
        $kept = (int) self::$db->value('SELECT COUNT(*) FROM search_terms');
        self::assertSame(Search::TERMS_KEPT, $kept, 'A script cannot fill the database.');
        self::assertSame(1, (int) self::$db->value("SELECT searches FROM search_terms WHERE query = 'nowe'"));
    }

    public function testTheTextOfALayoutIsWhatVisitorsRead(): void
    {
        $text = Search::text(['sections' => [['type' => 'section', 'children' => [['type' => 'column', 'children' => [
            ['type' => 'icon-list', 'content' => ['items' => [['text' => 'Szybko', 'icon' => 'bolt', 'url' => 'https://example.com']]]],
            ['type' => 'headline', 'content' => ['before' => 'Jesteśmy', 'words' => ['mili', 'tani'], 'tag' => 'h2']],
            ['type' => 'image', 'content' => ['alt' => 'Logo', 'src' => '/uploads/logo.png']],
        ]]]]]]);

        self::assertSame('Szybko Jesteśmy mili tani', $text);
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
    private function post(string $path, array $body = []): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    /** @param list<array{type: string, content: array<string, mixed>}> $blocks */
    private function page(string $locale, string $title, array $blocks): Entry
    {
        $n = 0;
        $children = array_map(static function (array $block) use (&$n): array {
            return ['id' => 'b' . ++$n] + $block;
        }, $blocks);
        $column = ['id' => 'c', 'type' => 'column', 'children' => $children];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [$column]]]];
        $body = Layout::clean($body, null, false, false, static fn (int $id): ?array => null);

        return $this->app->entries()->create('page', $locale, ['title' => $title, 'body' => $body, 'status' => Entries::PUBLISHED], null);
    }
}
