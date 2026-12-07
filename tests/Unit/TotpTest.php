<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Security\Totp;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    // "12345678901234567890" in base32: the RFC 4226 and RFC 6238 test secret.
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testMatchesRfc4226AppendixDValues(): void
    {
        $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];
        foreach ($expected as $counter => $code) {
            self::assertSame($code, Totp::code(self::SECRET, $counter * 30));
        }
    }

    public function testMatchesRfc6238AppendixBSha1Vectors(): void
    {
        // The RFC lists 8 digits; the 6-digit code is their last six.
        $vectors = [59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924',
            2000000000 => '279037', 20000000000 => '353130'];
        foreach ($vectors as $time => $code) {
            self::assertSame($code, Totp::code(self::SECRET, $time));
        }
    }

    public function testGeneratesBase32Secret(): void
    {
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', Totp::generateSecret());
        self::assertNotSame(Totp::generateSecret(), Totp::generateSecret());
    }

    public function testRejectsInvalidSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Totp::code('not base32!', 59);
    }

    public function testVerifyWindowEdges(): void
    {
        $now = 1111111109; // step 37037036
        $step = intdiv($now, 30);
        self::assertSame($step, Totp::verify(self::SECRET, Totp::code(self::SECRET, $now), $now));
        self::assertSame($step - 1, Totp::verify(self::SECRET, Totp::code(self::SECRET, $now - 30), $now));
        self::assertSame($step + 1, Totp::verify(self::SECRET, Totp::code(self::SECRET, $now + 30), $now));
        self::assertNull(Totp::verify(self::SECRET, Totp::code(self::SECRET, $now - 60), $now));
        self::assertNull(Totp::verify(self::SECRET, Totp::code(self::SECRET, $now + 60), $now));
    }

    public function testVerifyRejectsReplay(): void
    {
        $now = 1111111109;
        $step = intdiv($now, 30);
        $code = Totp::code(self::SECRET, $now);

        self::assertNull(Totp::verify(self::SECRET, $code, $now, $step));
        self::assertNull(Totp::verify(self::SECRET, Totp::code(self::SECRET, $now - 30), $now, $step));
        self::assertSame($step + 1, Totp::verify(self::SECRET, Totp::code(self::SECRET, $now + 30), $now, $step));
    }

    public function testACodeOfTwoStepsWorksOnce(): void
    {
        // With the RFC secret, 769717 is the code of both the step before and the step after this one.
        $now = 56295194 * 30;
        $first = Totp::verify(self::SECRET, '769717', $now);

        self::assertSame(56295195, $first);
        self::assertNull(Totp::verify(self::SECRET, '769717', $now, $first));
    }

    public function testVerifyStripsSpacesAndRejectsBadInput(): void
    {
        $now = 1111111109;
        self::assertSame(intdiv($now, 30), Totp::verify(self::SECRET, '081 804', $now));
        foreach (['', '81804', '0818040', 'abcdef', '08180x', '٠٨١٨٠٤'] as $bad) {
            self::assertNull(Totp::verify(self::SECRET, $bad, $now));
        }
    }

    public function testUri(): void
    {
        self::assertSame(
            'otpauth://totp/Lumos%20CMS:a%40b.test?secret=ABC&issuer=Lumos%20CMS&algorithm=SHA1&digits=6&period=30',
            Totp::uri('ABC', 'a@b.test', 'Lumos CMS'),
        );
    }
}
