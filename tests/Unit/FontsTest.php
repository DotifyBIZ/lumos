<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Media\Fonts;
use PHPUnit\Framework\TestCase;

final class FontsTest extends TestCase
{
    public function testANameIsWhatGoogleFontsWouldCallAFamily(): void
    {
        self::assertSame('Open Sans', Fonts::name('  "Open   Sans" '));
        self::assertNull(Fonts::name('Inter; } body { color: red'));
        self::assertNull(Fonts::name(''));
    }

    public function testOnlyLatinFacesWithAFileOnGoogleAreKept(): void
    {
        $face = static fn (string $subset, string $src, string $weight = '400'): string => "/* {$subset} */\n@font-face {\n"
            . "  font-family: 'Cinzel';\n  font-style: normal;\n  font-weight: {$weight};\n  font-display: swap;\n"
            . "  src: url({$src}) format('woff2');\n  unicode-range: U+0000-00FF, U+0131;\n}\n";
        $css = $face('cyrillic', 'https://fonts.gstatic.com/s/c/1.woff2')
            . $face('latin-ext', 'https://fonts.gstatic.com/s/c/2.woff2', '400 900')
            . $face('latin', 'https://evil.example.com/3.woff2')
            . $face('latin', 'https://fonts.gstatic.com/s/c/4.woff2');

        self::assertSame([
            ['style' => 'normal', 'weight' => '400 900', 'range' => 'U+0000-00FF, U+0131',
                'src' => 'https://fonts.gstatic.com/s/c/2.woff2'],
            ['style' => 'normal', 'weight' => '400', 'range' => 'U+0000-00FF, U+0131', 'src' => 'https://fonts.gstatic.com/s/c/4.woff2'],
        ], Fonts::faces($css));
    }
}
