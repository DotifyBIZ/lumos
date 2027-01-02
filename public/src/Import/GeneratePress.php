<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Content\Styles;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * A WordPress site's look where its theme, GeneratePress, draws it rather than Elementor: the body's type, colour and
 * background, links, headings, whether the header shows the site's name and tagline beside the logo, and its search
 * button. Read from the theme's settings as the exporter sends them (1.4.1 and later), with its defaults filled in.
 */
final class GeneratePress
{
    /** What GeneratePress's stylesheet gives the body, paragraphs and headings when its settings name nothing. */
    private const BASE = [
        'body.font-size' => '17px', 'body.line-height' => '1.5', 'paragraph.margin' => '0 0 1.5em', 'h1.font-size' => '42px',
        'h2.font-size' => '35px', 'h3.font-size' => '29px', 'h4.font-size' => '24px', 'h5.font-size' => '20px',
    ];

    /** Its global colours before a site changes them. */
    private const COLORS = [
        'contrast' => '#222222', 'contrast-2' => '#575760', 'contrast-3' => '#b2b2be', 'base' => '#f0f0f0',
        'base-2' => '#f7f8f9', 'base-3' => '#ffffff', 'accent' => '#1e73be',
    ];

    /**
     * The site's style as SiteStyle keeps it, and the header's name and tagline; null for anything but settings.
     *
     * @return array{style: array<string, array<string, string>>, name: bool, tagline: bool, search: bool}|null
     */
    public static function read(mixed $settings): ?array
    {
        if (!is_array($settings) || $settings === []) {
            return null;
        }
        $colors = self::COLORS;
        foreach (is_array($settings['global_colors'] ?? null) ? $settings['global_colors'] : [] as $color) {
            if (is_array($color) && is_string($color['slug'] ?? null) && is_string($color['color'] ?? null)) {
                $colors[$color['slug']] = $color['color'];
            }
        }
        $color = static function (mixed $value) use ($colors): ?string {
            if (!is_string($value)) {
                return null;
            }

            return preg_match('/^var\(--([a-z0-9-]+)\)$/', $value, $match) === 1 ? ($colors[$match[1]] ?? null) : $value;
        };
        $style = [
            'body.background-color' => $color($settings['background_color'] ?? null),
            'body.color' => $color($settings['text_color'] ?? null),
            'link.color' => $color($settings['link_color'] ?? null),
            'link:hover.color' => $color($settings['link_color_hover'] ?? null),
        ] + self::BASE;
        $style = array_merge($style, ($settings['use_dynamic_typography'] ?? false) ? self::dynamic($settings) : self::legacy($settings));

        $kept = [];
        foreach ($style as $key => $value) {
            try {
                if ($value !== null && $value !== '' && Styles::clean(['desktop' => [$key => $value]], SiteStyle::PARTS) !== []) {
                    $kept[$key] = $value;
                }
            } catch (ValidationException) {
                // A value Lumos cannot draw stays behind.
            }
        }

        return [
            'style' => $kept === [] ? [] : ['desktop' => $kept],
            'name' => !self::on($settings['hide_title'] ?? false),
            'tagline' => !self::on($settings['hide_tagline'] ?? false),
            'search' => ($settings['nav_search'] ?? '') === 'enable',
        ];
    }

    /**
     * GeneratePress 3's typography: a list of rules, each for a selector (body, h1 to h6 or all headings).
     *
     * @param array<mixed> $settings
     * @return array<string, string|null>
     */
    private static function dynamic(array $settings): array
    {
        $rules = array_filter(
            is_array($settings['typography'] ?? null) ? $settings['typography'] : [],
            static fn (mixed $rule): bool => is_array($rule) && is_string($rule['selector'] ?? null),
        );
        // The rule for all headings first, so a heading's own rule wins over it.
        usort($rules, static fn (array $a, array $b): int => ($b['selector'] === 'all-headings') <=> ($a['selector'] === 'all-headings'));
        $style = [];
        foreach ($rules as $rule) {
            $selector = $rule['selector'];
            $parts = match (true) {
                $selector === 'body', in_array($selector, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) => [$selector],
                $selector === 'all-headings' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
                default => [],
            };
            $unit = static fn (string $key, string $default): string => is_string($rule[$key] ?? null) ? $rule[$key] : $default;
            $size = self::number($rule['fontSize'] ?? null);
            $height = self::number($rule['lineHeight'] ?? null);
            $values = array_filter([
                'font-family' => self::family($rule['fontFamily'] ?? null),
                'font-weight' => self::weight($rule['fontWeight'] ?? null),
                'font-size' => $size === null ? null : $size . $unit('fontSizeUnit', 'px'),
                'line-height' => $height === null ? null : $height . $unit('lineHeightUnit', ''),
            ], static fn (?string $value): bool => $value !== null);
            foreach ($parts as $part) {
                foreach ($values as $property => $value) {
                    $style[$part . '.' . $property] = $value;
                }
            }
            // The body's bottom margin is the space GeneratePress leaves after each paragraph.
            $after = is_numeric($rule['marginBottom'] ?? null) ? (string) max(0, (float) $rule['marginBottom']) : null;
            if ($selector === 'body' && $after !== null) {
                $style['paragraph.margin'] = '0 0 ' . $after . $unit('marginBottomUnit', 'em');
            }
        }

        return $style;
    }

    /**
     * GeneratePress's older typography: settings by name, sizes in pixels, line heights without a unit.
     *
     * @param array<mixed> $settings
     * @return array<string, string|null>
     */
    private static function legacy(array $settings): array
    {
        $size = static fn (mixed $value): ?string => ($number = self::number($value)) === null ? null : $number . 'px';
        $style = [
            'body.font-family' => self::family($settings['font_body'] ?? null),
            'body.font-size' => $size($settings['body_font_size'] ?? null),
            'body.line-height' => self::number($settings['body_line_height'] ?? null),
            'body.font-weight' => self::weight($settings['body_font_weight'] ?? null),
        ];
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $index => $heading) {
            $number = $index + 1;
            $style[$heading . '.font-family'] = self::family($settings['font_heading_' . $number] ?? null);
            $style[$heading . '.font-weight'] = self::weight($settings['heading_' . $number . '_weight'] ?? null);
            $style[$heading . '.font-size'] = $size($settings['heading_' . $number . '_font_size'] ?? null);
        }

        return array_filter($style, static fn (?string $value): bool => $value !== null);
    }

    /** A family by its name, quoted as the layouts keep it; none for the system's fonts or the body's. */
    private static function family(mixed $value): ?string
    {
        $name = is_string($value) ? trim(explode(',', $value)[0], " \"'") : '';

        return $name === '' || in_array(strtolower($name), ['system stack', 'inherit', 'default'], true) ? null : '"' . $name . '"';
    }

    private static function weight(mixed $value): ?string
    {
        return match (true) {
            $value === 'normal' => '400',
            $value === 'bold' => '700',
            is_string($value) && preg_match('/^[1-9]00$/', $value) === 1 => $value,
            default => null,
        };
    }

    private static function number(mixed $value): ?string
    {
        return is_numeric($value) && (float) $value > 0 ? (string) (float) $value : null;
    }

    private static function on(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
}
