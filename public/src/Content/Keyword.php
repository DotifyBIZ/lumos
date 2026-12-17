<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * How well an entry uses its focus keyword, checked as Yoast checks it: in the search title, the description, the
 * address, the first paragraph and a subheading, used often enough but not too often, in a text long enough to rank.
 * Words match by their stem with Polish letters read plainly, so "kawa" also finds "kawę" and "kawy", and "coffee"
 * finds "coffees".
 */
final class Keyword
{
    public const CHECKS = ['title', 'description', 'address', 'intro', 'headings', 'density', 'length'];

    private const PLAIN = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

    /**
     * @param array{title: string, description: string, slug: string, html: string} $entry what search engines read:
     *        its search title and description, or else its title and summary
     * @return array<value-of<self::CHECKS>, bool> each check, passed or not; none without a keyword
     */
    public static function check(string $keyword, array $entry): array
    {
        $stems = array_map(
            static fn (string $word): array => ['stem' => self::stem($word), 'exact' => mb_strlen($word) < 4],
            self::words($keyword),
        );
        if ($stems === []) {
            return [];
        }
        $found = static fn (string $text): bool => self::count($stems, self::words($text)) > 0;
        $words = self::words($entry['html']);
        preg_match('#<p\b[^>]*>(.*?)</p>#is', $entry['html'], $intro);
        preg_match_all('#<h[2-6]\b[^>]*>(.*?)</h[2-6]>#is', $entry['html'], $headings);
        $density = $words === [] ? 0 : self::count($stems, $words) / count($words) * 100;

        return [
            'title' => $found($entry['title']),
            'description' => $found($entry['description']),
            'address' => $found(str_replace('-', ' ', $entry['slug'])),
            'intro' => $found($intro[1] ?? ''),
            'headings' => array_filter($headings[1], $found) !== [],
            'density' => $density >= 0.5 && $density <= 3,
            'length' => count($words) >= 300,
        ];
    }

    /**
     * The checks of an entry's own focus keyword, on what search engines read of it.
     *
     * @return array<value-of<self::CHECKS>, bool>
     */
    public static function of(Entry $entry): array
    {
        return self::check($entry->seo['keyword'] ?? '', [
            'title' => $entry->seo['title'] ?? $entry->title,
            'description' => $entry->seo['description'] ?? $entry->excerpt,
            'slug' => $entry->slug,
            'html' => self::html($entry->body),
        ]);
    }

    /**
     * The text of a layout as HTML, for check(): its headings and its text blocks, in order.
     *
     * @param array<mixed> $document
     */
    public static function html(array $document): string
    {
        $html = '';
        $walk = static function (mixed $nodes) use (&$walk, &$html): void {
            foreach (is_array($nodes) ? $nodes : [] as $node) {
                $content = is_array($node) && is_array($node['content'] ?? null) ? $node['content'] : [];
                $text = is_string($content['html'] ?? null) ? $content['html'] : '';
                if (($node['type'] ?? null) === 'heading') {
                    $tag = in_array($content['tag'] ?? null, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) ? $content['tag'] : 'h2';
                    $html .= '<' . $tag . '>' . $text . '</' . $tag . '>';
                } elseif (($node['type'] ?? null) === 'text') {
                    $html .= $text;
                }
                $walk(is_array($node) ? $node['children'] ?? [] : []);
            }
        };
        $walk($document['sections'] ?? []);

        return $html;
    }

    /** @return list<string> the words of a text or HTML, lower case, with Polish letters read plainly */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('#<[^>]+>#', ' ', $text);
        $text = strtr(mb_strtolower(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)), self::PLAIN);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $match);

        return $match[0];
    }

    /** A word without the ending inflection changes: two letters off a long word, one off a short one. */
    private static function stem(string $word): string
    {
        $length = mb_strlen($word);

        return $length >= 6 ? mb_substr($word, 0, $length - 2) : ($length >= 4 ? mb_substr($word, 0, $length - 1) : $word);
    }

    /**
     * How many times the keyword's words follow each other in these words.
     *
     * @param list<array{stem: string, exact: bool}> $stems
     * @param list<string>                           $words
     */
    private static function count(array $stems, array $words): int
    {
        $count = 0;
        for ($i = 0, $last = count($words) - count($stems); $i <= $last; $i++) {
            foreach ($stems as $k => $stem) {
                $word = $words[$i + $k];
                if ($stem['exact'] ? $word !== $stem['stem'] : !str_starts_with($word, $stem['stem'])) {
                    continue 2;
                }
            }
            $count++;
        }

        return $count;
    }
}
