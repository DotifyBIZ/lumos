<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** An entry's versions in the site's languages, linked in the editors, and the language switcher that leads to them. */
#[RunTestsInSeparateProcesses]
final class TranslationsTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl', 'en', 'de']);
    }

    public function testAPagesTranslationsAreLinkedAndTheSwitcherLeadsToThem(): void
    {
        $this->signIn('admin');
        $switcher = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [['id' => 'l', 'type' => 'languages', 'content' => []]]],
        ]]]];
        $home = $this->page('pl', 'Start', $switcher);
        $this->app->settings()->set('site.front_page', $home->id);
        $start = $this->page('en', 'Home', $switcher);
        $about = $this->page('pl', 'O nas', $switcher);
        $us = $this->page('en', 'About us', $switcher);
        $other = $this->page('en', 'Team', $switcher);

        $editor = $this->get('/admin/pages/' . $about->id)->body;
        self::assertStringContainsString('"translations":[{"locale":"en","chosen":null', $editor, 'The other languages, none linked yet.');
        self::assertStringContainsString('"' . $us->id . '":"About us"', $editor);

        self::assertSame(200, $this->postJson('/admin/pages/' . $about->id . '/translations', ['locale' => 'en', 'id' => $us->id])->status);
        self::assertSame($us->id, $this->entries()->translation($this->reload($about), 'en')?->id);
        self::assertSame($about->id, $this->entries()->translation($this->reload($us), 'pl')?->id, 'Both ways.');
        self::assertSame('entry.translated', $this->lastAction());
        $this->postJson('/admin/pages/' . $home->id . '/translations', ['locale' => 'en', 'id' => $start->id]);

        $page = $this->get('/o-nas')->body;
        self::assertStringContainsString('<span class="l-languages__current" lang="pl" aria-current="page">PL</span>', $page);
        self::assertStringContainsString('href="/en/about-us"', $page, 'To its English version.');
        self::assertStringContainsString('href="/de"', $page, 'No German one: to the German home page.');
        self::assertStringContainsString('href="/en"', $this->get('/')->body, 'The front page leads to the English home, not its address.');
        self::assertStringContainsString('href="/o-nas"', $this->get('/en/about-us')->body);
        $this->app->settings()->set('site.url', 'https://example.com/');
        $alternates = '<link rel="alternate" hreflang="pl" href="https://example.com/o-nas">'
            . '<link rel="alternate" hreflang="en" href="https://example.com/en/about-us">';
        self::assertStringContainsString($alternates, $this->get('/o-nas')->body, 'Search engines learn both versions, from each.');
        self::assertStringContainsString($alternates, $this->get('/en/about-us')->body);
        self::assertStringContainsString('hreflang="pl" href="https://example.com/">', $this->get('/en')->body, 'The front pages.');

        // Another English page instead: the first is left without a Polish version.
        $this->postJson('/admin/pages/' . $about->id . '/translations', ['locale' => 'en', 'id' => $other->id]);
        self::assertSame($other->id, $this->entries()->translation($this->reload($about), 'en')?->id);
        self::assertNull($this->entries()->translation($this->reload($us), 'pl'));
        // And none.
        $this->postJson('/admin/pages/' . $about->id . '/translations', ['locale' => 'en', 'id' => 0]);
        self::assertNull($this->entries()->translation($this->reload($about), 'en'));
        self::assertStringContainsString('href="/en"', $this->get('/o-nas')->body);
        self::assertStringNotContainsString('<link rel="alternate" hreflang', $this->get('/o-nas')->body, 'Alone in its language.');

        $refused = $this->postJson('/admin/pages/' . $about->id . '/translations', ['locale' => 'de', 'id' => $us->id]);
        self::assertSame(422, $refused->status, 'Not a German page.');
        $post = $this->app->entries()->create('post', 'en', ['title' => 'News'], null);
        $link = fn (string $locale, int $id): int
            => $this->postJson('/admin/pages/' . $about->id . '/translations', ['locale' => $locale, 'id' => $id])->status;
        self::assertSame(422, $link('en', $post->id), 'Not a page.');
        self::assertSame(422, $link('pl', 0), 'Its own language.');
    }

    public function testTheSitemapListsEveryIndexableAddressInEveryLanguageAndRobotsNameIt(): void
    {
        $this->app->settings()->set('site.url', 'https://example.com/');
        $home = $this->page('pl', 'Start');
        $this->app->settings()->set('site.front_page', $home->id);
        $this->entries()->link($home, 'en', $this->page('en', 'Home'));
        $this->page('pl', 'O nas');
        $this->page('en', 'Hidden', null);
        $hidden = $this->entries()->findByPath('en', '/hidden') ?? self::fail('Not created');
        $this->entries()->update($hidden, ['seo' => ['noindex' => true]]);
        $this->entries()->create('page', 'pl', ['title' => 'Szkic'], null);
        $post = $this->entries()->create('post', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        $terms = $this->app->terms();
        $terms->file($post->id, 'pl', 'category', $terms->check('category', 'pl', [], ['Napoje']));
        $terms->file($post->id, 'pl', 'tag', $terms->check('tag', 'pl', [], ['Pusty']));
        $terms->check('category', 'pl', [], ['Nic']);

        $sitemap = $this->app->handle(new Request('GET', '/sitemap.xml', ''));
        self::assertSame('application/xml; charset=utf-8', $sitemap->header('Content-Type'));
        preg_match_all('#<loc>([^<]+)</loc>#', $sitemap->body, $found);
        self::assertSame([
            'https://example.com/en',
            'https://example.com/kawa',
            'https://example.com/o-nas',
            'https://example.com/',
            'https://example.com/category/napoje',
            'https://example.com/tag/pusty',
        ], $found[1], 'Live and indexable only, front pages at their homes, archives with posts.');
        self::assertStringContainsString('<lastmod>' . substr($post->updatedAt, 0, 10) . '</lastmod>', $sitemap->body);

        $robots = $this->app->handle(new Request('GET', '/robots.txt', ''))->body;
        self::assertSame("User-agent: *\nDisallow: /admin\n\nSitemap: https://example.com/sitemap.xml\n", $robots);
        self::assertSame(404, $this->app->handle(new Request('GET', '/en/sitemap.xml', ''))->status, 'One, for the whole site.');
    }

    public function testAnEntryThatLeftAGroupStartsANewOne(): void
    {
        $a = $this->page('pl', 'A');
        $b = $this->page('en', 'B');
        $c = $this->page('en', 'C');
        $this->entries()->link($a, 'en', $b);
        $this->entries()->link($this->reload($b), 'pl', null);
        $this->entries()->link($this->reload($a), 'en', $c);
        self::assertSame($c->id, $this->entries()->translation($this->reload($a), 'en')?->id);
        self::assertNull($this->entries()->translation($this->reload($b), 'pl'), 'B stays apart.');
        $this->expectException(ValidationException::class);
        $this->entries()->link($this->reload($a), 'fr', null);
    }

    public function testAPostsTranslationIsChosenInItsFormAndAStaleFormKeepsALinkMadeMeanwhile(): void
    {
        $this->signIn('admin');
        $news = $this->app->entries()->create('post', 'pl', ['title' => 'Nowości', 'status' => Entries::PUBLISHED], null);
        $english = $this->app->entries()->create('post', 'en', ['title' => 'News', 'status' => Entries::PUBLISHED], null);
        $other = $this->app->entries()->create('post', 'en', ['title' => 'Other news'], null);
        $form = $this->get('/admin/posts/' . $news->id)->body;
        self::assertStringContainsString('name="translations[en]"', $form);
        self::assertStringContainsString('<option value="' . $english->id . '">News</option>', $form);

        $fields = fn (): array => ['title' => 'Nowości', 'slug' => 'nowosci', 'body' => '', 'excerpt' => '', 'image_id' => '',
            'published_at' => '', 'status' => 'published', 'updated_at' => $this->reload($news)->updatedAt];
        $saved = $this->post('/admin/posts/' . $news->id, $fields() + [
            'translations' => ['en' => (string) $english->id, 'de' => '0'], 'translations_were' => ['en' => '0', 'de' => '0'],
        ]);
        self::assertSame(302, $saved->status);
        self::assertSame($english->id, $this->entries()->translation($this->reload($news), 'en')?->id);

        // Someone links another meanwhile; a form that still shows the first, unchanged, leaves theirs.
        $this->entries()->link($this->reload($news), 'en', $other);
        self::assertSame(302, $this->post('/admin/posts/' . $news->id, $fields() + [
            'translations' => ['en' => (string) $english->id], 'translations_were' => ['en' => (string) $english->id],
        ])->status);
        self::assertSame($other->id, $this->entries()->translation($this->reload($news), 'en')?->id);
    }

    /** @param array<string, mixed>|null $body */
    private function page(string $locale, string $title, ?array $body = null): Entry
    {
        $input = ['title' => $title, 'status' => Entries::PUBLISHED] + ($body === null ? [] : ['body' => $body]);

        return $this->entries()->create('page', $locale, $input, null);
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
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

    private function lastAction(): string
    {
        return (string) self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1');
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, '', cookies: $this->cookies()));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    /** @param array<string, mixed> $body */
    private function postJson(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: $body, headers: [
            'accept' => 'application/json',
            'content-type' => 'application/json',
            'x-csrf-token' => $this->app->csrf()->token(),
        ]));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
