<?php

declare(strict_types=1);

namespace Dotify\Lumos\Media;

use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Makes an uploaded SVG safe to store. The file is parsed and a new document is
 * built from an allowlist of elements and attributes; what is stored is that
 * rebuilt markup, never the bytes that came in. A file that cannot be parsed, or
 * that carries something dangerous that cannot simply be left out, is refused.
 */
final class Svg
{
    private const NS = 'http://www.w3.org/2000/svg';

    private const XLINK = 'http://www.w3.org/1999/xlink';

    private const XML = 'http://www.w3.org/XML/1998/namespace';

    private const MESSAGE = 'The SVG file could not be read or is not safe.';

    /** libxml's memory is not counted by memory_limit: a 20 MB file took close to 1 GB. */
    private const MAX_BYTES = 2_000_000;

    /** Elements a browser may draw for all the <use> copies together. */
    private const MAX_COPIES = 100_000;

    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'style', 'filter',
        'feGaussianBlur', 'feOffset', 'feBlend', 'feColorMatrix', 'feFlood', 'feComposite', 'feMerge', 'feMergeNode',
    ];

    private const ATTRIBUTES = [
        'id', 'class', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'd', 'points', 'viewBox',
        'preserveAspectRatio', 'transform', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'clip-path',
        'clip-rule', 'mask', 'style', 'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'fx', 'fy', 'patternUnits', 'patternContentUnits', 'patternTransform', 'clipPathUnits', 'maskUnits', 'maskContentUnits',
        'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing', 'visibility',
        'display', 'color', 'filter', 'stdDeviation', 'dx', 'dy', 'in', 'in2', 'result', 'mode', 'values', 'type', 'operator',
        'k1', 'k2', 'k3', 'k4', 'flood-color', 'flood-opacity', 'version',
    ];

    /** What an icon drawn inside a page may hold: plain shapes, in the colours they name or the text's. */
    private const INLINE_ELEMENTS = ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon'];

    private const INLINE_ATTRIBUTES = [
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'd', 'points', 'viewBox', 'transform',
        'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity',
    ];

    /** Lower-case, without white space or control characters, as a browser would read it. */
    private const DANGEROUS = ['javascript:', 'expression(', '@import', 'behavior', '-moz-binding', 'image-set(', 'image(', 'src('];

    /** @throws ValidationException */
    public static function clean(string $xml): string
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw new ValidationException(['file' => 'An SVG file can be at most 2 MB.']);
        }
        if (!mb_check_encoding($xml, 'UTF-8') || preg_match('/<!(?:DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw self::refusal();
        }
        $source = self::parse($xml);
        $root = $source->documentElement;
        // The text check above misses a DOCTYPE in UTF-16 or UTF-7; the parsed document cannot hide it.
        if ($source->doctype !== null || $root === null || $root->localName !== 'svg' || $root->namespaceURI !== self::NS) {
            throw self::refusal();
        }
        $instructions = (new \DOMXPath($source))->query('//processing-instruction()');
        if ($instructions === false || $instructions->length !== 0) {
            throw self::refusal();
        }

        $target = new \DOMDocument('1.0', 'UTF-8');
        self::copy($root, $target, $target);
        self::limitCopies($target);

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $target->saveXML($target->documentElement);
    }

    /**
     * Clean markup as an icon a page holds inline, so currentColor takes the colour around it: plain shapes only.
     * Null for anything more, such as a style, an id or a reference, which a page would share with the SVG; the
     * file is then shown as an image. Its own width and height go: the page sizes it.
     */
    public static function inline(string $clean): ?string
    {
        try {
            $root = self::parse($clean)->documentElement;
        } catch (ValidationException) {
            return null;
        }
        if ($root === null || $root->localName !== 'svg') {
            return null;
        }
        $box = trim($root->getAttribute('viewBox'));
        if ($box === '') {
            [$width, $height] = self::size($clean);
            $box = $width === null || $height === null ? '' : '0 0 ' . $width . ' ' . $height;
        }

        $more = ' viewBox="' . htmlspecialchars($box, ENT_QUOTES) . '" aria-hidden="true" focusable="false"';

        return $box === '' ? null : self::shapes($root, $more);
    }

    /** One element and what it holds, or null when an element or an attribute is not a plain shape's. */
    private static function shapes(\DOMElement $element, string $more = ''): ?string
    {
        $name = (string) $element->localName;
        if ($element->namespaceURI !== self::NS || !in_array($name, self::INLINE_ELEMENTS, true)) {
            return null;
        }
        $html = '<' . $name . $more;
        foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
            $key = $attribute->localName;
            if ($attribute->namespaceURI !== null || in_array($key, ['id', 'class', 'version', 'xmlns'], true)) {
                continue;
            }
            if (!in_array($key, self::INLINE_ATTRIBUTES, true) || str_contains($attribute->value, 'url(')) {
                return null;
            }
            // The root's own size and box are set above.
            if ($more === '' || !in_array($key, ['width', 'height', 'viewBox'], true)) {
                $html .= ' ' . $key . '="' . htmlspecialchars($attribute->value, ENT_QUOTES) . '"';
            }
        }
        $html .= '>';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $inner = self::shapes($child);
                if ($inner === null) {
                    return null;
                }
                $html .= $inner;
            } elseif ($child instanceof \DOMText && trim($child->data) !== '') {
                return null;
            }
        }

        return $html . '</' . $name . '>';
    }

    /**
     * Width and height from clean markup: plain or px numbers, else the viewBox.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public static function size(string $clean): array
    {
        $root = self::parse($clean)->documentElement;
        if ($root === null) {
            return [null, null];
        }
        // Anything from half a pixel up to a size the database column holds; nonsense reads as unknown.
        $whole = static fn (float $number): ?int => $number >= 0.5 && $number < 100_000 ? (int) round($number) : null;
        $number = static function (string $value) use ($whole): ?int {
            return preg_match('/^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/', $value, $match) === 1 ? $whole((float) $match[1]) : null;
        };
        $width = $number($root->getAttribute('width'));
        $height = $number($root->getAttribute('height'));
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
        if (count($box) === 4 && array_filter($box, 'is_numeric') === $box) {
            $width ??= $whole((float) $box[2]);
            $height ??= $whole((float) $box[3]);
        }

        return [$width, $height];
    }

    private static function parse(string $xml): \DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw self::refusal();
        }

        return $document;
    }

    /**
     * Elements are attached before their attributes are set, so a namespace is declared once, on the root.
     * Only the root is created in the namespace and the rest inherit it: createElementNS for every element
     * takes quadratic time.
     */
    private static function copy(\DOMElement $from, \DOMDocument $into, \DOMNode $parent): void
    {
        $to = $parent === $into ? $into->createElementNS(self::NS, 'svg') : $into->createElement((string) $from->localName);
        $parent->appendChild($to);
        if ($parent === $into) {
            $to->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xlink', self::XLINK);
        }
        foreach (iterator_to_array($from->attributes ?? []) as $attribute) {
            self::copyAttribute($attribute, $to);
        }
        if ($from->localName === 'style') {
            self::checkStyle($from->textContent);
            $to->appendChild($into->createTextNode($from->textContent));

            return;
        }
        // Inside an HTML page, title and desc read their content as HTML, so they keep text only.
        $textOnly = in_array($from->localName, ['title', 'desc'], true);
        foreach ($from->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                if (!$textOnly && $child->namespaceURI === self::NS && in_array($child->localName, self::ELEMENTS, true)) {
                    self::copy($child, $into, $to);
                }
            } elseif ($child instanceof \DOMText && !($child instanceof \DOMCdataSection)) {
                $to->appendChild($into->createTextNode($child->data));
            }
        }
    }

    private static function copyAttribute(\DOMAttr $attribute, \DOMElement $to): void
    {
        $name = $attribute->localName;
        $value = $attribute->value;
        $namespace = $attribute->namespaceURI;
        if ($name === 'href' && ($namespace === null || $namespace === self::XLINK)) {
            if (str_starts_with($value, '#') && !self::dangerous($value)) {
                $namespace === null ? $to->setAttribute('href', $value) : $to->setAttributeNS(self::XLINK, 'xlink:href', $value);
            }

            return;
        }
        if ($namespace === self::XML && $name === 'space') {
            $to->setAttributeNS(self::XML, 'xml:space', $value);

            return;
        }
        if ($namespace === null && in_array($name, self::ATTRIBUTES, true) && !self::dangerous($value)) {
            $to->setAttribute($name, $value);
        }
    }

    /** Checked with comments and without: a browser does not read "/*" inside a string or a url() as a comment. */
    private static function dangerous(string $value): bool
    {
        foreach ([self::flatten($value, true), self::flatten($value, false)] as $flat) {
            if (str_contains($flat, '\\') || preg_match('/url\((?!#)/', $flat) === 1 || self::hasAny($flat)) {
                return true;
            }
        }

        return false;
    }

    /** @throws ValidationException */
    private static function checkStyle(string $css): void
    {
        $flat = self::flatten($css, false);
        if (str_contains($flat, '</') || self::dangerous($css)) {
            throw self::refusal();
        }
    }

    /** @throws ValidationException when a pattern gives up, which must not read as clean */
    private static function flatten(string $value, bool $withoutComments): string
    {
        $value = $withoutComments ? preg_replace('~/\*.*?\*/~s', '', $value) : $value;
        $value = $value === null ? null : preg_replace('/[\s\x00-\x1F\x7F]+/u', '', $value);

        return strtolower($value ?? throw self::refusal());
    }

    /**
     * A <use> draws a copy of what it points at. Copies of copies multiply, so a small file could ask a browser
     * to draw billions of elements: a <use> may not point at another <use>, and the copies together stay small.
     *
     * @throws ValidationException
     */
    private static function limitCopies(\DOMDocument $document): void
    {
        $ids = [];
        foreach ((new \DOMXPath($document))->query('//*[@id]') ?: [] as $element) {
            if ($element instanceof \DOMElement) {
                $ids[$element->getAttribute('id')] ??= $element;
            }
        }
        $copies = 0;
        foreach ($document->getElementsByTagName('use') as $use) {
            $href = $use->getAttribute('href') ?: $use->getAttributeNS(self::XLINK, 'href');
            $target = $ids[substr($href, 1)] ?? null;
            if ($target === null) {
                continue;
            }
            if ($target->localName === 'use' || $target->getElementsByTagName('use')->length > 0) {
                throw self::refusal();
            }
            $copies += 1 + $target->getElementsByTagName('*')->length;
            if ($copies > self::MAX_COPIES) {
                throw self::refusal();
            }
        }
    }

    private static function hasAny(string $flat): bool
    {
        foreach (self::DANGEROUS as $needle) {
            if (str_contains($flat, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function refusal(): ValidationException
    {
        return new ValidationException(['file' => self::MESSAGE]);
    }
}
