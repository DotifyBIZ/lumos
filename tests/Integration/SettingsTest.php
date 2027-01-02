<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Security\Csrf;

/** The site settings screen, and the languages it will not let go of. */
final class SettingsTest extends DatabaseTestCase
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

    public function testOnlyThoseWhoManageSettingsSeeThem(): void
    {
        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/settings')->status);
        self::assertSame(403, $this->post(['site_name' => 'Nope'] + $this->valid())->status);
        self::assertSame('Dotify', $this->app->settings()->string('site.name'));

        $this->signIn('admin');
        $page = $this->get('/admin/settings');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('value="Dotify"', $page->body);
    }

    public function testSavesTheSettings(): void
    {
        $home = $this->app->entries()->create('page', 'pl', ['title' => 'Start', 'status' => Entries::PUBLISHED], null);
        $this->signIn('admin');

        $saved = $this->post([
            'site_name' => ' Dotify Sp. z o.o. ',
            'languages' => 'pl, en en',
            'front_page' => (string) $home->id,
            'theme' => 'default',
            'timezone' => 'Europe/Warsaw',
            'youtube' => '1',
            'review' => '1',
            'schema' => 'person',
            'robots' => "User-agent: *\r\nDisallow: /prywatne\r\n",
        ]);
        self::assertSame(302, $saved->status);
        $settings = $this->app->settings();
        self::assertSame('Dotify Sp. z o.o.', $settings->string('site.name'));
        self::assertSame(['pl', 'en'], $settings->list('content.locales'));
        self::assertSame($home->id, $settings->int('site.front_page'));
        self::assertSame('Europe/Warsaw', $settings->string('site.timezone'));
        self::assertTrue($settings->bool('privacy.youtube'));
        self::assertTrue($settings->bool('content.review'));
        self::assertSame('settings.updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
        self::assertStringContainsString('Start', $this->get('/')->body);
        self::assertStringContainsString('"@type":"Person"', $this->get('/')->body, 'Search engines learn who runs the site.');
        $robots = $this->app->handle(new Request('GET', '/robots.txt', ''))->body;
        self::assertStringStartsWith("User-agent: *\nDisallow: /prywatne\n\nSitemap: ", $robots, 'robots.txt keeps the rules set here.');
    }

    public function testRefusesWhatItCannotUse(): void
    {
        $this->signIn('admin');
        foreach (
            [
                'site_name' => '',
                'timezone' => 'Mars/Olympus',
                'theme' => '../default',
                'front_page' => '999',
                'languages' => ' , ',
                'robots' => str_repeat('x', 5001),
            ] as $field => $bad
        ) {
            $refused = $this->post([$field => $bad] + $this->valid());
            self::assertSame(422, $refused->status, $field);
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        foreach (['pl, api', 'pl, EN!', 'pl, ' . str_repeat('x', 4)] as $languages) {
            self::assertSame(422, $this->post(['languages' => $languages] + $this->valid())->status, $languages);
        }
        self::assertSame('Dotify', $this->app->settings()->string('site.name'), 'Nothing was saved.');
        self::assertSame(['pl'], $this->app->settings()->list('content.locales'));
    }

    public function testTheLogoIsAnImageOfTheLibraryThatALogoBlockShows(): void
    {
        $logo = self::$db->insert('media', [
            'path' => '2026/12/logo.png', 'filename' => 'logo.png', 'mime' => 'image/png', 'size' => 100,
            'width' => 240, 'height' => 80, 'created_at' => Database::now(),
        ]);
        $file = self::$db->insert('media', [
            'path' => '2026/12/cennik.pdf', 'filename' => 'cennik.pdf', 'mime' => 'application/pdf', 'size' => 100,
            'created_at' => Database::now(),
        ]);
        $block = ['id' => 'l', 'type' => 'site-logo', 'content' => []];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$block]],
        ]]]];
        $this->app->entries()->create('page', 'pl', ['title' => 'Start', 'body' => $body, 'status' => Entries::PUBLISHED], null);
        $named = '<a class="l-site-logo__link" href="/" rel="home">';
        $pattern = '#' . preg_quote($named, '#') . '\s*<span class="l-site-logo__name">Dotify</span>#';
        self::assertMatchesRegularExpression($pattern, $this->get('/start')->body, 'The name while there is no logo.');
        self::assertStringNotContainsString('site-header__logo', $this->get('/start')->body);

        $this->signIn('admin');
        $refused = $this->post(['logo' => (string) $file] + $this->valid());
        self::assertSame(422, $refused->status, 'Only an image.');
        self::assertStringContainsString('id="logo-error"', $refused->body);
        self::assertSame(302, $this->post(['logo' => (string) $logo] + $this->valid())->status);
        self::assertSame($logo, $this->app->settings()->int('site.logo'));
        self::assertStringContainsString('src="/uploads/2026/12/logo.png"', $this->get('/admin/settings')->body);
        self::assertStringContainsString(
            '<img class="l-site-logo__img" src="/uploads/2026/12/logo.png" alt="Dotify" width="240" height="80" decoding="async">',
            $this->get('/start')->body,
        );
        self::assertStringContainsString(
            '<img class="site-header__logo" src="/uploads/2026/12/logo.png" alt="Dotify" width="240" height="80">',
            $this->get('/start')->body,
            'The default theme\'s header shows it too.',
        );

        self::assertSame(302, $this->post(['logo' => ''] + $this->valid())->status);
        self::assertSame(0, $this->app->settings()->int('site.logo'), 'Removed.');
    }

    public function testTheNameAndTaglineCanStandBesideTheLogoAndASearchButtonAfterTheMenu(): void
    {
        $logo = self::$db->insert('media', [
            'path' => '2026/12/logo.png', 'filename' => 'logo.png', 'mime' => 'image/png', 'size' => 100,
            'width' => 240, 'height' => 80, 'created_at' => Database::now(),
        ]);
        $this->app->entries()->create('page', 'pl', ['title' => 'Start', 'status' => Entries::PUBLISHED], null);
        $this->signIn('admin');
        $long = $this->post(['tagline' => str_repeat('x', 191)] + $this->valid());
        self::assertSame(422, $long->status);
        self::assertStringContainsString('id="tagline-error"', $long->body);

        self::assertSame(302, $this->post(['tagline' => ' Established 2021 ', 'logo' => (string) $logo] + $this->valid())->status);
        self::assertSame('Established 2021', $this->app->settings()->string('site.tagline'));
        $alone = $this->get('/start')->body;
        self::assertStringContainsString('alt="Dotify"', $alone);
        self::assertStringNotContainsString('site-header__tagline', $alone, 'The logo alone until the settings say otherwise.');

        $both = ['tagline' => 'Established 2021', 'logo' => (string) $logo, 'header_name' => '1'];
        self::assertSame(302, $this->post($both + $this->valid())->status);
        $beside = $this->get('/start')->body;
        $img = '<img class="site-header__logo" src="/uploads/2026/12/logo.png" alt=""';
        self::assertStringContainsString($img, $beside, 'The name beside it says it.');
        $text = '<span class="site-header__title">Dotify</span><span class="site-header__tagline">Established 2021</span>';
        self::assertStringContainsString($text, $beside);
        self::assertStringNotContainsString('site-header__search', $beside);

        self::assertSame(302, $this->post(['header_search' => '1'] + $this->valid())->status);
        $search = '<a class="site-header__search" href="/?s=" aria-label="Szukaj na stronie">';
        self::assertStringContainsString($search, $this->get('/start')->body);
    }

    public function testContactDetailsChangedOnceChangeEverywhere(): void
    {
        $column = ['id' => 'c', 'type' => 'column', 'children' => [
            ['id' => 'p', 'type' => 'contact', 'content' => ['field' => 'phone']],
            ['id' => 'm', 'type' => 'contact', 'content' => ['field' => 'address']],
            ['id' => 'o', 'type' => 'social', 'content' => ['items' => [['network' => 'x', 'url' => 'https://x.com/old']], 'site' => true]],
        ]];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [$column]]]];
        $this->app->entries()->create('page', 'pl', ['title' => 'Kontakt', 'body' => $body, 'status' => Entries::PUBLISHED], null);
        $this->signIn('admin');
        $contact = [
            'company' => 'Dotify Sp. z o.o.', 'address' => "ul. Długa 1\r\n00-001 Warszawa", 'phone' => '+48 600 100 200',
            'email' => 'biuro@dotify.biz', 'tax_id' => '525-000-00-00', 'facebook' => 'https://facebook.com/dotify',
        ];
        self::assertSame(302, $this->post(['contact' => $contact] + $this->valid())->status);

        $page = $this->get('/kontakt')->body;
        self::assertStringContainsString('<a class="l-contact__link" href="tel:+48600100200">+48 600 100 200</a>', $page, 'The block.');
        self::assertStringContainsString('<span>ul. Długa 1<br>' . "\n" . '00-001 Warszawa</span>', $page);
        self::assertStringContainsString('href="https://facebook.com/dotify"', $page, "The site's profiles.");
        self::assertStringNotContainsString('x.com/old', $page, 'In place of its own.');
        self::assertStringContainsString('<a href="tel:+48600100200">+48 600 100 200</a>', $page, "The theme's footer.");
        self::assertStringContainsString('NIP: 525-000-00-00', $page);

        $contact['phone'] = '22 100 20 30';
        self::assertSame(302, $this->post(['contact' => $contact] + $this->valid())->status);
        $page = $this->get('/kontakt')->body;
        self::assertSame(2, substr_count($page, 'href="tel:221002030"'), 'Changed once, changed everywhere.');
        self::assertStringNotContainsString('600 100 200', $page);

        $bads = ['email' => 'biuro', 'phone' => 'call me', 'facebook' => 'http://facebook.com/dotify', 'tax_id' => str_repeat('1', 41)];
        foreach ($bads as $field => $bad) {
            $refused = $this->post(['contact' => [$field => $bad] + $contact] + $this->valid());
            self::assertSame(422, $refused->status, $field);
            self::assertStringContainsString('id="contact_' . $field . '-error"', $refused->body, $field);
        }
        self::assertSame('22 100 20 30', $this->app->settings()->get('site.contact')['phone'] ?? null, 'Nothing was saved.');
    }

    public function testLanguagesAreAListInOrderOfSelectsWithOwnNames(): void
    {
        $this->signIn('admin');

        $page = $this->get('/admin/settings')->body;
        self::assertStringContainsString('name="languages[]"', $page);
        self::assertStringContainsString('>Polski</option>', $page);
        self::assertStringContainsString('<option value="pl" selected>', $page);

        self::assertSame(302, $this->post(['languages' => ['en', '', 'pl', 'en']] + $this->valid())->status);
        self::assertSame(['en', 'pl'], $this->app->settings()->list('content.locales'));

        $bad = $this->post(['languages' => ['pl', 'api']] + $this->valid());
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('<option value="api" selected>', $bad->body);
    }

    public function testALanguageKeepsItsContentAndAddresses(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->app->entries()->create('page', 'en', ['title' => 'About'], null);
        $this->app->entries()->create('page', 'pl', ['title' => 'De', 'slug' => 'de'], null);
        $this->signIn('admin');

        $removed = $this->post(['languages' => 'pl'] + $this->valid());
        self::assertSame(422, $removed->status);
        self::assertStringContainsString('EN', $removed->body);

        $hidden = $this->post(['languages' => 'pl, en, de'] + $this->valid());
        self::assertSame(422, $hidden->status, '/de would stop reaching its page.');
        self::assertSame(['pl', 'en'], $this->app->settings()->list('content.locales'));

        self::assertSame(302, $this->post(['languages' => 'pl, en, pt-BR'] + $this->valid())->status);
        self::assertSame(['pl', 'en', 'pt-BR'], $this->app->settings()->list('content.locales'));
    }

    public function testTheFrontPageIsAPublishedPageInTheMainLanguage(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $entries = $this->app->entries();
        $draft = $entries->create('page', 'pl', ['title' => 'Szkic'], null);
        $start = $entries->create('page', 'pl', ['title' => 'Start', 'status' => Entries::PUBLISHED], null);
        $home = $entries->create('page', 'en', ['title' => 'Home', 'status' => Entries::PUBLISHED], null);
        $contact = $entries->create('page', 'pl', ['title' => 'Kontakt', 'status' => Entries::PUBLISHED], null);
        self::$db->run('UPDATE content SET translation_group = :group WHERE id IN (:a, :b)', [
            'group' => $start->id,
            'a' => $start->id,
            'b' => $home->id,
        ]);
        $this->signIn('admin');

        $refused = $this->post(['languages' => 'pl, en', 'front_page' => (string) $draft->id] + $this->valid());
        self::assertSame(422, $refused->status, 'Visitors would get a 404 at the home page.');
        self::assertStringContainsString('id="front_page-error"', $refused->body);

        $untranslated = $this->post(['languages' => 'en, pl', 'front_page' => (string) $contact->id] + $this->valid());
        self::assertSame(422, $untranslated->status, 'No English version.');

        self::assertSame(302, $this->post(['languages' => 'en, pl', 'front_page' => (string) $start->id] + $this->valid())->status);
        self::assertSame($home->id, $this->app->settings()->int('site.front_page'), 'The main language\'s version is kept.');
        $selected = 'value="' . $home->id . '" selected';
        self::assertStringContainsString($selected, $this->get('/admin/settings')->body, 'So the next save keeps it.');

        $this->app->settings()->set('site.front_page', $start->id);
        self::assertStringContainsString($selected, $this->get('/admin/settings')->body, 'Shown in the main language.');
    }

    public function testEntriesCheckTheLanguagesAsStoredNow(): void
    {
        $entries = $this->app->entries();
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        self::assertSame('en', $entries->create('page', 'en', ['title' => 'About'], null)->locale, 'Saved after this began.');
        $this->app->settings()->set('content.locales', ['pl', 'en', 'de']);
        try {
            $entries->create('page', 'pl', ['title' => 'De', 'slug' => 'de'], null);
            self::fail('/de now belongs to German.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('slug', $exception->errors);
        }

        $this->app->db()->run('SET SESSION innodb_lock_wait_timeout = 1');
        self::$db->pdo()->beginTransaction();
        self::$db->run("SELECT value FROM settings WHERE name = 'content.locales' FOR UPDATE");
        try {
            $entries->create('page', 'pl', ['title' => 'Kontakt'], null);
            self::fail('The entry was checked against languages that were being saved.');
        } catch (\PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null, 'Lock wait timeout exceeded.');
        } finally {
            self::$db->pdo()->rollBack();
        }
    }

    public function testTheLargestFileCanBeSet(): void
    {
        $this->signIn('admin');
        $form = (string) preg_replace('/\s+/', ' ', $this->get('/admin/settings')->body);
        self::assertStringContainsString('name="largest_mb" min="1" max="512" required value="20"', $form);

        $this->post(['largest_mb' => '64'] + $this->valid());
        self::assertSame(64, $this->app->settings()->int(Media::LARGEST));
        $this->post($this->valid());
        self::assertSame(64, $this->app->settings()->int(Media::LARGEST), 'A form without it keeps the limit.');

        foreach (['0', '513', '2.5', 'many'] as $wrong) {
            $response = $this->post(['largest_mb' => $wrong] + $this->valid());
            self::assertSame(422, $response->status, $wrong);
            self::assertStringContainsString('Podaj rozmiar od 1 do 512 MB.', $response->body);
        }
        self::assertSame(64, $this->app->settings()->int(Media::LARGEST));
    }

    public function testOtherAddressesCanBeSentToTheSitesOwn(): void
    {
        $this->app->settings()->set('site.url', 'https://www.example.com');
        $at = fn (string $host, bool $secure, string $method = 'GET', array $query = []): Response => $this->app->handle(
            new Request($method, '/o-nas', '', query: $query, secure: $secure, host: $host),
        );
        self::assertNotSame(301, $at('old.example.org', true)->status, 'Off unless the owner chooses it.');

        $this->signIn('admin');
        self::assertStringContainsString('Przekierowuj inne adresy na https://www.example.com', $this->get('/admin/settings')->body);
        $this->post(['one_address' => '1'] + $this->valid());
        self::assertTrue($this->app->settings()->bool(App::ONE_ADDRESS));

        $moved = $at('old.example.org', true, 'GET', ['a' => 'b c']);
        self::assertSame([301, 'https://www.example.com/o-nas?a=b+c'], [$moved->status, $moved->header('Location')]);
        self::assertSame('https://www.example.com/o-nas', $at('www.example.com', false)->header('Location'), 'Plain HTTP too.');
        self::assertNotSame(301, $at('www.example.com', true)->status, 'Its own address stays.');
        self::assertNotSame(301, $at('old.example.org', true, 'POST')->status, 'A form sent elsewhere is not resent.');
    }

    /** @return array<string, string> a form that saves */
    private function valid(): array
    {
        return ['site_name' => 'Dotify', 'languages' => 'pl', 'front_page' => '', 'theme' => 'default', 'timezone' => 'UTC'];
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

    /** @param array<string, mixed> $body */
    private function post(array $body): Response
    {
        return $this->app->handle(new Request('POST', '/admin/settings', '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }
}
