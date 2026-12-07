<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Security\WebAuthn\Cbor;
use Dotify\Lumos\Security\WebAuthn\WebAuthnException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CborTest extends TestCase
{
    public function testDecodesSupportedTypes(): void
    {
        self::assertSame(0, Cbor::decode("\x00"));
        self::assertSame(500, Cbor::decode("\x19\x01\xf4"));
        self::assertSame(-1, Cbor::decode("\x20"));
        self::assertSame(-257, Cbor::decode("\x39\x01\x00"));
        self::assertSame("\x01\x02", Cbor::decode("\x42\x01\x02"));
        self::assertSame('héllo', Cbor::decode("\x66h\xc3\xa9llo"));
        self::assertSame([1, [2]], Cbor::decode("\x82\x01\x81\x02"));
        self::assertSame([1 => 'a', -2 => true], Cbor::decode("\xa2\x01\x61a\x21\xf5"));
        self::assertTrue(Cbor::decode("\xf5"));
        self::assertFalse(Cbor::decode("\xf4"));
        self::assertNull(Cbor::decode("\xf6"));
    }

    public function testDecodeFirstAdvancesOffset(): void
    {
        $offset = 1;
        self::assertSame(7, Cbor::decodeFirst("\xff\x07\x08", $offset));
        self::assertSame(2, $offset);
    }

    public function testAllowsNestingToSixteen(): void
    {
        self::assertIsArray(Cbor::decode(str_repeat("\x81", 16) . "\x00"));
    }

    /** @return array<string, array{string}> */
    public static function malformed(): array
    {
        return [
            'empty' => [''],
            'truncated argument' => ["\x19\x01"],
            'truncated string' => ["\x45abc"],
            'truncated array' => ["\x82\x01"],
            'trailing bytes' => ["\x01\x02"],
            'indefinite byte string' => ["\x5f\x41a\xff"],
            'indefinite array' => ["\x9f\x01\xff"],
            'indefinite map' => ["\xbf\x01\x02\xff"],
            'tag' => ["\xc1\x1a\x51\x4b\x67\xb0"],
            'float' => ["\xf9\x3c\x00"],
            'undefined' => ["\xf7"],
            'simple value' => ["\xf0"],
            'reserved length' => ["\x1c"],
            'nesting depth 17' => [str_repeat("\x81", 17) . "\x00"],
            'duplicate map key' => ["\xa2\x01\x02\x01\x03"],
            'duplicate across int and text' => ["\xa2\x01\x02\x611\x03"],
            'array key' => ["\xa1\x81\x01\x02"],
            'huge byte string length' => ["\x5b\x7f\xff\xff\xff\xff\xff\xff\xff"],
            'huge array count' => ["\x9a\x7f\xff\xff\xff"],
            'array of 1025 items' => ["\x99\x04\x01" . str_repeat("\x00", 1025)],
            'uint64 beyond int' => ["\x1b\xff\xff\xff\xff\xff\xff\xff\xff"],
            'invalid utf-8' => ["\x62\xc3\x28"],
        ];
    }

    #[DataProvider('malformed')]
    public function testRejectsMalformedInput(string $bytes): void
    {
        $this->expectException(WebAuthnException::class);
        Cbor::decode($bytes);
    }

    public function testAllowsExactlyMaxItems(): void
    {
        self::assertCount(1024, Cbor::decode("\x99\x04\x00" . str_repeat("\x00", 1024)));
    }
}
