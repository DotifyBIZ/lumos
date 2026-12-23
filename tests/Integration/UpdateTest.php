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
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** After an update, the admin waits on the database update screen until an administrator applies the changes. */
#[RunTestsInSeparateProcesses]
final class UpdateTest extends DatabaseTestCase
{
    private const LAST = '20261209000300_rename_content_blocks_to_body';

    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Dotify');
        $this->app->settings()->set('site.locale', 'pl');
    }

    public function testTheAdminWaitsForTheUpdate(): void
    {
        $this->signIn('viewer');
        self::assertSame(200, $this->get('/admin')->status, 'Nothing waits while the database is up to date.');

        $this->undoLast();
        $refused = $this->get('/admin');
        self::assertSame(503, $refused->status, 'Only an administrator can update.');
        self::assertStringContainsString('administrator', $refused->body);
        $roles = new Roles(self::$db);
        $this->signIn('settings', $roles->create('Settings', '', ['content.view', 'settings.manage']));
        self::assertSame(503, $this->get('/admin')->status, 'Changing settings is not applying updates.');
        $this->signIn('updates', $roles->create('Updates', '', ['content.view', 'system.update']));
        self::assertSame('/admin/update', $this->get('/admin')->header('Location'), 'Applying updates is.');

        $this->signIn('admin');
        $redirect = $this->get('/admin/pages');
        self::assertSame(302, $redirect->status);
        self::assertSame('/admin/update', $redirect->header('Location'));
        $screen = $this->get('/admin/update');
        self::assertSame(200, $screen->status);
        self::assertStringContainsString('Zmiany w sposobie, w jaki Lumos przechowuje dane.', $screen->body, 'No summary of its own.');
        $headers = ['accept' => 'application/json'];
        $json = $this->app->handle(new Request('GET', '/admin/media/library', '', headers: $headers, cookies: $this->cookies()));
        self::assertSame(503, $json->status);
    }

    public function testTheButtonAppliesTheChanges(): void
    {
        $this->undoLast();
        $this->signIn('admin');

        $done = $this->post('/admin/update');
        self::assertSame(302, $done->status);
        self::assertSame('/admin', $done->header('Location'));
        self::assertSame([], $this->app->pendingMigrations());
        self::assertNotNull(self::$db->value("SHOW COLUMNS FROM content LIKE 'body'"));
        self::assertSame('system.database_updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
        self::assertSame(200, $this->get('/admin')->status);
        self::assertSame(302, $this->get('/admin/update')->status, 'Nothing left to do: back to the dashboard.');
    }

    public function testAFailedChangeIsReportedAndStaysPending(): void
    {
        // Pending, but the column was already renamed: the change fails.
        self::$db->delete('schema_migrations', ['version' => self::LAST]);
        $this->signIn('admin');

        $failed = $this->post('/admin/update');
        self::assertSame('/admin/update', $failed->header('Location'));
        self::assertArrayHasKey(self::LAST, $this->app->pendingMigrations());
        self::assertTrue(self::$db->lock('lumos_update'), 'The lock is let go.');
        self::$db->unlock('lumos_update');
    }

    public function testALockHoldsWithinThisDatabaseOnly(): void
    {
        $other = Database::connect(self::databaseConfig());
        self::assertTrue(self::$db->lock('lumos_update'));
        self::assertFalse($other->lock('lumos_update'), 'A second request to the same site waits.');
        self::assertSame(1, (int) $other->value("SELECT IS_FREE_LOCK('lumos_update')"), 'Another site on the server does not.');
        self::$db->unlock('lumos_update');
        self::assertTrue($other->lock('lumos_update'));
        $other->unlock('lumos_update');
    }

    public function testAMigrationSaysWhatItChanges(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lumos');
        file_put_contents($file, "-- History.\n-- Summary: Each saved version of a page is kept.\nCREATE TABLE x (id INT);\n");
        self::assertSame('Each saved version of a page is kept.', Migrator::summary($file));
        file_put_contents($file, "CREATE TABLE x (id INT);\n");
        self::assertNull(Migrator::summary($file));
        unlink($file);
    }

    /** Takes the last migration back, as if Lumos had been updated and its database had not. */
    private function undoLast(): void
    {
        self::$db->run('ALTER TABLE content CHANGE COLUMN body blocks MEDIUMTEXT NOT NULL');
        self::$db->delete('schema_migrations', ['version' => self::LAST]);
    }

    private function signIn(string $role, ?int $roleId = null): void
    {
        $roleId ??= (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, '', cookies: $this->cookies()));
    }

    private function post(string $path): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()]));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
