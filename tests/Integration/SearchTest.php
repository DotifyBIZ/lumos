<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Search;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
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

    public function testTheTextOfALayoutIsWhatVisitorsRead(): void
    {
        $text = Search::text(['sections' => [['type' => 'section', 'children' => [['type' => 'column', 'children' => [
            ['type' => 'icon-list', 'content' => ['items' => [['text' => 'Szybko', 'icon' => 'bolt', 'url' => 'https://example.com']]]],
            ['type' => 'headline', 'content' => ['before' => 'Jesteśmy', 'words' => ['mili', 'tani'], 'tag' => 'h2']],
            ['type' => 'image', 'content' => ['alt' => 'Logo', 'src' => '/uploads/logo.png']],
        ]]]]]]);

        self::assertSame('Szybko Jesteśmy mili tani', $text);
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
