<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\Config;
use Dotify\Lumos\Database\Database;
use PHPUnit\Framework\TestCase;

/**
 * Tests that need a real MySQL or MariaDB. Each test class starts from an empty
 * database: every table is dropped first. Point it at a throwaway database with
 * LUMOS_TEST_DB_HOST, _PORT, _NAME, _USER and _PASSWORD. Without one the tests
 * are skipped, unless LUMOS_TEST_DB_REQUIRED=1, as in CI, where they fail.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected static Database $db;

    public static function setUpBeforeClass(): void
    {
        try {
            self::$db = Database::connect(self::databaseConfig());
        } catch (\PDOException $exception) {
            if (getenv('LUMOS_TEST_DB_REQUIRED') === '1') {
                throw $exception;
            }
            self::markTestSkipped('No test database: ' . $exception->getMessage());
        }
        self::dropAllTables();
    }

    /** @return array{host: string, port: int, name: string, user: string, password: string, socket: string} */
    protected static function databaseConfig(): array
    {
        return [
            'host' => (string) (getenv('LUMOS_TEST_DB_HOST') ?: '127.0.0.1'),
            'port' => (int) (getenv('LUMOS_TEST_DB_PORT') ?: 3306),
            'name' => (string) (getenv('LUMOS_TEST_DB_NAME') ?: 'lumos_test'),
            'user' => (string) (getenv('LUMOS_TEST_DB_USER') ?: 'root'),
            'password' => (string) (getenv('LUMOS_TEST_DB_PASSWORD') ?: ''),
            'socket' => '',
        ];
    }

    protected static function config(): Config
    {
        return Config::fromArray(self::configValues());
    }

    /** @return array<string, mixed> */
    protected static function configValues(): array
    {
        return [
            'db' => self::databaseConfig(),
            'app_key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'token_pepper' => 'base64:' . base64_encode(str_repeat('p', 32)),
        ];
    }

    protected static function dropAllTables(): void
    {
        self::$db->run('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::$db->all('SHOW TABLES') as $row) {
            $table = (string) array_values($row)[0];
            if (preg_match('/^[a-z0-9_]+$/', $table) === 1) {
                self::$db->run('DROP TABLE `' . $table . '`');
            }
        }
        self::$db->run('SET FOREIGN_KEY_CHECKS = 1');
    }
}
