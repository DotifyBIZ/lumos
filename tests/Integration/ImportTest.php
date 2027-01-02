<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Calculator\Calculators;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Import\Client;
use Dotify\Lumos\Import\ImportLayouts;
use Dotify\Lumos\Import\Importer;
use Dotify\Lumos\Import\ImportScripts;
use Dotify\Lumos\Import\ImportSubmissions;
use Dotify\Lumos\Import\ImportUsers;
use Dotify\Lumos\Tests\Unit\LegacyHashTest;

/** A whole import from a WordPress site, read through an exporter that answers from memory. */
final class ImportTest extends DatabaseTestCase
{
    /** YouTube's picture of a video: the smallest JPEG. */
    public const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////'
        . '////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private App $app;

    private string $dir;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->dir = sys_get_temp_dir() . '/lumos-import-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/uploads', 0777, true);
        $this->app = new App(LUMOS_ROOT, self::config(), $this->dir . '/uploads');
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl']);
        // Google Fonts, as it answers: CSS for a browser, then the files it names.
        $this->app->fetchFonts = static fn (string $url): ?string => match (true) {
            str_starts_with($url, 'https://fonts.googleapis.com/css2?family=Montserrat:ital') => implode("\n", [
                '/* cyrillic */', '@font-face {', "  font-family: 'Montserrat';", '  font-style: normal;', '  font-weight: 100 900;',
                '  src: url(https://fonts.gstatic.com/s/montserrat/v1/cyr.woff2) format(\'woff2\');',
                '  unicode-range: U+0301, U+0400-045F;', '}',
                '/* latin-ext */', '@font-face {', "  font-family: 'Montserrat';", '  font-style: normal;', '  font-weight: 100 900;',
                '  src: url(https://fonts.gstatic.com/s/montserrat/v1/ext.woff2) format(\'woff2\');',
                '  unicode-range: U+0100-02BA, U+1E00-1E9F;', '}',
                '/* latin */', '@font-face {', "  font-family: 'Montserrat';", '  font-style: italic;', '  font-weight: 100 900;',
                '  src: url(https://fonts.gstatic.com/s/montserrat/v1/lat.woff2) format(\'woff2\');', '  unicode-range: U+0000-00FF;', '}',
            ]),
            str_starts_with($url, 'https://fonts.gstatic.com/') => 'wOF2' . $url,
            default => null,
        };
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($this->dir);
    }

    public function testEveryFormOfAnImageAddressIsItsOriginal(): void
    {
        $photo = 'https://old.example.com/wp-content/uploads/2023/06/photo.jpg';
        $forms = [
            $photo,
            'https://old.example.com/wp-content/uploads/2023/06/photo-1024x769.jpg',
            'https://i1.wp.com/old.example.com/wp-content/uploads/2023/06/photo-769x1024.jpg?ssl=1',
            'https://old.example.com/wp-content/uploads/2023/06/photo-jpg-1.webp',
            'https://old.example.com/wp-content/uploads/2023/06/photo-jpg.webp',
            'https://old.example.com/wp-content/uploads/2023/06/photo-jpg-1-300x200.webp',
        ];
        foreach ($forms as $address) {
            self::assertSame($photo, ImportLayouts::original($address), $address);
        }
        $webp = 'https://old.example.com/wp-content/uploads/2023/06/photo.webp';
        self::assertSame($webp, ImportLayouts::original($webp), 'A WebP of its own stays one.');
        self::assertSame('https://cdn.example.org/a.png', ImportLayouts::original('https://cdn.example.org/a.png'));
    }
    public function testASiteComesInWithItsLinksRewritten(): void
    {
        $state = $this->import();

        self::assertNotNull($state['finished_at']);
        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 1], $state['counts']['media']);
        $child = $this->app->terms()->find('category', 'pl', 'aktualnosci')['id'] ?? 0;
        $root = $this->app->terms()->find('category', 'pl', 'wszystko')['id'] ?? 0;
        $parent = $this->app->db()->value('SELECT parent_id FROM terms WHERE id = ?', [$child]);
        self::assertSame($root, (int) $parent, 'A category keeps its parent.');
        self::assertSame(
            'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF, SVG, PDF or Lottie JSON.',
            $state['problems'][0]['reason'],
        );

        $entries = $this->app->entries();
        $about = $entries->findByPath('pl', '/o-nas') ?? self::fail('The page did not come in.');
        $team = $entries->findByPath('pl', '/o-nas/zespol') ?? self::fail('The child page is not below its parent.');
        self::assertSame($about->id, $team->parentId);
        self::assertSame('2024-02-01 09:00:00', $about->publishedAt, 'A page keeps its old date.');
        // Built with Elementor: the whole width.
        self::assertSame(['full', true, 'theme'], [$about->frame, $about->showTitle, $team->frame]);
        self::assertSame('draft', $team->status);
        self::assertSame($about->id, $this->app->settings()->int('site.front_page'), 'The front page is the same page.');

        self::assertNotNull($this->app->media()->image((int) $about->imageId), 'The featured image came in.');
        $logo = (int) self::$db->value("SELECT target_id FROM import_map WHERE kind = 'media' AND source_id = 30");
        self::assertSame($logo, $this->app->settings()->int('site.logo'), 'The old site\'s logo is the logo here.');
        $pages = array_values(array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'page'));
        self::assertSame('An image in its text is not in the library, so it is left out.', $pages[0]['reason']);
        $text = (string) json_encode($team->body, JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('alt=\\"Logo\\"', $text, 'An image in its text, found by the address of its resized copy.');
        self::assertStringContainsString('data-media=\\"' . $logo . '\\"', $text);
        self::assertStringNotContainsString('gone.gif', $text);
        self::assertStringContainsString('alt=\\"Przez CDN\\"', $text, 'Jetpack\'s copy of an image is the library\'s.');
        self::assertStringNotContainsString('wp.com', $text);
        $pasted = (int) self::$db->value("SELECT id FROM media WHERE filename = 'Kw9xT.png'");
        self::assertStringContainsString('alt=\\"Wklejony\\"', $text, 'An image from elsewhere is copied in.');
        self::assertStringContainsString('data-media=\\"' . $pasted . '\\"', $text);
        self::assertStringNotContainsString('images.example.org', $text);
        self::assertStringNotContainsString('<img alt=\\"\\">', $text, 'An image without a file is left out quietly.');
        self::assertStringContainsString('https://old.example.com/o-nas/cennik.pdf', $text, 'Only whole addresses are rewritten.');
        self::assertStringContainsString('href=\\"/o-nas#kontakt\\"', $text, 'A fragment stays after the new address.');
        $html = json_encode($about->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('href=\"/o-nas/zespol\"', (string) $html, 'A link to another page points here.');
        self::assertStringNotContainsString('old.example.com', (string) $html);

        $post = $entries->findByPath('pl', '/witaj') ?? self::fail('The post did not come in.');
        self::assertSame(['2025-03-01 10:00:00', 'Anna Kowalska'], [$post->publishedAt, $post->authorName], 'Its old author\'s name.');
        $text = $post->body['sections'][0]['children'][0]['children'][0]['content']['html'];
        self::assertSame('<p>Pierwszy akapit.</p><p>Drugi<br>wiersz.</p>', $text, 'Paragraphs, as WordPress adds them.');
        self::assertSame(
            ['category:Aktualności', 'tag:kawa'],
            array_map(static fn (array $term): string => $term['taxonomy'] . ':' . $term['name'], $this->app->terms()->of($post->id)),
        );

        $menu = $this->app->menus()->items('primary', 'pl');
        $expected = [['', $about->id, null, 0], ['Blog', null, 'https://blog.example.com', 1], ['Kontakt', null, '/kontakt/', 0]];
        self::assertSame($expected, array_map(
            static fn (array $item): array => [$item['label'], $item['entry'], $item['url'], $item['depth']],
            $menu,
        ));
        self::assertSame(['s1', 'c1'], [$about->body['sections'][0]['id'], $about->body['sections'][0]['children'][0]['id']]);
        self::assertSame(
            ['heading', 'text', 'missing', 'button', 'video', 'button'],
            array_column($about->body['sections'][0]['children'][0]['children'], 'type'),
            'Its Elementor layout, converted.',
        );
        self::assertSame(['eael-adv-accordion' => 1, 'wp-widget-calendar' => 1], $state['widgets']);
        $video = $about->body['sections'][0]['children'][0]['children'][4]['content'];
        $poster = (int) self::$db->value("SELECT target_id FROM import_map WHERE kind = 'youtube'");
        self::assertSame(['O4n1idqdHyY', $poster], [$video['youtube'], $video['media']], 'YouTube\'s picture, copied in.');
        self::assertNotNull($this->app->media()->image($poster));
        self::assertSame(['glowne' => 'Główne'], $this->app->menus()->own(), 'The old menu, as one of the site\'s own.');
        self::assertSame($menu, $this->app->menus()->items('glowne', 'pl'));
        $about = $entries->find($about->id) ?? self::fail('Gone.');
        $button = $about->body['sections'][0]['children'][0]['children'][3];
        self::assertSame('/witaj', $button['content']['url'], 'An Elementor link to the post points here.');
        // Elementor's Theme Builder: the header and popups, shown where they were, and the single post template.
        $parts = $this->app->themeParts()->all();
        self::assertSame(
            [
                // Its calendar is not converted yet: a draft, so the theme's header still shows.
                ['header', 'Nagłówek', 'draft', ['include/general', 'exclude/singular/page/' . $team->id]],
                // Without conditions it showed wherever a link opened it: here, on every page.
                ['popup', 'Okno 53', 'published', ['include/general']],
                ['popup', 'Okno 52', 'published', ['include/general']],
            ],
            array_map(static fn (array $part): array => [$part['part'], $part['title'], $part['status'], $part['conditions']], $parts),
        );
        $settings = fn (array $part): mixed => $this->app->themeParts()->of($part['id'])['settings'] ?? null;
        $expected = [
            [
                'trigger' => 'link', 'delay' => 0, 'times' => 0, 'width' => 800, 'place' => 'middle', 'full' => false, 'backdrop' => true,
                'close' => true,
            ],
            [
                'trigger' => 'load', 'delay' => 3, 'times' => 100, 'width' => 640, 'place' => 'bottom', 'full' => true, 'backdrop' => false,
                'close' => false,
            ],
        ];
        self::assertSame($expected, [$settings($parts[1]), $settings($parts[2])]);
        $login = $about->body['sections'][0]['children'][0]['children'][5];
        self::assertSame('#popup-' . $parts[1]['id'], $login['content']['url'], 'The button opens the popup here.');
        $close = ($entries->find($parts[1]['id']) ?? self::fail('No popup.'))->body['sections'][0]['children'][0]['children'][0];
        self::assertSame('#popup-never', $close['content']['url'], 'Its closing link keeps it shut.');
        $reasons = array_column(array_filter($state['problems'], static fn (array $problem): bool => $problem['id'] === 52), 'reason');
        self::assertSame(['Lumos opens a popup from its link or when the page loads; its other triggers are left out.'], $reasons);
        $header = $entries->find($parts[0]['id']) ?? self::fail('No header.');
        $blocks = $header->body['sections'][0]['children'][0]['children'];
        self::assertSame(['heading', 'menu', 'missing'], array_column($blocks, 'type'));
        $expected = ['menu' => 'glowne', 'layout' => 'horizontal', 'toggle' => 'tablet'];
        self::assertSame($expected, $blocks[1]['content'], 'Its menu block shows the old menu.');
        // The kit's colours, as the brand's, which its layouts point at.
        self::assertSame([['key' => 'primary', 'name' => 'Główny', 'value' => '#B4610E']], $this->app->palette()->all());
        $heading = $about->body['sections'][0]['children'][0]['children'][0];
        self::assertSame('var(--l-c-primary)', $heading['style']['desktop']['title.color'] ?? null);
        // The kit's Theme Style, as the site's own, under every page.
        $html = $this->app->handle(new Request('GET', '/', ''))->body;
        self::assertStringContainsString('body{color:var(--l-c-primary);font-family:"Lato"}:root{--l-width:1200px}</style>', $html);
        self::assertStringNotContainsString('red;}', $html);
        // Its fonts, the kit's too, kept here; those Google Fonts does not have are noted.
        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 2], $state['counts']['font']);
        $unknown = array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'font');
        self::assertContains('Lato', array_column($unknown, 'title'));
        self::assertContains('Google Fonts has no font by this name.', array_column($state['problems'], 'reason'));
        $fonts = $this->app->fonts()->all();
        self::assertSame(['Montserrat'], array_column($fonts, 'family'));
        self::assertSame([['normal', '100 900'], ['italic', '100 900']], array_map(
            static fn (array $face): array => [$face['style'], $face['weight']],
            $fonts[0]['faces'],
        ), 'Latin and latin-ext only.');
        self::assertFileExists($this->dir . '/uploads/' . $fonts[0]['faces'][0]['file']);
        self::assertStringContainsString(
            '@font-face{font-family:"Montserrat";font-style:normal;font-weight:100 900;font-display:swap;'
            . 'src:url("/uploads/fonts/montserrat-',
            $this->app->fonts()->css('/uploads'),
        );
        $this->app->fonts()->remove('Montserrat');
        self::assertSame([], $this->app->fonts()->all());
        self::assertFileDoesNotExist($this->dir . '/uploads/' . $fonts[0]['faces'][0]['file'], 'Its files go with it.');
        $template = $entries->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('No post template.');
        self::assertSame(['post-title', 'post-content'], array_column($template->body['sections'][0]['children'][0]['children'], 'type'));
        $reasons = array_column(array_filter($state['problems'], static fn (array $problem): bool => $problem['id'] === 51), 'reason');
        self::assertSame(
            ['Lumos has one post template: this one was shown in some categories only, and now every post uses it.'],
            $reasons,
            'Shown in the category that holds the post, so it is the post template.',
        );
        self::assertSame(['created' => 5, 'updated' => 0, 'skipped' => 0], $state['counts']['part']);
        $missing = $entries->findByPath('pl', Entries::NOT_FOUND) ?? self::fail('No page-not-found template.');
        self::assertSame(['404', 'published', 'full', false], [$missing->title, $missing->status, $missing->frame, $missing->showTitle]);
        self::assertSame('heading', $missing->body['sections'][0]['children'][0]['children'][0]['type']);
        $raw = self::$db->value("SELECT data FROM import_map WHERE kind = 'page' AND source_id = 10");
        self::assertStringContainsString('"widgetType":"heading"', (string) $raw, 'The Elementor layout is kept, to convert again.');
    }

    public function testPagesComeInBelowTheirParentsEvenWhenTheyShareASlug(): void
    {
        $page = static fn (int $id, string $slug, int $parent): array => [
            'id' => $id, 'status' => 'publish', 'slug' => $slug, 'parent' => $parent, 'title' => ucfirst($slug) . $id,
            'address' => 'https://old.example.com/' . $slug . '/', 'content' => '<p>x</p>',
        ];
        $this->import([], [
            // A child before its parent, and the parent's own child below it.
            $page(101, 'team', 100),
            $page(102, 'sub', 101),
            $page(100, 'uslugi', 0),
            $page(103, 'team', 104),
            $page(104, 'firma', 0),
        ]);

        $entries = $this->app->entries();
        $uslugi = $entries->findByPath('pl', '/uslugi') ?? self::fail('No parent.');
        $team = $entries->findByPath('pl', '/uslugi/team') ?? self::fail('The first team page is not below its parent.');
        self::assertSame($uslugi->id, $team->parentId);
        self::assertNotNull($entries->findByPath('pl', '/uslugi/team/sub'));
        self::assertNotNull($entries->findByPath('pl', '/firma/team'), 'The second team page is not dropped.');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM redirects WHERE path LIKE '%lumos-import-%'"));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE slug LIKE 'lumos-import-%'"));
    }

    public function testAPostWhosePageHasItsSlugComesInAtTheNextFreeAddress(): void
    {
        $state = $this->import([], [
            [
                'id' => 90, 'status' => 'publish', 'slug' => 'witaj', 'title' => 'Witaj strona',
                'address' => 'https://old.example.com/witaj/', 'content' => '<p>x</p>',
            ],
        ]);

        $entries = $this->app->entries();
        self::assertSame('Witaj strona', $entries->findByPath('pl', '/witaj')?->title, 'The page keeps it.');
        self::assertSame('Witaj', $entries->findByPath('pl', '/witaj-2')?->title, 'The post comes in beside it.');
        self::assertSame('/witaj-2', $this->app->redirects()->find('pl', '/blog/witaj')['target'] ?? null);
        $notes = array_values(array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'post'));
        self::assertCount(1, $notes);
        self::assertStringContainsString('/witaj-2', $notes[0]['title']);
        self::assertSame(0, $state['counts']['post']['skipped']);
    }

    public function testASecondImportUpdatesWhatTheFirstMade(): void
    {
        $this->import();
        Importer::clear($this->app);
        // As when a run stopped between making a part and keeping it: found at its address.
        self::$db->run("DELETE FROM import_map WHERE kind = 'part'");
        $state = $this->import(['Witaj' => 'Witaj ponownie']);

        self::assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], $state['counts']['post']);
        self::assertSame(['created' => 0, 'updated' => 5, 'skipped' => 0], $state['counts']['part']);
        self::assertSame(['created' => 0, 'updated' => 1, 'skipped' => 1], $state['counts']['media']);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE type = 'post'"));
        self::assertSame('Witaj ponownie', $this->app->entries()->findByPath('pl', '/witaj')?->title);
        self::assertSame(['created' => 0, 'updated' => 0, 'skipped' => 7], $state['counts']['redirect'], 'Those there already are kept.');
    }

    public function testAPageKeepsItsOldSearchSettingsAndRedirectsFromYoastOrRankMath(): void
    {
        $state = $this->import();

        $entries = $this->app->entries();
        $logo = (int) self::$db->value("SELECT target_id FROM import_map WHERE kind = 'media' AND source_id = 30");
        self::assertSame(
            ['title' => 'O nas – Stara strona', 'description' => 'Poznaj nasz zespół.', 'image' => $logo, 'keyword' => 'zespół'],
            $entries->findByPath('pl', '/o-nas')?->seo,
            'Yoast\'s, with its variables filled in.',
        );
        self::assertSame(
            ['title' => 'Witaj – Blog', 'description' => 'Pierwszy wpis.', 'noindex' => true, 'keyword' => 'witaj'],
            $entries->findByPath('pl', '/witaj')?->seo,
            'Rank Math\'s, with its first focus keyword.',
        );

        self::assertSame(['created' => 5, 'updated' => 0, 'skipped' => 2], $state['counts']['redirect']);
        $redirects = $this->app->redirects();
        $old = 'The post\'s old address, as WordPress\'s permalinks made it.';
        self::assertSame('/witaj', $redirects->find('pl', '/blog/witaj')['target'] ?? null, $old);
        self::assertSame('/witaj', $redirects->find('pl', '/stary-blog/witaj')['target'] ?? null);
        self::assertSame('/witaj', $redirects->find('pl', '/bardzo-stary/witaj')['target'] ?? null, 'From a later page, in one step too.');
        self::assertSame('/en/about-us', $redirects->find('en', '/old-about')['target'] ?? null);
        $moved = $this->app->handle(new Request('GET', '/stary-blog/witaj', ''));
        self::assertSame([301, '/witaj'], [$moved->status, $moved->header('Location')]);
        $left = array_values(array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'redirect'));
        self::assertSame(['/kategoria/.* → /blog', '/usuniete → '], array_column($left, 'title'));
        self::assertSame('Only a redirect from one address to another comes in.', $left[0]['reason']);
    }

    public function testOldCategoryAndTagAddressesAndTheirPagesLeadToTheArchiveInOneStep(): void
    {
        $this->import([], [], false, static function (array $site): array {
            $site['terms:category']['items'][0]['link'] = 'https://old.example.com/wszystko/aktualnosci/';
            for ($id = 30; $id < 40; $id++) {
                $site['entries:post']['items'][] = [
                    'id' => $id, 'status' => 'publish', 'slug' => 'wpis-' . $id, 'title' => 'Wpis ' . $id,
                    'date' => '2025-04-01 10:00:00', 'address' => 'https://old.example.com/blog/wpis-' . $id . '/',
                    'content' => 'x', 'terms' => ['category' => [5]],
                ];
            }

            return $site;
        });

        $redirects = $this->app->redirects();
        self::assertSame('/category/aktualnosci', $redirects->find('pl', '/wszystko/aktualnosci')['target'] ?? null, 'From its link.');
        self::assertSame('/category/aktualnosci', $redirects->find('pl', '/wszystko/aktualnosci/page/2')['target'] ?? null);
        self::assertNull($redirects->find('pl', '/wszystko/aktualnosci/page/3'), 'WordPress had no third page.');
        self::assertNull($redirects->find('pl', '/category/wszystko'), 'Where nothing moves, nothing is added.');
        self::assertNull($redirects->find('pl', '/tag/kawa'));

        $one = $this->app->handle(new Request('GET', '/wszystko/aktualnosci/', ''));
        self::assertSame([301, '/category/aktualnosci'], [$one->status, $one->header('Location')], 'One hop.');
        $page = $this->app->handle(new Request('GET', '/wszystko/aktualnosci/page/2/', ''));
        self::assertSame([301, '/category/aktualnosci'], [$page->status, $page->header('Location')]);
        $plain = $this->app->handle(new Request('GET', '/nic/tu/', ''));
        self::assertSame([301, '/nic/tu'], [$plain->status, $plain->header('Location')], 'With no redirect, the slash just goes.');
    }

    public function testCostCalculatorsComeInAsCalculatorsWhereTheirShortcodeStood(): void
    {
        $off = $this->import();
        $calculators = static fn (array $state): array
            => array_values(array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'calculator'));
        $needed = 'Cost calculators need the Calculator module. Turn it on under Modules and import again.';
        self::assertSame([$needed], array_column($calculators($off), 'reason'));
        self::assertSame(['wydarzenie'], array_keys(Types::all($this->app->settings())), 'Not content types.');

        $this->app->modules()->enable('calculator');
        $this->app = new App(LUMOS_ROOT, self::config(), $this->dir . '/uploads');
        $this->app->modules()->load($this->app);
        $state = $this->import();

        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 1], $state['counts']['calculator'], 'The draft demo stays behind.');
        $id = (int) self::$db->value("SELECT target_id FROM import_map WHERE kind = 'calculator' AND source_id = 870");
        $calculator = (new Calculators(self::$db))->find($id) ?? self::fail('No calculator.');
        self::assertSame('Koszt usług', $calculator['name']);
        $definition = $calculator['definition'];
        self::assertSame(
            [['checkboxes', 'checkbox_field_id_0', 2], ['choice', 'radio_field_id_2', 2], ['note', '', 0]],
            array_map(static fn (array $field): array => [$field['kind'], $field['name'], count($field['choices'])], $definition['fields']),
        );
        $choice = ['label' => 'Wsparcie sieci', 'value' => 390.0, 'hint' => 'Urządzenia sieciowe.'];
        self::assertSame($choice, $definition['fields'][0]['choices'][0]);
        self::assertSame('Większe firmy: hi@example.com', $definition['fields'][2]['label']);
        $total = ['( checkbox_field_id_0 ) * radio_field_id_2', 'Całkowita wartość'];
        self::assertSame($total, [$definition['formula'], $definition['total']]);
        self::assertContains('Koszt usług – Termin', array_column($calculators($state), 'title'), 'The date picker is named.');

        $calendar = $this->app->entries()->findByPath('pl', '/kalendarz') ?? self::fail('No calendar.');
        $block = $calendar->body['sections'][0]['children'][0]['children'][3];
        self::assertSame(['module', ['module' => 'calculator', 'item' => (string) $id]], [$block['type'], $block['content']]);
        self::assertStringContainsString('Rozmiar firmy', $this->app->handle(new Request('GET', '/kalendarz', ''))->body);
    }

    public function testItsContactFormComesInAndTakesMessages(): void
    {
        $this->import();
        $this->app->settings()->set('mail.transport', 'smtp');

        $calendar = $this->app->entries()->findByPath('pl', '/kalendarz') ?? self::fail('No calendar.');
        $block = $calendar->body['sections'][0]['children'][0]['children'][1];
        self::assertSame('form', $block['type']);
        $form = $block['content'];
        self::assertSame(['Zapisy', 'Zapisz mnie', 'zapisy@example.com'], [$form['name'], $form['button'], $form['email']]);
        self::assertSame(
            [['name', 'text', 50], ['email', 'email', 50], ['dzien', 'select', 100]],
            array_map(static fn (array $field): array => [$field['id'], $field['type'], $field['width']], $form['fields']),
            'The upload stays behind.',
        );
        self::assertSame(['Piątek lub sobota', 'Niedziela'], $form['fields'][2]['options']);
        $page = $this->app->handle(new Request('GET', '/kalendarz', ''))->body;
        self::assertStringContainsString('id="form-' . $block['id'] . '"', $page);
        $search = $calendar->body['sections'][0]['children'][0]['children'][2];
        self::assertSame('search', $search['type']);
        self::assertSame(['placeholder' => 'Co chcesz znaleźć?', 'button' => 'Szukaj', 'live' => true], $search['content']);
        $styled = array_intersect_key($search['style']['desktop'] ?? [], ['button.color' => 1, 'input.border-radius' => 1]);
        self::assertSame(['button.color' => '#FFFFFF', 'input.border-radius' => '5px 5px 5px 5px'], $styled);
        self::assertStringContainsString('placeholder="Co chcesz znaleźć?"', $page);
        self::assertStringContainsString('assets/blocks/search.js', $page);

        $drawn = ['owner' => $calendar->id, 'block' => $block['id'], 'at' => time() - 30, 'back' => '/kalendarz'];
        $token = $this->app->crypto()->sign('form', $drawn, 60);
        $answers = ['name' => 'Ola', 'email' => 'ola@example.com', 'dzien' => 'Niedziela'];
        $sent = $this->app->handle(new Request('POST', '/forms', '', body: ['token' => $token, 'website' => '', 'f' => $answers]));
        self::assertSame(303, $sent->status);
        self::assertSame('Zapisy', self::$db->value('SELECT form FROM form_submissions'), 'Sent and kept, though the mail could not go.');
    }

    public function testItsTranslationsComeInLinkedWithTheirLanguage(): void
    {
        $state = $this->import();

        self::assertSame(['pl', 'en'], $this->app->contentLocales(), 'English, as the old site had it.');
        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $state['counts']['language']);
        $entries = $this->app->entries();
        $about = $entries->findByPath('pl', '/o-nas') ?? self::fail('No Polish page.');
        $english = $entries->findByPath('en', '/about-us') ?? self::fail('No English page.');
        self::assertSame($english->id, $entries->translation($about, 'en')?->id);
        $switcher = $english->body['sections'][0]['children'][0]['children'][0];
        self::assertSame('languages', $switcher['type'], 'Polylang\'s switcher, converted.');
        // The front page's version: the English home, whose switcher leads to the Polish one.
        self::assertMatchesRegularExpression('#href="/"\s+hreflang="pl"#', $this->app->handle(new Request('GET', '/en', ''))->body);

        Importer::clear($this->app);
        $state = $this->import();
        self::assertArrayNotHasKey('language', $state['counts'], 'Kept from the first import.');
        $linked = $entries->translation($entries->find($about->id) ?? self::fail('Gone.'), 'en');
        self::assertSame($english->id, $linked?->id, 'Still linked.');
    }

    public function testEntriesWithoutALanguageTakeTheOldSitesAndAddItToTheSite(): void
    {
        $this->app->settings()->set('content.locales', ['en']);
        $state = $this->import(change: self::polishWithoutLanguages(...));

        self::assertSame(['pl', 'en'], $this->app->contentLocales(), 'A site with nothing yet takes it as its main language.');
        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $state['counts']['language']);
        self::assertNotNull($this->app->entries()->findByPath('pl', '/o-nas'), 'Polish, as the old site is.');
        self::assertNull($this->app->entries()->findByPath('en', '/o-nas'));
    }

    public function testASiteWithPagesOfItsOwnKeepsItsMainLanguage(): void
    {
        $this->app->settings()->set('content.locales', ['en']);
        $this->app->entries()->create('page', 'en', ['title' => 'About', 'status' => Entries::PUBLISHED], null);

        $this->import(change: self::polishWithoutLanguages(...));

        self::assertSame(['en', 'pl'], $this->app->contentLocales());
    }

    /**
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    private static function polishWithoutLanguages(array $site): array
    {
        $site['manifest']['site']['language'] = 'pl_PL';
        foreach (['entries:page', 'entries:post'] as $key) {
            foreach ($site[$key]['items'] as &$item) {
                unset($item['language']);
            }
            unset($item);
        }

        return $site;
    }

    public function testItsOwnPostTypeComesInAsAContentType(): void
    {
        $state = $this->import();

        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $state['counts']['type']);
        self::assertSame(['created' => 2, 'updated' => 0, 'skipped' => 0], $state['counts']['entry']);
        $type = Types::find($this->app->settings(), 'wydarzenie') ?? self::fail('No content type.');
        self::assertSame(['Wydarzenie', 'wydarzenie', true], [$type['name'], $type['base'], $type['public']]);
        self::assertSame(
            [
                ['data_wydarzenia', 'data_wydarzenia', 'date'], ['miejsce', 'Miejsce', 'text'],
                ['link_do_wydarzenia', 'link_do_wydarzenia', 'link'], ['miejsc', 'miejsc', 'text'],
            ],
            array_map(static fn (array $field): array => [$field['key'], $field['label'], $field['kind']], $type['fields']),
            'Its custom fields, by their values; a number that meets text becomes text; a list and a plugin\'s own fields do not come in.',
        );
        $entries = $this->app->entries();
        $event = $entries->findByPath('pl', '/wydarzenie/zlot') ?? self::fail('The event is not at its old address.');
        self::assertSame(['wydarzenie', '2026-05-01 12:00:00'], [$event->type, $event->publishedAt]);
        self::assertSame(
            ['data_wydarzenia' => '2026-06-21', 'miejsce' => 'Kraków', 'link_do_wydarzenia' => 'https://fb.me/e/abc', 'miejsc' => '40'],
            $event->fields,
        );

        $calendar = $entries->findByPath('pl', '/kalendarz') ?? self::fail('No calendar.');
        self::assertSame('wydarzenie', $calendar->body['sections'][0]['children'][0]['children'][0]['content']['type']);
        $page = $this->app->handle(new Request('GET', '/kalendarz', ''));
        self::assertStringContainsString('href="/wydarzenie/zlot"', $page->body, 'Its list shows the event.');
        self::assertSame(200, $this->app->handle(new Request('GET', '/wydarzenie/zlot', ''))->status);

        Importer::clear($this->app);
        $state = $this->import();
        self::assertSame(['created' => 0, 'updated' => 2, 'skipped' => 0], $state['counts']['entry']);
        self::assertArrayNotHasKey('type', $state['counts'], 'The type made before is used again.');
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE type = 'wydarzenie'"));
        $first = $this->app->entries()->findByPath('pl', '/wydarzenie/zlot') ?? self::fail('No event.');
        $second = $this->app->entries()->findByPath('pl', '/wydarzenie/zlot-2') ?? self::fail('No second event.');
        self::assertSame(['40', 'brak'], [$first->fields['miejsc'] ?? null, $second->fields['miejsc'] ?? null], 'Both values kept.');
        self::assertSame(['wydarzenie'], array_keys(Types::all($this->app->settings())), 'The plugin\'s type stays out.');
    }

    public function testPostsAndPagesKeepTheirCustomFields(): void
    {
        $this->import();
        $settings = $this->app->settings();
        self::assertSame(
            [['rating_score', 'number'], ['podtytul', 'text'], ['event_hyperlink', 'link']],
            array_map(static fn (array $field): array => [$field['key'], $field['kind']], Types::fieldsOf($settings, 'post')),
            'A plugin\'s own fields stay out.',
        );
        self::assertSame(
            [['podtytul', 'text']],
            array_map(static fn (array $field): array => [$field['key'], $field['kind']], Types::fieldsOf($settings, 'page')),
        );
        $entries = $this->app->entries();
        self::assertSame(
            ['rating_score' => '92', 'podtytul' => 'Pierwszy wpis', 'event_hyperlink' => 'https://fb.me/e/1'],
            $entries->findByPath('pl', '/witaj')?->fields,
        );
        self::assertSame(['podtytul' => 'Kim jesteśmy'], $entries->findByPath('pl', '/o-nas')?->fields);
        self::assertSame(['wydarzenie'], array_keys(Types::all($settings)), 'Posts and pages are not added types.');
    }

    public function testADryRunReportsWhatTheImportWouldDoAndWritesNothing(): void
    {
        $before = $this->snapshot();
        $dry = $this->import([], [], true);
        self::assertSame($before, $this->snapshot(), 'A dry run writes nothing and stores no file.');
        Importer::clear($this->app);

        $state = $this->import();
        $kinds = ['category', 'tag', 'media', 'calculator', 'page', 'post', 'entry', 'type', 'language', 'part', 'menu', 'setting',
            'comment'];
        foreach ($kinds as $kind) {
            self::assertSame($state['counts'][$kind] ?? null, $dry['counts'][$kind] ?? null, 'As the import then counts its ' . $kind);
        }
        self::assertSame($state['widgets'], $dry['widgets'], 'The widgets it cannot convert yet.');
        self::assertContains(['kind' => 'page', 'id' => 10, 'title' => 'O nas', 'what' => 'created'], $dry['items']);
        $refused = 'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF, SVG, PDF or Lottie JSON.';
        self::assertContains(['kind' => 'media', 'id' => 31, 'title' => 'Program', 'reason' => $refused], $dry['problems']);

        // After the import, what it brought in is updated.
        Importer::clear($this->app);
        $before = $this->snapshot();
        $again = $this->import(['Witaj' => 'Witaj ponownie'], [], true);
        self::assertSame($before, $this->snapshot(), 'Nothing written the second time either.');
        self::assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], $again['counts']['post']);
        self::assertSame(['created' => 0, 'updated' => 5, 'skipped' => 0], $again['counts']['part']);
    }

    public function testCommentsComeInApprovedUnderTheirPostAndAreNotDuplicated(): void
    {
        $state = $this->import();
        $post = $this->app->entries()->findByPath('pl', '/witaj') ?? self::fail('The post did not come in.');

        // The one on a post that is not here is skipped.
        self::assertSame(['created' => 2, 'updated' => 0, 'skipped' => 1], $state['counts']['comment']);
        $shown = $this->app->comments()->shown($post->id);
        self::assertSame(['Jan', 'Anna Kowalska'], array_column($shown, 'name'), 'Approved, in the order they were written.');
        self::assertSame("Świetny wpis!\nDzięki & pozdrawiam", $shown[0]['body']);
        self::assertSame("Proszę bardzo.\nalert(1)", $shown[1]['body'], 'Plain text: no tags.');
        self::assertSame('2025-03-02 08:30:00', $shown[0]['created_at'], 'Their own date.');
        self::assertSame(0, $this->app->comments()->waiting());

        Importer::clear($this->app);
        $again = $this->import();
        self::assertSame(['created' => 0, 'updated' => 2, 'skipped' => 1], $again['counts']['comment']);
        self::assertCount(2, $this->app->comments()->shown($post->id));
    }

    public function testAnExporterWithoutCommentsIsNotedAndTheImportGoesOn(): void
    {
        $state = $this->import([], [], false, static function (array $site): array {
            unset($site['comments']);

            return $site;
        });

        self::assertNotNull($state['finished_at']);
        self::assertArrayNotHasKey('comment', $state['counts']);
        $noted = array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'comment');
        $reasons = array_column($noted, 'reason');
        self::assertSame(['The comments of the site were not read. Update Lumos Exporter on the site.'], $reasons);
    }

    public function testThePageScriptsAreListedNotCopiedAndTheAdminDecides(): void
    {
        $state = $this->import();
        $scripts = $state['scripts'] ?? self::fail('No scripts listed.');

        self::assertSame(['head', 'foot', 'snippet', 'snippet'], array_column($scripts, 'where'), 'Blank code and drafts are not listed.');
        self::assertSame([['tool' => 'ga4', 'id' => 'G-ABC123XYZ']], $scripts[0]['tools']);
        self::assertSame([['tool' => 'pixel', 'id' => '1234567890']], $scripts[1]['tools']);
        self::assertSame([['tool' => 'hotjar', 'id' => '3456789']], $scripts[2]['tools']);
        self::assertSame([], $scripts[3]['tools'], 'Unknown code is listed as it is.');
        self::assertSame(['', '', 'Hotjar', 'Chat'], array_column($scripts, 'title'));
        self::assertSame('', $this->app->consent()->tools()['ga4'], 'Nothing is copied by itself.');

        self::assertNull(ImportScripts::decide($this->app, 0, true));
        self::assertNull(ImportScripts::decide($this->app, 1, true));
        self::assertNull(ImportScripts::decide($this->app, 2, false));
        $tools = $this->app->consent()->tools();
        self::assertSame(['G-ABC123XYZ', '1234567890'], [$tools['ga4'], $tools['pixel']]);
        self::assertSame(['added', 'added', 'left', null], array_column(Importer::state($this->app)['scripts'] ?? [], 'done'));

        // A tool already set to another ID is not replaced.
        $this->app->consent()->save(['ga4' => 'G-OTHER1234', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        self::assertNotNull(ImportScripts::decide($this->app, 0, true));
        self::assertSame('G-OTHER1234', $this->app->consent()->tools()['ga4']);
    }

    public function testAnUnknownScriptCanBeAddedWholeAsOwnCode(): void
    {
        $hotjar = '<script>(function(h){h.hj=h.hj||function(){};h._hjSettings={hjid:3456789};})(window);</script>';
        $this->app->settings()->set(Importer::STATE, ['scripts' => [
            ImportScripts::script('snippet', 'Hotjar tracking', $hotjar) ?? self::fail('No script.'),
            ImportScripts::script('head', '', '<div id="chat"></div>') ?? self::fail('No script.'),
        ]]);
        $scripts = Importer::state($this->app)['scripts'] ?? [];
        self::assertTrue(ImportScripts::codeable($scripts[0]));
        self::assertFalse(ImportScripts::codeable($scripts[1]), 'Not only scripts: it cannot wait for consent.');

        self::assertNull(ImportScripts::decide($this->app, 0, true, true));
        $snippets = $this->app->consent()->snippets();
        self::assertSame([['Hotjar', 'statistics']], array_map(static fn (array $s): array => [$s['name'], $s['category']], $snippets));
        self::assertSame($hotjar, $snippets[0]['code']);
        self::assertSame('added', Importer::state($this->app)['scripts'][0]['done'] ?? null);
    }

    public function testAPartThatWasADraftWithWidgetsLumosLacksIsNoNews(): void
    {
        $noted = static fn (array $state): array => array_column(array_filter(
            $state['problems'],
            static fn (array $problem): bool => $problem['kind'] === 'part' && $problem['id'] === 50,
        ), 'reason');
        self::assertSame(['Some of its widgets are not converted yet, so it waits as a draft.'], $noted($this->import()));

        Importer::clear($this->app);
        $state = $this->import([], [], false, static function (array $site): array {
            $site['entries:elementor_library']['items'][1]['status'] = 'draft';

            return $site;
        });
        self::assertSame([], $noted($state), 'A draft there, a draft here: nothing to say.');
    }

    public function testKnownTrackersAreRecognisedByTheirIds(): void
    {
        $id = static fn (string $code): array => ImportScripts::recognise($code);

        $gtm = "<script>(function(w,d,s,l,i){j.src='https://www.googletagmanager.com/gtm.js?id=GTM-ABC1234'})</script>";
        self::assertSame([['tool' => 'gtm', 'id' => 'GTM-ABC1234']], $id($gtm));
        $clarity = '<script>(function(c,l,a,r,i,t,y){})(window, document, "clarity", "script", "abcde12345");</script>';
        self::assertSame([['tool' => 'clarity', 'id' => 'abcde12345']], $id($clarity));
        self::assertSame([['tool' => 'linkedin', 'id' => '123456']], $id('<script>_linkedin_partner_id = "123456";</script>'));
        self::assertSame([], $id('<script>console.log("G-NOTATRACKER")</script>'));

        $matomo = '<script>var _paq = window._paq = window._paq || []; (function() { var u="//stats.example.com/";'
            . ' _paq.push([\'setTrackerUrl\', u+\'matomo.php\']); _paq.push([\'setSiteId\', \'3\']); })();</script>';
        self::assertSame([['tool' => 'matomo', 'id' => 'https://stats.example.com/ 3']], $id($matomo));
    }

    public function testAnOldMatomoIsAddedWithItsAddressAndSite(): void
    {
        $code = '<script>var u="https://stats.example.com/"; _paq.push(["setSiteId", "3"]);</script>';
        $script = ImportScripts::script('head', '', $code) ?? self::fail('No script.');
        $this->app->settings()->set(Importer::STATE, ['scripts' => [$script]]);

        self::assertNull(ImportScripts::decide($this->app, 0, true));
        $tools = $this->app->consent()->tools();
        self::assertSame(['https://stats.example.com/', '3'], [$tools['matomo_url'], $tools['matomo_site']]);
    }

    public function testTheReportShowsAMatomoByItsHostAndSite(): void
    {
        $state = $this->import();
        $code = '<script>var u="https://stats.example.com/"; _paq.push(["setSiteId", "3"]);</script>';
        $state['scripts'] = [ImportScripts::script('head', '', $code) ?? self::fail('No script.')];
        $this->app->settings()->set(Importer::STATE, $state);
        $role = (int) (new Roles(self::$db))->idOf('owner');
        $owner = $this->app->users()->create('boss@example.com', 'Boss', $role, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($owner) ?? self::fail(), 'password');

        $screen = $this->app->handle(new Request('GET', '/admin/import', ''))->body;
        self::assertStringContainsString('Matomo stats.example.com · 3</span>', $screen);
    }

    public function testAnExporterWithoutScriptsListsNone(): void
    {
        $state = $this->import([], [], false, static function (array $site): array {
            unset($site['manifest']['options'], $site['entries:wpcode']);
            unset($site['manifest']['counts']['wpcode']);

            return $site;
        });

        self::assertNotNull($state['finished_at']);
        self::assertArrayNotHasKey('scripts', $state);
    }

    public function testFormSubmissionsComeInWithTheirDatesAndAreNotDuplicated(): void
    {
        $state = $this->import();
        $calendar = $this->app->entries()->findByPath('pl', '/kalendarz') ?? self::fail('No calendar.');
        $list = $this->app->forms()->listing(1)['items'];

        self::assertSame(['created' => 2, 'updated' => 0, 'skipped' => 0], $state['counts']['submission']);
        self::assertCount(2, $list, 'The one in the bin stays behind.');
        [$loose, $matched] = $list;
        self::assertSame(
            [$calendar->id, 'Zapisy', $calendar->title, '2025-04-05 06:07:08'],
            [$matched['content_id'], $matched['form'], $matched['page'], $matched['created_at']],
        );
        self::assertSame(
            [
                ['label' => 'Imię', 'value' => 'Ola'],
                ['label' => 'E-mail', 'value' => 'ola@example.com'],
                ['label' => 'Dzień', 'value' => 'Niedziela'],
            ],
            $matched['data'],
        );
        self::assertSame([null, 'Newsletter', '/gdzies/'], [$loose['content_id'], $loose['form'], $loose['page']]);
        self::assertSame([['label' => 'email', 'value' => 'ktos@example.com']], $loose['data']);
        $kept = self::$db->value("SELECT COUNT(*) FROM import_map WHERE kind = 'submission' AND data LIKE '%ola@%'");
        self::assertSame(0, (int) $kept, 'Their answers are not kept in the map.');

        Importer::clear($this->app);
        $again = $this->import();
        self::assertSame(['created' => 0, 'updated' => 2, 'skipped' => 0], $again['counts']['submission']);
        self::assertCount(2, $this->app->forms()->listing(1)['items']);
    }

    public function testAnExporterWithoutSubmissionsIsNotedAndTheImportGoesOn(): void
    {
        $state = $this->import([], [], false, static function (array $site): array {
            unset($site['submissions']);

            return $site;
        });

        self::assertNotNull($state['finished_at']);
        self::assertArrayNotHasKey('submission', $state['counts']);
        $noted = array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'submission');
        self::assertSame([ImportSubmissions::NO_SUBMISSIONS], array_column($noted, 'reason'));
        self::assertSame([], $this->app->forms()->listing(1)['items']);
    }

    public function testAnExporterWithoutUsersIsNotedAndTheImportGoesOn(): void
    {
        $state = $this->import();

        self::assertNotNull($state['finished_at']);
        self::assertArrayNotHasKey('user', $state['counts']);
        $noted = array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'user');
        self::assertSame([ImportUsers::NO_USERS], array_column($noted, 'reason'));
    }

    public function testThePeopleChosenComeInWithTheirPasswordsAndWriteTheirPosts(): void
    {
        $users = $this->app->users();
        $roles = new Roles(self::$db);
        // Here already, under another case: linked, and nothing of it changes.
        $known = $users->create('redaktor@example.com', 'Redaktor tutaj', (int) $roles->idOf('author'), 'correct horse battery staple');
        $knownHash = $users->find($known)?->passwordHash;
        $people = static function (array $site): array {
            $site['manifest']['users'] = 5;
            $site['users'] = ['pages' => [[
                ['id' => 1, 'login' => 'ania', 'email' => 'ania@example.com', 'name' => 'Ania Nowak', 'roles' => ['administrator'],
                    'posts' => 1, 'avatar' => 30, 'description' => "Pisze <b>o kawie</b>.\r\nCodziennie.", 'locale' => 'pl_PL',
                    'password' => LegacyHashTest::WORDPRESS],
                ['id' => 2, 'login' => 'red', 'email' => 'Redaktor@Example.com', 'name' => 'Redaktor', 'roles' => ['editor'],
                    'password' => LegacyHashTest::PHPASS],
            ], [
                ['id' => 3, 'login' => 'czytelnik', 'email' => 'czytelnik@example.com', 'name' => '', 'first_name' => 'Jan',
                    'last_name' => 'Czytelnik', 'roles' => ['subscriber'], 'password' => LegacyHashTest::PHPASS],
                ['id' => 4, 'login' => 'gosc', 'email' => 'gosc@example.com', 'name' => 'Gość', 'roles' => ['customer'],
                    'password' => null],
                ['id' => 5, 'login' => 'autor', 'email' => 'autor@example.com', 'name' => 'Autor', 'roles' => ['contributor'],
                    'password' => null],
            ]]];
            $site['entries:post']['items'][0]['author_id'] = 1;

            return $site;
        };
        $rosters = [];
        $chosen = static function (array $roster) use (&$rosters): array {
            $rosters[] = $roster;

            // Gość stays behind; Autor becomes an editor.
            return [1 => 'admin', 2 => 'editor', 3 => 'member', 5 => 'editor'];
        };

        $before = $this->snapshot();
        $dry = $this->import([], [], true, $people);
        self::assertSame($before, $this->snapshot(), 'A dry run writes nothing.');
        self::assertSame(['created' => 4, 'updated' => 1, 'skipped' => 0], $dry['counts']['user'], 'Everyone, as the list starts.');
        Importer::clear($this->app);

        $state = $this->import([], [], false, $people, null, $chosen);
        self::assertSame(['admin', 'editor', 'member', 'member', 'author'], array_column($rosters[0], 'pick'), 'The roles they become.');
        self::assertSame([false, true, false, false, false], array_column($rosters[0], 'here'), 'Who is here already.');
        self::assertArrayNotHasKey('password', $rosters[0][0], 'The list keeps no hash.');
        self::assertSame(['created' => 3, 'updated' => 1, 'skipped' => 0], $state['counts']['user']);
        self::assertStringNotContainsString('$P$', (string) json_encode($state), 'The state keeps no hash.');
        self::assertStringNotContainsString('$P$', (string) self::$db->value('SELECT GROUP_CONCAT(data) FROM import_map'));

        $ania = $users->findByEmail('ania@example.com') ?? self::fail('Ania came in.');
        self::assertSame(['admin', null, true, 'pl'], [$ania->roleSlug, $ania->passwordHash, $ania->welcome, $ania->locale]);
        self::assertTrue($ania->entraClaim);
        self::assertSame(LegacyHashTest::WORDPRESS, $users->legacyHash($ania));
        self::assertSame("Pisze o kawie.\nCodziennie.", $ania->bio);
        self::assertNotNull($ania->pictureId);
        self::assertNotNull($this->app->media()->image((int) $ania->pictureId), 'Her picture, the logo that came in.');
        $redaktor = $users->find($known) ?? self::fail();
        self::assertSame(['author', $knownHash, false], [$redaktor->roleSlug, $redaktor->passwordHash, $redaktor->welcome]);
        self::assertNull(self::$db->value('SELECT legacy_hash FROM users WHERE id = ?', [$known]));
        self::assertSame('editor', $users->findByEmail('autor@example.com')?->roleSlug);
        self::assertNull($users->findByEmail('gosc@example.com'));
        self::assertNull($this->app->members()->byEmail('gosc@example.com'));
        $member = $this->app->members()->byEmail('czytelnik@example.com') ?? self::fail('Jan came in as a member.');
        self::assertSame(['Jan Czytelnik', true, ''], [$member['name'], $member['welcome'], $member['password_hash']]);
        self::assertNotNull($member['confirmed_at']);
        self::assertNull($users->findByEmail('czytelnik@example.com'));

        $post = $this->app->entries()->findByPath('pl', '/witaj') ?? self::fail();
        self::assertSame([$ania->id, ''], [$post->authorId, $post->authorName], 'Her post is hers.');

        // Again: nobody twice.
        Importer::clear($this->app);
        $again = $this->import([], [], false, $people, null, $chosen);
        self::assertSame(['created' => 0, 'updated' => 4, 'skipped' => 0], $again['counts']['user']);
        self::assertSame(3, (int) self::$db->value('SELECT COUNT(*) FROM users'));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM members'));
    }

    public function testAStepEndsWhenItsTimeIsSpentAndTheNextOneGoesOn(): void
    {
        // Each reading of the clock is 100 s later: a step takes one file, entry or font, then stops.
        $now = 0;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            $reads++;

            return $now += 100;
        };
        $state = $this->import([], [], false, null, $clock);

        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 1], $state['counts']['media']);
        self::assertSame(3, (int) self::$db->value('SELECT COUNT(*) FROM media'), 'Logo, video poster, pasted image: once each.');
        // The links and fonts steps went on in the same way, to the end.
        $about = $this->app->entries()->findByPath('pl', '/o-nas') ?? self::fail('No page.');
        self::assertSame('/witaj', $about->body['sections'][0]['children'][0]['children'][3]['content']['url']);
        self::assertSame(['created' => 1, 'updated' => 0, 'skipped' => 2], $state['counts']['font']);
        self::assertSame(['Montserrat'], array_column($this->app->fonts()->all(), 'family'));
        self::assertGreaterThan(10, $reads, 'Many short steps.');
    }

    public function testASiteOnGeneratePressKeepsTheThemesLookUnderTheKitsAndItsNameBesideTheLogo(): void
    {
        $this->import(change: static function (array $site): array {
            $site['manifest']['options']['theme']['generate_settings'] = [
                'font_body' => 'Merriweather', 'background_color' => 'var(--base-2)', 'hide_title' => '', 'hide_tagline' => '1',
                'nav_search' => 'enable',
            ];

            return $site;
        });

        $style = $this->app->settings()->get(SiteStyle::SETTING);
        self::assertSame('var(--l-c-primary)', $style['desktop']['body.color'] ?? null, 'The kit\'s Theme Style wins.');
        self::assertSame('"Lato"', $style['desktop']['body.font-family'] ?? null);
        $theme = [$style['desktop']['body.background-color'] ?? null, $style['desktop']['h2.font-size'] ?? null];
        self::assertSame(['#f7f8f9', '35px'], $theme, 'The theme\'s, where the kit sets nothing.');
        self::assertTrue($this->app->settings()->bool('site.header_name'));
        self::assertTrue($this->app->settings()->bool('site.header_search'));
        self::assertSame('', $this->app->settings()->string('site.tagline'), 'The theme hid it.');
    }

    public function testItTakesTheSitesNameTaglineIconAndTimeZone(): void
    {
        $settings = $this->app->settings();
        $own = static fn (): array => [
            $settings->string('site.name'), $settings->int('site.favicon'), $settings->string('site.timezone'),
            $settings->string('site.tagline'),
        ];
        $settings->set('site.name', 'Proinwest trial');
        $dry = $this->import([], [], true);
        self::assertSame(['Proinwest trial', 0, '', ''], $own());
        Importer::clear($this->app);

        $state = $this->import();
        $icon = (int) self::$db->value("SELECT target_id FROM import_map WHERE kind = 'media' AND source_id = 30");
        self::assertSame(['Stara strona', $icon, 'Europe/Warsaw', 'Established 2021'], $own());
        self::assertSame($state['counts']['setting'], $dry['counts']['setting'], 'The dry run counts the same.');
        self::assertSame(5, $state['counts']['setting']['updated']);

        Importer::clear($this->app);
        $settings->set('site.tagline', '');
        $this->import(change: static function (array $site): array {
            $site['manifest']['site']['description'] = 'Kolejna witryna oparta na WordPressie';

            return $site;
        });
        self::assertSame('', $settings->string('site.tagline'), 'WordPress\'s own tagline for a new site stays behind.');
    }

    public function testCommentsAreTurnedOnWhenTheOldSiteTookThem(): void
    {
        $settings = $this->app->settings();
        $open = static function (array $site): array {
            $site['manifest']['site']['comments'] = ['open' => true, 'registered' => true];
            $site['entries:post']['items'][0]['comments'] = false;

            return $site;
        };
        $this->import([], [], true, $open);
        self::assertFalse($settings->bool('comments.enabled'), 'A dry run writes nothing.');
        Importer::clear($this->app);

        $this->import([], [], false, $open);
        self::assertTrue($settings->bool('comments.enabled'));
        self::assertSame('signed-in', $settings->string('comments.who'), 'Only registered users commented there.');
        $post = $this->app->entries()->findByPath('pl', '/witaj') ?? self::fail('No post.');
        self::assertFalse($post->comments, 'The post had its comments closed.');
    }

    public function testCommentsStayOffWhenTheOldSiteDidNotTakeThem(): void
    {
        $this->import([], [], false, static function (array $site): array {
            $site['manifest']['site']['comments'] = ['open' => false, 'registered' => false];

            return $site;
        });
        self::assertFalse($this->app->settings()->bool('comments.enabled'));
    }

    public function testATimeZoneAsAnOffsetIsLeftAloneWithANote(): void
    {
        $settings = $this->app->settings();
        $settings->set('site.timezone', 'Europe/Berlin');
        $offset = static function (array $site): array {
            $site['manifest']['site']['timezone'] = '+02:00';

            return $site;
        };
        $state = $this->import([], [], false, $offset);

        self::assertSame('Europe/Berlin', $settings->string('site.timezone'));
        $notes = array_filter($state['problems'], static fn (array $problem): bool => $problem['kind'] === 'setting');
        self::assertSame(['+02:00'], array_column($notes, 'title'));
    }

    public function testAKitThatDoesNotComeInStopsTheImportBeforeAnyContent(): void
    {
        $noEntry = static function (array $site): array {
            $site['manifest']['kit'] = 99;

            return $site;
        };
        foreach ([true, false] as $dry) {
            $before = $this->snapshot();
            try {
                $this->import([], [], $dry, $noEntry);
                self::fail('The import went on without the kit.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('Update Lumos Exporter on the site to 1.1.1 or later.', $exception->first());
            }
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM content'), 'No page came in.');
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM terms'));
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM media'));
            self::assertSame($before[1], $this->snapshot()[1], 'No file came in.');
            Importer::clear($this->app);
        }

        $noType = static function (array $site): array {
            unset($site['manifest']['counts']['elementor_library']);

            return $site;
        };
        try {
            $this->import([], [], false, $noType);
            self::fail('The import started without the kit.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('could not be read', $exception->first());
        }
        self::assertNull(Importer::state($this->app), 'Nothing is left open.');
    }

    public function testASiteWithoutElementorImportsWithoutAKit(): void
    {
        $plain = static function (array $site): array {
            $site['manifest']['kit'] = 0;
            unset($site['manifest']['counts']['elementor_library']);

            return $site;
        };
        $state = $this->import([], [], false, $plain);

        self::assertNotNull($state['finished_at']);
        self::assertNotNull($this->app->entries()->findByPath('pl', '/o-nas'));
        self::assertSame([], $this->app->palette()->all());
    }

    /**
     * Every table's rows but the import's own state and token, and the files in uploads.
     *
     * @return array{array<string, string>, list<string>}
     */
    private function snapshot(): array
    {
        $tables = [];
        foreach (self::$db->all('SHOW TABLES') as $row) {
            $table = (string) array_values($row)[0];
            $where = $table === 'settings' ? " WHERE name NOT LIKE 'import.%'" : '';
            $tables[$table] = md5(serialize(self::$db->all('SELECT * FROM ' . $table . $where)));
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/uploads', \FilesystemIterator::SKIP_DOTS));

        return [$tables, array_map(strval(...), iterator_to_array($files, false))];
    }

    /**
     * Runs an import from the site below to the end.
     *
     * @param array<string, string> $renamed titles changed on the old site since
     * @param list<array<string, mixed>> $pages more pages on the old site
     * @param \Closure|null $change changes the old site's routes before the import reads them
     * @param \Closure|null $clock the importer's clock, in seconds
     * @param \Closure|null $choose who of the old site's people comes over, from the list the admin sees; else everyone
     * @return array<string, mixed> the finished state
     */
    private function import(
        array $renamed = [],
        array $pages = [],
        bool $dry = false,
        ?\Closure $change = null,
        ?\Closure $clock = null,
        ?\Closure $choose = null,
    ): array {
        $site = self::site($renamed);
        if ($change !== null) {
            $site = $change($site);
        }
        $site['entries:page']['items'] = [...$site['entries:page']['items'], ...$pages];
        $client = new class ($site, base64_decode(self::PNG)) extends Client {
            /** @param array<string, mixed> $site */
            public function __construct(private readonly array $site, private readonly string $png)
            {
                parent::__construct('https://old.example.com/', 'token');
            }

            public function get(string $route, array $query = []): array
            {
                $key = implode(':', [$route, ...array_values(array_intersect_key($query, ['type' => 1, 'taxonomy' => 1]))]);
                $answer = $this->site[$key] ?? (in_array($route, ['comments', 'users', 'submissions'], true)
                    ? throw new \Dotify\Lumos\Exceptions\ValidationException(['route' => 'No such route.'])
                    : throw new \LogicException('Not on the site: ' . $key));
                if (isset($answer['pages'])) {
                    // A list that comes in pages, as a long one does.
                    $page = (int) ($query['page'] ?? 1);
                    $answer = ['items' => $answer['pages'][$page - 1] ?? [], 'more' => $page < count($answer['pages'])];
                }

                return ['v' => 1] + (isset($answer['items']) ? $answer + ['more' => false] : $answer);
            }

            public function check(string $url): void
            {
            }

            public function download(string $url, string $path, int $maxBytes): void
            {
                file_put_contents($path, match (true) {
                    str_ends_with($url, '.png') => $this->png,
                    $url === 'https://i.ytimg.com/vi/O4n1idqdHyY/hqdefault.jpg' => (string) base64_decode(ImportTest::JPEG),
                    str_starts_with($url, 'https://images.example.org/') => $this->png,
                    default => 'MZ not an image',
                });
            }
        };
        $importer = new Importer($this->app, $client, null, $clock);
        $state = $importer->start('https://old.example.com/', $dry);
        if (isset($state['roster'])) {
            $picks = array_column($state['roster'], 'pick', 'id');
            Importer::choose($this->app, $choose === null ? $picks : $choose($state['roster']), true);
        }
        for ($steps = 0; $state['finished_at'] === null; $steps++) {
            self::assertLessThan(50, $steps, 'The import never finished.');
            $state = $importer->step();
        }

        return $state;
    }

    /**
     * The old site, route by route.
     *
     * @param array<string, string> $renamed
     * @return array<string, mixed>
     */
    private static function site(array $renamed): array
    {
        $old = 'https://old.example.com';
        // Elementor's dynamic link to the post.
        $toPost = self::tag('internal-url', ['type' => 'post', 'post_id' => '20']);

        return [
            'manifest' => [
                'site' => ['name' => 'Stara strona', 'front' => ['shows' => 'page', 'page' => 10, 'posts' => 0], 'logo' => 30,
                    'icon' => 30, 'timezone' => 'Europe/Warsaw', 'description' => 'Established 2021',
                ],
                // Its events, of a post type of its own, and a plugin's type, left out: the exporter is never asked for it.
                'counts' => [
                    'page' => 4, 'post' => 1, 'elementor_library' => 7, 'wydarzenie' => 2, 'acf-field-group' => 2, 'cost-calc' => 2,
                    'cost-calc-templates' => 3, 'wpcode' => 3,
                ],
                'media' => 2,
                'kit' => 49,
                // Insert Headers and Footers: code the old site adds to every page.
                'options' => ['scripts' => [
                    'head' => '<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABC123XYZ"></script>'
                        . "\n<script>gtag('config', 'G-ABC123XYZ');</script>",
                    'body' => '  ',
                    'foot' => "<script>fbq('init', '1234567890');</script>",
                ]],
            ],
            'entries:elementor_library' => ['items' => [
                ['id' => 49, 'status' => 'publish', 'title' => 'Kit', 'elementor' => [
                    'mode' => 'builder', 'type' => 'kit', 'data' => [], 'settings' => [
                        'system_colors' => [['_id' => 'primary', 'title' => 'Główny', 'color' => '#B4610E']],
                        // Its Theme Style: one value Lumos cannot draw, and a font no page uses.
                        '__globals__' => ['body_color' => 'globals/colors?id=primary'],
                        'body_typography_typography' => 'custom', 'body_typography_font_family' => 'Lato', 'h1_color' => 'red;}',
                        'container_width' => ['unit' => 'px', 'size' => 1200],
                    ]],
                ],
                [
                    'id' => 50, 'status' => 'publish', 'title' => 'Nagłówek',
                    'elementor' => [
                        'mode' => 'builder', 'type' => 'header',
                        'conditions' => ['include/general', 'exclude/singular/page/11'],
                        'data' => [
                        ['id' => 'hd', 'elType' => 'section', 'settings' => [], 'elements' => [
                            ['id' => 'hc', 'elType' => 'column', 'settings' => [], 'elements' => [
                            ['id' => 'hh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [
                                'title' => 'Stara strona', 'typography_typography' => 'custom',
                                'typography_font_family' => 'Nie Ma Takiego',
                            ]],
                            ['id' => 'hn', 'elType' => 'widget', 'widgetType' => 'nav-menu', 'settings' => ['menu' => 'glowne']],
                            ['id' => 'hw', 'elType' => 'widget', 'widgetType' => 'wp-widget-calendar', 'settings' => []],
                            ]]]],
                        ],
                    ],
                ],
                [
                    'id' => 51, 'status' => 'publish', 'title' => 'Wpis',
                    'elementor' => [
                        'mode' => 'builder', 'type' => 'single-post', 'conditions' => ['include/singular/in_category/5'],
                        'data' => [
                        ['id' => 'sd', 'elType' => 'section', 'settings' => [], 'elements' => [
                            ['id' => 'sc', 'elType' => 'column', 'settings' => [], 'elements' => [
                            ['id' => 'st', 'elType' => 'widget', 'widgetType' => 'theme-post-title', 'settings' => []],
                            ['id' => 'sb', 'elType' => 'widget', 'widgetType' => 'theme-post-content', 'settings' => []],
                            ]]]],
                        ],
                    ],
                ],
                // Opens on load, and on leaving, which Lumos leaves to its link.
                self::popup(52, ['include/general'], [
                    'triggers' => ['page_load' => 'yes', 'page_load_delay' => 3, 'exit_intent' => 'yes'],
                    'timing' => ['times' => 'yes', 'times_times' => 1000],
                ]),
                // No conditions and no triggers: only the button opens it.
                self::popup(53, [], null),
                [
                    'id' => 54, 'status' => 'publish', 'title' => '404',
                    'elementor' => ['mode' => 'builder', 'type' => 'error-404', 'data' => [
                        ['id' => 'nf', 'elType' => 'section', 'settings' => [], 'elements' => [
                            ['id' => 'nc', 'elType' => 'column', 'settings' => [], 'elements' => [
                                ['id' => 'nh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Nie ma tu nic']],
                            ]],
                        ]],
                    ]],
                ],
                // A draft one is left out.
                [
                    'id' => 55, 'status' => 'draft', 'title' => '404 stary',
                    'elementor' => ['mode' => 'builder', 'type' => 'error-404', 'data' => []],
                ],
            ]],
            'terms:category' => ['items' => [
                ['id' => 5, 'name' => 'Aktualności', 'slug' => 'aktualnosci', 'language' => null, 'parent' => 7],
                ['id' => 7, 'name' => 'Wszystko', 'slug' => 'wszystko', 'language' => null, 'parent' => 0],
            ]],
            'terms:post_tag' => ['items' => [['id' => 6, 'name' => 'kawa', 'slug' => 'kawa', 'language' => null]]],
            'media' => ['items' => [
                ['id' => 30, 'address' => $old . '/wp-content/uploads/2025/03/logo.png', 'alt' => 'Logo', 'title' => 'Logo'],
                ['id' => 31, 'address' => $old . '/wp-content/uploads/2025/03/program.exe', 'alt' => '', 'title' => 'Program'],
            ]],
            'entries:page' => ['items' => [
                [
                    'id' => 10, 'status' => 'publish', 'slug' => 'o-nas', 'parent' => 0, 'title' => 'O nas', 'image' => 30,
                    'date' => '2024-02-01 09:00:00',
                    'fields' => ['podtytul' => 'Kim jesteśmy', '_edit_last' => '1'],
                    'seo' => [
                        '_yoast_wpseo_title' => '%%title%% %%sep%% %%sitename%%', '_yoast_wpseo_metadesc' => 'Poznaj nasz zespół.',
                        '_yoast_wpseo_focuskw' => 'zespół', '_yoast_wpseo_opengraph-image-id' => '30',
                    ],
                    'address' => $old . '/o-nas/', 'language' => ['code' => 'pl', 'translations' => ['pl' => 10, 'en' => 13]],
                    'content' => '<h2>Kim jesteśmy</h2><p>Poznaj <a href="' . $old . '/o-nas/zespol/">zespół</a>.</p>'
                        . '<p><img src="' . $old . '/wp-content/uploads/2025/03/logo.png" alt="Logo"></p>',
                    'elementor' => ['mode' => 'builder', 'data' => [['id' => 's1', 'elType' => 'section', 'settings' => [], 'elements' => [
                        ['id' => 'c1', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [
                            ['id' => 'h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [
                                'title' => 'Kim jesteśmy', 'typography_typography' => 'custom', 'typography_font_family' => 'Montserrat',
                                '__globals__' => ['title_color' => 'globals/colors?id=primary'],
                            ]],
                            ['id' => 't1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [
                                'editor' => '<p>Poznaj <a href="' . $old . '/o-nas/zespol/">zespół</a>.</p>',
                            ]],
                            ['id' => 'x1', 'elType' => 'widget', 'widgetType' => 'eael-adv-accordion', 'settings' => []],
                            ['id' => 'b1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                                'text' => 'Czytaj', '__dynamic__' => ['link' => $toPost],
                            ]],
                            ['id' => 'v1', 'elType' => 'widget', 'widgetType' => 'video', 'settings' => [
                                'youtube_url' => 'https://youtu.be/O4n1idqdHyY',
                            ]],
                            ['id' => 'b2', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                                'text' => 'Zaloguj', '__dynamic__' => ['link' => self::tag('popup', ['popup' => '53'])],
                            ]],
                        ]],
                    ]]]],
                ],
                // Its calendar: Elementor's list of the events.
                [
                    'id' => 12, 'status' => 'publish', 'slug' => 'kalendarz', 'parent' => 0, 'title' => 'Kalendarz',
                    'address' => $old . '/kalendarz/', 'content' => '',
                    'elementor' => ['mode' => 'builder', 'data' => [['id' => 'k1', 'elType' => 'section', 'settings' => [], 'elements' => [
                        ['id' => 'k2', 'elType' => 'column', 'settings' => [], 'elements' => [
                            ['id' => 'k3', 'elType' => 'widget', 'widgetType' => 'posts', 'settings' => [
                                'posts_post_type' => 'wydarzenie',
                            ]],
                            // Elementor Pro's form, with a field Lumos leaves behind.
                            ['id' => 'k4', 'elType' => 'widget', 'widgetType' => 'form', 'settings' => [
                                'form_name' => 'Zapisy', 'button_text' => 'Zapisz mnie', 'success_message' => 'Do zobaczenia!',
                                'email_to' => 'zapisy@example.com, nie-adres', 'email_subject' => 'Nowy zapis',
                                'form_fields' => [
                                    [
                                        'custom_id' => 'name', 'field_type' => 'text', 'field_label' => 'Imię', 'required' => 'true',
                                        'width' => '50',
                                    ],
                                    [
                                        'custom_id' => 'email', 'field_type' => 'email', 'field_label' => 'E-mail', 'required' => 'true',
                                        'width' => '50',
                                    ],
                                    [
                                        'custom_id' => 'dzien', 'field_type' => 'select', 'field_label' => 'Dzień',
                                        'field_options' => "Piątek lub sobota|sat\nNiedziela|sun",
                                    ],
                                    ['custom_id' => 'plik', 'field_type' => 'upload', 'field_label' => 'Plik'],
                                ],
                            ]],
                            // Essential Addons' search, as starawiara.org's library has it.
                            ['id' => 'k5', 'elType' => 'widget', 'widgetType' => 'eael-advanced-search', 'settings' => [
                                'eael_adv_search_post_list' => ['post'], 'search_field_placeholder_text' => 'Co chcesz znaleźć?',
                                'search_field_button_text' => 'Szukaj', 'search_button_text_color' => '#FFFFFF',
                                'search_field_padding_radius' => [
                                    'unit' => 'px', 'top' => '5', 'right' => '5', 'bottom' => '5', 'left' => '5',
                                ],
                            ]],
                            // Stylemix's cost calculator, as dotify.biz's price list places it.
                            [
                                'id' => 'k6', 'elType' => 'widget', 'widgetType' => 'shortcode',
                                'settings' => ['shortcode' => '[stm-calc id="870"]'],
                            ],
                        ]],
                    ]]]],
                ],
                // Its English version, in Polylang, with Polylang's switcher.
                [
                    'id' => 13, 'status' => 'publish', 'slug' => 'about-us', 'parent' => 0, 'title' => 'About us',
                    'address' => $old . '/en/about-us/', 'content' => '',
                    'language' => ['code' => 'en', 'translations' => ['pl' => 10, 'en' => 13]],
                    'elementor' => ['mode' => 'builder', 'data' => [['id' => 'e1', 'elType' => 'section', 'settings' => [], 'elements' => [
                        ['id' => 'e2', 'elType' => 'column', 'settings' => [], 'elements' => [
                            ['id' => 'e3', 'elType' => 'widget', 'widgetType' => 'polylang-language-switcher', 'settings' => []],
                        ]],
                    ]]]],
                ],
                // A draft below its parent.
                [
                    'id' => 11, 'status' => 'draft', 'slug' => 'zespol', 'parent' => 10, 'title' => 'Zespół',
                    'address' => $old . '/o-nas/zespol/',
                    'content' => '<p><img src="' . $old . '/wp-content/uploads/2025/03/logo-300x120.png" alt="Logo" class="wp-image-99">'
                        . '<img src="' . $old . '/wp-content/uploads/2025/03/gone.gif">'
                        // Through Jetpack's image CDN, with no wp-image class.
                        . '<img src="https://i2.wp.com/old.example.com/wp-content/uploads/2025/03/logo-150x60.png?ssl=1" alt="Przez CDN">'
                        // Pasted from another site, and an image without a file.
                        . '<img src="https://images.example.org/pasted/Kw9xT?w=336" alt="Wklejony"><img alt=""></p>'
                        // A file beside a page is not the page; a page with a fragment is.
                        . '<p><a href="' . $old . '/o-nas/cennik.pdf">Cennik</a> <a href="' . $old . '/o-nas/#kontakt">Kontakt</a></p>',
                ],
            ]],
            // dotify.biz's, cut down, and one of the plugin's demos, a draft.
            'entries:cost-calc' => ['items' => [
                ['id' => 870, 'status' => 'publish', 'title' => 'Koszt usług', 'fields' => [
                    'stm-fields' => [['type' => 'page-break', 'groupElements' => [['type' => 'section', 'fields' => [
                        ['type' => 'Checkbox', 'alias' => 'checkbox_field_id_0', 'label' => 'Usługi podstawowe', 'options' => [
                            ['optionText' => 'Wsparcie sieci', 'optionValue' => '390', 'optionHint' => 'Urządzenia sieciowe.'],
                            ['optionText' => 'Wsparcie stanowisk', 'optionValue' => '440', 'optionHint' => ''],
                        ]],
                        ['type' => 'Radio Button', 'alias' => 'radio_field_id_2', 'label' => 'Rozmiar firmy', 'options' => [
                            ['optionText' => '1-20', 'optionValue' => '1'], ['optionText' => '21-50', 'optionValue' => '2'],
                        ]],
                        [
                            'type' => 'Html', 'alias' => 'html_field_id_4',
                            'htmlContent' => '<p>Większe firmy: <a href="mailto:hi@example.com">hi@example.com</a></p>',
                        ],
                        ['type' => 'Date Picker', 'alias' => 'datePicker_field_id_5', 'label' => 'Termin'],
                        ['type' => 'Total', 'alias' => 'total_field_id_1', 'label' => 'Całkowita wartość'],
                    ]]]]],
                    'stm-formula' => [[
                        'alias' => 'total_field_id_1', 'label' => 'Całkowita wartość',
                        'formula' => ' (  checkbox_field_id_0  )  *  radio_field_id_2 ',
                    ]],
                ]],
                ['id' => 1392, 'status' => 'draft', 'title' => 'Barber Shop Booking', 'fields' => []],
            ]],
            'entries:wydarzenie' => ['items' => [[
                'id' => 60, 'status' => 'publish', 'slug' => 'zlot', 'title' => 'Zlot', 'date' => '2026-05-01 12:00:00',
                'address' => $old . '/wydarzenie/zlot/', 'content' => 'Zapraszamy.',
                'fields' => [
                    'data_wydarzenia' => '20260621', 'Miejsce' => 'Kraków', 'galeria' => [1, 2],
                    'link_do_wydarzenia' => 'https://fb.me/e/abc', 'ppma_authors_name' => 'Anna', 'ppma_disable_author_box' => '0',
                    'miejsc' => '40',
                ],
            ], [
                'id' => 61, 'status' => 'publish', 'slug' => 'zlot-2', 'title' => 'Zlot 2', 'date' => '2026-05-02 12:00:00',
                'address' => $old . '/wydarzenie/zlot-2/', 'content' => 'Znowu.',
                'fields' => ['miejsc' => 'brak'],
            ]]],
            'entries:post' => ['items' => [[
                'id' => 20, 'status' => 'publish', 'slug' => 'witaj', 'title' => $renamed['Witaj'] ?? 'Witaj',
                'date' => '2025-03-01 10:00:00', 'author' => 'Anna Kowalska',
                'address' => $old . '/blog/witaj/', 'content' => "Pierwszy akapit.\n\nDrugi\nwiersz.",
                'seo' => [
                    'rank_math_title' => '%title% %page% %sep% Blog', 'rank_math_description' => 'Pierwszy wpis.',
                    'rank_math_focus_keyword' => 'witaj,start', 'rank_math_robots' => ['noindex', 'nofollow'],
                ],
                'terms' => ['category' => [5], 'post_tag' => [6]],
                'fields' => [
                    'rating-score' => '92', 'Podtytul' => 'Pierwszy wpis',
                    'event-hyperlink' => 'https://fb.me/e/1', '_x' => 'y', 'ppma_x' => 'z',
                ],
            ]]],
            // WPCode's snippets: an active tracker, a script that is not known, one in draft.
            'entries:wpcode' => ['items' => [
                ['id' => 80, 'status' => 'publish', 'title' => 'Hotjar',
                    'content' => '<script>h._hjSettings={hjid:3456789,hjsv:6};</script>'],
                ['id' => 81, 'status' => 'publish', 'title' => 'Chat', 'content' => '<script src="https://chat.example/w.js"></script>'],
                ['id' => 82, 'status' => 'draft', 'title' => 'Old', 'content' => '<script>old()</script>'],
            ]],
            // Approved ones, as the exporter gives them: the reply after its parent, one on a post that is not here.
            'comments' => ['items' => [
                ['id' => 1, 'post' => 20, 'parent' => 0, 'author' => 'Jan', 'url' => 'https://jan.example', 'date' => '2025-03-02 08:30:00',
                    'content' => "Świetny wpis!\r\nDzięki &amp; pozdrawiam"],
                ['id' => 2, 'post' => 20, 'parent' => 1, 'author' => 'Anna Kowalska', 'url' => '', 'date' => '2025-03-02 09:00:00',
                    'content' => '<p>Proszę <a href="https://x.example">bardzo</a>.</p><script>alert(1)</script>'],
                ['id' => 3, 'post' => 999, 'parent' => 0, 'author' => 'Ewa', 'url' => '', 'date' => '2025-03-03 08:00:00',
                    'content' => 'Gdzie?'],
            ]],

            // Elementor Pro's: one on the calendar's form, one on a form that did not come in, one in the bin.
            'submissions' => ['pages' => [[
                ['id' => 7, 'post' => 12, 'element' => 'k4', 'form' => 'Zapisy', 'page' => 'https://old.example.com/kalendarz/',
                    'user' => 0,
                    'status' => 'new', 'date' => '2025-04-05 06:07:08',
                    'values' => ['name' => 'Ola', 'email' => 'ola@example.com', 'dzien' => 'Niedziela']],
                ['id' => 8, 'post' => 999, 'element' => 'zz', 'form' => 'Newsletter', 'page' => 'https://old.example.com/gdzies/',
                    'user' => 3,
                    'status' => 'read', 'date' => '2025-04-06 10:00:00', 'values' => ['email' => 'ktos@example.com']],
            ], [
                ['id' => 9, 'post' => 12, 'element' => 'k4', 'form' => 'Zapisy', 'page' => '', 'user' => 0, 'status' => 'trash',
                    'date' => '2025-04-07 10:00:00', 'values' => ['name' => 'Spam']],
            ]]],
            // Redirection's, Rank Math's and Yoast Premium's, as the exporter gives them.
            'redirects' => ['pages' => [[
                [
                    'source' => 'redirection', 'from' => '/stary-blog/witaj/', 'match' => 'exact',
                    'to' => $old . '/blog/witaj/', 'code' => 301,
                ],
                ['source' => 'rank-math', 'from' => 'en/old-about', 'match' => 'exact', 'to' => $old . '/en/about-us/', 'code' => 302],
                ['source' => 'yoast', 'from' => 'kategoria/.*', 'match' => 'regex', 'to' => '/blog', 'code' => 301],
                ['source' => 'rank-math', 'from' => 'usuniete', 'match' => 'exact', 'to' => '', 'code' => 410],
            ], [
                [
                    'source' => 'redirection', 'from' => '/bardzo-stary/witaj', 'match' => 'exact',
                    'to' => $old . '/blog/witaj/', 'code' => 301,
                ],
            ]]],
            'menus' => [
                'locations' => [['location' => 'primary', 'name' => 'Main', 'menu' => 2]],
                'menus' => [['id' => 2, 'name' => 'Główne', 'slug' => 'glowne', 'items' => [
                    ['id' => 40, 'parent' => 0, 'order' => 1, 'title' => 'O nas', 'object' => 'page', 'object_id' => 10],
                    ['id' => 41, 'parent' => 40, 'order' => 2, 'title' => 'Blog', 'url' => 'https://blog.example.com'],
                    ['id' => 42, 'parent' => 0, 'order' => 3, 'title' => 'Kontakt', 'url' => $old . '/kontakt/'],
                ]]],
            ],
        ];
    }

    /**
     * Elementor's dynamic tag, as it stores one in a setting.
     *
     * @param array<string, string> $settings
     */
    private static function tag(string $name, array $settings): string
    {
        return '[elementor-tag id="x" name="' . $name . '" settings="' . rawurlencode((string) json_encode($settings)) . '"]';
    }

    /**
     * An Elementor popup template with a closing link.
     *
     * @param list<string> $conditions
     * @param array<string, mixed>|null $display its triggers and timing
     * @return array<string, mixed>
     */
    private static function popup(int $id, array $conditions, ?array $display): array
    {
        $close = self::tag('popup', ['action' => 'close', 'do_not_show_again' => 'yes']);

        return [
            'id' => $id, 'status' => 'publish', 'title' => 'Okno ' . $id,
            'elementor' => [
                'mode' => 'builder', 'type' => 'popup', 'conditions' => $conditions, 'popup' => $display,
                // 52 is a cookie bar: the full width at the bottom, without a backdrop or a close button.
                'settings' => $id === 52
                    ? ['width' => ['unit' => 'vw', 'size' => 100], 'vertical_position' => 'bottom', 'overlay' => '', 'close_button' => '']
                    : ['width' => ['unit' => 'px', 'size' => 800]],
                'data' => [['id' => 'p' . $id, 'elType' => 'section', 'settings' => [], 'elements' => [
                    ['id' => 'pc' . $id, 'elType' => 'column', 'settings' => [], 'elements' => [
                        ['id' => 'pb' . $id, 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                            'text' => 'Zamknij', '__dynamic__' => ['link' => $close],
                        ]],
                    ]],
                ]]],
            ],
        ];
    }
}
