<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\Controllers\InstallController;
use Dotify\Lumos\Database\Migrator;

/** The database the installer accepts: an empty one, or one where an install of Lumos stopped before its owner. */
final class InstallTest extends DatabaseTestCase
{
    public function testOnlyAnEmptyDatabaseOrAnUnfinishedInstallIsUsed(): void
    {
        self::assertNull(InstallController::taken(self::$db));

        self::$db->run('CREATE TABLE wp_posts (id INT PRIMARY KEY)');
        self::assertSame('This database holds the tables of another app. Use an empty database.', InstallController::taken(self::$db));
        self::$db->run('DROP TABLE wp_posts');

        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        self::assertNull(InstallController::taken(self::$db), 'an install that stopped before its owner runs again');

        $when = '2026-01-01 00:00:00';
        $role = self::$db->insert('roles', [
            'slug' => 'owner', 'name' => 'Owner', 'permissions' => '[]', 'created_at' => $when, 'updated_at' => $when,
        ]);
        self::$db->insert('users', [
            'email' => 'owner@example.com', 'name' => 'Owner', 'role_id' => $role, 'password_hash' => 'x',
            'created_at' => $when, 'updated_at' => $when,
        ]);
        self::assertSame('This database already holds a Lumos site. Use an empty database.', InstallController::taken(self::$db));
    }
}
