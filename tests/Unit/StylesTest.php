<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Styles;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StylesTest extends TestCase
{
    /** @return list<array{string, string}> */
    public static function values(): array
    {
        return [
            ['padding', '10px 20px 10px 20px'],
            ['padding', '0'],
            ['margin', '0px auto'],
            ['margin', '-1.5em 0 .5rem 10%'],
            ['width', '33.333%'],
            ['max-width', 'none'],
            ['min-height', '100vh'],
            ['color', '#fff'],
            ['color', '#1D1D1BCC'],
            ['color', 'rgba(0, 0, 0, 0.5)'],
            ['color', 'hsl(210deg 40% 50% / 0.8)'],
            ['color', 'var(--l-color-primary)'],
            ['font-family', '"Open Sans", sans-serif'],
            ['font-family', 'Fraunces'],
            ['font-family', 'var(--l-font-display)'],
            ['font-weight', '700'],
            ['line-height', '1.5'],
            ['line-height', '24px'],
            ['box-shadow', '0px 10px 20px 0px rgba(0,0,0,0.2)'],
            ['box-shadow', '0 0 5px #000 inset'],
            ['background-image', 'url(/uploads/2026/12/hero-1.jpg)'],
            ['background-position', 'top left'],
            ['z-index', '-1'],
            ['opacity', '0.75'],
            ['display', 'none'],
            ['grid-template-columns', 'repeat(12,minmax(0,1fr))'],
            ['aspect-ratio', '3 / 2'],
            ['position', 'sticky'],
            ['background-image', 'linear-gradient(90deg, #000000 0%, #00000000 56%)'],
            ['background-image', 'radial-gradient(at bottom left, var(--l-color-secondary) 0%, rgba(0, 0, 0, 0.5) 100%)'],
            ['top', '0'],
            ['bottom', '20px'],
        ];
    }

    #[DataProvider('values')]
    public function testAcceptsValuesOfEachGrammar(string $property, string $value): void
    {
        self::assertSame(['desktop' => [$property => $value]], Styles::clean(['desktop' => [$property => $value]], []));
    }

    /** @return list<array{string, string}> */
    public static function attacks(): array
    {
        return [
            ['color', 'red;}body{display:none'],
            ['color', '#fff}'],
            ['color', 'expression(alert(1))'],
            ['color', 'var(--x)'],
            ['color', 'rgb(0 0 0);x:y'],
            ['background-image', 'url(javascript:alert(1))'],
            ['background-image', 'url(/uploads/../config/lumos-config.php)'],
            ['background-image', "url('/uploads/a.jpg')"],
            ['background-image', 'url(https://tracker.example/pixel.gif)'],
            ['font-family', 'x;y'],
            ['font-family', 'x</style><script>alert(1)</script>'],
            ['font-family', '"a\\"'],
            ['width', '100px !important'],
            ['width', '10'],
            ['padding', '1px 2px 3px 4px 5px'],
            ['padding', '1px  2px'],
            ['font-weight', 'heavy'],
            ['behavior', 'url(/uploads/x.htc)'],
            ['box-shadow', '0 0 #000 #fff'],
            ['color', "#fff\n"],
            ['grid-template-columns', 'repeat(13,minmax(0,1fr))'],
            ['grid-template-columns', 'repeat(2,1fr) 100px'],
            ['aspect-ratio', '7 / 5'],
            ['position', 'fixed'],
            ['background-image', 'linear-gradient(90deg, #000 0%, url(/uploads/a.jpg) 50%)'],
            ['background-image', 'radial-gradient(at center center, #000 0%, #fff 50%, #000 100%)'],
            ['background-image', 'radial-gradient(circle, #000 0%, #fff 100%)'],
            ['top', 'auto;left:0'],
        ];
    }

    #[DataProvider('attacks')]
    public function testRefusesAnythingOutsideTheGrammar(string $property, string $value): void
    {
        $this->expectException(ValidationException::class);
        Styles::clean(['desktop' => [$property => $value]], []);
    }

    public function testKeysNameAKnownPartAndHover(): void
    {
        self::assertSame(
            ['desktop' => [':hover.background-color' => '#000', 'title.color' => '#fff', 'title:hover.color' => '#eee']],
            Styles::clean(
                ['desktop' => ['title:hover.color' => '#eee', 'title.color' => '#fff', ':hover.background-color' => '#000']],
                ['title'],
            ),
        );
        foreach (['title.color', '.color', 'title:focus.color', 'Title.color', 'title.color.x', 'title..color'] as $key) {
            try {
                Styles::clean(['desktop' => [$key => '#fff']], $key === 'title.color' ? [] : ['title']);
                self::fail('Accepted ' . $key);
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testKeepsOneShapePerStyle(): void
    {
        // Devices in order, keys sorted, empty values dropped: two equal styles are equal arrays.
        self::assertSame(
            ['desktop' => ['color' => '#fff', 'padding' => '0'], 'mobile' => ['color' => '#000']],
            Styles::clean(
                ['mobile' => ['color' => '#000'], 'tablet' => ['margin' => ''], 'desktop' => ['padding' => '0', 'color' => '#fff']],
                [],
            ),
        );
        self::assertSame([], Styles::clean(null, []));
        foreach ([['watch' => []], ['desktop' => 'red'], ['desktop' => ['color' => 5]], 'red', [['color' => '#fff']]] as $style) {
            try {
                Styles::clean($style, []);
                self::fail('Accepted ' . json_encode($style));
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
