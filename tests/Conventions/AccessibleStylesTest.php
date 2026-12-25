<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use PHPUnit\Framework\TestCase;

/**
 * The admin's and the default theme's colours read at WCAG 2.2 AA in light and dark (1.4.3 text 4.5:1, 1.4.11
 * borders and the focus ring 3:1), focus always shows (2.4.7) and motion stops for those who ask (2.3.3).
 * The ratios come from the stylesheets' own tokens, so a token changed below the line fails here.
 */
final class AccessibleStylesTest extends TestCase
{
    private const SURFACES = ['bg', 'surface', 'surface-raised', 'surface-sunken'];

    /** Text tokens, each read on every surface. */
    private const TEXT = ['text', 'text-muted', 'text-subtle', 'accent-text', 'success', 'warning', 'danger', 'info'];

    /** Text on a filled background: a button, a badge, an alert. */
    private const PAIRS = [
        ['accent-contrast', 'accent'], ['accent-contrast', 'accent-hover'], ['on-danger', 'danger'],
        ['accent-text', 'accent-soft'], ['text-muted', 'surface-sunken'], ['success', 'success-soft'],
        ['warning', 'warning-soft'], ['danger', 'danger-soft'], ['info', 'info-soft'], ['surface', 'success'],
    ];

    public function testAdminTextReadsOnEverySurfaceInBothAppearances(): void
    {
        foreach ($this->adminTokens() as $mode => $tokens) {
            foreach (self::TEXT as $text) {
                foreach (self::SURFACES as $surface) {
                    $this->assertRatio(4.5, $tokens[$text], $tokens[$surface], "$mode: $text on $surface");
                }
            }
            foreach (self::PAIRS as [$text, $fill]) {
                $this->assertRatio(4.5, $tokens[$text], $tokens[$fill], "$mode: $text on $fill");
            }
            foreach (['focus', 'border-strong'] as $line) {
                foreach (self::SURFACES as $surface) {
                    $this->assertRatio(3, $tokens[$line], $tokens[$surface], "$mode: $line on $surface");
                }
            }
        }
    }

    public function testTheDarkTokensAreTheSameForTheSystemAndTheSwitch(): void
    {
        $css = $this->css('assets/lumos.css');
        preg_match('/@media \(prefers-color-scheme:dark\)\{\s*:root:not\(\[data-theme="light"\]\)\{(.*?)\n  \}/s', $css, $system);
        self::assertArrayHasKey(1, $system, 'The dark block for the system setting.');

        self::assertSame($this->adminTokens()['dark'], $this->tokens($system[1] ?? '', '--color-'));
    }

    public function testTheDefaultThemeReads(): void
    {
        preg_match('/:root\{(.*?)\}/s', $this->css('themes/default/assets/theme.css'), $root);
        $theme = $this->tokens($root[1] ?? '', '--');

        foreach (['text', 'muted', 'accent-text', 'accent'] as $text) {
            $this->assertRatio(4.5, $theme[$text], $theme['page'], "$text on page");
        }
        $this->assertRatio(4.5, '#ffffff', $theme['accent'], 'a button');
        $this->assertRatio(4.5, '#ffffff', $theme['accent-text'], 'a button under the pointer');
    }

    public function testFocusShowsAndMotionStops(): void
    {
        $admin = $this->css('assets/lumos.css');
        self::assertMatchesRegularExpression('/(^|\}):focus-visible\{outline:3px solid var\(--color-focus\)/m', $admin);
        self::assertStringNotContainsString('outline:none', $admin);
        self::assertStringNotContainsString('outline:0', $admin);
        self::assertMatchesRegularExpression(
            '/@media \(prefers-reduced-motion:reduce\)\{\s*\*,\*::before,\*::after\{animation-duration:\.01ms!important;'
                . 'animation-iteration-count:1!important;transition-duration:\.01ms!important/',
            $admin,
            'One block stops every animation and transition in the admin.',
        );

        $theme = $this->css('themes/default/assets/theme.css');
        self::assertStringContainsString(':focus-visible{outline:3px solid var(--accent)', $theme);
        // The theme moves only inside a no-preference block.
        $still = (string) preg_replace('/@media \(prefers-reduced-motion:no-preference\)\{.*?\}\}/s', '', $theme);
        self::assertDoesNotMatchRegularExpression('/transition|animation/', $still);
    }

    /** Sticky parts leave room, so what has focus is not hidden under them (2.4.11), and no ring is cut off. */
    public function testFocusIsNotHiddenOrCutOff(): void
    {
        $admin = $this->css('assets/lumos.css');
        self::assertMatchesRegularExpression('/\nhtml\{[^}]*scroll-padding-top:5rem/', $admin, 'Room for the sticky top bar.');
        $matrix = '.table-wrap:has(.matrix){max-height:30rem;scroll-padding:3rem 0 0 14rem}';
        self::assertStringContainsString($matrix, $admin, 'For its sticky head and column.');
        self::assertStringContainsString('.tabs__tab:focus-visible{outline-offset:-3px}', $admin, 'Inside the tab: the row clips.');

        $theme = $this->css('themes/default/assets/theme.css');
        self::assertStringContainsString('.menu__item.is-closed>.menu__list{display:none}', $theme, 'Escape hides a submenu.');
        self::assertStringContainsString("e.key !== 'Escape'", $this->css('themes/default/assets/menu.js'));
        self::assertStringContainsString('.menu__item--flip>.menu__list{left:auto;right:-1rem}', $theme, 'Opens leftwards at the edge.');
        self::assertStringContainsString("classList.add('menu__item--flip')", $this->css('themes/default/assets/menu.js'));
    }

    /** @return array{light: array<string, string>, dark: array<string, string>} */
    private function adminTokens(): array
    {
        $css = $this->css('assets/lumos.css');
        preg_match('/\n:root\{(.*?)\n\}/s', $css, $light);
        preg_match('/\nhtml\[data-theme="dark"\]\{(.*?)\n\}/s', $css, $dark);

        return ['light' => $this->tokens($light[1] ?? '', '--color-'), 'dark' => $this->tokens($dark[1] ?? '', '--color-')];
    }

    /** @return array<string, string> name without the prefix => #rrggbb */
    private function tokens(string $block, string $prefix): array
    {
        preg_match_all('/' . preg_quote($prefix, '/') . '([a-z-]+):(#[0-9a-f]{6})\b/', $block, $found);
        self::assertNotEmpty($found[1], 'The tokens are found.');

        return array_combine($found[1], $found[2]);
    }

    private function css(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/public/' . $path);
    }

    private function assertRatio(float $least, string $one, string $two, string $what): void
    {
        $luminance = static function (string $hex): float {
            $channel = static function (int $value): float {
                $value /= 255;

                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            };
            [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));

            return 0.2126 * $channel((int) $r) + 0.7152 * $channel((int) $g) + 0.0722 * $channel((int) $b);
        };
        $a = $luminance($one);
        $b = $luminance($two);
        $ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);

        self::assertGreaterThanOrEqual($least, $ratio, sprintf('%s: %.2f:1, %s on %s', $what, $ratio, $one, $two));
    }
}
