<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Auth\TwoFactor;
use Dotify\Lumos\Config;
use Dotify\Lumos\Controllers\Admin\LoginController;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Import\Importer;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Security\Totp;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Who may open what in the admin. Each test has its own process, as each has its own PHP session. */
#[RunTestsInSeparateProcesses]
final class AdminAccessTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
    }

    public function testVisitorsAreSentToSignIn(): void
    {
        $page = $this->app->handle(new Request('GET', '/admin/users', ''));
        self::assertSame(302, $page->status);
        self::assertSame('/admin/login', $page->header('Location'));

        $api = $this->app->handle(new Request('GET', '/admin/users', '', headers: ['accept' => 'application/json']));
        self::assertSame(401, $api->status);
    }

    public function testTheRoleDecidesWhatOpens(): void
    {
        $this->signIn('viewer');

        self::assertSame(200, $this->get('/admin')->status);
        self::assertSame(200, $this->get('/admin/account')->status);
        self::assertSame(403, $this->get('/admin/users')->status);
        self::assertSame(403, $this->get('/admin/roles')->status);
    }

    public function testEveryAdminPageOpensForTheOwner(): void
    {
        $this->signIn('owner');
        $pages = [
            '/admin', '/admin/account', '/admin/account/two-factor', '/admin/users', '/admin/users/new', '/admin/users/1',
            '/admin/roles', '/admin/activity', '/admin/brand', '/admin/backups', '/admin/packages', '/admin/tokens', '/admin/security',
        ];

        foreach ($pages as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->status, $path);
            self::assertStringContainsString('</html>', $response->body, $path);
        }
    }

    public function testOnlyOwnersOpenBackupsAndPackages(): void
    {
        $this->signIn('admin');

        self::assertSame(403, $this->get('/admin/backups')->status);
        self::assertSame(403, $this->get('/admin/packages')->status);
        self::assertStringNotContainsString('/admin/backups', $this->get('/admin')->body, 'nor see them in the menu');
        self::assertStringNotContainsString('/admin/packages', $this->get('/admin')->body);
    }

    public function testHealthNeedsTheSettingsRight(): void
    {
        self::assertSame(302, $this->get('/admin/health')->status, 'Signed out.');

        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/health')->status);

        $this->signIn('admin');
        $page = $this->get('/admin/health');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('badge--', $page->body);
    }

    public function testTheImportNeedsEveryRightItUses(): void
    {
        $roles = new Roles(self::$db);
        $importer = $roles->create('Importer', '', ['content.view', 'import.run']);
        $id = $this->app->users()->create('importer@example.com', 'Importer', $importer, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
        self::assertSame(403, $this->get('/admin/import')->status, 'It would publish, and write HTML, styles, menus and settings.');

        $all = ['content.view', 'import.run', 'content.publish', 'content.html', 'content.design', 'menus.manage', 'settings.manage'];
        $fullRole = $roles->create('Full importer', '', $all);
        $full = $this->app->users()->create('full@example.com', 'Full', $fullRole, 'correct horse battery staple');
        $this->app->auth()->login($this->app->users()->find($full) ?? self::fail(), 'password');
        self::assertSame(200, $this->get('/admin/import')->status);
        self::assertStringContainsString('name="dry"', $this->get('/admin/import')->body, 'A dry run beside the import.');

        // A dry run's report names what would come in.
        $this->app->settings()->set(Importer::STATE, [
            'site' => 'old.example.com', 'name' => 'Old', 'step' => 'done', 'totals' => [], 'problems' => [], 'dry' => true,
            'counts' => ['redirect' => ['created' => 1, 'updated' => 0, 'skipped' => 0]], 'finished_at' => '2026-12-24 00:00:00',
            'items' => [['kind' => 'redirect', 'id' => 0, 'title' => '/stara → /nowa', 'what' => 'created']],
        ]);
        $body = $this->get('/admin/import')->body;
        self::assertStringContainsString('Would come in', $body);
        self::assertStringContainsString('/stara → /nowa', $body);
    }

    public function testAnUpdateThatCannotBeDownloadedLeavesTheSiteAsItWas(): void
    {
        $this->signIn('owner');
        $zip = \Dotify\Lumos\Updates::DOWNLOADS . 'v99.0.0/lumos-99.0.0.zip';
        $this->app->fetchUpdate = static fn (string $url, ?string $file): ?string => $url === \Dotify\Lumos\Updates::FEED
            ? (string) json_encode(['tag_name' => 'v99.0.0', 'assets' => [['browser_download_url' => $zip]]])
            : null;
        $index = (string) file_get_contents(LUMOS_ROOT . '/index.php');

        $this->post('/admin/packages/check', []);
        self::assertStringContainsString('99.0.0', $this->get('/admin/packages')->body, 'It offers the newer release.');
        $download = $this->post('/admin/update/download', []);
        self::assertSame(422, $download->status);
        self::assertStringContainsString('The release cannot be downloaded now.', $download->body);
        self::assertSame($index, file_get_contents(LUMOS_ROOT . '/index.php'));
        self::assertFileDoesNotExist(LUMOS_ROOT . '/storage/packages/update.zip', 'Nothing is left behind.');
        $this->post('/admin/packages/back', []);
        self::assertStringContainsString('There is no earlier release to go back to.', $this->get('/admin/packages')->body);
    }

    public function testARevokedApiTokenIsRefusedAtOnce(): void
    {
        $this->signIn('owner');
        $made = $this->post('/admin/tokens', ['name' => 'Zabbix', 'scopes' => ['metrics'], 'expires' => '']);
        self::assertSame(201, $made->status);
        self::assertSame(1, preg_match('/lumos_[0-9a-f]{16}_[0-9a-f]{64}/', $made->body, $found), 'The token is shown once.');
        $token = $found[0] ?? self::fail();
        $metrics = fn (string $authorization): Response => $this->app->handle(
            new Request('GET', '/api/v1/metrics', '', headers: ['authorization' => $authorization])
        );

        $read = $metrics('Bearer ' . $token);
        self::assertSame(200, $read->status);
        self::assertStringContainsString('"version":"' . App::VERSION . '"', $read->body);
        self::assertSame(401, $metrics('')->status);
        $wrong = substr($token, 0, -1) . ($token[-1] === '0' ? '1' : '0');
        self::assertSame(401, $metrics('Bearer ' . $wrong)->status, 'A wrong secret is refused.');
        self::assertStringNotContainsString($token, $this->get('/admin/tokens')->body, 'It is not shown again.');

        $id = (int) self::$db->value('SELECT id FROM api_tokens');
        self::assertSame('/admin/tokens', $this->post('/admin/tokens/' . $id . '/revoke', [])->header('Location'));
        self::assertSame(401, $metrics('Bearer ' . $token)->status);
    }

    public function testTheZabbixTemplateReadsWhatTheMetricsSay(): void
    {
        $token = $this->app->apiTokens()->create('Zabbix', ['metrics'], '', null)['token'];
        $read = $this->app->handle(new Request('GET', '/api/v1/metrics', '', headers: ['authorization' => 'Bearer ' . $token]));
        self::assertSame(200, $read->status);
        $metrics = json_decode($read->body, true);
        $export = json_decode((string) file_get_contents(LUMOS_ROOT . '/../docs/zabbix-template-lumos.json'), true);
        self::assertIsArray($metrics);
        self::assertIsArray($export);
        $template = $export['zabbix_export']['templates'][0];

        $keys = array_column($template['items'], 'key');
        $read = 0;
        foreach ($template['items'] as $item) {
            if (($item['master_item']['key'] ?? null) !== 'lumos.metrics') {
                continue;
            }
            $value = $metrics;
            foreach (explode('.', substr($item['preprocessing'][0]['parameters'][0], 2)) as $step) {
                self::assertIsArray($value);
                self::assertArrayHasKey($step, $value, $item['key'] . ' reads a key the metrics have.');
                $value = $value[$step];
            }
            self::assertTrue(is_int($value) || is_string($value), $item['key'] . ' reads a value.');
            $read++;
            foreach ($item['triggers'] ?? [] as $trigger) {
                preg_match_all('~/' . preg_quote($template['template'], '~') . '/([^,)]+)~', $trigger['expression'], $used);
                self::assertSame([], array_diff($used[1], $keys), $trigger['name'] . ' watches items of the template.');
            }
        }
        self::assertGreaterThan(10, $read);

        preg_match_all('/"uuid": "([^"]+)"/', (string) file_get_contents(LUMOS_ROOT . '/../docs/zabbix-template-lumos.json'), $uuids);
        self::assertSame($uuids[1], array_unique($uuids[1]), 'Each uuid is used once.');
        foreach ($uuids[1] as $uuid) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{12}4[0-9a-f]{3}[89ab][0-9a-f]{15}$/', $uuid, 'A version 4 uuid, no dashes.');
        }
    }

    public function testTheAdminAnswersOnlyToListedAddresses(): void
    {
        $this->signIn('owner');
        $refused = $this->post('/admin/security', ['admin_addresses' => '203.0.113.7', 'trusted_proxies' => '']);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('Your address, 127.0.0.1, is not on the list.', $refused->body);
        self::assertSame(422, $this->post('/admin/security', ['admin_addresses' => 'nonsense', 'trusted_proxies' => ''])->status);

        $saved = $this->post('/admin/security', ['admin_addresses' => "127.0.0.1\n203.0.113.0/24", 'trusted_proxies' => '']);
        self::assertSame('/admin/security', $saved->header('Location'));
        $from = fn (App $app, string $ip): int => $app->handle(new Request('GET', '/admin/login', '', remoteAddr: $ip))->status;
        self::assertSame(403, $from($this->app, '198.51.100.1'));
        self::assertNotSame(403, $from($this->app, '203.0.113.9'));
        self::assertSame(200, $this->get('/admin/security')->status);

        $wayBack = new App(LUMOS_ROOT, Config::fromArray(['admin_allowlist' => false] + self::configValues()));
        self::assertNotSame(403, $from($wayBack, '198.51.100.1'), 'The config file turns the list off.');
    }

    public function testACopyFromGitHasNoFileListToCheck(): void
    {
        $this->signIn('owner');

        self::assertSame('/admin/packages', $this->post('/admin/packages/files', [])->header('Location'));
        $page = $this->get('/admin/packages')->body;
        self::assertStringContainsString('This copy of Lumos has no file list to check against.', $page);
        self::assertStringContainsString('The files have not been checked yet.', $page);
    }

    public function testAdministratorsCannotOpenOwners(): void
    {
        $owner = $this->createUser('owner');
        $this->signIn('admin');

        self::assertSame(200, $this->get('/admin/users')->status);
        self::assertSame(403, $this->get('/admin/users/' . $owner)->status);
    }

    public function testSensitiveChangesAskToConfirmFirst(): void
    {
        $this->signIn('admin');
        $this->app->session()->set('auth.confirmed_at', time() - 3600);

        $response = $this->app->handle(new Request('POST', '/admin/users', '', body: [
            Csrf::FIELD => $this->app->csrf()->token(),
            'name' => 'New Person',
            'email' => 'new@example.com',
        ]));

        self::assertSame(302, $response->status);
        self::assertSame('/admin/confirm', $response->header('Location'));
        self::assertNull(self::$db->value("SELECT id FROM users WHERE email = 'new@example.com'"));
    }

    public function testChangesNeedTheFormToken(): void
    {
        $this->signIn('admin');

        self::assertSame(419, $this->app->handle(new Request('POST', '/admin/logout', ''))->status);
    }

    public function testOnlyTheUploadChecksItsOwnToken(): void
    {
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $own = [];
        foreach ($this->app->router->routes() as $route) {
            if ($route->option('csrf', true) === false) {
                $own[] = $route->pattern;
            }
        }

        self::assertSame(['/admin/media'], $own, 'A route that turns the check off must check the token itself, with a test that it does.');
    }

    public function testALockedAccountStopsTheSecondStep(): void
    {
        $user = $this->app->users()->find($this->createUser('admin')) ?? self::fail();
        $secret = Totp::generateSecret();
        $this->twoFactor()->enableTotp($user, $secret, Totp::code($secret, time() - 60), time() - 60);
        $this->get('/admin/login');
        $step = $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'correct horse battery staple']);
        self::assertSame('/admin/login/verify', $step->header('Location'));

        // Wrong codes from other browsers lock the account.
        $throttle = new Throttle(self::$db, $this->app->crypto(), $this->app->log);
        for ($i = 0; $i < 5; $i++) {
            $throttle->record('admin@example.com', '203.0.113.50', false);
        }
        $verify = $this->post('/admin/login/verify', ['code' => Totp::code($secret, time())]);

        self::assertSame('/admin/login', $verify->header('Location'), 'Even the right code waits.');
        self::assertNull(self::$db->value('SELECT id FROM user_sessions LIMIT 1'));
    }

    public function testAnotherSpellingOfTheAddressSharesItsAttempts(): void
    {
        $this->createUser('owner');
        $throttle = new Throttle(self::$db, $this->app->crypto(), $this->app->log);
        for ($i = 0; $i < 5; $i++) {
            $throttle->record('owner@example.com', '203.0.113.50', false);
        }
        $this->get('/admin/login');

        // The database finds the account with an accent too; the attempts must count for it as well.
        $response = $this->post('/admin/login', ['email' => 'ówner@example.com', 'password' => 'correct horse battery staple']);
        self::assertSame(429, $response->status);
    }

    public function testASignInLinkStopsWhenItWouldGiveMore(): void
    {
        $roles = new Roles(self::$db);
        $users = $this->app->users();
        $people = $roles->create('People', 'Looks after accounts.', ['users.manage', 'content.view']);
        $issuer = $users->find($users->create('people@example.com', 'People', $people, 'correct horse battery staple')) ?? self::fail();
        $viewer = $users->find($this->createUser('viewer')) ?? self::fail();
        $link = LoginController::passwordLink($this->app->crypto(), $viewer, $issuer);
        self::assertSame(200, $this->get($link)->status);

        $users->setRoleAndStatus($viewer->id, (int) $roles->idOf('admin'), true);
        $promoted = $this->get($link);
        self::assertSame(302, $promoted->status, 'The viewer became an administrator, which the issuer may not manage.');
        self::assertSame('/admin/login', $promoted->header('Location'));
    }

    public function testAWaitingChangeStaysWithWhoStartedIt(): void
    {
        $admin = $this->signIn('admin');
        $this->app->session()->set('auth.confirmed_at', time() - 3600);
        $waiting = $this->post('/admin/users', ['name' => 'New Person', 'email' => 'new@example.com']);
        self::assertSame('/admin/confirm', $waiting->header('Location'));
        $this->post('/admin/logout', []);

        // The next person in this browser confirms; nothing is offered to them.
        $this->signIn('owner');
        self::assertSame('/admin', $this->get('/admin/confirm')->header('Location'));

        $this->app->session()->set('confirm.pending', ['user_id' => $admin, 'path' => '/admin/users', 'body' => []]);
        self::assertSame('/admin', $this->get('/admin/confirm')->header('Location'), 'A change left by someone else.');
        self::assertNull(self::$db->value("SELECT id FROM users WHERE email = 'new@example.com'"));
    }

    public function testGuessingTheCurrentPasswordSignsOut(): void
    {
        $this->signIn('admin');
        $change = fn (int $i): Response => $this->post('/admin/account/password', [
            'current_password' => 'wrong guess ' . $i,
            'new_password' => 'a brand new passphrase',
        ]);
        for ($i = 1; $i < 5; $i++) {
            self::assertSame(422, $change($i)->status);
        }

        self::assertSame('/admin/login', $change(5)->header('Location'));
        self::assertSame(302, $this->get('/admin')->status, 'Signed out.');
    }

    public function testAnAccountWithoutAPasswordGetsItsFirstOnlyFromALink(): void
    {
        // As Microsoft sign-in or Nox support make it.
        $id = $this->app->users()->create('editor@example.com', 'Editor', (int) (new Roles(self::$db))->idOf('editor'));
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'entra');
        self::assertStringContainsString('Ask an administrator for a link to set your password.', $this->get('/admin/account')->body);
        $set = $this->post('/admin/account/password', ['new_password' => 'a brand new passphrase']);
        self::assertSame(403, $set->status);
        self::assertNull(self::$db->value('SELECT password_hash FROM users WHERE id = ?', [$id]), 'A taken-over session gets no password.');
    }

    public function testTheAdminSearchShowsOnlyWhatTheRoleMaySee(): void
    {
        $this->findable();
        $this->signIn('viewer');

        $page = $this->find('kawa');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('Kawa poranna', $page->body);
        self::assertStringNotContainsString('/admin/pages/', $page->body, 'a viewer may not change the page');
        self::assertStringNotContainsString('kawa.jpg', $page->body);
        self::assertStringNotContainsString('kawa.nowak@example.com', $page->body);
    }

    public function testTheAdminSearchFindsContentFilesAndPeople(): void
    {
        $id = $this->findable();
        $this->signIn('admin');

        $page = $this->find('KAWA');
        self::assertStringContainsString('/admin/pages/' . $id, $page->body);
        self::assertStringContainsString('kawa.jpg', $page->body);
        self::assertStringContainsString('kawa.nowak@example.com', $page->body);
        self::assertStringContainsString('Nothing found', $this->find('100%')->body, 'a percent sign is a letter, not a wildcard');
        self::assertStringContainsString('Kawa poranna', $this->find('/kawa-poranna')->body, 'the address is searched too');
    }

    /** A page, a file and a person to find; the page's id. */
    private function findable(): int
    {
        $this->app->users()->create('kawa.nowak@example.com', 'Kawa Nowak', (int) (new Roles(self::$db))->idOf('author'));
        self::$db->insert('media', [
            'path' => '2026/12/kawa.jpg', 'filename' => 'kawa.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 1, 'height' => 1,
            'created_at' => '2026-12-17 10:00:00',
        ]);

        return $this->app->entries()->create('page', $this->app->contentLocales()[0], ['title' => 'Kawa poranna'], null)->id;
    }

    private function find(string $query): Response
    {
        return $this->app->handle(new Request('GET', '/admin/find', '', query: ['q' => $query]));
    }

    public function testTheLanguageIsSwitchedFromTheMenuWithoutConfirmingAndBackOnTheSameScreen(): void
    {
        $id = $this->signIn('editor');
        $this->app->session()->set('auth.confirmed_at', time() - 3600);

        $response = $this->post('/admin/account/language', ['locale' => 'pl', 'back' => '/admin/pages']);
        self::assertSame(302, $response->status);
        self::assertSame('/admin/pages', $response->header('Location'));
        self::assertSame('pl', self::$db->value('SELECT locale FROM users WHERE id = ?', [$id]));

        $response = $this->post('/admin/account/language', ['locale' => 'xx', 'back' => 'https://example.org/admin']);
        self::assertSame('/admin', $response->header('Location'));
        self::assertNull(self::$db->value('SELECT locale FROM users WHERE id = ?', [$id]));
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, ''));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    private function twoFactor(): TwoFactor
    {
        return new TwoFactor(self::$db, $this->app->users(), $this->app->crypto());
    }

    private function createUser(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);

        return $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
    }

    private function signIn(string $role): int
    {
        $user = $this->app->users()->find($this->createUser($role)) ?? self::fail();
        // The session belongs to a request, so open the sign-in page first, as a browser would.
        $this->get('/admin/login');
        $this->app->auth()->login($user, 'password');

        return $user->id;
    }
}
