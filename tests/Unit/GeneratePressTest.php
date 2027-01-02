<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Import\GeneratePress;
use PHPUnit\Framework\TestCase;

final class GeneratePressTest extends TestCase
{
    public function testTheOlderSettingsGiveTheBodyAndHeadingsWithTheThemesSizesWhereTheyNameNone(): void
    {
        $read = GeneratePress::read([
            'font_body' => 'Merriweather', 'body_font_size' => '17', 'body_line_height' => '1.5', 'body_font_weight' => 'normal',
            'font_heading_1' => 'inherit', 'heading_1_font_size' => '50', 'heading_2_font_size' => '',
            'background_color' => 'var(--base-2)', 'text_color' => 'var(--contrast)', 'link_color' => '#093B70',
            'global_colors' => [['name' => 'Contrast', 'slug' => 'contrast', 'color' => '#111111']],
            'hide_title' => '', 'hide_tagline' => '', 'nav_search' => 'enable',
        ]) ?? self::fail('Nothing read.');

        $style = $read['style']['desktop'];
        self::assertSame(['"Merriweather"', '17px', '1.5', '400'], [
            $style['body.font-family'], $style['body.font-size'], $style['body.line-height'], $style['body.font-weight'],
        ]);
        self::assertSame(['50px', '35px', '24px'], [$style['h1.font-size'], $style['h2.font-size'], $style['h4.font-size']]);
        self::assertArrayNotHasKey('h1.font-family', $style, 'A heading that inherits the body\'s font.');
        self::assertSame(['#f7f8f9', '#111111', '#093B70'], [$style['body.background-color'], $style['body.color'], $style['link.color']]);
        self::assertSame('0 0 1.5em', $style['paragraph.margin'], 'GeneratePress\'s space after a paragraph.');
        self::assertSame([true, true, true], [$read['name'], $read['tagline'], $read['search']]);
    }

    public function testGeneratePress3sTypographyLetsAHeadingsOwnRuleWinOverAllHeadings(): void
    {
        $read = GeneratePress::read([
            'use_dynamic_typography' => true,
            'typography' => [
                ['selector' => 'h2', 'fontSize' => '30', 'fontWeight' => '700'],
                ['selector' => 'all-headings', 'fontFamily' => 'Lora', 'fontWeight' => '600'],
                [
                    'selector' => 'body', 'fontFamily' => 'Merriweather, serif', 'fontSize' => '1', 'fontSizeUnit' => 'rem',
                    'lineHeight' => '1.6', 'marginBottom' => '20', 'marginBottomUnit' => 'px',
                ],
                ['selector' => 'main-title', 'fontSize' => '25'],
            ],
            'hide_tagline' => true,
        ]) ?? self::fail('Nothing read.');

        $style = $read['style']['desktop'];
        self::assertSame(['30px', '700', '"Lora"'], [$style['h2.font-size'], $style['h2.font-weight'], $style['h2.font-family']]);
        self::assertSame(['29px', '600'], [$style['h3.font-size'], $style['h3.font-weight']], 'The theme\'s size, the rule\'s weight.');
        $body = [$style['body.font-family'], $style['body.font-size'], $style['body.line-height']];
        self::assertSame(['"Merriweather"', '1rem', '1.6'], $body);
        self::assertSame('0 0 20px', $style['paragraph.margin'], 'The body\'s bottom margin is the space after a paragraph.');
        self::assertSame([true, false, false], [$read['name'], $read['tagline'], $read['search']], 'No search button unless turned on.');
        self::assertNull(GeneratePress::read(null), 'An exporter older than 1.4.1 sends none.');
    }
}
