<?php

declare(strict_types=1);

namespace Dotify\Lumos\Utils;

/** URL-safe names from titles: lowercase ASCII letters, digits and single hyphens. */
final class Slug
{
    /** Letters with marks in the languages Lumos sites are written in, spelled without them. */
    private const LETTERS = [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'č' => 'c', 'ç' => 'c',
        'ď' => 'd', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ě' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i',
        'ï' => 'i', 'ľ' => 'l', 'ĺ' => 'l', 'ň' => 'n', 'ñ' => 'n', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'ø' => 'o', 'ő' => 'o', 'œ' => 'oe', 'ř' => 'r', 'ŕ' => 'r', 'š' => 's', 'ß' => 'ss', 'ť' => 't', 'ú' => 'u',
        'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ů' => 'u', 'ű' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z',
    ];

    /** Empty when nothing usable is left, so callers pick their own fallback. */
    public static function make(string $text, int $max = 80): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtr(mb_strtolower($text), self::LETTERS)), '-');
        if (strlen($slug) <= $max) {
            return $slug;
        }
        $cut = substr($slug, 0, $max + 1);
        $hyphen = strrpos($cut, '-');

        return rtrim($hyphen === false || $hyphen === 0 ? substr($slug, 0, $max) : substr($cut, 0, $hyphen), '-');
    }
}
