<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * Inline formatting people may write in text blocks: bold, italic, code,
 * links and line breaks. Everything else is reduced to its text, so pasted
 * markup cannot bring scripts, styles or event handlers onto a page.
 */
final class Html
{
    private const KEEP = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'code' => 'code', 'a' => 'a', 'br' => 'br'];

    /** Elements whose content is not text a reader should see. */
    private const DROP = ['script', 'style', 'template', 'iframe', 'object', 'embed', 'noscript', 'textarea', 'title', 'svg', 'math'];

    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        // The whole document, not one wrapper element: a stray </div> or </body> would end a wrapper and drop the rest.
        return trim(self::children($document));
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

    private static function children(\DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $html .= htmlspecialchars($child->data, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            } elseif ($child instanceof \DOMElement) {
                $html .= self::element($child);
            }
        }

        return $html;
    }

    private static function element(\DOMElement $element): string
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, self::DROP, true)) {
            return '';
        }
        $inner = self::children($element);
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
}
