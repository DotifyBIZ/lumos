<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Icons;
use PHPUnit\Framework\TestCase;

final class IconsTest extends TestCase
{
    public function testTheSetHasHeroiconsInTwoStylesAndBrandMarks(): void
    {
        self::assertTrue(Icons::exists('star'));
        self::assertTrue(Icons::exists('star-solid'));
        self::assertTrue(Icons::exists('brand-facebook'));
        self::assertFalse(Icons::exists('dragon'));
        self::assertGreaterThan(600, count(Icons::names()));
        self::assertTrue(Icons::exists(Icons::FALLBACK));
    }

    public function testAnIconIsInlineSvgHiddenFromScreenReaders(): void
    {
        self::assertMatchesRegularExpression(
            '#^<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path [^<]+/></svg>$#',
            Icons::svg('star-solid'),
        );
        self::assertSame(Icons::svg(Icons::FALLBACK), Icons::svg('dragon'), 'A name the set lacks draws the fallback.');
    }

    public function testFontAwesomeIconsBecomeTheMostLikeOne(): void
    {
        $cases = [
            'fas fa-star' => 'star-solid',
            'far fa-star' => 'star',
            'fa fa-check' => 'check-solid',
            'fa-solid fa-house' => 'home-solid',
            'fas fa-globe-europe' => 'globe-europe-africa-solid',
            'fas fa-map-marker-alt' => 'map-pin-solid',
            'far fa-envelope' => 'envelope',
            'fab fa-facebook-f' => 'brand-facebook',
            'fab fa-x-twitter' => 'brand-x',
        ];
        foreach ($cases as $classes => $name) {
            self::assertSame($name, Icons::fromFontAwesome($classes), $classes);
        }
        self::assertNull(Icons::fromFontAwesome('fab fa-whatsapp'), 'A brand Lumos has no mark for.');
        self::assertNull(Icons::fromFontAwesome('fas fa-dragon'));
        self::assertNull(Icons::fromFontAwesome(''));
    }
}
