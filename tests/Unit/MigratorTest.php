<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testSplitsOnSemicolonsOutsideStrings(): void
    {
        $sql = "-- a comment; with a semicolon\n"
            . "CREATE TABLE a (id INT);\n"
            . "INSERT INTO a VALUES ('x;y', 'it''s', \"q;\", 'back\\';slash');\n"
            . "INSERT INTO `odd;name` VALUES (1)\n";

        self::assertSame([
            'CREATE TABLE a (id INT)',
            "INSERT INTO a VALUES ('x;y', 'it''s', \"q;\", 'back\\';slash')",
            'INSERT INTO `odd;name` VALUES (1)',
        ], Migrator::splitStatements($sql));
    }

    public function testDropsLineCommentsAndKeepsBlockComments(): void
    {
        $sql = "# it's a comment; with a semicolon\n"
            . "CREATE TABLE b (id INT) /* it's; fine */ ENGINE=InnoDB;\n"
            . "/*!40101 SET NAMES utf8mb4 */;\n";

        self::assertSame([
            "CREATE TABLE b (id INT) /* it's; fine */ ENGINE=InnoDB",
            '/*!40101 SET NAMES utf8mb4 */',
        ], Migrator::splitStatements($sql));
    }

    public function testCoreMigrationsAreNamedByTimestamp(): void
    {
        $files = Migrator::files(LUMOS_ROOT . '/database/migrations');
        self::assertNotEmpty($files);
        foreach (array_keys($files) as $name) {
            self::assertMatchesRegularExpression('/^\d{14}_[a-z0-9_]+$/', $name);
        }
    }
}
