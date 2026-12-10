<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Menus: the places a theme names, saving them in the admin, and how the site shows them. */
#[RunTestsInSeparateProcesses]
final class MenusTest extends DatabaseTestCase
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

    public function testTheSiteShowsLivePagesWhereTheThemePutsTheMenu(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        $services = $this->page('Usługi', Entries::PUBLISHED);
        $careers = $this->page('Kariera', Entries::DRAFT);
        $this->menu([
            ['label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0],
            ['label' => 'Nasze usługi', 'entry' => $services->id, 'url' => null, 'depth' => 1],
            ['label' => '', 'entry' => $careers->id, 'url' => null, 'depth' => 0],
            ['label' => 'Pod szkicem', 'entry' => null, 'url' => '/praca', 'depth' => 1],
            ['label' => 'Kontakt', 'entry' => null, 'url' => '#kontakt', 'depth' => 0],
        ]);

        $html = $this->get('/oferta')->body;
        self::assertStringContainsString('<nav class="menu menu--primary" aria-label="Menu główne">', $html);
        self::assertStringContainsString(
            '<a class="menu__link" href="/oferta" aria-current="page">Oferta</a>',
            $html,
            'Its title, and where we are.',
        );
        $nested = '<ul class="menu__list"><li class="menu__item"><a class="menu__link" href="/uslugi">Nasze usługi</a>';
        self::assertStringContainsString($nested, $html, 'Below its item, with its own label.');
        self::assertStringContainsString('href="#kontakt">Kontakt</a>', $html);
        self::assertStringNotContainsString('Kariera', $html, 'A draft stays out of the menu…');
        self::assertStringNotContainsString('Pod szkicem', $html, '…with everything below it.');
        self::assertStringNotContainsString('menu--footer', $html, 'A place without a menu shows nothing.');

        $this->app->settings()->set('site.front_page', $offer->id);
        self::assertStringContainsString(
            '<a class="menu__link" href="/" aria-current="page">Oferta</a>',
            $this->get('/')->body,
            'The front page links home.',
        );
        self::assertStringNotContainsString('menu__link', $this->get('/en')->body, 'Each language has its own menu.');
    }

    public function testAnEditorSavesAMenuAndTheFirstSaveWins(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        $this->signIn('editor');
        $screen = $this->get('/admin/menus');
        self::assertSame(200, $screen->status);
        self::assertStringContainsString('Menu w stopce', $screen->body, 'The places the theme names, in the admin language.');
        $version = $this->app->menus()->version('primary', 'pl');

        $items = [
            ['label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0],
            ['label' => 'Blog', 'entry' => null, 'url' => 'https://blog.example.com', 'depth' => 1],
        ];
        $saved = $this->save($items, $version);
        self::assertSame(302, $saved->status);
        self::assertSame($items, $this->app->menus()->items('primary', 'pl'));
        self::assertSame([], $this->app->menus()->items('primary', 'en'));
        self::assertSame('menu.updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $late = $this->save([['label' => 'Moja wersja', 'entry' => null, 'url' => '/moja', 'depth' => 0]], $version);
        self::assertSame(409, $late->status, 'Someone saved since this copy was opened.');
        self::assertStringContainsString('Ktoś inny zapisał to menu', $late->body);
        self::assertStringContainsString('Moja wersja', $late->body, 'Shown again, so nothing is lost.');
        self::assertSame($items, $this->app->menus()->items('primary', 'pl'));

        $current = $this->app->menus()->version('primary', 'pl');
        self::assertSame(
            422,
            $this->save([['label' => '', 'entry' => null, 'url' => '/blog', 'depth' => 0]], $current)->status,
            'A link needs a label.',
        );
        $script = [['label' => 'X', 'entry' => null, 'url' => 'javascript:alert(1)', 'depth' => 0]];
        self::assertSame(422, $this->save($script, $current)->status);
        self::assertSame(404, $this->save([], $current, 'sidebar')->status, 'Only a place the theme names.');
        self::assertSame($items, $this->app->menus()->items('primary', 'pl'));

        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/menus')->status);
    }

    public function testAMenuIsAListWhereEachItemSitsAtMostOneLevelBelowTheOneAbove(): void
    {
        $item = static fn (int $depth, ?int $entry = 7): array
            => ['label' => 'A', 'entry' => $entry, 'url' => $entry === null ? '/a' : null, 'depth' => $depth];
        $valid = [$item(0), $item(1), $item(2, null), $item(1), $item(0)];
        self::assertSame($valid, Menus::clean($valid, [7]));

        foreach (
            [
                'starts below nothing' => [$item(1)],
                'skips a level' => [$item(0), $item(2)],
                'too deep' => [$item(0), $item(1), $item(2), $item(3)],
                'a page and an address' => [['label' => 'A', 'entry' => 7, 'url' => '/a', 'depth' => 0]],
                'neither' => [['label' => 'A', 'entry' => null, 'url' => null, 'depth' => 0]],
                'another language' => [$item(0, 8)],
                'two lines' => [['label' => "A\nB", 'entry' => 7, 'url' => null, 'depth' => 0]],
                'too many' => array_fill(0, Menus::MAX_ITEMS + 1, $item(0)),
                'not a list' => ['a' => $item(0)],
            ] as $case => $items
        ) {
            try {
                Menus::clean($items, [7]);
                self::fail('Accepted: ' . $case);
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAThemeNamesItsPlacesInItsOwnFile(): void
    {
        $theme = sys_get_temp_dir() . '/lumos-theme-' . bin2hex(random_bytes(4));
        mkdir($theme);
        try {
            self::assertSame([], Menus::locations($theme, 'pl'), 'No theme.json: no menus.');
            file_put_contents($theme . '/theme.json', json_encode(['menus' => [
                'top' => ['en' => 'Top', 'pl' => 'Góra'],
                'side' => ['en' => 'Side'],
                'Bad Key' => ['en' => 'Bad'],
                'bare' => 'not labels',
            ]]));
            self::assertSame(['top' => 'Góra', 'side' => 'Side', 'bare' => 'bare'], Menus::locations($theme, 'pl'));
            file_put_contents($theme . '/theme.json', '{not json');
            self::assertSame([], Menus::locations($theme, 'pl'));
        } finally {
            @unlink($theme . '/theme.json');
            rmdir($theme);
        }
    }

    private function page(string $title, string $status): Entry
    {
        return $this->app->entries()->create('page', 'pl', ['title' => $title, 'status' => $status], null);
    }

    /** @param list<array{label: string, entry: int|null, url: string|null, depth: int}> $items */
    private function menu(array $items): void
    {
        $this->app->menus()->save('primary', 'pl', $items, $this->app->menus()->version('primary', 'pl'));
    }

    /** @param list<array<string, mixed>> $items */
    private function save(array $items, string $version, string $location = 'primary'): Response
    {
        return $this->app->handle(new Request('POST', '/admin/menus', '', body: [
            Csrf::FIELD => $this->app->csrf()->token(),
            'location' => $location,
            'locale' => 'pl',
            'version' => $version,
            'items' => json_encode($items),
        ]));
    }

    private function signIn(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        return $id;
    }

    private function get(string $path): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;
        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', cookies: $cookies));
    }
}
