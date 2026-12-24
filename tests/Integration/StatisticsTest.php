<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class StatisticsTest extends DatabaseTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/133.0';

    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testVisitorsAreToldApartForADayWithoutBeingKnown(): void
    {
        $stats = $this->app->statistics();
        $now = (int) strtotime('2026-12-18 12:00:00 UTC');
        self::assertTrue($stats->count('/kawa', 'https://www.google.com/', '203.0.113.7', self::BROWSER, 'example.com', $now));
        $stats->count('/kontakt', 'https://example.com/kawa', '203.0.113.7', self::BROWSER, 'example.com', $now);
        $stats->count('/kawa', '', '203.0.113.8', self::BROWSER, 'example.com', $now);
        self::assertFalse($stats->count('/kawa', '', '203.0.113.9', 'Googlebot/2.1', 'example.com', $now), 'Programs are not visitors.');
        self::assertFalse($stats->count('https://evil.example/x', '', '203.0.113.9', self::BROWSER, 'example.com', $now));
        self::assertFalse($stats->count('//evil.example', '', '203.0.113.9', self::BROWSER, 'example.com', $now));

        $day = $stats->summary(1, $now);
        self::assertSame([2, 3], [$day['visitors'], $day['views']]);
        self::assertSame(
            [['path' => '/kawa', 'views' => 2, 'visitors' => 2], ['path' => '/kontakt', 'views' => 1, 'visitors' => 0]],
            $day['pages'],
        );
        self::assertSame([['host' => 'www.google.com', 'views' => 1]], $day['referrers'], 'Its own pages are no referrer.');
        $kept = (string) json_encode(self::$db->all('SELECT * FROM visits'));
        self::assertStringNotContainsString('203.0.113', $kept, 'No address is kept.');

        $stats->count('/kawa', '', '203.0.113.7', self::BROWSER, 'example.com', $now + 86400);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM visitors_today'), 'Yesterday\'s visitors are forgotten.');
        $week = $stats->summary(7, $now + 86400);
        self::assertCount(7, $week['days']);
        self::assertSame(['2026-12-19', 1, 1], [$week['days'][6]['day'], $week['days'][6]['visitors'], $week['days'][6]['views']]);
        self::assertSame(3, $week['visitors'], 'A new day, a new salt: the same person counts again.');
    }

    public function testAVisitIsCountedOnTheSitesDay(): void
    {
        $this->app->settings()->set('site.timezone', 'Europe/Warsaw');
        $stats = $this->app->statistics();
        // 23:30 UTC on 18 December is already the 19th in Warsaw.
        $now = (int) strtotime('2026-12-18 23:30:00 UTC');
        $stats->count('/kawa', '', '203.0.113.7', self::BROWSER, 'example.com', $now);
        self::assertSame('2026-12-19', self::$db->value('SELECT day FROM visits'));
        $days = $stats->summary(2, $now)['days'];
        self::assertSame(['2026-12-18', '2026-12-19'], array_column($days, 'day'));
        self::assertSame(1, $days[1]['views']);
    }

    public function testPagesSendTheirViewAndSetNoCookie(): void
    {
        $this->app->entries()->create('page', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        $page = $this->app->handle(new Request('GET', '/kawa', ''));
        self::assertMatchesRegularExpression('#<script src="/assets/stats\.js\?v=[^"]+" data-url="/stats" defer></script>#', $page->body);
        self::assertNull($page->header('Set-Cookie'));

        $sent = $this->beacon();
        self::assertSame([204, ''], [$sent->status, $sent->body]);
        self::assertNull($sent->header('Set-Cookie'));
        self::assertSame(1, (int) self::$db->value('SELECT SUM(views) FROM visits'));

        $this->app->settings()->set('stats.enabled', false);
        $this->beacon();
        self::assertSame(1, (int) self::$db->value('SELECT SUM(views) FROM visits'), 'Off: nothing is counted.');
        self::assertStringNotContainsString('stats.js', $this->app->handle(new Request('GET', '/kawa', ''))->body);
    }

    public function testOnlyPublicPagesAreCountedUnderTheirOwnAddress(): void
    {
        $this->app->entries()->create('page', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        $this->app->entries()->create('page', 'pl', ['title' => 'Szkic', 'status' => Entries::DRAFT], null);
        foreach (['/kawa', '/szkic', '/nie-ma-takiej', '/x?id=1', '/', '/kawa'] as $path) {
            $this->beacon($path);
        }
        self::assertSame(
            ['/' => 1, '/kawa' => 2, Entries::NOT_FOUND => 3],
            array_map(intval(...), array_column(self::$db->all('SELECT path, SUM(views) AS v FROM visits GROUP BY path'), 'v', 'path')),
            'A path nobody can open is stored as nothing but a count.',
        );
    }

    public function testAHostThatSendsTooManyIsNotCounted(): void
    {
        $this->app->entries()->create('page', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        for ($i = 0; $i < 105; $i++) {
            $this->beacon();
        }
        self::assertSame(100, (int) self::$db->value('SELECT SUM(views) FROM visits'));
    }

    public function testOldVisitsAreDeletedDaily(): void
    {
        $stats = $this->app->statistics();
        $now = time();
        $stats->count('/kawa', '', '203.0.113.7', self::BROWSER, 'example.com', $now - 800 * 86400);
        $stats->count('/kawa', '', '203.0.113.7', self::BROWSER, 'example.com', $now);
        $this->app->privacy()->prune($now);
        self::assertSame([gmdate('Y-m-d', $now)], array_column(self::$db->all('SELECT day FROM visits'), 'day'));
    }

    public function testEditorsReadTheStatistics(): void
    {
        $this->app->statistics()->count('/kawa', 'https://duckduckgo.com/', '203.0.113.7', self::BROWSER, 'example.com', time());
        $this->signIn('author');
        $page = $this->app->handle(new Request('GET', '/admin/statistics', '', query: ['days' => '7']));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('<svg class="chart"', $page->body);
        self::assertStringContainsString('duckduckgo.com', $page->body);
        self::assertStringNotContainsString('name="enabled"', $page->body, 'Only people who change settings turn it off.');
    }

    private function beacon(string $path = '/kawa'): Response
    {
        return $this->app->handle(new Request(
            'POST',
            '/stats',
            '',
            body: ['p' => $path, 'r' => ''],
            headers: ['user-agent' => self::BROWSER],
        ));
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
