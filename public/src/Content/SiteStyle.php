<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The site's own look under its blocks, as an Elementor kit's Theme Style sets it: body text and background, the space
 * after paragraphs, links, headings, buttons, form fields and labels, the content's width and the space between blocks.
 * Kept as Styles keep a node's, a part per element, so every value is checked against their grammar. Printed after the
 * theme's stylesheet at an element's weight, or a class's where a block draws one: it wins over the theme's base values
 * and over a block's defaults, and a block's own style wins over it.
 */
final class SiteStyle
{
    public const SETTING = 'brand.style';

    /** Part => the elements it styles, each under :where(body); the body is itself. */
    private const ELEMENTS = [
        'body' => ['body'],
        // The default theme's entry sets its own paragraph margins and heading sizes: its class lets the site's win.
        'paragraph' => ['p', '.entry p'],
        'link' => ['a'],
        'h1' => ['h1', '.entry h1'], 'h2' => ['h2', '.entry h2'], 'h3' => ['h3', '.entry h3'], 'h4' => ['h4', '.entry h4'],
        'h5' => ['h5', '.entry h5'], 'h6' => ['h6', '.entry h6'],
        'button' => ['button', 'input:where([type=button],[type=submit])', '.l-form__button'],
        'field' => ['input:where(:not([type=button],[type=submit],[type=checkbox],[type=radio]))', 'textarea', 'select', '.l-form__input'],
        'label' => ['label', '.l-form__label'],
    ];

    /** The layout's properties, as the variables layout.css sizes its boxes by. */
    private const LAYOUT = ['max-width' => '--l-width', 'gap' => '--l-space'];

    public const PARTS = ['body', 'paragraph', 'link', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button', 'field', 'label', 'layout'];

    /** The style as CSS, for every page; nothing when it is not one Styles would keep. */
    public static function css(mixed $style): string
    {
        try {
            $style = Styles::clean($style, self::PARTS);
        } catch (ValidationException) {
            return '';
        }
        $css = '';
        foreach ($style as $device => $values) {
            $rules = [];
            foreach ($values as $key => $value) {
                $rule = Styles::parse($key);
                $part = $rule['part'] ?? '';
                if ($rule === null || $part === '') {
                    continue;
                }
                if ($part === 'layout') {
                    if (isset(self::LAYOUT[$rule['property']])) {
                        $rules[':root'][] = self::LAYOUT[$rule['property']] . ':' . $value;
                    }
                    continue;
                }
                $hover = $rule['hover'] ? ':hover' : '';
                $selector = implode(',', array_map(
                    static fn (string $element): string => ($part === 'body' ? '' : ':where(body) ') . $element . $hover,
                    self::ELEMENTS[$part],
                ));
                $rules[$selector][] = $rule['property'] . ':' . $value;
            }
            $block = '';
            foreach ($rules as $selector => $declarations) {
                $block .= $selector . '{' . implode(';', $declarations) . '}';
            }
            $media = Styles::DEVICES[$device];
            $css .= $media === '' || $block === '' ? $block : '@media' . $media . '{' . $block . '}';
        }

        return $css;
    }
}
