<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Utils\Slug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SlugTest extends TestCase
{
    /** @return list<array{string, int, string}> */
    public static function cases(): array
    {
        return [
            ['Zażółć gęślą jaźń', 80, 'zazolc-gesla-jazn'],
            ['ŁÓDŹ', 80, 'lodz'],
            ['Straße & Œuvre', 80, 'strasse-oeuvre'],
            ['Hello, World!', 80, 'hello-world'],
            ['  --Already--slugged--  ', 80, 'already-slugged'],
            ['日本語', 80, ''],
            ['alpha beta', 10, 'alpha-beta'],
            ['alpha beta gamma', 10, 'alpha-beta'],
            ['alpha beta gamma', 12, 'alpha-beta'],
            ['abcdefghijkl', 5, 'abcde'],
        ];
    }

    #[DataProvider('cases')]
    public function testMakesUrlSafeNames(string $text, int $max, string $slug): void
    {
        self::assertSame($slug, Slug::make($text, $max));
    }
}
