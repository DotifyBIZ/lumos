<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Auth\TwoFactor;
use Dotify\Lumos\Auth\User;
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
