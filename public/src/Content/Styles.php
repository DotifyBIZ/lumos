<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * The styles of one layout node, per device:
 *
 *   {"desktop": {"padding": "20px 0px 20px 0px", ":hover.background-color": "#ffffff"},
 *    "mobile": {"title.font-size": "28px"}}
 *
 * A key is [part][:hover].property: the node itself or one of its parts,
 * optionally on hover. Only the properties below are known, and every value
 * must match its property's grammar, so a stored style is safe to print
 * inside a <style> element: no value can hold ; { } < > \ or end a string.
 * Colours and fonts may name the site's tokens, var(--l-...).
 */
final class Styles
{
    /** Device => its media query. Desktop is the base; the others hold only what differs, as in Elementor. */
    public const DEVICES = ['desktop' => '', 'tablet' => '(max-width:1024px)', 'mobile' => '(max-width:767px)'];

    private const LENGTH = '(?:-?(?:\d{1,5}(?:\.\d{1,4})?|\.\d{1,4})(?:px|%|em|rem|vh|vw)|0)';

    private const COLOR = '(?:#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})|(?:rgba?|hsla?)\([0-9., %\/deg]{1,60}\)'
        . '|transparent|currentcolor|var\(--l-[a-z0-9-]{1,40}\))';

    private const FONT = '(?:"[A-Za-z0-9 _-]{1,60}"|\'[A-Za-z0-9 _-]{1,60}\'|[A-Za-z][A-Za-z0-9 _-]{0,59})';

    // One of Elementor's two-colour gradients: linear at an angle, or radial from a point.
    private const STOP = self::COLOR . ' \d{1,3}(?:\.\d{1,4})?%';

    private const GRADIENT = '(?:linear-gradient\(\d{1,3}deg|radial-gradient\(at (?:center|top|bottom) (?:center|left|right)), '
        . self::STOP . ', ' . self::STOP . '\)';

    private const GRAMMAR = [
        'length' => self::LENGTH,
        // A row gap and a column gap, or one for both.
        'gap' => self::LENGTH . '(?: ' . self::LENGTH . ')?',
        'size' => '(?:' . self::LENGTH . '|auto|none)',
        'box' => '(?:' . self::LENGTH . '|auto)(?: (?:' . self::LENGTH . '|auto)){0,3}',
        'color' => self::COLOR,
        'number' => '-?\d{1,5}(?:\.\d{1,4})?',
        'integer' => '-?\d{1,6}',
        'line-height' => '(?:\d{1,3}(?:\.\d{1,4})?|' . self::LENGTH . ')',
        'font' => '(?:var\(--l-[a-z0-9-]{1,40}\)|' . self::FONT . '(?:, ?' . self::FONT . '){0,5})',
        'shadow' => '(?:none|(?:inset )?' . self::LENGTH . ' ' . self::LENGTH . '(?: ' . self::LENGTH . '(?: ' . self::LENGTH . ')?)? '
            . self::COLOR . '(?: inset)?)',
        'image' => '(?:none|post-image|url\(\/uploads\/(?!.*\.\.)[A-Za-z0-9\/._-]{1,190}\)|' . self::GRADIENT . ')',
        'columns' => 'repeat\((?:[1-9]|1[0-2]),minmax\(0,1fr\)\)',
        'time' => '(?:\d{1,5}ms|0)',
    ];

    private const BORDER = ['none', 'solid', 'double', 'dotted', 'dashed', 'groove'];

    private const FLEX = ['flex-start', 'center', 'flex-end', 'space-between', 'space-around', 'space-evenly', 'stretch', 'baseline'];

    /** Property => its grammar, or the values it may take. */
    private const PROPERTIES = [
        'margin' => 'box',
        'padding' => 'box',
        'width' => 'size',
        'max-width' => 'size',
        'height' => 'size',
        'min-height' => 'size',
        // The space between a section's columns: drawn as padding inside each column, as Elementor does.
        'gap' => 'gap',
        'color' => 'color',
        'background-color' => 'color',
        'background-image' => 'image',
        'background-position' => [
            'center center', 'center left', 'center right', 'top center', 'top left', 'top right', 'bottom center', 'bottom left',
            'bottom right',
        ],
        'background-repeat' => ['no-repeat', 'repeat', 'repeat-x', 'repeat-y'],
        'background-size' => ['auto', 'cover', 'contain'],
        'background-attachment' => ['scroll', 'fixed'],
        'border-style' => self::BORDER,
        'border-width' => 'box',
        'border-color' => 'color',
        'border-radius' => 'box',
        'border-top-style' => self::BORDER,
        'border-top-width' => 'length',
        'border-top-color' => 'color',
        'box-shadow' => 'shadow',
        'font-family' => 'font',
        'font-size' => 'length',
        'font-weight' => ['100', '200', '300', '400', '500', '600', '700', '800', '900', 'normal', 'bold'],
        'font-style' => ['normal', 'italic', 'oblique'],
        'text-transform' => ['none', 'uppercase', 'lowercase', 'capitalize'],
        'text-decoration' => ['none', 'underline', 'overline', 'line-through'],
        'line-height' => 'line-height',
        'letter-spacing' => 'length',
        'text-align' => ['left', 'center', 'right', 'justify', 'start', 'end'],
        'opacity' => 'number',
        'z-index' => 'integer',
        // Sticky: kept at its distance from the top or bottom of the window while its parent scrolls past.
        'position' => ['static', 'sticky'],
        'top' => 'length',
        'bottom' => 'length',
        'align-items' => self::FLEX,
        'align-content' => self::FLEX,
        'justify-content' => self::FLEX,
        'align-self' => self::FLEX,
        // How a container lays out what it holds, and how a container in one grows or shrinks.
        'flex-direction' => ['row', 'column', 'row-reverse', 'column-reverse'],
        'flex-wrap' => ['nowrap', 'wrap'],
        'flex-grow' => ['0', '1'],
        'flex-shrink' => ['0', '1'],
        'display' => ['none', 'block', 'flex'],
        'object-fit' => ['fill', 'contain', 'cover', 'none', 'scale-down'],
        'grid-template-columns' => 'columns',
        'aspect-ratio' => ['auto', '1 / 1', '3 / 2', '4 / 3', '2 / 3', '3 / 4', '9 / 16', '16 / 9', '21 / 9'],
        // An entrance animation (motion.css), how long it plays and how long it waits once in view.
        'animation-name' => ['none', ...self::ANIMATIONS],
        'animation-duration' => ['0.75s', '1.25s', '2s'],
        'animation-delay' => 'time',
    ];

    /** The entrance animations motion.css draws. */
    public const ANIMATIONS = [
        'l-fade-in', 'l-fade-in-up', 'l-fade-in-down', 'l-fade-in-left', 'l-fade-in-right', 'l-zoom-in', 'l-slide-in-up',
        'l-slide-in-down', 'l-slide-in-left', 'l-slide-in-right', 'l-bounce-in',
    ];

    /**
     * The style as it may be stored: devices in order, keys sorted, empty values and devices left out,
     * so two equal styles are equal arrays.
     *
     * @param list<string> $parts the parts the node's type has
     * @return array<string, array<string, string>>
     */
    public static function clean(mixed $style, array $parts): array
    {
        if ($style === null) {
            return [];
        }
        if (!is_array($style) || array_diff_key($style, self::DEVICES) !== []) {
            throw Layout::unreadable();
        }
        $clean = [];
        foreach (array_keys(self::DEVICES) as $device) {
            $values = $style[$device] ?? [];
            if (!is_array($values)) {
                throw Layout::unreadable();
            }
            foreach ($values as $key => $value) {
                if (!is_string($key) || !is_string($value)) {
                    throw Layout::unreadable();
                }
                if ($value === '') {
                    continue;
                }
                $rule = self::parse($key);
                $part = $rule['part'] ?? '';
                if ($rule === null || ($part !== '' && !in_array($part, $parts, true)) || !self::valid($rule['property'], $value)) {
                    throw Layout::unreadable();
                }
                $clean[$device][$key] = $value;
            }
            if (isset($clean[$device])) {
                ksort($clean[$device]);
            }
        }

        return $clean;
    }

    /**
     * What a key names, or null when it is not a key of a known property.
     *
     * @return array{part: string, hover: bool, property: string}|null
     */
    public static function parse(string $key): ?array
    {
        if (preg_match('/^(?:([a-z][a-z0-9]{0,19})?(:hover)?\.)?([a-z-]{1,30})$/D', $key, $match) !== 1 || str_starts_with($key, '.')) {
            return null;
        }

        return isset(self::PROPERTIES[$match[3]]) ? ['part' => $match[1], 'hover' => $match[2] !== '', 'property' => $match[3]] : null;
    }

    private static function valid(string $property, string $value): bool
    {
        $grammar = self::PROPERTIES[$property];

        return is_array($grammar) ? in_array($value, $grammar, true) : preg_match('/^' . self::GRAMMAR[$grammar] . '$/D', $value) === 1;
    }
}
