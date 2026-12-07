<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Security\RecoveryCodes;
use PHPUnit\Framework\TestCase;

final class RecoveryCodesTest extends TestCase
{
    public function testGeneratesFormattedUniqueCodes(): void
    {
        $codes = RecoveryCodes::generate();

        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[2-9a-hjkmnp-z]{5}-[2-9a-hjkmnp-z]{5}$/', $code);
        }
        self::assertCount(3, RecoveryCodes::generate(3));
    }

    public function testNormalise(): void
    {
        self::assertSame('abcde23456', RecoveryCodes::normalise(' ABCDE-23456 '));
        self::assertSame('abcde23456', RecoveryCodes::normalise("abc de\t2345-6"));
        self::assertSame('', RecoveryCodes::normalise('abcde-0o1il'));
        self::assertSame('', RecoveryCodes::normalise('abcde-23456!'));
        self::assertSame('', RecoveryCodes::normalise(''));
    }

    public function testGeneratedCodesSurviveNormalise(): void
    {
        foreach (RecoveryCodes::generate(5) as $code) {
            self::assertSame(str_replace('-', '', $code), RecoveryCodes::normalise(strtoupper($code)));
        }
    }
}
