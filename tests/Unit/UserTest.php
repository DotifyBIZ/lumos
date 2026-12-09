<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testOwnersCanDoEverything(): void
    {
        $owner = self::user(Roles::OWNER, []);

        self::assertTrue($owner->can('anything.at_all'));
        self::assertTrue($owner->mayManage(self::user(Roles::OWNER, [])));
        self::assertTrue($owner->mayGive(['slug' => Roles::OWNER, 'permissions' => []]));
    }

    public function testNobodyManagesOrCreatesSomeoneWhoCanDoMore(): void
    {
        // Someone trusted with users only must not invite an administrator, nor take one over with a sign-in link.
        $hr = self::user('hr', ['users.manage', 'content.view']);
        $admin = self::user('admin', ['users.manage', 'content.view', 'settings.manage']);
        $viewer = self::user('viewer', ['content.view']);

        self::assertFalse($hr->mayManage($admin));
        self::assertFalse($hr->mayGive(['slug' => 'admin', 'permissions' => $admin->permissions]));
        self::assertTrue($hr->mayManage($viewer));
        self::assertTrue($hr->mayManage($hr), 'The same permissions are not more.');
        self::assertTrue($hr->mayGive(['slug' => 'viewer', 'permissions' => ['content.view']]));

        self::assertFalse($admin->mayManage(self::user(Roles::OWNER, [])), 'Only owners manage owners.');
        self::assertFalse($admin->mayGive(['slug' => Roles::OWNER, 'permissions' => []]));
        self::assertTrue($admin->mayManage($hr));
    }

    public function testInitials(): void
    {
        self::assertSame('ŁK', self::user('viewer', [], 'łucja  kowalska nowak')->initials());
        self::assertSame('?', self::user('viewer', [], '  ')->initials());
    }

    /** @param list<string> $permissions */
    private static function user(string $role, array $permissions, string $name = 'Ann Example'): User
    {
        return new User(1, 'ann@example.com', $name, 1, $role, ucfirst($role), $permissions, 'active', null, null, false, null, null);
    }
}
