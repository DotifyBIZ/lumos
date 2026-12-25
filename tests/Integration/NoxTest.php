<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\Compare;
use Dotify\Lumos\Nox;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class NoxTest extends DatabaseTestCase
{
    private const SITE = '/api/nox/v1/site';

    private App $app;

    /** Where this test's site keeps its modules, backups and uploads. */
    private string $folder;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->folder = sys_get_temp_dir() . '/lumos-nox-' . bin2hex(random_bytes(4));
        mkdir($this->folder . '/uploads', 0777, true);
        $this->app = new App(LUMOS_ROOT, self::config(), $this->folder . '/uploads');
        $this->app->packagesRoot = $this->folder;
        $this->app->modulesDirectory = $this->folder . '/modules';
        $this->app->backupsDirectory = $this->folder . '/backups';
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->settings()->set('site.url', 'https://example.com');
    }

    public function testNoxListsTheSiteWithItsVersions(): void
    {
        self::assertSame(404, $this->signed('anything', 'n0nce-0000000001')->status, 'Not connected: not there.');

        $this->signIn();
        $made = $this->app->handle(new Request('POST', '/admin/nox', '', body: [Csrf::FIELD => $this->app->csrf()->token()]));
        self::assertSame(200, $made->status);
        self::assertSame(1, preg_match('/id="nox-key" value="([A-Za-z0-9_-]{43})"/', $made->body, $found), 'No key shown.');
        $key = $found[1] ?? '';
        self::assertStringContainsString('value="https://example.com/api/nox/v1"', $made->body);
        self::assertSame($key, $this->app->settings()->secret(Nox::SECRET));
        self::assertStringNotContainsString($key, (string) self::$db->value("SELECT value FROM settings WHERE name = 'nox.secret'"));
        self::assertStringNotContainsString($key, $this->app->handle(new Request('GET', '/admin/nox', ''))->body, 'Shown once.');

        $site = $this->signed($key, 'n0nce-0000000002');
        self::assertSame(200, $site->status, $site->body);
        $data = json_decode($site->body, true);
        self::assertIsArray($data);
        self::assertSame([App::VERSION, PHP_VERSION], [$data['versions']['lumos'], $data['versions']['php']]);
        self::assertSame('https://example.com', $data['site']['url']);
        self::assertSame('default', $data['theme']['key']);
        self::assertIsArray($data['modules']);
        self::assertArrayHasKey('database_updates_pending', $data['health']);
        self::assertSame(
            ['php', 'database', 'disk', 'backup', 'offsite', 'task', 'mail', 'cache', 'sign_ins', 'migrations', 'images'],
            array_keys($data['health']['checks']),
        );
        self::assertSame(['good', PHP_VERSION], [$data['health']['checks']['php']['state'], $data['health']['checks']['php']['value']]);
        self::assertSame('problem', $data['health']['checks']['backup']['state'], 'No backup was made.');
        self::assertSame(0, $data['health']['checks']['migrations']['value']);
        self::assertSame(['pages_total' => 0, 'pages_signed_off' => 0, 'needs_work' => 0], $data['migration']);

        // Pages the import brought in, one of them signed off: what the migration checklist reads.
        foreach ([1, 2] as $source) {
            $page = $this->app->entries()->create('page', $this->app->contentLocales()[0], ['title' => 'Strona ' . $source], null);
            self::$db->run(
                "INSERT INTO import_map (site, kind, source_id, target_id, data, imported_at)
                 VALUES ('old.example.com', 'page', ?, ?, '{}', ?)",
                [$source, $page->id, Database::now()],
            );
            if ($source === 1) {
                (new Compare(self::$db))->set($page->id, Compare::MATCHES, '', (int) self::$db->value('SELECT MIN(id) FROM users'));
            }
        }
        $again = json_decode($this->signed($key, 'n0nce-0000000009')->body, true);
        self::assertSame(['pages_total' => 2, 'pages_signed_off' => 1, 'needs_work' => 0], $again['migration']);
    }

    public function testOnlyAFreshSignedRequestIsAnswered(): void
    {
        $key = $this->app->nox()->connect(time());
        self::assertSame(200, $this->signed($key, 'n0nce-0000000001')->status);
        self::assertSame(401, $this->signed($key, 'n0nce-0000000001')->status, 'Sent twice.');
        self::assertSame(401, $this->signed('a-wrong-key', 'n0nce-0000000003')->status);
        self::assertSame(401, $this->signed($key, 'n0nce-0000000004', time() - Nox::WINDOW - 1)->status, 'Too old.');
        self::assertSame(401, $this->signed($key, 'n0nce-0000000005', time() + Nox::WINDOW + 1)->status, 'From the future.');
        self::assertSame(401, $this->signed($key, 'short')->status);
        self::assertSame(401, $this->app->handle(new Request('GET', self::SITE, ''))->status, 'Not signed.');

        $this->app->nox()->disconnect();
        self::assertSame(404, $this->signed($key, 'n0nce-0000000006')->status);
    }

    public function testAPushedModuleGoesInAfterABackupAndCanBeTakenBack(): void
    {
        $key = $this->withHello();
        $pushed = $this->push($key, $this->hello('2.0.0', 'CREATE TABLE hello_things (id INT PRIMARY KEY)'), 'CHG-1');
        self::assertSame(200, $pushed->status, $pushed->body);
        self::assertSame(['kind' => 'module', 'key' => 'hello', 'version' => '2.0.0'], json_decode($pushed->body, true)['package']);
        self::assertStringContainsString('2.0.0', (string) file_get_contents($this->folder . '/modules/hello/module.json'));
        self::assertTrue($this->hasTable('hello_things'));
        self::assertCount(1, $this->app->backups()->all(), 'A backup first.');
        self::assertSame('package.installed', $this->app->audit()->recent(1)[0]['action']);

        self::assertSame(404, $this->push($key, '', 'CHG-0', '/api/nox/v1/rollback')->status, 'Only the last one.');
        $back = $this->push($key, '', 'CHG-1', '/api/nox/v1/rollback');
        self::assertSame(200, $back->status, $back->body);
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->folder . '/modules/hello/module.json'));
        self::assertFalse($this->hasTable('hello_things'), 'The database is as before the update.');
        self::assertSame(404, $this->push($key, '', 'CHG-1', '/api/nox/v1/rollback')->status, 'Once.');
    }

    public function testBackupsAreListedAndRestored(): void
    {
        $key = $this->app->nox()->connect(time());
        $backups = $this->app->backups();
        $name = $backups->create(time());
        $list = $this->push($key, '', '', '/api/nox/v1/backups', 'GET');
        self::assertSame(200, $list->status, $list->body);
        $first = json_decode($list->body, true)['backups'][0];
        self::assertSame($name, $first['name']);
        self::assertIsInt($first['size']);
        self::assertIsInt($first['created']);

        $restore = fn (string $backup, string $change): Response => $this->push(
            $key,
            '',
            $change,
            '/api/nox/v1/restore',
            'POST',
            ['backup' => $backup],
        );
        self::assertSame(400, $restore($name, '')->status);
        self::assertSame(404, $restore('nope.zip', 'CHG-1')->status);
        self::assertSame(404, $restore('not-a-backup.txt', 'CHG-1')->status);

        $done = $restore($name, 'CHG-2');
        self::assertSame(200, $done->status, $done->body);
        $body = json_decode($done->body, true);
        self::assertSame([$name, 'CHG-2'], [$body['restored'], $body['change']]);
        self::assertNotNull($backups->file($body['before']));
        self::assertSame('backup.restored', $this->app->audit()->recent(1)[0]['action']);
    }

    public function testAPushedUpdateThatFailsIsTakenBack(): void
    {
        $key = $this->withHello();
        $broken = $this->push($key, $this->hello('2.0.0', "CREATE TABLE hello_half (id INT);\nTHIS IS NOT SQL"), 'CHG-2');
        self::assertSame(500, $broken->status);
        self::assertSame('rolled_back', json_decode($broken->body, true)['error']['code']);
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->folder . '/modules/hello/module.json'));
        self::assertFalse($this->hasTable('hello_half'), 'A change that failed halfway is undone.');
        self::assertSame('nox.update_failed', $this->app->audit()->recent(1)[0]['action']);

        $this->app->fetchSelf = static fn (): array => [500, 'Fatal error'];
        self::assertSame(500, $this->push($key, $this->hello('2.0.0', 'CREATE TABLE hello_things (id INT)'), 'CHG-3')->status);
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->folder . '/modules/hello/module.json'));
        self::assertFalse($this->hasTable('hello_things'), 'The site broke after it: taken back.');

        self::assertSame(422, $this->push($key, $this->hello('2.0.0', ''), '')->status, 'No change record.');
        self::assertSame(422, $this->push($key, 'not a zip', 'CHG-4')->status);
        self::assertCount(2, $this->app->backups()->all(), 'One for each update tried; none for a refused one.');
    }

    public function testSupportSignsInOnceFromASignedLink(): void
    {
        $link = fn (string $key, string $email, int $time): string => $this->link($key, $email, $time);
        self::assertSame(404, $this->open($link('anything', 'ania@dotify.biz', time()))->status, 'Not connected: not there.');
        $key = $this->app->nox()->connect(time());

        $first = $link($key, 'ania@dotify.biz', time());
        self::assertSame('/admin', $this->open($first)->headers['Location'] ?? null);
        $user = $this->app->auth()->user();
        self::assertSame(['ania@dotify.biz', Roles::ADMIN], [$user?->email, $user?->roleSlug]);
        self::assertSame(200, $this->app->handle(new Request('GET', '/admin', ''))->status, 'Signed in.');
        self::assertSame('nox.support_signed_in', $this->app->audit()->recent(1)[0]['action']);
        self::assertSame(401, $this->open($first)->status, 'Once.');

        self::assertSame(401, $this->open($link($key, 'ania@dotify.biz', time() - Nox::WINDOW - 1))->status, 'Expired.');
        self::assertSame(401, $this->open(str_replace('ania', 'ola', $link($key, 'ania@dotify.biz', time())))->status, 'Changed.');
        self::assertSame(302, $this->open($link($key, 'ania@dotify.biz', time()))->status, 'Again, with a new link.');
        self::assertCount(1, array_filter($this->app->users()->all(), static fn ($one): bool => $one->email === 'ania@dotify.biz'));

        $this->signIn();
        self::assertSame(403, $this->open($link($key, 'owner@example.com', time()))->status, 'Not anyone else.');
        $this->app->users()->setRoleAndStatus((int) $user?->id, (int) $user?->roleId, false);
        self::assertSame(403, $this->open($link($key, 'ania@dotify.biz', time()))->status, 'Not when turned off.');
    }

    public function testOnlyOwnersHoldTheKey(): void
    {
        $this->signIn(Roles::ADMIN);
        self::assertSame(403, $this->app->handle(new Request('GET', '/admin/nox', ''))->status);
    }

    private function signed(string $key, string $nonce, ?int $time = null): Response
    {
        $time ??= time();

        return $this->app->handle(new Request('GET', self::SITE, '', headers: [
            'x-nox-time' => (string) $time,
            'x-nox-nonce' => $nonce,
            'x-nox-signature' => Nox::sign($key, $time, $nonce, 'GET', self::SITE, ''),
        ]));
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            foreach (is_dir($path) ? array_diff(scandir($path) ?: [], ['.', '..']) : [] as $item) {
                $remove($path . '/' . $item);
            }
            is_dir($path) ? @rmdir($path) : @unlink($path);
        };
        $remove($this->folder);
        self::$db->run('DROP TABLE IF EXISTS hello_things');
        self::$db->run('DROP TABLE IF EXISTS hello_half');
    }

    /** The module hello 1.0.0, turned on, with the site read back in the same process after an update. */
    private function withHello(): string
    {
        mkdir($this->folder . '/modules/hello', 0777, true);
        file_put_contents($this->folder . '/modules/hello/module.json', '{"name": "Hello", "version": "1.0.0"}');
        file_put_contents($this->folder . '/modules/hello/module.php', '<?php return static function (): void {};');
        $this->app->modules()->enable('hello');
        $this->app->fetchSelf = function (string $url, array $headers): array {
            self::assertSame('https://example.com' . self::SITE, $url);
            $named = [];
            foreach ($headers as $header) {
                [$name, $value] = explode(': ', $header, 2);
                $named[strtolower($name)] = $value;
            }
            $site = $this->app->handle(new Request('GET', self::SITE, '', headers: $named));

            return [$site->status, $site->body];
        };

        return $this->app->nox()->connect(time());
    }

    private function hello(string $version, string $migration): string
    {
        $file = $this->folder . '/hello-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        $zip->addFromString('hello/module.json', '{"name": "Hello", "version": "' . $version . '"}');
        $zip->addFromString('hello/module.php', '<?php return static function (): void {};');
        if ($migration !== '') {
            $zip->addFromString('hello/database/migrations/20990101000000_hello.sql', $migration);
        }
        $zip->close();

        return (string) file_get_contents($file);
    }

    /** @param array<string, string> $more */
    private function push(
        string $key,
        string $zip,
        string $change,
        string $path = '/api/nox/v1/update',
        string $method = 'POST',
        array $more = [],
    ): Response {
        $time = time();
        $nonce = bin2hex(random_bytes(12));
        $query = ($change === '' ? [] : ['change' => $change]) + $more;
        $target = $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return $this->app->handle(new Request($method, $path, '', query: $query, headers: [
            'x-nox-time' => (string) $time,
            'x-nox-nonce' => $nonce,
            'x-nox-signature' => Nox::sign($key, $time, $nonce, $method, $target, $zip),
        ], rawBody: $zip));
    }

    /** A sign-in link as Nox makes it: the query in this order, signed over the path and all of it but the signature. */
    private function link(string $key, string $email, int $time): string
    {
        $nonce = bin2hex(random_bytes(12));
        $query = http_build_query(['email' => $email, 'name' => 'Ania', 'time' => $time, 'nonce' => $nonce], '', '&', PHP_QUERY_RFC3986);

        return '/admin/nox/support?' . $query . '&signature=' . Nox::sign($key, $time, $nonce, 'GET', '/admin/nox/support?' . $query, '');
    }

    private function open(string $link): Response
    {
        [$path, $query] = explode('?', $link, 2);
        parse_str($query, $params);

        return $this->app->handle(new Request('GET', $path, '', query: array_filter($params, 'is_string', ARRAY_FILTER_USE_KEY)));
    }

    private function hasTable(string $name): bool
    {
        $sql = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?';

        return (int) self::$db->value($sql, [$name]) === 1;
    }

    private function signIn(string $role = 'owner'): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
