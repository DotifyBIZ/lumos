<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Utils\Ip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IpTest extends TestCase
{
    /** @return list<array{string, string, bool}> */
    public static function cases(): array
    {
        return [
            ['192.168.1.10', '192.168.1.10', true],
            ['192.168.1.10', '192.168.1.0/24', true],
            ['192.168.2.10', '192.168.1.0/24', false],
            ['10.1.2.3', '10.0.0.0/8', true],
            ['172.16.5.4', '172.16.0.0/12', true],
            ['172.32.0.1', '172.16.0.0/12', false],
            ['2001:db8::1', '2001:db8::/32', true],
            ['2001:db9::1', '2001:db8::/32', false],
            ['2001:db8::1', '192.168.0.0/16', false],
            ['not-an-ip', '0.0.0.0/0', false],
            ['8.8.8.8', '0.0.0.0/0', true],
            ['8.8.8.8', '8.8.8.0/33', false],
            ['8.8.8.8', '10.0.0.0/', false],
            ['8.8.8.8', '10.0.0.0/x', false],
            ['8.8.8.8', '10.0.0.0/-1', false],
        ];
    }

    #[DataProvider('cases')]
    public function testMatches(string $ip, string $range, bool $expected): void
    {
        self::assertSame($expected, Ip::matches($ip, $range));
    }

    public function testValidatesRanges(): void
    {
        self::assertTrue(Ip::isValidRange('203.0.113.0/24'));
        self::assertTrue(Ip::isValidRange('2001:db8::/48'));
        self::assertFalse(Ip::isValidRange('203.0.113.0/40'));
        self::assertFalse(Ip::isValidRange('example.com'));
    }
}
