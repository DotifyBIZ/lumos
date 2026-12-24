<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Backups;
use Dotify\Lumos\Config;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Backups: made, kept, restored onto an empty install, and copied off the host. */
#[RunTestsInSeparateProcesses]
final class BackupsTest extends DatabaseTestCase
{
    private string $folder;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->folder = sys_get_temp_dir() . '/lumos-backups-' . bin2hex(random_bytes(4));
        mkdir($this->folder . '/uploads/2026/12', 0777, true);
        mkdir($this->folder . '/backups');
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($this->folder);
    }

    public function testABackupRestoresOntoAnEmptyInstallWithAnotherKey(): void
    {
        $app = $this->app('k');
        $app->entries()->create('page', $app->contentLocales()[0], ['title' => 'O nas', 'status' => Entries::PUBLISHED], null);
        $app->settings()->setSecret('mail.smtp_password', 'tajne');
        (new Roles(self::$db))->seedDefaults(Permissions::keys($app->events));
        $role = (int) (new Roles(self::$db))->idOf('owner');
        $owner = $app->users()->create('owner@example.com', 'Właścicielka', $role, 'correct horse battery staple');
        $app->users()->setTotp($owner, 'JBSWY3DPEHPK3PXP');
        $app->settings()->set('site.url', 'https://st.example.com');
        file_put_contents($this->folder . '/uploads/2026/12/kawa.txt', 'kawa');
        file_put_contents($this->folder . '/uploads/.htaccess', 'rules');

        $name = $app->backups()->create(time());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->folder . '/backups/' . $name));
        self::assertNotFalse($zip->locateName('uploads/2026/12/kawa.txt'));
        self::assertFalse($zip->locateName('uploads/.htaccess'), 'the folder\'s own rules are not part of it');
        $zip->close();

        // An empty install: a fresh database, other files, another app key.
        self::dropAllTables();
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        unlink($this->folder . '/uploads/2026/12/kawa.txt');
        file_put_contents($this->folder . '/uploads/2026/12/obce.txt', 'obce');
        $empty = $this->app('x');
        $empty->settings()->set('site.url', 'https://example.com');

        self::assertTrue($empty->backups()->restore($name), 'what the old key encrypted is dropped');
        $restored = $this->app('x');
        self::assertNotNull($restored->entries()->findByPath($restored->contentLocales()[0], '/o-nas'));
        self::assertSame('kawa', file_get_contents($this->folder . '/uploads/2026/12/kawa.txt'));
        self::assertFileDoesNotExist($this->folder . '/uploads/2026/12/obce.txt');
        self::assertSame('rules', file_get_contents($this->folder . '/uploads/.htaccess'));
        self::assertFalse($restored->settings()->hasSecret('mail.smtp_password'));
        self::assertNull(self::$db->value('SELECT totp_secret FROM users WHERE id = ?', [$owner]));
        self::assertNotNull($restored->users()->find($owner)?->passwordHash, 'the password still signs in');
        self::assertSame('https://example.com', $restored->settings()->string('site.url'), 'the address stays this host\'s');
    }

    public function testASiteWithModuleMigrationsRestoresItsOwnBackup(): void
    {
        $app = $this->app('k');
        // A module records its migrations as "key:version", which sorts after every core version.
        self::$db->run('INSERT INTO schema_migrations (version, applied_at) VALUES (?, NOW())', ['calculator:20261218000000_calculators']);
        $name = $app->backups()->create(time());

        $app->backups()->restore($name);
        self::assertSame(
            'calculator:20261218000000_calculators',
            self::$db->value("SELECT version FROM schema_migrations WHERE version LIKE 'calculator:%'"),
        );
    }

    public function testWithTheSameKeySecretsAreKept(): void
    {
        $app = $this->app('k');
        $app->settings()->setSecret('mail.smtp_password', 'tajne');
        $name = $app->backups()->create(time());
        $app->settings()->setSecret('mail.smtp_password', 'inne');

        $keys = self::foreignKeys();
        self::assertFalse($app->backups()->restore($name));
        self::assertSame('tajne', $this->app('k')->settings()->secret('mail.smtp_password'));
        self::assertSame($keys, self::foreignKeys(), 'the foreign keys come back with their names');
        self::assertSame(array_keys(self::snapshot()), array_keys(self::snapshot(true)), 'no working table is left');
    }

    public function testARestoreThatFailsHalfwayLeavesTheDatabaseAsItWas(): void
    {
        $app = $this->app('k');
        $name = $app->backups()->create(time());
        $app->entries()->create('page', $app->contentLocales()[0], ['title' => 'Po kopii', 'status' => Entries::PUBLISHED], null);
        $before = self::snapshot();
        $keys = self::foreignKeys();
        $zip = new \ZipArchive();
        $zip->open($this->folder . '/backups/' . $name);
        $lines = explode("\n", (string) $zip->getFromName('database.sql'));
        $zip->close();

        $cases = [
            'a statement that fails' => ['INSERT INTO `api_tokens` VALUES (', \PDOException::class],
            'a statement of its own' => ['DROP TABLE `users`;', ValidationException::class],
        ];
        foreach ($cases as $case => [$bad, $expected]) {
            // The bad line comes after some tables are loaded already.
            $broken = $lines;
            array_splice($broken, intdiv(count($broken), 2), 0, [$bad]);
            $file = $this->folder . '/backups/broken.zip';
            copy($this->folder . '/backups/' . $name, $file);
            $zip->open($file);
            $zip->addFromString('database.sql', implode("\n", $broken));
            $zip->close();
            try {
                $app->backups()->restore('broken.zip');
                self::fail('Restored a backup with ' . $case);
            } catch (\PDOException | ValidationException $exception) {
                self::assertInstanceOf($expected, $exception, $case);
            }
            self::assertSame($before, self::snapshot(true), $case);
            self::assertSame($keys, self::foreignKeys(), $case);
        }
    }

    public function testABackupAndARestoreNeverRunTogether(): void
    {
        $app = $this->app('k');
        $name = $app->backups()->create(time());
        // Another request holds the lock, on its own connection.
        self::assertTrue(self::$db->lock('lumos_backup'));
        $runs = ['backup' => fn () => $app->backups()->create(time()), 'restore' => fn () => $app->backups()->restore($name)];
        try {
            foreach ($runs as $case => $run) {
                try {
                    $run();
                    self::fail('A ' . $case . ' ran under the lock');
                } catch (ValidationException $exception) {
                    self::assertSame('A backup or a restore is already running. Try again in a few minutes.', $exception->first());
                }
            }
        } finally {
            self::$db->unlock('lumos_backup');
        }
        self::assertFalse($app->backups()->restore($name), 'the lock is let go');
    }

    public function testOnlyALumosBackupWithPlainNamesIsTaken(): void
    {
        $app = $this->app('k');
        $manifest = (string) json_encode(['lumos' => 'backup', 'format' => 1]);
        foreach (
            [
                'escapes the folder' => ['manifest.json' => $manifest, 'database.sql' => '', 'uploads/../index.php' => '<?php'],
                'replaces its rules' => ['manifest.json' => $manifest, 'database.sql' => '', 'uploads/.htaccess' => ''],
                'has no manifest' => ['database.sql' => '', 'uploads/a.txt' => ''],
                'is something else' => ['manifest.json' => $manifest, 'database.sql' => '', 'index.php' => '<?php'],
            ] as $case => $entries
        ) {
            $file = $this->zip($entries);
            try {
                $app->backups()->keep($file, 'cudza.zip');
                self::fail('Taken a zip that ' . $case);
            } catch (ValidationException) {
                self::assertFileDoesNotExist($this->folder . '/backups/cudza.zip', $case);
            }
        }

        $later = (string) json_encode(['lumos' => 'backup', 'schema' => '99991231000000_later']);
        $newer = $this->zip(['manifest.json' => $later, 'database.sql' => '']);
        $name = $app->backups()->keep($newer, 'nowsza.zip');
        $this->expectException(ValidationException::class);
        $app->backups()->restore($name);
    }

    public function testTheNewestAreKeptAndOneAboutToBeRestoredStays(): void
    {
        $backups = $this->app('k')->backups();
        // Made in the past, the oldest first; the next ones are made now.
        $past = time() - 100_000;
        $first = $backups->create($past);
        touch($this->folder . '/backups/' . $first, $past);
        for ($i = 1; $i < Backups::KEEP; $i++) {
            touch($this->folder . '/backups/' . $backups->create($past + $i), $past + $i);
        }
        $backups->create(time(), $first);
        self::assertCount(Backups::KEEP + 1, $backups->all(), 'the one about to be restored stays');

        $backups->create(time() + 1);
        self::assertCount(Backups::KEEP, $backups->all());
        self::assertNull($backups->file($first));
    }

    public function testACopyGoesToS3OrWebDav(): void
    {
        $url = '';
        $first = '';
        $status = 200;
        $app = $this->app('k');
        $app->sendBackup = function (string $method, string $address, array $headers, ?string $file) use (&$url, &$first, &$status): array {
            if ($method === 'GET') {
                return [200, '<ListBucketResult></ListBucketResult>'];
            }
            $url = $address;
            $first = (string) ($headers[0] ?? '');

            return [$status, ''];
        };
        $file = $this->zip(['a.txt' => 'a']);

        $app->remoteCopy()->save([
            'target' => 's3', 's3_endpoint' => 'https://s3.eu-central-1.example.com', 's3_region' => 'eu-central-1',
            's3_bucket' => 'kopie', 's3_prefix' => '/strona/', 's3_key' => 'AKIA', 's3_secret' => 'sekret',
        ]);
        self::assertNull($app->remoteCopy()->copy($file, 'lumos-1.zip', 1_800_000_000));
        self::assertSame('https://s3.eu-central-1.example.com/kopie/strona/lumos-1.zip', $url);
        $credential = 'Authorization: AWS4-HMAC-SHA256 Credential=AKIA/20270115/eu-central-1/s3/aws4_request,';
        self::assertStringStartsWith($credential, $first);

        $app->remoteCopy()->save([
            'target' => 'webdav', 'webdav_url' => 'https://dav.example.com/kopie/', 'webdav_user' => 'jan', 'webdav_password' => 'hasło',
        ]);
        self::assertNull($app->remoteCopy()->copy($file, 'lumos-2.zip', 1_800_000_000));
        self::assertSame('https://dav.example.com/kopie/lumos-2.zip', $url);
        self::assertSame('Authorization: Basic ' . base64_encode('jan:hasło'), $first);
        self::assertSame('sekret', $app->settings()->secret('backups.s3_secret'), 'a secret left empty is kept');

        $status = 403;
        self::assertSame('The server refused the copy.', $app->remoteCopy()->copy($file, 'lumos-3.zip', 1_800_000_000));
        self::assertSame(403, $app->remoteCopy()->result()['code'] ?? null, 'a refused copy is recorded, not thrown');

        $this->expectException(ValidationException::class);
        $app->remoteCopy()->save(['target' => 'webdav', 'webdav_url' => 'http://dav.example.com/', 'webdav_user' => 'jan']);
    }
    private function app(string $key): App
    {
        $app = new App(LUMOS_ROOT, Config::fromArray([
            'db' => self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat($key, 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ]), $this->folder . '/uploads');
        $app->backupsDirectory = $this->folder . '/backups';

        return $app;
    }

    /**
     * Every table with its rows; a restore's working tables only when $all.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function snapshot(bool $all = false): array
    {
        $tables = [];
        foreach (self::$db->all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $row) {
            $table = (string) array_values($row)[0];
            if ($all || preg_match('/^_(restore|old)_/', $table) !== 1) {
                $tables[$table] = self::$db->all('SELECT * FROM `' . $table . '`');
            }
        }
        ksort($tables);

        return $tables;
    }

    /** @return list<array<string, mixed>> */
    private static function foreignKeys(): array
    {
        return self::$db->all(
            'SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() ORDER BY CONSTRAINT_NAME',
        );
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $file = $this->folder . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $file;
    }
}
