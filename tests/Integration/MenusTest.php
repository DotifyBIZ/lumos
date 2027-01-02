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

/** Menus: the places a theme names, saving them in the admin, and how the site shows them. */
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

    public function testTheDefaultThemeFoldsItsMenuBehindATranslatedButton(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        self::assertStringNotContainsString('site-header__toggle', $this->get('/oferta')->body, 'No menu, no button.');
        $this->menu([['label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0]]);

        $html = $this->get('/oferta')->body;
        $button = '#<button class="site-header__toggle" type="button" aria-expanded="false" aria-controls="site-menu" hidden>'
            . '<svg[^>]+aria-hidden="true".*</svg><span class="site-header__label">Pokaż menu</span></button>#';
        self::assertMatchesRegularExpression($button, $html, 'An icon, and the words for screen readers.');
        self::assertMatchesRegularExpression('#<div class="site-header__menu" id="site-menu"><nav class="menu menu--primary"#', $html);
        self::assertStringContainsString('/themes/default/assets/menu.js', $html);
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

    public function testAnEditorSavesAMenu(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        $this->signIn('editor');
        $screen = $this->get('/admin/menus');
        self::assertSame(200, $screen->status);
        self::assertStringContainsString('Menu w stopce', $screen->body, 'The places the theme names, in the admin language.');
        $version = $this->app->menus()->version('primary', 'pl');

        $items = [
            ['id' => 'a1', 'label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0],
            ['id' => 'b1', 'label' => 'Blog', 'entry' => null, 'url' => 'https://blog.example.com', 'depth' => 1],
        ];
        $saved = $this->save($items, $version);
        self::assertSame(302, $saved->status);
        self::assertSame($items, $this->app->menus()->items('primary', 'pl'));
        self::assertSame([], $this->app->menus()->items('primary', 'en'));
        self::assertSame('menu.updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $late = $this->save([['label' => 'Moja wersja', 'entry' => null, 'url' => '/moja', 'depth' => 0]], $version);
        self::assertSame(409, $late->status, 'Someone saved since this copy was opened, and it has no base to merge from.');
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

    public function testTheSiteAddsMenusOfItsOwnThatAMenuBlockShows(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        $this->signIn('editor');
        self::assertSame(302, $this->post('/admin/menus/new', ['name' => '  Menu w   nagłówku '])->status);
        $this->post('/admin/menus/new', ['name' => 'Menu w nagłówku']);
        $this->post('/admin/menus/new', ['name' => ' ']);
        $own = ['menu-w-naglowku' => 'Menu w nagłówku', 'menu-w-naglowku-2' => 'Menu w nagłówku'];
        self::assertSame($own, $this->app->menus()->own(), 'A key of its own each; a name is needed.');
        self::assertSame('menu.created', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
        self::assertStringContainsString('menu-w-naglowku-2', $this->get('/admin/menus')->body, 'Beside the theme\'s places.');

        $items = [
            ['id' => 'a1', 'label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0],
            ['id' => 'a2', 'label' => 'Cennik', 'entry' => null, 'url' => '/cennik', 'depth' => 1],
        ];
        self::assertSame(302, $this->save($items, $this->app->menus()->version('menu-w-naglowku', 'pl'), 'menu-w-naglowku')->status);
        $block = ['id' => 'm', 'type' => 'menu', 'content' => ['menu' => 'menu-w-naglowku', 'layout' => 'vertical', 'toggle' => 'mobile']];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$block]],
        ]]]];
        $this->app->entries()->create('page', 'pl', ['title' => 'Start', 'body' => $body, 'status' => Entries::PUBLISHED], null);
        $page = $this->get('/start')->body;
        $nav = '<nav class="l-menu__nav l-menu__nav--vertical l-menu__nav--fold-mobile" aria-label="Menu w nagłówku">';
        self::assertStringContainsString($nav, $page);
        $parent = '<li class="l-menu__item l-menu__item--parent"><a class="l-menu__link" href="/oferta">Oferta</a>';
        self::assertStringContainsString($parent, $page, 'Marked: it opens a submenu.');
        self::assertStringContainsString('<li class="l-menu__item"><a class="l-menu__link" href="/cennik">Cennik</a>', $page);
        self::assertStringContainsString('class="l-menu__toggle" type="button" aria-expanded="false"', $page);
        self::assertStringContainsString('/assets/blocks/menu.js', $page, 'Its script folds it on phones.');

        self::assertSame(404, $this->post('/admin/menus/delete', ['location' => 'primary'])->status, 'The theme\'s places stay.');
        self::assertSame(302, $this->post('/admin/menus/delete', ['location' => 'menu-w-naglowku'])->status);
        self::assertSame(['menu-w-naglowku-2' => 'Menu w nagłówku'], $this->app->menus()->own());
        self::assertSame([], $this->app->menus()->items('menu-w-naglowku', 'pl'), 'Gone in every language.');
        self::assertStringNotContainsString('<nav class="l-menu__nav', $this->get('/start')->body, 'Its block shows nothing now.');
    }

    public function testSavesOfOneMenuMerge(): void
    {
        $offer = $this->page('Oferta', Entries::PUBLISHED);
        // Stored before items had ids: everyone who opens it sees the same ones.
        $this->app->settings()->set('menu.primary.pl', [
            ['label' => '', 'entry' => $offer->id, 'url' => null, 'depth' => 0],
            ['label' => 'Blog', 'entry' => null, 'url' => '/blog', 'depth' => 0],
        ]);
        $this->signIn('editor');
        $opened = $this->app->menus()->items('primary', 'pl');
        $version = $this->app->menus()->version('primary', 'pl');
        self::assertSame(['m0', 'm1'], array_column($opened, 'id'));

        $theirs = $opened;
        $theirs[1]['label'] = 'Blog firmowy';
        self::assertSame(302, $this->save($theirs, $version, base: $opened)->status);

        $mine = $opened;
        $mine[] = ['id' => 'new1', 'label' => 'Kontakt', 'entry' => null, 'url' => '/kontakt', 'depth' => 1];
        self::assertSame(302, $this->save($mine, $version, base: $opened)->status);
        self::assertSame(
            [['m0', '', 0], ['m1', 'Blog firmowy', 0], ['new1', 'Kontakt', 1]],
            array_map(
                static fn (array $item): array => [$item['id'], $item['label'], $item['depth']],
                $this->app->menus()->items('primary', 'pl'),
            ),
        );
    }

    public function testAClashIsHeldWithYourVersionBesideIt(): void
    {
        $this->signIn('editor');
        $this->menu([['id' => 'b1', 'label' => 'Blog', 'entry' => null, 'url' => '/blog', 'depth' => 0]]);
        $opened = $this->app->menus()->items('primary', 'pl');
        $version = $this->app->menus()->version('primary', 'pl');
        self::assertSame(302, $this->save([['label' => 'Ich blog'] + $opened[0]], $version, base: $opened)->status);

        $held = $this->save([['label' => 'Mój blog'] + $opened[0]], $version, base: $opened);
        self::assertSame(409, $held->status);
        self::assertStringContainsString('Nie zapisano', $held->body);
        self::assertStringContainsString('"yours":{"b1":"Mój blog → /blog"}', $held->body);
        self::assertSame('Ich blog', $this->app->menus()->items('primary', 'pl')[0]['label'], 'Nothing is saved.');
    }

    public function testAMenuIsAListWhereEachItemSitsAtMostOneLevelBelowTheOneAbove(): void
    {
        $ids = 0;
        $item = static function (int $depth, ?int $entry = 7) use (&$ids): array {
            return ['id' => 'i' . ++$ids, 'label' => 'A', 'entry' => $entry, 'url' => $entry === null ? '/a' : null, 'depth' => $depth];
        };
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
                'an id twice' => [['id' => 'x'] + $item(0), ['id' => 'x'] + $item(0)],
                'an id that is not one' => [['id' => 'X Y'] + $item(0)],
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

    /** @param list<array<string, mixed>> $items */
    private function menu(array $items): void
    {
        $clean = Menus::clean($items, array_values(array_filter(array_column($items, 'entry'), 'is_int')));
        $this->app->menus()->save('primary', 'pl', $clean, $this->app->menus()->version('primary', 'pl'));
    }

    /**
     * @param list<array<string, mixed>>      $items
     * @param list<array<string, mixed>>|null $base the menu as it was opened
     */
    private function save(array $items, string $version, string $location = 'primary', ?array $base = null): Response
    {
        return $this->app->handle(new Request('POST', '/admin/menus', '', body: [
            Csrf::FIELD => $this->app->csrf()->token(),
            'location' => $location,
            'locale' => 'pl',
            'version' => $version,
            'items' => json_encode($items),
        ] + ($base === null ? [] : ['base' => json_encode($base)])));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        $session = $this->app->session();

        return $this->app->handle(new Request(
            'POST',
            $path,
            '',
            body: [Csrf::FIELD => $this->app->csrf()->token()] + $body,
            cookies: [$session->cookieName() => $session->id()],
        ));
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
