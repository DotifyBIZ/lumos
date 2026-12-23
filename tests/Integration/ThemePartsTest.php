<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Headers and footers built in the editor: made in the admin, shown on the site where their conditions say. */
#[RunTestsInSeparateProcesses]
final class ThemePartsTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Dotify');
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testAHeaderShowsWhereItsConditionsSayInPlaceOfTheThemes(): void
    {
        $about = $this->page('O nas');
        $contact = $this->page('Kontakt');
        $this->signIn('admin');

        self::assertSame(302, $this->post('/admin/theme-parts', ['title' => 'Nagłówek główny', 'part' => 'header'])->status);
        $id = (int) self::$db->value("SELECT id FROM content WHERE type = 'template'");
        $header = $this->app->entries()->find($id) ?? self::fail('Not created.');
        self::assertSame(
            ['part' => 'header', 'conditions' => ['include/general'], 'settings' => ThemeParts::POPUP],
            $this->app->themeParts()->of($header->id),
        );
        self::assertStringContainsString('site-header', $this->get('/o-nas')->body, 'A draft shows nowhere.');

        $this->app->entries()->update($header, ['status' => Entries::PUBLISHED, 'body' => self::layout('Witaj w Dotify')]);
        self::assertSame(302, $this->post('/admin/theme-parts/' . $header->id, [
            'mode' => ['include', 'exclude', 'include'],
            'target' => ['general', 'singular/page/' . $contact->id, ''],
        ])->status);
        $saved = $this->app->themeParts()->of($header->id)['conditions'] ?? null;
        self::assertSame(['include/general', 'exclude/singular/page/' . $contact->id], $saved);

        $html = $this->get('/o-nas')->body;
        self::assertStringContainsString('Witaj w Dotify', $html);
        self::assertStringNotContainsString('site-header', $html, 'In place of the theme\'s header.');
        self::assertStringContainsString('site-footer', $html, 'The footer is still the theme\'s.');
        self::assertStringContainsString('site-header', $this->get('/kontakt')->body, 'Excluded: the theme\'s own.');

        $unknown = $this->post('/admin/theme-parts/' . $header->id, ['mode' => ['include'], 'target' => ['everything']]);
        self::assertSame(422, $unknown->status);
        // Where it shows, in words.
        self::assertStringContainsString('Cała witryna, nie: Strona: Kontakt', $this->get('/admin/theme-parts')->body);
    }

    public function testAPartLeavesThePagesColumnWidthsAlone(): void
    {
        $about = $this->page('O nas');
        $layout = self::layout('Kim jesteśmy');
        $layout['sections'][0]['children'][0]['style'] = ['desktop' => ['width' => '30%']];
        $this->app->entries()->update($about, ['body' => $layout]);
        $this->signIn('admin');
        $this->post('/admin/theme-parts', ['title' => 'Stopka', 'part' => 'footer']);
        $footer = $this->app->entries()->find((int) self::$db->value("SELECT id FROM content WHERE type = 'template'")) ?? self::fail();
        $this->app->entries()->update($footer, ['status' => Entries::PUBLISHED, 'body' => self::layout('Kontakt z nami')]);

        $html = $this->get('/o-nas')->body;
        self::assertStringContainsString('Kontakt z nami', $html);
        $base = '.l-column{position:relative';
        self::assertSame(1, substr_count($html, $base), 'The layout\'s CSS comes once, for the page and its footer.');
        self::assertLessThan(
            (int) strpos($html, '.l-n-c1{width:30%;flex:none}'),
            (int) strpos($html, $base),
            'Before the page\'s rules, which it would override.',
        );
    }

    public function testTheEditorEditsAPartOnAPageOfTheSite(): void
    {
        $this->page('O nas');
        $this->signIn('admin');
        $this->post('/admin/theme-parts', ['title' => 'Stopka', 'part' => 'footer']);
        $footer = $this->app->entries()->find((int) self::$db->value("SELECT id FROM content WHERE type = 'template'")) ?? self::fail();
        $this->app->entries()->update($footer, ['body' => self::layout('Kontakt z nami')]);

        $editor = $this->get('/admin/pages/' . $footer->id);
        self::assertSame(200, $editor->status, 'No post is needed to show it on.');
        $frame = $this->get('/o-nas', ['editor' => '1', 'template' => (string) $footer->id])->body;
        self::assertMatchesRegularExpression('#<div data-l-body>.*Kontakt z nami#s', $frame, 'The draft footer is what the editor marks.');
        self::assertSame(1, substr_count($frame, 'data-l-body'), 'The page under it is not marked.');
    }

    public function testAPopupWaitsClosedOnThePagesItShowsOnUntilItsLinkOrThePageLoadOpensIt(): void
    {
        $this->page('O nas');
        $contact = $this->page('Kontakt');
        $this->signIn('admin');
        self::assertSame(302, $this->post('/admin/theme-parts', ['title' => 'Rejestracja', 'part' => 'popup'])->status);
        $popup = $this->app->entries()->find((int) self::$db->value("SELECT id FROM content WHERE type = 'template'")) ?? self::fail();
        self::assertSame(ThemeParts::POPUP, $this->app->themeParts()->of($popup->id)['settings'] ?? null, 'Opened by its link.');
        self::assertStringContainsString('value="#popup-' . $popup->id . '"', $this->get('/admin/theme-parts/' . $popup->id)->body);

        $this->app->entries()->update($popup, ['status' => Entries::PUBLISHED, 'body' => self::layout('Witaj podróżniku')]);
        self::assertSame(302, $this->post('/admin/theme-parts/' . $popup->id, [
            'mode' => ['include', 'exclude'], 'target' => ['general', 'singular/page/' . $contact->id],
            'trigger' => 'load', 'delay' => '3', 'times' => '1', 'width' => '99999', 'place' => 'bottom', 'full' => '1', 'backdrop' => '1',
        ])->status);
        $settings = [
            'trigger' => 'load', 'delay' => 3, 'times' => 1, 'width' => 1600, 'place' => 'bottom', 'full' => true, 'backdrop' => true,
            'close' => false,
        ];
        self::assertSame($settings, $this->app->themeParts()->of($popup->id)['settings'] ?? null, 'Within bounds.');

        $html = $this->get('/o-nas')->body;
        self::assertStringContainsString('<dialog class="l-popup l-popup--bottom l-popup--full" id="popup-' . $popup->id
            . '" aria-label="Rejestracja" data-l-popup="' . htmlspecialchars((string) json_encode($settings)) . '">', $html);
        self::assertStringNotContainsString('<button class="l-popup__close"', $html, 'Without a close button.');
        self::assertStringContainsString('Witaj podróżniku', $html);
        self::assertStringContainsString('#popup-' . $popup->id . '{width:100%}', $html);
        self::assertStringContainsString('assets/blocks/popup.js', $html);
        self::assertStringNotContainsString('l-popup', $this->get('/kontakt')->body, 'Excluded.');

        $frame = $this->get('/o-nas', ['editor' => '1', 'template' => (string) $popup->id])->body;
        $editing = '#<dialog class="l-popup l-popup--bottom l-popup--full l-popup--editing" open[^>]*>.*<div data-l-body>.*Witaj#s';
        self::assertMatchesRegularExpression($editing, $frame);
    }

    public function testASyncedSectionChangedOnceChangesEverywhereItIsPlaced(): void
    {
        $about = $this->page('O nas');
        $contact = $this->page('Kontakt');
        $this->signIn('admin');
        $saved = $this->post('/admin/pages/sections', ['title' => 'Zapisy', 'section' => self::layout('Newsletter')['sections'][0]]);
        self::assertSame(200, $saved->status);
        $id = (int) (json_decode($saved->body, true)['id'] ?? 0);
        self::assertSame('section', $this->app->themeParts()->of($id)['part'] ?? null);
        $section = $this->app->entries()->find($id) ?? self::fail('Not created.');
        self::assertSame(Entries::PUBLISHED, $section->status, 'Its author may publish.');
        $column = ['title' => 'Kolumna', 'section' => ['id' => 'c1', 'type' => 'column']];
        self::assertSame(422, $this->post('/admin/pages/sections', $column)->status);

        $synced = ['v' => 1, 'sections' => [['id' => 'p1', 'type' => 'synced', 'content' => ['entry' => $id]]]];
        $this->app->entries()->update($about, ['body' => $synced]);
        $this->app->entries()->update($contact, ['body' => $synced]);
        self::assertStringContainsString('Newsletter', $this->get('/o-nas')->body);

        $this->app->entries()->update($section, ['body' => self::layout('Zapisy otwarte')]);
        foreach (['/o-nas', '/kontakt'] as $path) {
            self::assertStringContainsString('Zapisy otwarte', $this->get($path)->body, $path);
        }
        $frame = $this->get('/o-nas', ['editor' => '1'])->body;
        self::assertMatchesRegularExpression('#<div class="l-synced" data-l-id="p1"><section[^>]*>.*Zapisy otwarte#s', $frame);
        $own = $this->get('/', ['editor' => '1', 'template' => (string) $id])->body;
        self::assertMatchesRegularExpression('#<div data-l-body>.*Zapisy otwarte#s', $own, 'Edited on a page of its own.');
        self::assertStringNotContainsString('Gdzie się pokazuje', $this->get('/admin/theme-parts/' . $id)->body, 'It has no conditions.');

        $this->app->entries()->update($section, ['status' => Entries::DRAFT]);
        self::assertStringNotContainsString('Zapisy otwarte', $this->get('/kontakt')->body, 'A draft shows nowhere.');
    }

    private function page(string $title): Entry
    {
        return $this->app->entries()->create('page', 'pl', ['title' => $title, 'status' => Entries::PUBLISHED], null);
    }

    /** @return array<string, mixed> one section with one heading */
    private static function layout(string $heading): array
    {
        return ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [
            ['id' => 'c1', 'type' => 'column', 'children' => [
                ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => $heading, 'tag' => 'p']],
            ]],
        ]]]];
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $this->cookies()));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        $body = [Csrf::FIELD => $this->app->csrf()->token()] + $body;

        return $this->app->handle(new Request('POST', $path, '', body: $body, cookies: $this->cookies()));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
