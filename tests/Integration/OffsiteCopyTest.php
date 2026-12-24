<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Config;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\RemoteStore;
use Dotify\Lumos\SiteHealth;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Backups copied off the host: the newest few stay, a failure is recorded and never fails the backup. */
#[RunTestsInSeparateProcesses]
final class OffsiteCopyTest extends DatabaseTestCase
{
    private string $folder;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->folder = sys_get_temp_dir() . '/lumos-offsite-' . bin2hex(random_bytes(4));
        mkdir($this->folder . '/uploads', 0777, true);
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

    public function testACopyKeepsTheNewestAndLeavesForeignFilesAlone(): void
    {
        $app = $this->app();
        $store = new FakeRemoteStore([
            'lumos-20270101-000000-aaaaaa.zip', 'lumos-20270102-000000-bbbbbb.zip', 'lumos-20270103-000000-cccccc.zip',
            'lumos-20260101-000000-dddddd.zip', 'notes.txt', 'uploaded-20260101.zip', 'lumos-x.zip',
        ]);
        $app->backupStore = static fn (): RemoteStore => $store;
        $app->remoteCopy()->save($this->sftp(['keep' => '3']));
        $name = $app->backups()->create(1_800_000_000);

        self::assertNull($app->remoteCopy()->copy((string) $app->backups()->file($name), $name, 1_800_000_000));
        self::assertSame([$name], $store->put);
        // The new one is the newest, so it and the two before it stay.
        self::assertSame(['lumos-20270101-000000-aaaaaa.zip', 'lumos-20260101-000000-dddddd.zip'], $store->deleted);
        self::assertSame(['at' => 1_800_000_000, 'ok' => true, 'error' => null, 'code' => 0], $app->remoteCopy()->result());
        self::assertSame('good', (new SiteHealth($app))->checks(1_800_000_000)['offsite']['state']);
    }

    public function testAFailedCopyIsRecordedAndTheBackupStays(): void
    {
        $app = $this->app();
        $store = new FakeRemoteStore([]);
        $store->fail = new LumosException('The server refused the sign-in.');
        $app->backupStore = static fn (): RemoteStore => $store;
        $app->remoteCopy()->save($this->sftp([]));

        $name = $app->backups()->create(1_800_000_000);
        $file = (string) $app->backups()->file($name);
        self::assertSame('The server refused the sign-in.', $app->remoteCopy()->copy($file, $name, 1_800_000_000));
        self::assertNotNull($app->backups()->file($name), 'The backup is made.');
        self::assertFalse($app->remoteCopy()->result()['ok'] ?? true);
        $health = (new SiteHealth($app))->checks(1_800_000_000)['offsite'];
        self::assertSame(['problem', 1_800_000_000], [$health['state'], $health['value']]);

        $store->fail = new \RuntimeException('boom');
        self::assertSame('The copy failed.', $app->remoteCopy()->copy($file, $name, 1_800_000_100));
    }

    public function testWithoutATargetTheCheckIsGood(): void
    {
        $app = $this->app();
        self::assertNull($app->remoteCopy()->copy('none.zip', 'lumos-1.zip', 1_800_000_000));
        self::assertSame(['good', null], array_values((new SiteHealth($app))->checks(1_800_000_000)['offsite']));
        $app->remoteCopy()->save($this->sftp([]));
        self::assertSame('warning', (new SiteHealth($app))->checks(1_800_000_000)['offsite']['state'], 'Set, and never copied.');
    }

    public function testS3ListsAndDeletesOldCopies(): void
    {
        $app = $this->app();
        $calls = [];
        $app->sendBackup = function (string $method, string $url, array $headers, ?string $file) use (&$calls): array {
            $calls[] = $method . ' ' . $url;
            $listing = '<ListBucketResult><IsTruncated>false</IsTruncated>'
                . '<Contents><Key>strona/lumos-20270101-000000-aaaaaa.zip</Key></Contents>'
                . '<Contents><Key>strona/lumos-20270102-000000-bbbbbb.zip</Key></Contents>'
                . '<Contents><Key>strona/lumos-20270103-000000-eeeeee.zip</Key></Contents>'
                . '<Contents><Key>strona/deep/lumos-20260101-000000-cccccc.zip</Key></Contents></ListBucketResult>';

            return [$method === 'GET' ? 200 : 204, $listing];
        };
        $app->remoteCopy()->save([
            'target' => 's3', 's3_endpoint' => 'http://127.0.0.1:9000', 's3_region' => 'us-east-1', 's3_bucket' => 'kopie',
            's3_prefix' => 'strona', 's3_key' => 'AKIA', 's3_secret' => 'sekret', 'keep' => '1',
        ]);
        $name = 'lumos-20270103-000000-eeeeee.zip';

        self::assertNull($app->remoteCopy()->copy($this->folder . '/backups/x.zip', $name, 1_800_000_000));
        self::assertSame([
            'PUT http://127.0.0.1:9000/kopie/strona/' . $name,
            'GET http://127.0.0.1:9000/kopie?list-type=2&prefix=strona%2F',
            'DELETE http://127.0.0.1:9000/kopie/strona/lumos-20270102-000000-bbbbbb.zip',
            'DELETE http://127.0.0.1:9000/kopie/strona/lumos-20270101-000000-aaaaaa.zip',
        ], $calls);
    }

    public function testSecretsAreEncryptedAtRest(): void
    {
        $app = $this->app();
        $app->remoteCopy()->save([
            'target' => 's3', 's3_endpoint' => 'https://s3.example.com', 's3_region' => 'eu-1', 's3_bucket' => 'kopie',
            's3_key' => 'AKIA', 's3_secret' => 'sekretny-klucz',
        ]);
        $app->remoteCopy()->save($this->sftp(['sftp_password' => 'hasło-sftp']));
        $stored = (string) self::$db->value("SELECT GROUP_CONCAT(value) FROM settings WHERE name LIKE 'backups.%'");
        self::assertStringNotContainsString('sekretny-klucz', $stored);
        self::assertStringNotContainsString('hasło-sftp', $stored);
        self::assertSame('hasło-sftp', $app->settings()->secret('backups.sftp_password'));
        self::assertSame('abcdef0123456789abcdef0123456789abcdef01', $app->settings()->string('backups.sftp_fingerprint'));
        self::assertSame('sekretny-klucz', $app->settings()->secret('backups.s3_secret'));
    }

    public function testSettingsAreValidatedWhereTheyEnter(): void
    {
        $app = $this->app();
        $s3 = [
            'target' => 's3', 's3_endpoint' => 'https://s3.example.com', 's3_region' => 'eu-1', 's3_bucket' => 'kopie', 's3_key' => 'AKIA',
            's3_secret' => 'sekret',
        ];
        $bad = [
            'endpoint' => [['s3_endpoint' => 'http://s3.example.com'], 's3_endpoint'],
            'bucket' => [['s3_bucket' => 'Kopie_!'], 's3_bucket'],
            'prefix' => [['s3_prefix' => '../x'], 's3_prefix'],
            'keep low' => [['keep' => '0'], 'keep'],
            'keep high' => [['keep' => '91'], 'keep'],
            'port' => [['sftp_port' => '70000'] + $this->sftp([]), 'sftp_port'],
            'host' => [['sftp_host' => 'not a host'] + $this->sftp([]), 'sftp_host'],
            'fingerprint' => [['sftp_fingerprint' => 'abc'] + $this->sftp([]), 'sftp_fingerprint'],
            'no fingerprint' => [['sftp_fingerprint' => ''] + $this->sftp([]), 'sftp_fingerprint'],
            'secret' => [['s3_secret' => ''], 's3_secret'],
        ];
        foreach ($bad as $case => [$change, $field]) {
            try {
                $app->remoteCopy()->save($change + $s3);
                self::fail($case . ' passed');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey($field, $exception->errors, $case);
            }
        }
        $app->remoteCopy()->save(['s3_endpoint' => 'http://localhost:9000', 'keep' => '90'] + $s3);
        self::assertSame(90, $app->remoteCopy()->keep());

        // The stored secret stays for the same place, and is asked for again at another.
        $app->remoteCopy()->save(['s3_secret' => '', 's3_endpoint' => 'http://localhost:9000'] + $s3);
        self::assertSame('sekret', $app->settings()->secret('backups.s3_secret'));
        try {
            $app->remoteCopy()->save(['s3_secret' => '', 's3_endpoint' => 'https://other.example.com'] + $s3);
            self::fail('A moved endpoint kept the secret');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('s3_secret', $exception->errors);
        }
        $app->remoteCopy()->save($this->sftp([]));
        try {
            $app->remoteCopy()->save($this->sftp(['sftp_host' => 'other.example.com', 'sftp_password' => '']));
            self::fail('A moved host kept the password');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('sftp_password', $exception->errors);
        }
    }

    /**
     * @param array<string, string> $change
     * @return array<string, string>
     */
    private function sftp(array $change): array
    {
        return $change + [
            'target' => 'sftp', 'sftp_host' => 'sftp.example.com', 'sftp_user' => 'jan', 'sftp_password' => 'hasło', 'keep' => '7',
            'sftp_fingerprint' => 'AB:CD:EF:01:23:45:67:89:AB:CD:EF:01:23:45:67:89:AB:CD:EF:01',
        ];
    }

    private function app(): App
    {
        $app = new App(LUMOS_ROOT, Config::fromArray([
            'db' => self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ]), $this->folder . '/uploads');
        $app->backupsDirectory = $this->folder . '/backups';

        return $app;
    }
}
