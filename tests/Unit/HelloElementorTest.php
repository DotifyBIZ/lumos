<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Import\HelloElementor;
use PHPUnit\Framework\TestCase;

final class HelloElementorTest extends TestCase
{
    public function testHelloAndItsChildThemesGiveTheirHeadingsAndParagraphsAndOthersNothing(): void
    {
        $read = HelloElementor::read('hello-theme-child-master') ?? self::fail('A child theme of Hello.');
        $style = $read['style']['desktop'];
        self::assertSame(['2.5rem', '2rem', '0 0 0.9rem'], [$style['h1.font-size'], $style['h2.font-size'], $style['paragraph.margin']]);
        self::assertSame([false, true, false], [$read['name'], $read['tagline'], $read['search']], 'The logo alone, no search.');
        self::assertStringContainsString(':where(body) h2,:where(body) .entry h2{font-size:2rem}', SiteStyle::css($read['style']));
        self::assertNotNull(HelloElementor::read('hello-elementor'));
        self::assertNull(HelloElementor::read('generatepress'));
        self::assertNull(HelloElementor::read(null));
    }
}
