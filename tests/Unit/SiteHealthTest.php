<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\SiteHealth;
use PHPUnit\Framework\TestCase;

final class SiteHealthTest extends TestCase
{
    public function testFreeDiskIsJudgedByItsThresholds(): void
    {
        $state = static fn (?int $free): string => SiteHealth::state($free, SiteHealth::DISK_WARNING, SiteHealth::DISK_PROBLEM);

        self::assertSame('good', $state(null), 'A host that does not say is not a problem.');
        self::assertSame('good', $state(SiteHealth::DISK_WARNING));
        self::assertSame('warning', $state(SiteHealth::DISK_WARNING - 1));
        self::assertSame('warning', $state(SiteHealth::DISK_PROBLEM));
        self::assertSame('problem', $state(SiteHealth::DISK_PROBLEM - 1));
    }

    public function testBackupAgeIsJudgedByItsThresholds(): void
    {
        $state = static fn (?int $age): string => SiteHealth::ageState($age, SiteHealth::BACKUP_WARNING, SiteHealth::BACKUP_PROBLEM);

        self::assertSame('good', $state(SiteHealth::BACKUP_WARNING - 1));
        self::assertSame('warning', $state(SiteHealth::BACKUP_WARNING));
        self::assertSame('warning', $state(SiteHealth::BACKUP_PROBLEM - 1));
        self::assertSame('problem', $state(SiteHealth::BACKUP_PROBLEM));
        self::assertSame('problem', $state(null), 'No backup at all.');
    }

    public function testFailedSignInsAreJudgedByTheirThresholds(): void
    {
        $state = static fn (int $count): string => SiteHealth::ageState($count, SiteHealth::SIGN_INS_WARNING, SiteHealth::SIGN_INS_PROBLEM);

        self::assertSame('good', $state(0));
        self::assertSame('warning', $state(SiteHealth::SIGN_INS_WARNING));
        self::assertSame('problem', $state(SiteHealth::SIGN_INS_PROBLEM));
    }
}
