<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Auth\TwoFactor;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Security\Totp;

final class AuthTest extends DatabaseTestCase
{
    private static App $app;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        self::$app = new App(LUMOS_ROOT, self::config());
    }

    protected function setUp(): void
    {
        (new Roles(self::$db))->seedDefaults(Permissions::keys(self::$app->events));
    }

    public function testFiveWrongPasswordsLockTheAccountForAWhile(): void
    {
        $throttle = new Throttle(self::$db, self::$app->crypto(), self::$app->log);
        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($throttle->isBlocked('locked@example.com', '198.51.100.1'));
            $throttle->record('locked@example.com', '198.51.100.1', false);
        }

        self::assertTrue($throttle->isBlocked('LOCKED@example.com', '203.0.113.9'), 'From any address, in any case.');
        self::assertFalse($throttle->isBlocked('other@example.com', '203.0.113.9'));
        self::assertStringNotContainsString(
            'locked@example.com',
            (string) self::$db->value('SELECT GROUP_CONCAT(email_hash) FROM login_attempts'),
            'Attempts keep no email address.',
        );
    }

    public function testAnAppCodeWorksOnce(): void
    {
        $user = $this->user('totp@example.com');
        $twoFactor = $this->twoFactor();
        $secret = Totp::generateSecret();
        $now = 1_800_000_000;

        self::assertTrue($twoFactor->enableTotp($user, $secret, Totp::code($secret, $now), $now));
        $user = self::$app->users()->find($user->id) ?? self::fail();
        self::assertTrue($twoFactor->isEnabled($user));

        self::assertFalse($twoFactor->verifyTotp($user, Totp::code($secret, $now), $now), 'The code that turned it on is spent.');
        $next = Totp::code($secret, $now + 30);
        self::assertTrue($twoFactor->verifyTotp($user, $next, $now + 30));
        self::assertFalse($twoFactor->verifyTotp($user, $next, $now + 30), 'A code works once.');
        self::assertFalse($twoFactor->verifyTotp($user, Totp::code($secret, $now), $now + 30), 'An older code no longer works.');
    }

    public function testARecoveryCodeWorksOnce(): void
    {
        $user = $this->user('recovery@example.com');
        $twoFactor = $this->twoFactor();
        $codes = $twoFactor->newRecoveryCodes($user);

        self::assertTrue($twoFactor->useRecoveryCode($user, $codes[0]));
        self::assertFalse($twoFactor->useRecoveryCode($user, $codes[0]));
        self::assertSame(count($codes) - 1, $twoFactor->remainingRecoveryCodes($user));
        self::assertFalse($twoFactor->useRecoveryCode($this->user('other-recovery@example.com'), $codes[1]), 'Codes belong to one user.');

        $twoFactor->newRecoveryCodes($user);
        self::assertFalse($twoFactor->useRecoveryCode($user, $codes[1]), 'New codes replace the old ones.');
    }

    public function testPasswordsNeedTwelveCharactersAndNotTheEmail(): void
    {
        $users = self::$app->users();
        foreach (['short', 'person@example.com'] as $bad) {
            try {
                $users->assertPassword($bad, 'person@example.com');
                self::fail("\"$bad\" was accepted.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $users->assertPassword('a few unrelated words', 'person@example.com');
    }

    public function testBuiltInRolesAndRolesInUseStay(): void
    {
        $roles = new Roles(self::$db);
        $custom = $roles->create('Proofreader', 'Reads before it goes out.', ['content.view']);
        self::$app->users()->create('proofreader@example.com', 'Proof Reader', $custom);

        foreach ([(int) $roles->idOf('editor'), $custom] as $id) {
            try {
                $roles->delete($id);
                self::fail("Role $id was deleted.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $empty = $roles->create('Unused', '', []);
        $roles->delete($empty);
        self::assertNull($roles->find($empty));
    }

    public function testAnIpv6NetworkSharesOneBudget(): void
    {
        $throttle = new Throttle(self::$db, self::$app->crypto(), self::$app->log);
        for ($i = 1; $i <= 30; $i++) {
            $throttle->record("spray$i@example.com", '2001:db8:1:2::' . dechex($i), false);
        }
        self::assertTrue($throttle->isBlocked('fresh@example.com', '2001:db8:1:2:ffff::1'), 'Same /64.');
        self::assertFalse($throttle->isBlocked('fresh@example.com', '2001:db8:1:3::1'), 'Next /64.');

        for ($i = 1; $i <= 15; $i++) {
            $throttle->record("mapped$i@example.com", '::ffff:192.0.2.9', false);
            $throttle->record("plain$i@example.com", '192.0.2.9', false);
        }
        self::assertTrue($throttle->isBlocked('fresh@example.com', '192.0.2.9'), 'An IPv4-mapped address is the IPv4 one.');
    }

    public function testTheStandInHashCostsAsMuchAsARealOne(): void
    {
        $user = $this->user('cost@example.com');

        self::assertSame(password_get_info((string) $user->passwordHash), password_get_info(Users::dummyHash()));
    }

    public function testManagingRolesStaysWithAdministrators(): void
    {
        $roles = new Roles(self::$db);
        $known = Permissions::keys(self::$app->events);
        $helper = $roles->create('Helper', '', ['content.view', Roles::ADMIN_PERMISSION]);
        self::assertSame(['content.view'], $roles->find($helper)['permissions'] ?? null);

        $roles->setPermissions($helper, ['content.view', Roles::ADMIN_PERMISSION], $known);
        self::assertSame(['content.view'], $roles->find($helper)['permissions'] ?? null);

        $admin = (int) $roles->idOf(Roles::ADMIN);
        $roles->setPermissions($admin, ['content.view'], $known);
        self::assertSame(['content.view', Roles::ADMIN_PERMISSION], $roles->find($admin)['permissions'] ?? null);
    }

    public function testATurnedOffModuleKeepsItsPermissionsOnRoles(): void
    {
        $roles = new Roles(self::$db);
        $known = Permissions::keys(self::$app->events);
        $role = $roles->create('Shop keeper', '', []);
        $roles->setPermissions($role, ['shop.orders'], [...$known, 'shop.orders']);
        $roles->setPermissions($role, ['content.view', 'shop.orders'], $known);

        self::assertSame(['content.view', 'shop.orders'], $roles->find($role)['permissions'] ?? null);
    }

    private function user(string $email): User
    {
        $roleId = (int) (new Roles(self::$db))->idOf('editor');
        $id = self::$app->users()->create($email, 'Test User', $roleId, 'correct horse battery staple');

        return self::$app->users()->find($id) ?? self::fail();
    }

    private function twoFactor(): TwoFactor
    {
        return new TwoFactor(self::$db, self::$app->users(), self::$app->crypto());
    }
}
