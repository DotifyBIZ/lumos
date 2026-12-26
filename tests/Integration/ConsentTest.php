<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Consent;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;

final class ConsentTest extends DatabaseTestCase
{
    private const VISITOR = '0123456789abcdef0123456789abcdef';

    /** The tools part of the form, with one tool so the site shows the banner. */
    private const FORM = [
        'ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '', 'page' => '0', 'button' => '1',
    ];

    private App $app;

    private ?int $admin = null;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->entries()->create('page', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
    }

    public function testNothingOutsideLoadsBeforeConsent(): void
    {
        $page = $this->app->handle(new Request('GET', '/kawa', ''));
        self::assertStringNotContainsString('consent.js', $page->body, 'No outside tool: no banner.');
        self::assertStringNotContainsString('googletagmanager', (string) $page->header('Content-Security-Policy'));

        $this->signIn();
        $saved = $this->post('/admin/cookies', [
            'ga4' => 'g-abc123xyz', 'gtm' => '', 'matomo_url' => 'https://stats.example.com', 'matomo_site' => '3',
            'pixel' => '123456789012345', 'page' => '0', 'button' => '1',
        ]);
        self::assertSame(302, $saved->status);
        self::assertSame('G-ABC123XYZ', $this->app->consent()->tools()['ga4']);
        self::assertSame(2, $this->app->consent()->version(), 'New tools: everyone is asked again.');
        $this->app->auth()->logout();

        $page = $this->app->handle(new Request('GET', '/kawa', ''));
        // Only the site's own script, which loads the tools after the visitor allows them.
        $script = '#<script src="/assets/consent\.js\?v=[^"]+" data-config="([^"]+)" defer></script>#';
        $config = preg_match($script, $page->body, $found) === 1 ? json_decode(html_entity_decode($found[1]), true) : self::fail();
        self::assertDoesNotMatchRegularExpression('#<script[^>]+src="https://#', $page->body);
        self::assertIsArray($config);
        self::assertSame(2, $config['v']);
        self::assertSame(['G-ABC123XYZ', 'https://stats.example.com/'], [$config['tools']['ga4'], $config['tools']['matomo_url']]);
        self::assertStringContainsString('data-consent="accept">Akceptuj wszystkie<', $page->body);
        $csp = (string) $page->header('Content-Security-Policy');
        self::assertStringContainsString('https://www.googletagmanager.com', $csp);
        self::assertStringContainsString('https://stats.example.com', $csp);
        self::assertStringContainsString('https://connect.facebook.net', $csp);
        self::assertNull($page->header('Set-Cookie'));
    }

    public function testAnAnswerIsKeptAsTheRecordOfConsent(): void
    {
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        $sent = $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '1', 'm' => '0']);
        self::assertSame([204, ''], [$sent->status, $sent->body]);
        $this->answer(['id' => 'not-a-visitor', 'v' => '2', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '9', 's' => '1', 'm' => '1']);
        self::assertSame(
            [['visitor' => self::VISITOR, 'version' => 2, 'statistics' => true, 'marketing' => false]],
            array_map(static fn (array $row): array => array_diff_key($row, ['created_at' => true]), $this->app->consent()->recent(5)),
            'Only a real answer to a question that was asked.',
        );
        self::assertSame(['all' => 0, 'some' => 1, 'none' => 0], $this->app->consent()->totals(time() - 60));

        $this->signIn();
        $page = $this->app->handle(new Request('GET', '/admin/cookies', ''));
        self::assertSame(200, $page->status);
        self::assertStringContainsString(self::VISITOR, $page->body);
        $this->post('/admin/cookies/again', []);
        self::assertSame(3, $this->app->consent()->version());

        self::$db->run("UPDATE consents SET created_at = '2020-01-01 00:00:00'");
        $this->app->privacy()->prune(time());
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM consents'), 'Kept as long as form submissions.');
    }

    public function testAVisitorHasOneAnswerPerVersion(): void
    {
        $this->app->consent()->askAgain();
        $this->answer(['id' => self::VISITOR, 'v' => '1', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '0', 'm' => '0']);
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM consents'), 'One for each version.');
        self::assertSame(['all' => 1, 'some' => 0, 'none' => 1], $this->app->consent()->totals(time() - 60), 'The later answer stands.');
    }

    public function testANetworkThatSendsTooManyAnswersIsIgnored(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->answer(['id' => sprintf('%032x', $i), 'v' => '1', 's' => '1', 'm' => '1']);
        }
        self::assertSame(20, (int) self::$db->value('SELECT COUNT(*) FROM consents'));
    }

    public function testWrongToolsAreRefused(): void
    {
        $this->signIn();
        $refused = $this->post('/admin/cookies', [
            'ga4' => 'UA-1234-5', 'gtm' => 'GTM-1', 'matomo_url' => 'http://stats.example.com', 'matomo_site' => '',
            'pixel' => 'abc', 'page' => '999', 'button' => '',
        ]);
        self::assertSame(422, $refused->status);
        foreach (['ga4', 'gtm', 'matomo_url', 'pixel', 'page'] as $field) {
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        self::assertFalse($this->app->consent()->used());
    }

    public function testTheBannerIsDrawnAsTheOwnerMadeItInEachLayout(): void
    {
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        $this->signIn();
        foreach (Consent::LAYOUTS as $layout) {
            $saved = $this->post('/admin/cookies', self::FORM + [
                'layout' => $layout, 'buttons' => 'pill', 'font' => 'georgia', 'background' => '#FFF8E7', 'color' => '#222222',
                'button_background' => '#0b5394', 'button_color' => '#ffffff', 'title' => ['pl' => 'Ciasteczka'],
                'text' => ['pl' => 'Pytamy <b>grzecznie</b>.'],
            ]);
            self::assertSame(302, $saved->status, $layout);
            $page = $this->visit('/kawa');
            self::assertStringContainsString('<dialog class="l-consent l-consent--' . $layout . ' l-consent--pill"', $page->body, $layout);
        }
        self::assertStringContainsString('>Ciasteczka</h2>', $page->body);
        self::assertStringContainsString('Pytamy &lt;b&gt;grzecznie&lt;/b&gt;.', $page->body, 'The words are text, not markup.');
        $css = '.l-consent,.l-consent__open{--lc-bg:#fff8e7;--lc-fg:#222222;--lc-btn:#0b5394;--lc-btn-fg:#ffffff;--lc-font:'
            . Consent::FONTS['Georgia'] . '}';
        self::assertStringContainsString('<style>' . $css . '</style>', $page->body);
        $hash = "'sha256-" . base64_encode(hash('sha256', $css, true)) . "'";
        self::assertStringContainsString($hash, (string) $page->header('Content-Security-Policy'), 'Allowed by its hash.');
        // The categories stay the three the site loads tools by: necessary always, statistics and marketing as chosen.
        preg_match_all('#<input type="checkbox"([^>]*)>#', $page->body, $boxes);
        self::assertSame([' checked disabled', ' name="s"', ' name="m"'], $boxes[1]);
        self::assertStringContainsString('<template id="l-consent"><dialog', $page->body, 'Closed until the script opens it.');
        self::assertSame(1, substr_count($page->body, 'data-consent="reject"'));

        $this->post('/admin/cookies', self::FORM + ['font' => 'system-ui']);
        self::assertSame('system-ui', $this->app->consent()->design()['font']);
    }

    public function testAWrongBannerIsRefusedAndNothingIsSaved(): void
    {
        $this->signIn();
        $refused = $this->post('/admin/cookies', self::FORM + [
            'layout' => 'popup', 'buttons' => 'shiny', 'font' => 'Comic Sans', 'background' => 'red', 'color' => '#12345',
            'button_background' => 'url(x)', 'button_color' => '#ffffff;}', 'title' => ['pl' => str_repeat('a', 121)],
            'text' => ['pl' => str_repeat('a', 601)],
        ]);
        self::assertSame(422, $refused->status);
        $fields = ['layout', 'buttons', 'font', 'background', 'color', 'button_background', 'button_color', 'title-pl', 'text-pl'];
        foreach ($fields as $field) {
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        self::assertNull($this->app->settings()->get('consent.design'));
    }

    public function testTheDefaultsTakeTheBrandsColoursThatCanBeRead(): void
    {
        $defaults = $this->app->consent()->design();
        self::assertSame(['box', '#ffffff', '#1f2328', '#1f2328', '#ffffff', '', 'rounded'], array_values(array_slice($defaults, 0, 7)));

        $this->app->palette()->save([
            ['name' => 'Primary', 'value' => '#FC0'],
            ['name' => 'Accent', 'value' => '#0B5394'],
            ['name' => 'Text', 'value' => '#333333'],
        ]);
        $design = $this->app->consent()->design();
        self::assertSame('#0b5394', $design['button_background'], 'A yellow too light for white words is passed over.');
        self::assertSame('#333333', $design['color']);
        self::assertSame([], Consent::lowContrast($design));
    }

    public function testColoursThatAreHardToReadAreFlagged(): void
    {
        self::assertEqualsWithDelta(21.0, Consent::contrast('#000000', '#ffffff'), 0.01);
        self::assertEqualsWithDelta(4.54, Consent::contrast('#767676', '#ffffff'), 0.01);
        $design = $this->app->consent()->design();
        self::assertSame(['text'], Consent::lowContrast(['color' => '#aaaaaa'] + $design));
        self::assertSame(['buttons'], Consent::lowContrast(['button_color' => '#3a3f44'] + $design));
        self::assertSame(
            ['buttons'],
            Consent::lowContrast(['buttons' => 'outline', 'button_background' => '#ffffff'] + $design),
            'An outline button\'s words are its colour on the background.',
        );

        $this->signIn();
        $this->post('/admin/cookies', self::FORM + ['color' => '#aaaaaa']);
        $screen = $this->app->handle(new Request('GET', '/admin/cookies', ''));
        self::assertStringContainsString('role="status" data-low="text">', $screen->body, 'Saved, with a warning.');
        self::assertStringContainsString('data-low="buttons" hidden', $screen->body);
    }

    public function testEachLanguageHasItsOwnWordsAndAPreview(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->app->settings()->set('consent.title', 'Stary tytuł');
        $this->app->entries()->create('page', 'en', ['title' => 'Coffee', 'status' => Entries::PUBLISHED], null);
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        self::assertSame('Stary tytuł', $this->app->consent()->design()['texts']['pl']['title'], 'The words from before stay.');

        $this->signIn();
        $screen = $this->app->handle(new Request('GET', '/admin/cookies', ''));
        self::assertStringContainsString('data-language="en"', $screen->body);
        self::assertStringContainsString('<template data-banner="pl"><dialog', $screen->body);
        self::assertStringContainsString('data-consent="accept">Accept all<', $screen->body, 'The English preview speaks English.');
        $this->post('/admin/cookies', self::FORM + ['title' => ['pl' => 'Ciasteczka', 'en' => 'Cookies, briefly'], 'text' => ['pl' => '']]);

        $english = $this->visit('/en/coffee');
        self::assertStringContainsString('>Cookies, briefly</h2>', $english->body);
        self::assertStringContainsString('data-consent="reject">Reject all<', $english->body);
        self::assertStringContainsString('>Ciasteczka</h2>', $this->visit('/kawa')->body);
    }

    public function testPastedCodeIsSplitIntoScriptsAndItsAddressesFound(): void
    {
        $pasted = "<!-- Hotjar -->\r\n<script>\n(function(h){h.hj=1})(window);\n</script>\n"
            . '<script async src="https://static.hotjar.com/c/hotjar-1234.js?sv=6"></script>'
            . '<noscript><img src="https://px.example.org/x"></noscript>';
        self::assertSame([
            ['code' => '(function(h){h.hj=1})(window);'],
            ['src' => 'https://static.hotjar.com/c/hotjar-1234.js?sv=6'],
        ], Consent::parts($pasted), 'Comments and the noscript fallback are dropped.');
        self::assertSame([['code' => 'window.x = 1;']], Consent::parts('window.x = 1;'), 'Plain JavaScript is one part.');
        self::assertSame(
            ['https://hotjar.com', 'https://*.hotjar.com', 'https://example.co.uk', 'https://*.example.co.uk'],
            Consent::addressesIn('s.src="https://static.hotjar.com/c.js"; u="//api.example.co.uk/x"'),
        );
        $refused = [
            '<div>Hi</div><script>a()</script>', '<script src="http://example.com/a.js"></script>', '<script type="module">a()</script>',
        ];
        foreach ($refused as $wrong) {
            try {
                Consent::parts($wrong);
                self::fail('Refused: ' . $wrong);
            } catch (\Dotify\Lumos\Exceptions\ValidationException $exception) {
                self::assertArrayHasKey('code', $exception->errors);
            }
        }
    }

    public function testOwnCodeRunsAfterConsentAllowedByItsHash(): void
    {
        $this->signIn();
        $code = "<script>window.hj = 'on';</script>\n<script src=\"https://static.hotjar.com/c/hotjar-1234.js\"></script>";
        $saved = $this->post('/admin/cookies', self::FORM + ['code' => [
            ['name' => 'Hotjar', 'category' => 'statistics', 'code' => $code, 'addresses' => ''],
            ['name' => '', 'category' => 'marketing', 'code' => '', 'addresses' => ''],
        ]]);
        self::assertSame(302, $saved->status);
        $snippets = $this->app->consent()->snippets();
        self::assertSame(['https://hotjar.com', 'https://*.hotjar.com'], $snippets[0]['addresses'], 'Left empty: those in the code.');
        self::assertCount(1, $snippets, 'An empty row is left out.');
        self::assertStringContainsString('value="Hotjar"', $this->app->handle(new Request('GET', '/admin/cookies', ''))->body);

        $page = $this->visit('/kawa');
        $csp = (string) $page->header('Content-Security-Policy');
        self::assertStringContainsString("'sha256-" . base64_encode(hash('sha256', "window.hj = 'on';", true)) . "'", $csp);
        self::assertStringContainsString('https://*.hotjar.com', $csp);
        self::assertStringContainsString('wss://*.hotjar.com', $csp);
        self::assertStringNotContainsString("window.hj = 'on';</script>", $page->body, 'Not on the page before consent.');
        preg_match('#data-config="([^"]+)"#', $page->body, $found);
        $config = json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($config);
        $parts = [['code' => "window.hj = 'on';"], ['src' => 'https://static.hotjar.com/c/hotjar-1234.js']];
        self::assertSame([['c' => 's', 'p' => $parts]], $config['code']);

        // Removed: gone from the page and its policy.
        $removed = ['name' => 'Hotjar', 'category' => 'statistics', 'code' => $code, 'remove' => '1'];
        $this->post('/admin/cookies', self::FORM + ['code' => [$removed]]);
        self::assertSame([], $this->app->consent()->snippets());
        self::assertStringNotContainsString('hotjar', (string) $this->visit('/kawa')->header('Content-Security-Policy'));
    }

    public function testWrongCodeIsRefusedAndNothingIsSaved(): void
    {
        $this->signIn();
        $page = $this->post('/admin/cookies', self::FORM + ['code' => [
            ['name' => '', 'category' => 'statistics', 'code' => '<iframe src="https://example.com"></iframe>', 'addresses' => 'x.com'],
        ]]);
        self::assertSame(422, $page->status);
        self::assertStringContainsString('Paste only scripts: other HTML cannot wait for consent.', $page->body);
        self::assertStringContainsString('aria-invalid="true" aria-describedby="code_0_code-error"', $page->body);
        self::assertSame([], $this->app->consent()->snippets());
        self::assertSame('', $this->app->consent()->tools()['ga4'], 'Nothing else is saved either.');
    }

    public function testOnlySomeoneWhoMayAddRawHtmlSeesOrChangesOwnCode(): void
    {
        $snippet = ['name' => 'Hotjar', 'category' => 'statistics', 'code' => 'window.hj = 1;', 'addresses' => []];
        $this->app->consent()->saveSnippets([$snippet]);
        $roles = new Roles(self::$db);
        $role = $roles->create('Settings', '', ['settings.manage']);
        $id = $this->app->users()->create('settings@example.com', 'Settings', $role, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        $page = $this->app->handle(new Request('GET', '/admin/cookies', ''));
        self::assertSame(200, $page->status);
        self::assertStringNotContainsString('name="code[0][code]"', $page->body);
        self::assertSame(302, $this->post('/admin/cookies', self::FORM + ['code' => []])->status);
        self::assertCount(1, $this->app->consent()->snippets(), 'Kept: this admin cannot change it.');
    }

    private function visit(string $path): Response
    {
        $this->app->auth()->logout();
        $page = $this->app->handle(new Request('GET', $path, ''));
        $this->signIn();

        return $page;
    }

    /** @param array<string, string> $body */
    private function answer(array $body): Response
    {
        return $this->app->handle(new Request('POST', '/consent', '', body: $body));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    private function signIn(): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf(Roles::ADMIN);
        $id = $this->admin ??= $this->app->users()->create('admin@example.com', 'Admin', $roleId, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
