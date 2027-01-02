<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

/**
 * The look Hello Elementor's stylesheet (reset.css) gives a site under its Elementor kit: body text, links, headings
 * and the space after paragraphs. It has no settings of its own, so the theme's name is enough; a child theme is known
 * by the "hello" in its name. The kit's Theme Style is laid over it.
 */
final class HelloElementor
{
    private const STYLE = [
        'body.color' => '#333333', 'body.font-size' => '1rem', 'body.line-height' => '1.5', 'paragraph.margin' => '0 0 0.9rem',
        'link.color' => '#cc3366', 'h1.font-size' => '2.5rem', 'h2.font-size' => '2rem', 'h3.font-size' => '1.75rem',
        'h4.font-size' => '1.5rem', 'h5.font-size' => '1.25rem', 'h6.font-size' => '1rem',
    ];

    /**
     * The site's style as SiteStyle keeps it, and its header: Hello shows the logo alone and no search. Null for
     * another theme.
     *
     * @return array{style: array<string, array<string, string>>, name: bool, tagline: bool, search: bool}|null
     */
    public static function read(mixed $stylesheet): ?array
    {
        if (!is_string($stylesheet) || !str_contains(strtolower($stylesheet), 'hello')) {
            return null;
        }

        return ['style' => ['desktop' => self::STYLE], 'name' => false, 'tagline' => true, 'search' => false];
    }
}
