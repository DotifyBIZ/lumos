<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\AutoUpdate;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Controllers\Admin\PackagesController;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Updates;

/**
 * Database changes are made on their own: as the last step of an update, and on the first request after new code
 * appears. One run at a time; a failure is shown to owners and tried again, and never stops sign-in or the admin.
 */
final class UpdateTest extends DatabaseTestCase
{
    private const LAST = '20261209000300_rename_content_blocks_to_body';

    private const ZIP = Updates::DOWNLOADS . 'v99.0.0/lumos-99.0.0.zip';

    private App $app;

    /** Where this test's site keeps the files an update replaces, and its backups. */
    private string $folder;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->folder = sys_get_temp_dir() . '/lumos-update-' . bin2hex(random_bytes(4));
        mkdir($this->folder . '/uploads', 0777, true);
        $this->app = new App(LUMOS_ROOT, self::config(), $this->folder . '/uploads');
        $this->app->packagesRoot = $this->folder;
        $this->app->backupsDirectory = $this->folder . '/backups';
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Dotify');
        $this->app->settings()->set('site.locale', 'pl');
    }

    public function testNewMigrationsRunOnTheFirstRequestAfterNewCode(): void
    {
        self::assertSame(200, $this->get('/admin/login')->status);
        $this->undoLast();
        self::assertSame(200, $this->get('/admin/login')->status);
        self::assertArrayHasKey(self::LAST, $this->app->pendingMigrations(), 'The folders did not change: nothing is looked for.');

        $this->newCode();
        self::assertSame(200, $this->get('/admin/login')->status);
        self::assertSame([], $this->app->pendingMigrations());
        self::assertNotNull(self::$db->value("SHOW COLUMNS FROM content LIKE 'body'"));
        self::assertSame('system.database_updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
    }

    public function testWhileAnotherRequestMakesTheChangesTheSiteAsksToComeBack(): void
    {
        $this->newCode();
        $other = Database::connect(self::databaseConfig());
        self::assertTrue($other->lock('lumos_migrate'));

        $page = $this->get('/admin/login');
        self::assertSame(503, $page->status);
        self::assertSame('10', $page->header('Retry-After'));
        self::assertStringContainsString('Strona jest aktualizowana.', $page->body);
        $json = $this->app->handle(new Request('GET', '/admin/login', '', headers: ['accept' => 'application/json']));
        self::assertSame('updating', json_decode($json->body, true)['error']['code']);

        $other->unlock('lumos_migrate');
        self::assertSame(200, $this->get('/admin/login')->status);
    }

    public function testAFailureIsShownToOwnersAndTriedAgainLater(): void
    {
        // Pending, but the column was already renamed: the change fails.
        self::$db->delete('schema_migrations', ['version' => self::LAST]);
        $this->newCode();
        self::assertSame(200, $this->get('/admin/login')->status, 'Signing in is never stopped.');
        $failed = $this->app->settings()->get(App::MIGRATION_FAILED);
        self::assertIsArray($failed);
        self::assertSame(self::LAST, $failed['version']);
        self::assertStringContainsString('SQLSTATE', $failed['message']);
        self::assertTrue(self::$db->lock('lumos_migrate'), 'The lock is let go.');
        self::$db->unlock('lumos_migrate');

        $this->signIn('owner');
        $dashboard = $this->get('/admin');
        self::assertSame(200, $dashboard->status);
        self::assertStringContainsString('Zmiana w bazie danych nie powiodła się.', $dashboard->body);
        self::assertSame(200, $this->get('/admin/pages')->status, 'The admin opens; no screen to wait on.');
        self::assertStringContainsString('SQLSTATE', $this->get('/admin/health')->body);
        $screen = $this->get('/admin/update');
        self::assertSame(200, $screen->status);
        self::assertStringContainsString('data-step="database"', $screen->body);
        self::assertStringNotContainsString('data-step="backup"', $screen->body, 'No update ran: only the change shows.');

        // The cause goes away, but it is not tried again yet.
        self::$db->run('ALTER TABLE content CHANGE COLUMN body blocks MEDIUMTEXT NOT NULL');
        $this->get('/admin/login');
        self::assertArrayHasKey(self::LAST, $this->app->pendingMigrations());
        $this->app->settings()->set(App::MIGRATION_FAILED, ['at' => time() - App::RETRY_MIGRATION] + $failed);
        $this->get('/admin/login');
        self::assertSame([], $this->app->pendingMigrations());
        self::assertNull($this->app->settings()->get(App::MIGRATION_FAILED));
    }

    public function testTheOwnerCanTryAFailedChangeAgainAtOnce(): void
    {
        $this->signIn('owner');
        $this->undoLast();
        $this->app->settings()->set(App::MIGRATION_FAILED, ['version' => self::LAST, 'message' => 'Gone away', 'at' => time()]);

        $again = $this->post('/admin/update/database');
        self::assertSame(200, $again->status, $again->body);
        self::assertSame(['version' => App::VERSION], json_decode($again->body, true));
        self::assertSame([], $this->app->pendingMigrations());
        self::assertSame(302, $this->get('/admin/update')->status, 'Nothing left to show.');
    }

    public function testAnUpdateRunsAsStepsAndEndsWithTheDatabase(): void
    {
        $release = $this->release();
        $this->app->fetchUpdate = static function (string $url, ?string $file) use ($release): ?string {
            if ($url === Updates::FEED) {
                return (string) json_encode(['tag_name' => 'v99.0.0', 'assets' => [['browser_download_url' => self::ZIP]]]);
            }

            return $url === self::ZIP && $file !== null && copy($release, $file) ? '' : null;
        };
        $this->signIn('owner');
        $this->post('/admin/packages/check');
        self::assertStringContainsString('href="/admin/update"', $this->get('/admin/packages')->body);
        self::assertStringContainsString('Zaktualizuj do 99.0.0', $this->get('/admin/update')->body);

        $started = $this->post('/admin/update');
        self::assertSame('/admin/update', $started->header('Location'));
        self::assertStringContainsString('"run":true', $this->get('/admin/update')->body);
        self::assertStringContainsString('"run":false', $this->get('/admin/update')->body, 'Once: a reload does not start it again.');

        self::assertSame(200, $this->post('/admin/update/backup')->status);
        self::assertCount(1, $this->app->backups()->all());
        self::assertSame(200, $this->post('/admin/update/download')->status);
        self::assertFileExists($this->folder . '/storage/packages/update.zip');
        $installed = $this->post('/admin/update/install');
        self::assertSame(['version' => '99.0.0'], json_decode($installed->body, true), $installed->body);
        self::assertSame('new', file_get_contents($this->folder . '/index.php'));
        self::assertFileDoesNotExist($this->folder . '/storage/packages/update.zip', 'Nothing is left behind.');
        self::assertNull($this->app->settings()->get(PackagesController::LATEST));

        // The new code brings a database change; the last step makes it.
        $this->undoLast();
        $database = $this->post('/admin/update/database');
        self::assertSame(200, $database->status, $database->body);
        self::assertSame([], $this->app->pendingMigrations());
    }

    public function testAStepThatFailsSaysWhyAndChangesNothing(): void
    {
        $this->app->settings()->set(PackagesController::LATEST, ['version' => '99.0.0', 'zip' => self::ZIP]);
        $this->app->fetchUpdate = static fn (): ?string => null;
        $this->signIn('owner');

        $failed = $this->post('/admin/update/download');
        self::assertSame(422, $failed->status);
        self::assertSame('Nie można teraz pobrać wydania. Spróbuj później.', json_decode($failed->body, true)['error']['message']);
        self::assertFileDoesNotExist($this->folder . '/storage/packages/update.zip');
        self::assertSame(422, $this->post('/admin/update/install')->status, 'Nothing to install.');
        self::assertFileDoesNotExist($this->folder . '/index.php');

        self::assertTrue(self::$db->lock('lumos_update'));
        $busy = $this->post('/admin/update/backup');
        self::assertSame(409, $busy->status, 'One update at a time.');
        self::$db->unlock('lumos_update');
        $other = Database::connect(self::databaseConfig());
        self::assertTrue($other->lock('lumos_update'));
        $elsewhere = "SELECT IS_FREE_LOCK(CONCAT('lumos_update:', MD5('another_site')))";
        self::assertSame(1, (int) $other->value($elsewhere), 'Another site on the server does not wait.');
        $other->unlock('lumos_update');
    }

    public function testAnOwnerCanLetLumosUpdateItself(): void
    {
        $this->offerRelease();
        (new AutoUpdate($this->app))->run(time());
        self::assertFileDoesNotExist($this->folder . '/index.php', 'Off unless the owner switches it on.');
        self::assertCount(0, $this->app->backups()->all());

        $this->signIn('owner');
        $screen = $this->get('/admin/packages')->body;
        self::assertStringContainsString('value="1" data-autosubmit>', $screen, 'The switch saves when flipped.');
        self::assertStringContainsString('<noscript><button', $screen, 'Without the script, a button saves it.');
        $this->post('/admin/packages/automatic', ['automatic' => '1']);
        self::assertTrue($this->app->settings()->bool(AutoUpdate::ON));
        (new AutoUpdate($this->app))->run(time());
        self::assertSame('new', file_get_contents($this->folder . '/index.php'));
        self::assertCount(1, $this->app->backups()->all(), 'A backup first.');
        self::assertNull($this->app->settings()->get(PackagesController::LATEST));
        $last = $this->app->settings()->get(AutoUpdate::LAST);
        self::assertSame([true, '99.0.0', App::VERSION], [$last['ok'] ?? null, $last['version'] ?? null, $last['from'] ?? null]);
        self::assertStringContainsString('Lumos zaktualizował się sam do 99.0.0', $this->get('/admin/packages')->body);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'package.installed'"));
        self::assertTrue(self::$db->lock('lumos_update'), 'The update lock is let go.');
        self::$db->unlock('lumos_update');

        $this->post('/admin/packages/automatic', ['automatic' => '']);
        self::assertFalse($this->app->settings()->bool(AutoUpdate::ON));
    }

    public function testAFailedAutomaticUpdateIsShownAndChangesNothing(): void
    {
        $this->app->settings()->set(AutoUpdate::ON, true);
        $this->app->fetchUpdate = static fn (string $url): ?string => $url === Updates::FEED
            ? (string) json_encode(['tag_name' => 'v99.0.0', 'assets' => [['browser_download_url' => self::ZIP]]])
            : null;
        (new AutoUpdate($this->app))->run(time());
        self::assertFileDoesNotExist($this->folder . '/index.php');
        self::assertFileDoesNotExist($this->folder . '/storage/packages/update.zip', 'Nothing is left behind.');
        $last = $this->app->settings()->get(AutoUpdate::LAST);
        self::assertSame([false, 'The release cannot be downloaded now. Try again later.'], [$last['ok'] ?? null, $last['reason'] ?? null]);
        $this->signIn('owner');
        self::assertStringContainsString('Nie można teraz pobrać wydania. Spróbuj później.', $this->get('/admin/packages')->body);
    }

    public function testASiteNoxManagesNeverUpdatesItself(): void
    {
        $this->offerRelease();
        $this->app->settings()->set(AutoUpdate::ON, true);
        $this->app->nox()->connect(time());
        (new AutoUpdate($this->app))->run(time());
        self::assertFileDoesNotExist($this->folder . '/index.php', 'Nox decides, after an approved change.');

        $this->signIn('owner');
        self::assertStringContainsString('Tę stronę aktualizuje Nox.', $this->get('/admin/packages')->body);
        self::assertStringNotContainsString('name="automatic"', $this->get('/admin/packages')->body);
        $this->post('/admin/packages/automatic', ['automatic' => '']);
        self::assertTrue($this->app->settings()->bool(AutoUpdate::ON), 'Not changed here.');

        // Nor by hand: the release is found, but only Nox installs it.
        $this->post('/admin/packages/check');
        self::assertStringNotContainsString('href="/admin/update"', $this->get('/admin/packages')->body);
        self::assertSame(302, $this->get('/admin/update')->status);
        self::assertSame(403, $this->post('/admin/update/backup')->status);
        self::assertSame(403, $this->post('/admin/update/download')->status);
        self::assertCount(0, $this->app->backups()->all());
    }

    /** The feed offers 99.0.0, and its zip downloads. */
    private function offerRelease(): void
    {
        $release = $this->release();
        $this->app->fetchUpdate = static function (string $url, ?string $file) use ($release): ?string {
            if ($url === Updates::FEED) {
                return (string) json_encode(['tag_name' => 'v99.0.0', 'assets' => [['browser_download_url' => self::ZIP]]]);
            }

            return $url === self::ZIP && $file !== null && copy($release, $file) ? '' : null;
        };
    }

    /** Takes the last migration back, as if Lumos had been updated and its database had not. */
    private function undoLast(): void
    {
        self::$db->run('ALTER TABLE content CHANGE COLUMN body blocks MEDIUMTEXT NOT NULL');
        self::$db->delete('schema_migrations', ['version' => self::LAST]);
    }

    /** As if new code had come: the migration folders are not as the last run found them. */
    private function newCode(): void
    {
        $this->app->settings()->set(App::MIGRATED, 'before the update');
    }

    private function release(): string
    {
        $path = $this->folder . '/release.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('lumos-99.0.0/public/index.php', 'new');
        $zip->addFromString('lumos-99.0.0/public/src/App.php', "<?php const VERSION = '99.0.0';");
        $zip->close();

        return $path;
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $email = $role . bin2hex(random_bytes(3)) . '@example.com';
        $id = $this->app->users()->create($email, ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, '', cookies: $this->cookies()));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body = []): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
