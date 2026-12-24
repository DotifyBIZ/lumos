<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Utils\Slug;

/**
 * Fills the table of contents blocks of a rendered page (see views/blocks/toc.php): each lists the page's headings of
 * the levels it was given and links to them, and the headings that have no id get one made from their text, so the
 * links keep working. A block with the scope content lists only the headings inside the post content (the markers
 * views/blocks/post-content.php leaves around it). No script.
 */
final class Toc
{
    /** A block leaves this where its list goes; the nav around it is the block's. */
    private const MARK = '~(<nav class="l-toc__nav"[^>]*>(?:(?!</nav>).)*?)<!--l-toc:([1-6](?:,[1-6]){0,5})\|(ol|ul)'
        . '(\|content)?-->(\s*</nav>)~s';

    /** @param bool $editor keep an empty block, so it can be found and chosen */
    public static function apply(string $html, bool $editor = false): string
    {
        $taken = [];
        if (preg_match_all('/\sid=(["\'])([^"\']+)\1/i', $html, $ids) > 0) {
            $taken = array_fill_keys($ids[2], true);
        }
        $headings = [];
        $inside = 0;
        $pattern = '~<!--(/?)l-content-->|<h([1-6])\b([^>]*)>(.*?)</h\2>~is';
        $html = (string) preg_replace_callback($pattern, static function (array $found) use (&$headings, &$taken, &$inside): string {
            if (!isset($found[2])) {
                $inside = max(0, $inside + ($found[1] === '' ? 1 : -1));

                return $found[0];
            }
            $found = [$found[0], ...array_slice($found, 2)];
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($found[3]), ENT_QUOTES | ENT_HTML5)));
            if ($text === '') {
                return $found[0];
            }
            $attributes = $found[2];
            if (preg_match('/\sid=(["\'])([^"\']+)\1/i', $attributes, $has) === 1) {
                $id = $has[2];
            } else {
                $base = Slug::make($text, 60);
                $base = $base === '' ? 'section' : $base;
                $id = $base;
                for ($n = 2; isset($taken[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $taken[$id] = true;
                $attributes .= ' id="' . $id . '"';
            }
            $headings[] = [(int) $found[1], $id, $text, $inside > 0];

            return '<h' . $found[1] . $attributes . '>' . $found[3] . '</h' . $found[1] . '>';
        }, $html);

        return (string) preg_replace_callback(self::MARK, static function (array $found) use ($headings, $editor): string {
            $levels = array_map('intval', explode(',', $found[2]));
            $scoped = $found[4] !== '';
            $shown = array_values(array_filter(
                $headings,
                static fn (array $heading): bool => in_array($heading[0], $levels, true) && (!$scoped || $heading[3]),
            ));
            if ($shown === []) {
                return $editor ? $found[1] . $found[5] : '';
            }
            // Each level sits one step in from the one above it, from the highest the page has among those chosen.
            $top = min(array_column($shown, 0));
            $list = '';
            foreach ($shown as [$level, $id, $text]) {
                $list .= '<li class="l-toc__item l-toc__item--d' . ($level - $top + 1) . '"><a class="l-toc__link" href="#'
                    . htmlspecialchars($id, ENT_QUOTES) . '">' . htmlspecialchars($text, ENT_QUOTES) . '</a></li>';
            }

            return $found[1] . '<' . $found[3] . ' class="l-toc__list">' . $list . '</' . $found[3] . '>' . $found[5];
        }, $html);
    }
}
