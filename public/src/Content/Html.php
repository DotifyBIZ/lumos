<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * Formatting people may write in text: bold, italic, code, links and line
 * breaks, and in rich text also paragraphs, lists, quotes, headings and tables
 * (cells keep only their colspan and rowspan).
 * Everything else is reduced to its text, so pasted markup cannot bring
 * scripts, styles or event handlers onto a page.
 */
final class Html
{
    private const KEEP = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'code' => 'code', 'a' => 'a', 'br' => 'br'];

    /** Elements rich text keeps as they are, without attributes. */
    private const RICH = ['p', 'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** Table parts rich text keeps; empty cells stay so rows stay aligned. */
    private const TABLE = ['table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td'];

    /** Table parts that hold rows or cells, not text. */
    private const TABLE_GROUP = ['table', 'thead', 'tbody', 'tfoot', 'tr'];

    /** Elements whose content is not text a reader should see. */
    private const DROP = ['script', 'style', 'template', 'iframe', 'object', 'embed', 'noscript', 'textarea', 'title', 'svg', 'math'];

    /** Inline formatting only. */
    public static function clean(string $html): string
    {
        return self::sanitise($html, false);
    }

    /**
     * Inline formatting inside paragraphs, lists, quotes and headings, and images of the media library: an img with
     * data-media, its address and size copied from the library by $image, so drawing the text needs no lookup.
     * Any other image is dropped.
     *
     * @param (\Closure(int): (array{src: string, width: int|null, height: int|null}|null))|null $image
     */
    public static function rich(string $html, ?\Closure $image = null): string
    {
        return self::sanitise($html, true, $image);
    }

    /**
     * A link target people may use: web, mail and phone links, or a path on
     * the site. Null for anything that could run code, such as javascript:.
     */
    public static function url(string $url): ?string
    {
        $url = trim($url);
        // Browsers ignore tabs and newlines inside a scheme ("java\tscript:"), so no control character or space is allowed at all.
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        if (preg_match('/^(https?|mailto|tel):/i', $url) === 1) {
            return $url;
        }

        return preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1 ? null : $url;
    }

    private static function sanitise(string $html, bool $rich, ?\Closure $image = null): string
    {
        if (trim($html) === '') {
            return '';
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Inside an element no input can name, so no stray end tag can close it: libxml 2.9 drops text
        // that has no element around it. The whole document is walked all the same.
        $wrapper = 'x-' . bin2hex(random_bytes(8));
        $document->loadHTML(
            '<?xml encoding="utf-8"?><' . $wrapper . '>' . $html . '</' . $wrapper . '>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return trim(self::children($document, $rich, $image));
    }

    private static function children(\DOMNode $node, bool $rich, ?\Closure $image): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $html .= htmlspecialchars($child->data, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            } elseif ($child instanceof \DOMElement) {
                $html .= self::element($child, $rich, $image);
            }
        }

        return $html;
    }

    private static function element(\DOMElement $element, bool $rich, ?\Closure $image): string
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, self::DROP, true)) {
            return '';
        }
        if ($tag === 'img') {
            return $rich && $image !== null ? self::image($element, $image) : '';
        }
        if ($rich && in_array($tag, self::TABLE, true)) {
            return self::table($element, $tag, $image);
        }
        $inner = self::children($element, $rich, $image);
        if ($rich && in_array($tag, self::RICH, true)) {
            return trim($inner) === '' ? '' : "<$tag>$inner</$tag>";
        }
        $keep = self::KEEP[$tag] ?? null;
        if ($keep === null) {
            // A block element inside a paragraph keeps its words apart.
            return in_array($tag, ['p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) ? $inner . ' ' : $inner;
        }
        if ($keep === 'br') {
            return '<br>';
        }
        if ($keep === 'a') {
            $href = self::url($element->getAttribute('href'));
            if ($href === null) {
                return $inner;
            }

            return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">' . $inner . '</a>';
        }

        return $inner === '' ? '' : "<$keep>$inner</$keep>";
    }

    private static function table(\DOMElement $element, string $tag, ?\Closure $image): string
    {
        $inner = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMText) {
                // Spaces between rows and cells are layout, not content.
                if (!in_array($tag, self::TABLE_GROUP, true)) {
                    $inner .= htmlspecialchars($child->data, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
                }
            } elseif ($child instanceof \DOMElement) {
                $inner .= self::element($child, true, $image);
            }
        }
        $span = '';
        if ($tag === 'th' || $tag === 'td') {
            foreach (['colspan', 'rowspan'] as $name) {
                $value = $element->getAttribute($name);
                if (preg_match('/^[1-9][0-9]{0,2}$/', $value) === 1 && (int) $value <= 100) {
                    $span .= " $name=\"$value\"";
                }
            }
        }

        return "<$tag$span>$inner</$tag>";
    }

    /**
     * An image of the library, as the text keeps it; empty when it is not one.
     * ponytail: a root path, as links in text are; a site in a subfolder would need its base added when drawn.
     */
    private static function image(\DOMElement $element, \Closure $image): string
    {
        $id = $element->getAttribute('data-media');
        $found = ctype_digit($id) ? $image((int) $id) : null;
        if (!is_array($found)) {
            return '';
        }
        $alt = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $element->getAttribute('alt'))), 0, 300);
        $size = isset($found['width'], $found['height'])
            ? ' width="' . (int) $found['width'] . '" height="' . (int) $found['height'] . '"'
            : '';

        return '<img src="' . htmlspecialchars($found['src'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"'
            . ' alt="' . htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '"' . $size
            . ' loading="lazy" decoding="async" data-media="' . (int) $id . '">';
    }
}
