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

    /** Lower-case, without white space or control characters, as a browser would read it. */
    private const DANGEROUS = ['javascript:', 'expression(', '@import', 'behavior', '-moz-binding'];

    /** @throws ValidationException */
    public static function clean(string $xml): string
    {
        if (!mb_check_encoding($xml, 'UTF-8') || preg_match('/<!(?:DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw self::refusal();
        }
        $source = self::parse($xml);
        $root = $source->documentElement;
        if ($root === null || $root->localName !== 'svg' || $root->namespaceURI !== self::NS) {
            throw self::refusal();
        }
        $instructions = (new \DOMXPath($source))->query('//processing-instruction()');
        if ($instructions === false || $instructions->length !== 0) {
            throw self::refusal();
        }

        $target = new \DOMDocument('1.0', 'UTF-8');
        self::copy($root, $target, $target);

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $target->saveXML($target->documentElement);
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
        $number = static function (string $value): ?int {
            return preg_match('/^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/', $value, $match) === 1 && (float) $match[1] >= 0.5
                ? (int) round((float) $match[1]) : null;
        };
        $width = $number($root->getAttribute('width'));
        $height = $number($root->getAttribute('height'));
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
        if (count($box) === 4 && array_filter($box, 'is_numeric') === $box) {
            $width ??= (float) $box[2] >= 0.5 ? (int) round((float) $box[2]) : null;
            $height ??= (float) $box[3] >= 0.5 ? (int) round((float) $box[3]) : null;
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

    /** Elements are attached before their attributes are set, so a namespace is declared once, on the root. */
    private static function copy(\DOMElement $from, \DOMDocument $into, \DOMNode $parent): void
    {
        $to = $into->createElementNS(self::NS, (string) $from->localName);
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
        foreach ($from->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                if ($child->namespaceURI === self::NS && in_array($child->localName, self::ELEMENTS, true)) {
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

    private static function dangerous(string $value): bool
    {
        $flat = self::flatten($value);

        return str_contains($flat, '\\') || preg_match('/url\((?!#)/', $flat) === 1 || self::hasAny($flat);
    }

    /** @throws ValidationException */
    private static function checkStyle(string $css): void
    {
        $flat = self::flatten($css);
        if (str_contains($flat, '</') || self::dangerous($css)) {
            throw self::refusal();
        }
    }

    private static function flatten(string $value): string
    {
        $value = (string) preg_replace('~/\*.*?\*/~s', '', $value);

        return strtolower((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', '', $value));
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
