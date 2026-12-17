<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;

/**
 * The site's own search: an index of the words of its public entries, kept in the database. Words are read in
 * lower case with Polish letters plain, so "zolw" finds "żółw". A word also finds its other forms, as "kawa" finds
 * "kawę" and "coffee" finds "coffees", and a word with a typo finds the word meant. Words in a title count most,
 * then the summary and search description, then the text; a word few entries use counts more than a common one.
 */
final class Search
{
    /** How much a word counts where it stands. */
    private const TITLE = 10;
    private const SUMMARY = 3;
    private const TEXT = 1;

    /** How well a word found matches the word asked for. */
    private const EXACT = 1.0;
    private const FORM = 0.8;
    private const TYPO = 0.5;

    /** The content fields of blocks that hold text visitors read. */
    private const READ = ['html', 'text', 'title', 'label', 'before', 'after', 'words', 'features', 'period'];

    private const PLAIN = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

    public function __construct(private readonly Database $db, private readonly Entries $entries)
    {
    }

    /**
     * What a visitor finds on the site in one language: its live entries of these types that search engines may
     * index too, read first if they changed. Words hold only letters and digits, so none is a LIKE wildcard.
     *
     * @param list<string> $types
     * @return list<array{id: int, score: float}>
     */
    public function site(string $query, string $locale, array $types, int $limit = 50): array
    {
        $entries = $this->entries->indexable($types);
        $this->refresh($entries);
        $among = [];
        foreach ($entries as $entry) {
            if ($entry['locale'] === $locale && !str_starts_with($entry['path'], '/lumos-')) {
                $among[] = $entry['id'];
            }
        }

        return $this->find($query, $among, $limit);
    }

    /**
     * Reads again each of these entries that changed since it was last read, and forgets any entry not among them.
     *
     * @param list<array{id: int, updated_at: string}> $entries every entry search may find
     */
    public function refresh(array $entries): void
    {
        $read = [];
        foreach ($this->db->all('SELECT content_id, read_at FROM search_documents') as $row) {
            $read[(int) $row['content_id']] = (string) $row['read_at'];
        }
        foreach ($entries as $entry) {
            // Times are to the second: an entry changed in the second it was read may have changed after.
            if (!isset($read[$entry['id']]) || $entry['updated_at'] >= $read[$entry['id']]) {
                $found = $this->entries->find($entry['id']);
                if ($found !== null) {
                    $this->index($found);
                }
            }
            unset($read[$entry['id']]);
        }
        foreach (array_keys($read) as $gone) {
            $this->forget($gone);
        }
    }

    /** Reads an entry's words into the index, in place of what was read of it before. */
    public function index(Entry $entry): void
    {
        $weights = [];
        $count = static function (string $text, int $weight) use (&$weights): void {
            foreach (self::words($text) as $word) {
                $weights[$word] = ($weights[$word] ?? 0) + $weight;
            }
        };
        $count($entry->title, self::TITLE);
        $count($entry->excerpt . ' ' . ($entry->seo['title'] ?? '') . ' ' . ($entry->seo['description'] ?? ''), self::SUMMARY);
        $count(self::text($entry->body), self::TEXT);

        $this->db->transaction(function (Database $db) use ($entry, $weights): void {
            $db->run('DELETE FROM search_postings WHERE content_id = ?', [$entry->id]);
            $ids = $this->ids(array_map(strval(...), array_keys($weights)));
            foreach (array_chunk(array_keys($weights), 500) as $chunk) {
                $rows = [];
                $params = [];
                foreach ($chunk as $word) {
                    $rows[] = '(?, ?, ?)';
                    array_push($params, $ids[(string) $word], $entry->id, min($weights[$word], 65535));
                }
                $db->run('INSERT INTO search_postings (word_id, content_id, weight) VALUES ' . implode(', ', $rows), $params);
            }
            $db->run(
                'INSERT INTO search_documents (content_id, read_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE read_at = VALUES(read_at)',
                [$entry->id, Database::now()],
            );
        });
    }

    public function forget(int $contentId): void
    {
        $this->db->run('DELETE FROM search_postings WHERE content_id = ?', [$contentId]);
        $this->db->run('DELETE FROM search_documents WHERE content_id = ?', [$contentId]);
    }

    /**
     * The entries among $among that hold every word of the query, best first.
     *
     * @param list<int> $among the entries the visitor may find, as refresh() was given them
     * @return list<array{id: int, score: float}>
     */
    public function find(string $query, array $among, int $limit = 50): array
    {
        $asked = array_values(array_unique(self::words($query)));
        if ($asked === [] || $among === []) {
            return [];
        }
        $matches = [];
        foreach ($asked as $word) {
            $matches[$word] = $this->matches($word);
            if ($matches[$word] === []) {
                return [];
            }
        }
        $wordIds = array_unique(array_merge(...array_values(array_map(array_keys(...), $matches))));
        $postings = [];
        $frequency = [];
        $words = implode(', ', array_map(intval(...), $wordIds));
        $entries = implode(', ', array_map(intval(...), $among));
        $sql = "SELECT word_id, content_id, weight FROM search_postings WHERE word_id IN ($words) AND content_id IN ($entries)";
        foreach ($this->db->all($sql) as $row) {
            $postings[(int) $row['content_id']][(int) $row['word_id']] = (int) $row['weight'];
            $frequency[(int) $row['word_id']] = ($frequency[(int) $row['word_id']] ?? 0) + 1;
        }
        $total = count($among);
        $scores = [];
        foreach ($postings as $contentId => $has) {
            $score = 0.0;
            foreach ($matches as $found) {
                $best = 0.0;
                foreach ($found as $wordId => $quality) {
                    if (isset($has[$wordId])) {
                        $rarity = log(1 + $total / $frequency[$wordId]);
                        $best = max($best, $quality * log(1 + $has[$wordId]) * $rarity);
                    }
                }
                if ($best === 0.0) {
                    continue 2;
                }
                $score += $best;
            }
            $scores[$contentId] = $score;
        }
        arsort($scores);
        $best = [];
        foreach (array_slice($scores, 0, $limit, true) as $id => $score) {
            $best[] = ['id' => $id, 'score' => round($score, 4)];
        }

        return $best;
    }

    /**
     * The words of a text or HTML as the index keeps them: lower case, Polish letters plain, at least two letters.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = (string) preg_replace(['#<(script|style)\b.*?</\1>#is', '#<[^>]+>#'], ' ', $text);
        $text = strtr(mb_strtolower(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)), self::PLAIN);
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $text, $match);

        return array_map(static fn (string $word): string => mb_substr($word, 0, 64), $match[0]);
    }

    /**
     * The text visitors read in a layout: what its blocks say, in order.
     *
     * @param array<mixed> $document
     */
    public static function text(array $document): string
    {
        $parts = [];
        // A block's content, the items of a list, accordion or tabs, and the sections, columns and blocks inside.
        $read = static function (mixed $value) use (&$read, &$parts): void {
            if (is_string($value)) {
                $parts[] = $value;

                return;
            }
            foreach (is_array($value) ? $value : [] as $key => $inner) {
                if (is_int($key) || in_array($key, [...self::READ, 'items', 'content', 'children'], true)) {
                    $read($inner);
                }
            }
        };
        $read($document['sections'] ?? []);

        return implode(' ', $parts);
    }

    /**
     * The words of the index a word asked for finds, by id, with how well each matches: the word itself, its other
     * forms (the same beginning, a few letters more or less at the end) and, when neither is there, the words one
     * or two letters off it.
     *
     * @return array<int, float>
     */
    private function matches(string $word): array
    {
        $length = mb_strlen($word);
        // A number is only itself.
        $number = ctype_digit($word);
        $stem = match (true) {
            $number || $length < 4 => $word,
            $length < 6 => mb_substr($word, 0, $length - 1),
            default => mb_substr($word, 0, $length - 2),
        };
        $found = [];
        $sql = 'SELECT id, word FROM search_words WHERE word LIKE ? AND CHAR_LENGTH(word) <= ?';
        foreach ($this->db->all($sql, [$stem . '%', $number ? $length : $length + 4]) as $row) {
            $found[(int) $row['id']] = $row['word'] === $word ? self::EXACT : self::FORM;
        }
        if ($found !== [] || $number || $length < 4) {
            return $found;
        }
        // ponytail: a typo in the first letter is not found; a trigram table would find it, if that is ever missed.
        $first = mb_substr($word, 0, 1) . '%';
        $rows = $this->db->all(
            'SELECT id, word FROM search_words WHERE word LIKE ? AND CHAR_LENGTH(word) BETWEEN ? AND ?',
            [$first, $length - 2, $length + 2],
        );
        $allowed = $length <= 5 ? 1 : 2;
        foreach ($rows as $row) {
            if (levenshtein($word, (string) $row['word']) <= $allowed) {
                $found[(int) $row['id']] = self::TYPO;
            }
        }

        return $found;
    }

    /**
     * The ids of these words in the index, which adds those it does not have yet.
     *
     * @param list<string> $words
     * @return array<string, int>
     */
    private function ids(array $words): array
    {
        $ids = [];
        $read = function (array $chunk) use (&$ids): void {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all('SELECT id, word FROM search_words WHERE word IN (' . $in . ')', $chunk) as $row) {
                $ids[(string) $row['word']] = (int) $row['id'];
            }
        };
        foreach (array_chunk($words, 500) as $chunk) {
            $read($chunk);
            // Most words are known already: only new ones are added, which is half the time of adding them all.
            $new = array_values(array_filter($chunk, static fn (string $word): bool => !isset($ids[$word])));
            if ($new !== []) {
                $this->db->run('INSERT IGNORE INTO search_words (word) VALUES ' . implode(', ', array_fill(0, count($new), '(?)')), $new);
                $read($new);
            }
        }

        return $ids;
    }
}
