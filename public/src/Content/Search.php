<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;

/**
 * The site's own search: an index of the words of its public entries, kept in the database. Words are read in
 * lower case with Polish letters plain, so "zolw" finds "żółw". A word also finds its other forms, as "kawa" finds
 * "kawę" and "coffee" finds "coffees", and a word with a typo finds the word meant. Words in a title count most,
 * then the summary and search description, then the text; a word few entries use counts more than a common one.
 * Admins tune it (Admin\SearchController): words that mean the same, and entries pinned first for a query.
 *
 * @phpstan-type SearchTerm array{id: int, locale: string, query: string, shown: string, searches: int, results: int, last_at: string}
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
    private const SYNONYM = 0.9;

    /** The most synonym groups, words in a group and pinned results kept. */
    public const MAX_GROUPS = 200;
    public const MAX_GROUP = 20;
    public const MAX_PINS = 200;

    /** The most searches kept for the report, the most recent; and how many of each list it shows. */
    public const TERMS_KEPT = 1000;
    public const TERMS_SHOWN = 50;

    /** The content fields of blocks that hold text visitors read. */
    private const READ = ['html', 'text', 'title', 'label', 'before', 'after', 'words', 'features', 'period'];

    private const PLAIN = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

    public function __construct(
        private readonly Database $db,
        private readonly Entries $entries,
        private readonly Settings $settings,
    ) {
    }

    /**
     * What a visitor finds on the site in one language: its live entries of these types that search engines may
     * index too, read first if they changed; only those of one type, filed under one category or published since a
     * time, when asked. Words hold only letters and digits, so none is a LIKE wildcard.
     *
     * @param list<string>                                              $types
     * @param array{type?: string, category?: int, since?: string}      $only
     * @return list<array{id: int, score: float}>
     */
    public function site(string $query, string $locale, array $types, int $limit = 50, array $only = []): array
    {
        $entries = $this->entries->indexable($types);
        $this->refresh($entries);
        $filed = null;
        if (isset($only['category'])) {
            $rows = $this->db->all('SELECT content_id FROM content_terms WHERE term_id = ?', [$only['category']]);
            $filed = array_map(intval(...), array_column($rows, 'content_id'));
        }
        $among = [];
        foreach ($entries as $entry) {
            $kept = $entry['locale'] === $locale && !str_starts_with($entry['path'], '/lumos-')
                && (!isset($only['type']) || $entry['type'] === $only['type'])
                && ($filed === null || in_array($entry['id'], $filed, true))
                && (!isset($only['since']) || $entry['published_at'] >= $only['since']);
            if ($kept) {
                $among[] = $entry['id'];
            }
        }

        return $this->find($query, $among, $limit);
    }

    /**
     * Groups of words that mean the same, as an admin writes them: one group a line, its words separated by commas.
     * Each word is kept as the index reads it.
     *
     * @return list<list<string>>
     * @throws ValidationException when there are too many
     */
    public static function synonyms(string $text): array
    {
        $groups = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $words = array_values(array_unique(array_map(
                static fn (string $phrase): string => implode(' ', self::words($phrase)),
                explode(',', $line),
            )));
            $words = array_values(array_filter($words, static fn (string $word): bool => $word !== '' && !str_contains($word, ' ')));
            if (count($words) > self::MAX_GROUP) {
                throw new ValidationException(['synonyms' => 'A group holds at most 20 words.']);
            }
            if (count($words) > 1) {
                $groups[] = $words;
            }
        }
        if (count($groups) > self::MAX_GROUPS) {
            throw new ValidationException(['synonyms' => 'Keep at most 200 groups.']);
        }

        return $groups;
    }

    /**
     * The entries pinned first for each query, in order.
     *
     * @return list<array{query: string, id: int}>
     */
    public function pinned(): array
    {
        $pins = [];
        foreach ((array) $this->settings->get('search.pinned', []) as $pin) {
            if (is_array($pin) && is_string($pin['query'] ?? null) && is_int($pin['id'] ?? null)) {
                $pins[] = ['query' => $pin['query'], 'id' => $pin['id']];
            }
        }

        return $pins;
    }

    /** Pins an entry first for a query, after any pinned for it before. */
    public function pin(string $query, int $contentId): void
    {
        $query = implode(' ', array_unique(self::words($query)));
        if ($query === '') {
            throw new ValidationException(['query' => 'Enter what visitors search for.']);
        }
        $pins = array_values(array_filter(
            $this->pinned(),
            static fn (array $pin): bool => $pin['query'] !== $query || $pin['id'] !== $contentId,
        ));
        if (count($pins) >= self::MAX_PINS) {
            throw new ValidationException(['query' => 'Keep at most 200 pinned results.']);
        }
        $pins[] = ['query' => $query, 'id' => $contentId];
        $this->settings->set('search.pinned', $pins);
    }

    /** Counts a visitor's search for the report, with how many results it had. */
    public function searched(string $locale, string $query, int $results): void
    {
        $shown = mb_substr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query))), 0, 200);
        $query = mb_substr(implode(' ', array_unique(self::words($query))), 0, 200);
        if ($query === '') {
            return;
        }
        $now = Database::now();
        $added = $this->db->run(
            'INSERT INTO search_terms (locale, query, shown, searches, results, last_at) VALUES (?, ?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE shown = VALUES(shown), searches = searches + 1, results = VALUES(results), last_at = VALUES(last_at)',
            [$locale, $query, $shown, $results, $now],
        )->rowCount() === 1;
        if ($added) {
            // ponytail: trimmed on each new query, as the 404 log is; the scheduled tasks (#75) can take this over.
            $this->db->run(
                'DELETE FROM search_terms WHERE id NOT IN (SELECT id FROM (SELECT id FROM search_terms ORDER BY last_at DESC, id DESC
                 LIMIT ' . self::TERMS_KEPT . ') kept)',
            );
        }
    }

    /**
     * What visitors search for, most often first: the searches that found nothing, and all of them.
     *
     * @return array{empty: list<SearchTerm>, top: list<SearchTerm>}
     */
    public function terms(): array
    {
        $list = fn (string $where): array => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'locale' => (string) $row['locale'],
            'query' => (string) $row['query'],
            'shown' => (string) $row['shown'],
            'searches' => (int) $row['searches'],
            'results' => (int) $row['results'],
            'last_at' => (string) $row['last_at'],
        ], $this->db->all(
            'SELECT id, locale, query, shown, searches, results, last_at FROM search_terms' . $where
            . ' ORDER BY searches DESC, last_at DESC, id DESC LIMIT ' . self::TERMS_SHOWN,
        ));

        return ['empty' => $list(' WHERE results = 0'), 'top' => $list('')];
    }

    public function forgetTerm(int $id): void
    {
        $this->db->delete('search_terms', ['id' => $id]);
    }

    /** Takes the pin at this place in pinned() off. */
    public function unpin(int $index): void
    {
        $pins = $this->pinned();
        unset($pins[$index]);
        $this->settings->set('search.pinned', array_values($pins));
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
        // Pinned for this very query, in their order, if the visitor may find them.
        $pinned = [];
        foreach ($this->pinned() as $pin) {
            if ($pin['query'] === implode(' ', $asked) && in_array($pin['id'], $among, true)) {
                $pinned[$pin['id']] = ['id' => $pin['id'], 'score' => 0.0];
            }
        }
        $pinned = array_values($pinned);
        $groups = (array) $this->settings->get('search.synonyms', []);
        $matches = [];
        foreach ($asked as $word) {
            $matches[$word] = $this->matches($word);
            foreach ($groups as $group) {
                if (is_array($group) && in_array($word, $group, true)) {
                    foreach ($group as $same) {
                        foreach (is_string($same) && $same !== $word ? $this->matches($same) : [] as $id => $quality) {
                            $matches[$word][$id] = max($matches[$word][$id] ?? 0.0, $quality * self::SYNONYM);
                        }
                    }
                }
            }
            if ($matches[$word] === []) {
                return array_slice($pinned, 0, $limit);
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
        $best = $pinned;
        $first = array_column($pinned, 'id');
        foreach ($scores as $id => $score) {
            if (!in_array($id, $first, true)) {
                $best[] = ['id' => $id, 'score' => round($score, 4)];
            }
        }

        return array_slice($best, 0, $limit);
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
