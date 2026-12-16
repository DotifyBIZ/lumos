<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * What changed between two versions of a layout, as the page history shows it
 * side by side: the widgets added, removed or changed, each changed text
 * word by word, the older version's words that went marked on its side and
 * the newer's that came on its own.
 *
 * @phpstan-type Words list<array{0: 'same'|'gone'|'new', 1: string}>
 * @phpstan-type Change array{id: string, type: string, change: 'added'|'removed'|'changed',
 *                            texts: list<array{old: Words, new: Words}>, styled: bool}
 */
final class Compare
{
    /** Past this many word pairs a text is shown as replaced whole, not word by word. */
    private const MAX_PAIRS = 250000;

    /**
     * Every section, column and widget that is new, gone or different, in the newer version's order, those gone after.
     *
     * @param array<mixed> $old
     * @param array<mixed> $new
     * @return list<Change>
     */
    public static function layouts(array $old, array $new): array
    {
        $before = self::nodes($old['sections'] ?? []);
        $after = self::nodes($new['sections'] ?? []);
        $changes = [];
        foreach ($after as $id => $node) {
            $was = $before[$id] ?? null;
            if ($was === null || $was['type'] !== $node['type']) {
                $texts = self::texts([], $node['texts']);
                $changes[] = ['id' => $id, 'type' => $node['type'], 'change' => 'added', 'texts' => $texts, 'styled' => false];
                continue;
            }
            $texts = self::texts($was['texts'], $node['texts']);
            $styled = $was['rest'] !== $node['rest'];
            if ($texts !== [] || $styled) {
                $changes[] = ['id' => $id, 'type' => $node['type'], 'change' => 'changed', 'texts' => $texts, 'styled' => $styled];
            }
        }
        foreach ($before as $id => $node) {
            if (!isset($after[$id]) || $after[$id]['type'] !== $node['type']) {
                $texts = self::texts($node['texts'], []);
                $changes[] = ['id' => $id, 'type' => $node['type'], 'change' => 'removed', 'texts' => $texts, 'styled' => false];
            }
        }

        return $changes;
    }

    /**
     * Two texts word by word: on the older side its words, those that went marked gone; on the newer, those that
     * came marked new. Spaces stay with the words, so each side reads as its text.
     *
     * @return array{old: Words, new: Words}
     */
    public static function words(string $old, string $new): array
    {
        $a = self::split($old);
        $b = self::split($new);
        if (count($a) * count($b) > self::MAX_PAIRS) {
            return ['old' => $old === '' ? [] : [['gone', $old]], 'new' => $new === '' ? [] : [['new', $new]]];
        }
        // The longest run they share, counted from the end: lengths[i][j] for a[i..] and b[j..].
        $lengths = array_fill(0, count($a) + 1, array_fill(0, count($b) + 1, 0));
        for ($i = count($a) - 1; $i >= 0; $i--) {
            for ($j = count($b) - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $a[$i] === $b[$j] ? $lengths[$i + 1][$j + 1] + 1 : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }
        $left = [];
        $right = [];
        $i = 0;
        $j = 0;
        while ($i < count($a) || $j < count($b)) {
            if ($i < count($a) && $j < count($b) && $a[$i] === $b[$j]) {
                self::add($left, 'same', $a[$i++]);
                self::add($right, 'same', $b[$j++]);
            } elseif ($j < count($b) && ($i === count($a) || $lengths[$i][$j + 1] >= $lengths[$i + 1][$j])) {
                self::add($right, 'new', $b[$j++]);
            } else {
                self::add($left, 'gone', $a[$i++]);
            }
        }

        return ['old' => $left, 'new' => $right];
    }

    /**
     * Each node by id: its type, its content's texts by where they are in it, and the rest of it but its children.
     *
     * @return array<string, array{type: string, texts: array<string, string>, rest: array<mixed>}>
     */
    private static function nodes(mixed $nodes): array
    {
        $found = [];
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if (!is_array($node) || !is_string($node['id'] ?? null) || !is_string($node['type'] ?? null)) {
                continue;
            }
            $rest = $node;
            unset($rest['id'], $rest['type'], $rest['children'], $rest['content']);
            $texts = [];
            self::flatten($node['content'] ?? [], '', $texts);
            $found[$node['id']] = ['type' => $node['type'], 'texts' => $texts, 'rest' => $rest];
            $found += self::nodes($node['children'] ?? []);
        }

        return $found;
    }

    /**
     * A content's values as text by their path in it: HTML read as its words, the rest as written.
     *
     * @param array<string, string> $texts
     */
    private static function flatten(mixed $value, string $path, array &$texts): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::flatten($item, $path === '' ? (string) $key : $path . '.' . $key, $texts);
            }
        } elseif (is_string($value)) {
            // A paragraph's or a line's end parts words; a bold word stays one with what follows it.
            $value = (string) preg_replace('#<(br|/p|/li|/h[1-6]|/div|/td|/th|/blockquote)\b[^>]*>#i', ' $0', $value);
            $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5)));
            if ($text !== '') {
                $texts[$path] = $text;
            }
        } elseif (is_int($value) || is_float($value) || is_bool($value)) {
            $texts[$path] = is_bool($value) ? ($value ? '✓' : '✗') : (string) $value;
        }
    }

    /**
     * The texts that differ, compared word by word.
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @return list<array{old: Words, new: Words}>
     */
    private static function texts(array $old, array $new): array
    {
        $texts = [];
        foreach (array_unique([...array_keys($new), ...array_keys($old)]) as $path) {
            if (($old[$path] ?? '') !== ($new[$path] ?? '')) {
                $texts[] = self::words($old[$path] ?? '', $new[$path] ?? '');
            }
        }

        return $texts;
    }

    /** @return list<string> words, each with the space after it */
    private static function split(string $text): array
    {
        preg_match_all('/\S+\s*|\s+/u', $text, $match);

        return $match[0];
    }

    /**
     * Adds a word, joined to the one before when both are marked alike.
     *
     * @param Words                $side
     * @param 'same'|'gone'|'new' $mark
     */
    private static function add(array &$side, string $mark, string $word): void
    {
        $last = count($side) - 1;
        if ($last >= 0 && $side[$last][0] === $mark) {
            $side[$last][1] .= $word;
        } else {
            $side[] = [$mark, $word];
        }
    }
}
