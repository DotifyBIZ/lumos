<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Config;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\PageCache;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Finished pages for visitors: sent without the database, the same for everyone, gone with any change. */
#[RunTestsInSeparateProcesses]
final class PageCacheTest extends DatabaseTestCase
{
    private App $app;

    private string $directory;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->directory = sys_get_temp_dir() . '/lumos-pages-' . bin2hex(random_bytes(4));
        $this->app = $this->app(self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
    }

    protected function tearDown(): void
    {
        (new PageCache($this->directory))->clear();
        @unlink($this->directory . '/cleared');
        @rmdir($this->directory);
    }

    public function testAKeptPageIsSentWithoutTheDatabaseAndAChangeShowsAtOnce(): void
    {
        $entry = $this->page();
        self::assertStringContainsString('O nas', $this->get('/o-nas')->body);
        self::$db->update('content', ['title' => 'Kim jesteśmy'], ['id' => $entry->id]);

        $broken = $this->app(Config::fromArray([
            'db' => ['password' => 'wrong'] + self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ]));
        $kept = $broken->handle(new Request('GET', '/o-nas', ''));
        self::assertSame(200, $kept->status, 'sent with no database');
        self::assertStringContainsString('O nas', $kept->body);

        // Any change in the admin clears the kept pages.
        $this->signIn();
        $sent = [Csrf::FIELD => $this->app->csrf()->token(), 'synonyms' => ''];
        $this->app->handle(new Request('POST', '/admin/search/synonyms', '', body: $sent));
        self::assertStringContainsString('Kim jesteśmy', $this->get('/o-nas')->body);
    }

    public function testWhileTheDatabaseIsDownAnOldPageIsSentAndOthersSay503(): void
    {
        $this->page();
        $this->get('/o-nas');
        $files = glob($this->directory . '/*.json') ?: [];
        self::assertCount(1, $files);
        // The kept page's time is past, as it is an hour after it was made.
        $stored = json_decode((string) file_get_contents($files[0]), true);
        $stored['until'] = time() - 60;
        file_put_contents($files[0], json_encode($stored));

        $broken = $this->app(Config::fromArray([
            'db' => ['password' => 'wrong'] + self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ]));
        $old = $broken->handle(new Request('GET', '/o-nas', ''));
        self::assertSame(200, $old->status, 'the last kept version');
        self::assertStringContainsString('O nas', $old->body);
        self::assertSame('no-store', $old->header('Cache-Control'));

        $none = $broken->handle(new Request('GET', '/kontakt', ''));
        self::assertSame(503, $none->status, 'a short outage, not a broken site');
        self::assertSame('60', $none->header('Retry-After'));
        self::assertStringContainsString('Try again in a minute.', $none->body);

        // With the database back, the old page is made again rather than sent.
        self::assertStringContainsString('O nas', $this->get('/o-nas')->body);
        $stored = json_decode((string) file_get_contents($files[0]), true);
        self::assertGreaterThan(time(), $stored['until']);
    }
    public function testTheEditorsHeartbeatKeepsThePages(): void
    {
        $entry = $this->page();
        $this->get('/o-nas');
        $this->signIn();
        $this->app->handle(new Request('POST', '/admin/pages/' . $entry->id . '/editing', '', body: [], headers: [
            'accept' => 'application/json',
            'content-type' => 'application/json',
            'x-csrf-token' => $this->app->csrf()->token(),
        ]));
        self::assertCount(1, glob($this->directory . '/*.json') ?: [], 'an open editor changes nothing a visitor sees');
    }

    public function testOnlyPagesAtTheSitesOwnAddressAreKept(): void
    {
        $this->page();
        $this->app->settings()->set('site.url', 'https://example.com');
        foreach (['example.com:8080', 'attacker.example', 'EXAMPLE.com:1'] as $host) {
            $this->app->handle(new Request('GET', '/o-nas', '', host: $host, secure: true));
        }
        $this->app->handle(new Request('GET', '/o-nas', '', host: 'example.com'));
        self::assertSame([], glob($this->directory . '/*.json'), 'another host, port or scheme is not kept');

        $this->app->handle(new Request('GET', '/o-nas', '', host: 'example.com', secure: true));
        self::assertCount(1, glob($this->directory . '/*.json') ?: []);
    }

    public function testAPageBegunBeforeAClearIsNotKept(): void
    {
        $cache = new PageCache($this->directory);
        $key = $cache->key(new Request('GET', '/o-nas', '')) ?? self::fail();
        $page = new Response('<p>old</p>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
        $begun = microtime(true);
        @mkdir($this->directory, 0775, true);
        usleep(1000);
        $cache->clear();
        $cache->put($key, $page, time() + 60, $begun);
        self::assertFileDoesNotExist($key, 'rendered before the save, so it may show what the save changed');

        $cache->put($key, $page, time() + 60, microtime(true));
        self::assertFileExists($key);
    }

    public function testBehindAProxyHttpAndHttpsKeepTheirOwnPages(): void
    {
        $cache = new PageCache($this->directory);
        $key = static fn (?string $proto): ?string => $cache->key(
            new Request('GET', '/o-nas', '', headers: $proto === null ? [] : ['x-forwarded-proto' => $proto]),
        );
        self::assertNotSame($key('https'), $key('http'));
        self::assertNotSame($key('https'), $key(null));
        self::assertSame($key(null), $key('gopher'), 'only what a proxy can say counts');
    }

    public function testAnOldPageIsKeptADayForOutagesThenDeletedWhenAskedFor(): void
    {
        $cache = new PageCache($this->directory);
        $key = $cache->key(new Request('GET', '/o-nas', '')) ?? self::fail();
        @mkdir($this->directory, 0775, true);
        file_put_contents($key, (string) json_encode(['until' => time() - 1, 'headers' => [], 'body' => 'x']));
        self::assertNull($cache->get($key, time()));
        self::assertNotNull($cache->stale($key, time()), 'kept, for while the database cannot be opened');

        file_put_contents($key, (string) json_encode(['until' => time() - PageCache::STALE_SECONDS - 1, 'headers' => [], 'body' => 'x']));
        self::assertNull($cache->get($key, time()));
        self::assertFileDoesNotExist($key);
    }

    public function testOnlyWhatEveryoneGetsIsKept(): void
    {
        $this->page();

        $this->get('/o-nas', ['x' => '1']);
        $this->get('/brak');
        $this->get('/o-nas', [], ['lumos-0a1b2c3d' => 'session']);
        self::assertSame([], glob($this->directory . '/*.json'), 'a query, a missing page and a session are not kept');

        $this->get('/o-nas');
        self::assertCount(1, glob($this->directory . '/*.json') ?: []);
    }

    public function testAPageIsKeptNoLongerThanUntilTheNextEntryGoesLive(): void
    {
        $locale = $this->app->contentLocales()[0];
        $this->app->entries()->create('page', $locale, ['title' => 'O nas', 'status' => Entries::PUBLISHED], null);
        $later = gmdate('Y-m-d H:i:s', time() + 600);
        $tomorrow = ['title' => 'Jutro', 'status' => Entries::PUBLISHED, 'published_at' => $later];
        $this->app->entries()->create('post', $locale, $tomorrow, null);

        $this->get('/o-nas');
        $files = glob($this->directory . '/*.json') ?: [];
        self::assertCount(1, $files);
        $kept = json_decode((string) file_get_contents($files[0]), true);
        self::assertIsArray($kept);
        self::assertLessThanOrEqual(time() + 600, $kept['until']);
        self::assertArrayNotHasKey('X-Request-Id', $kept['headers']);
    }

    private function page(): Entry
    {
        $about = ['title' => 'O nas', 'status' => Entries::PUBLISHED];

        return $this->app->entries()->create('page', $this->app->contentLocales()[0], $about, null);
    }

    private function app(Config $config): App
    {
        $app = new App(LUMOS_ROOT, $config);
        $app->pageCache = new PageCache($this->directory);

        return $app;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     */
    private function get(string $path, array $query = [], array $cookies = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $cookies));
    }

    private function signIn(): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf('owner');
        $id = $this->app->users()->create('owner@example.com', 'Owner', $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
