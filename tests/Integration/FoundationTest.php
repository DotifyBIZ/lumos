<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Config;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Settings;

final class FoundationTest extends DatabaseTestCase
{
    public function testMigrationsRunOnceAndInOrder(): void
    {
        $migrator = new Migrator(self::$db);
        $sources = ['' => LUMOS_ROOT . '/database/migrations'];

        $applied = $migrator->migrate($sources);
        self::assertNotEmpty($applied);
        self::assertSame(array_keys(Migrator::files(LUMOS_ROOT . '/database/migrations')), $applied);
        self::assertSame([], $migrator->migrate($sources), 'A second run applies nothing.');
        self::assertSame([], $migrator->pending($sources));
    }

    public function testAMigrationThatFailedHalfwayGoesOnWhereItStopped(): void
    {
        $folder = sys_get_temp_dir() . '/lumos-migrations-' . bin2hex(random_bytes(4));
        mkdir($folder);
        file_put_contents(
            $folder . '/20990101000000_half.sql',
            "-- Summary: Half.\nCREATE TABLE half_a (id INT);\nINSERT INTO half_b (id) VALUES (1);\nCREATE TABLE half_c (id INT);\n",
        );
        $migrator = new Migrator(self::$db);
        $sources = ['half' => $folder];

        try {
            $migrator->migrate($sources);
            self::fail('The second statement fails: half_b is not there.');
        } catch (\PDOException) {
        }
        self::assertArrayHasKey('half:20990101000000_half', $migrator->pending($sources));
        self::assertNull(self::$db->value("SHOW TABLES LIKE 'half_c'"));

        self::$db->run('CREATE TABLE half_b (id INT)');
        self::assertSame(['half:20990101000000_half'], $migrator->migrate($sources), 'half_a is not made twice.');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM half_b'));
        self::assertNotNull(self::$db->value("SHOW TABLES LIKE 'half_c'"));
        self::assertSame([], $migrator->pending($sources));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM schema_migration_progress'));

        self::$db->run('DROP TABLE half_a, half_b, half_c');
        unlink($folder . '/20990101000000_half.sql');
        rmdir($folder);
    }

    public function testWorkAfterTheResponseRunsAtOnceWhenNoResponseIsBeingSent(): void
    {
        $ran = false;
        (new App(LUMOS_ROOT, self::config()))->afterResponse(function () use (&$ran): void {
            $ran = true;
        });
        self::assertTrue($ran, 'Tests and the command line have no response to wait for.');
    }

    public function testSettingsKeepTypesAndEncryptSecrets(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $settings = new Settings(self::$db, new Crypto(str_repeat('k', 32)));

        $settings->set('site.name', 'Zażółć gęślą jaźń');
        $settings->set('security.trusted_proxies', ['10.0.0.0/8']);
        $settings->set('security.hsts', false);
        $settings->setSecret('mail.smtp_password', 'hunter2');

        $fresh = new Settings(self::$db, new Crypto(str_repeat('k', 32)));
        self::assertSame('Zażółć gęślą jaźń', $fresh->string('site.name'));
        self::assertSame(['10.0.0.0/8'], $fresh->list('security.trusted_proxies'));
        self::assertFalse($fresh->bool('security.hsts', true));
        self::assertSame('hunter2', $fresh->secret('mail.smtp_password'));
        self::assertStringNotContainsString(
            'hunter2',
            (string) self::$db->value("SELECT value FROM settings WHERE name = 'mail.smtp_password'"),
        );
    }

    public function testHealthAnswersWithoutTouchingSettings(): void
    {
        self::dropAllTables();
        $app = new App(LUMOS_ROOT, self::config());
        $response = $app->handle(new Request('GET', '/api/v1/health', '', secure: true));

        self::assertSame(200, $response->status);
        self::assertSame('{"status":"ok"}', $response->body);
        self::assertSame("default-src 'none'; frame-ancestors 'none'", $response->header('Content-Security-Policy'));
        // HSTS follows the setting, so it is left out when the settings were never read.
        self::assertNull($response->header('Strict-Transport-Security'));
    }

    public function testTheFirewallRefusesScannersBeforeAnythingRuns(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $probe = new Request('GET', '/wp-login.php', '');

        $refused = (new App(LUMOS_ROOT, self::config()))->handle($probe);
        self::assertSame(403, $refused->status);
        self::assertSame('Forbidden', $refused->body);
        self::assertNotNull($refused->header('X-Request-Id'));

        $off = Config::fromArray([
            'firewall' => false,
            'db' => self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ]);
        self::assertSame(404, (new App(LUMOS_ROOT, $off))->handle($probe)->status, 'The config file turns it off.');
    }

    public function testUnknownPathsAnswer404AndErrorsCarryARequestId(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $app = new App(LUMOS_ROOT, self::config());
        $response = $app->handle(new Request('GET', '/nowhere', '', headers: ['accept' => 'application/json']));

        self::assertSame(404, $response->status);
        self::assertSame('not_found', json_decode($response->body, true)['error']['code'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $response->header('X-Request-Id'));
    }

    public function testAFailedReadIsNeverTakenForEmptySettings(): void
    {
        self::dropAllTables();
        $settings = new Settings(self::$db, new Crypto(str_repeat('k', 32)));

        // Twice: the second read must fail as the first did, not answer with the default.
        foreach ([1, 2] as $try) {
            try {
                $settings->bool('security.hsts', true);
                self::fail('Read ' . $try . ' answered without a settings table.');
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
