<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * A theme's header and footer built in the page editor, as Elementor's Theme
 * Builder builds them. Each is an entry of type template with a row in
 * theme_parts: which part it is, and where it shows. Conditions are written as
 * Elementor writes them, so imported ones keep their meaning:
 *
 *   include/general                  everywhere
 *   include/singular/front_page      the front page
 *   include/singular/page            every page; include/singular/page/12: page 12
 *   include/singular/post            every post; include/singular/post/34: post 34
 *   include/archive                  category and tag pages
 *   include/singular/not_found404    the page for an address that does not exist
 *
 * and the same with exclude/. A part shows where one of its includes matches
 * and none of its excludes does. Where several headers show, the one whose
 * matching include is most specific wins, as in Elementor; then the newest.
 *
 * @phpstan-type Place array{entry: Entry|null, front: bool, archive: bool, missing: bool}
 */
final class ThemeParts
{
    public const PARTS = ['header', 'footer'];

    /** The most rules a part may have. */
    public const MAX_RULES = 20;

    private const RULE = '#^(include|exclude)/(general|archive|singular(?:/(?:front_page|not_found404|(?:page|post)(?:/\d{1,10})?))?)$#D';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Checks the rules of a part as an admin sent them: known shapes only, each once.
     *
     * @param list<mixed> $rules
     * @return list<string>
     * @throws ValidationException
     */
    public static function clean(array $rules): array
    {
        $clean = [];
        foreach ($rules as $rule) {
            if (!is_string($rule) || preg_match(self::RULE, $rule) !== 1) {
                throw new ValidationException(['conditions' => 'A condition could not be read. Reload the page and try again.']);
            }
            $clean[$rule] = $rule;
        }
        if (count($clean) > self::MAX_RULES) {
            throw new ValidationException(['conditions' => 'A part has at most 20 conditions.']);
        }

        return array_values($clean);
    }

    /**
     * Every part, newest first.
     *
     * @return list<array{id: int, part: string, title: string, status: string, locale: string, conditions: list<string>}>
     */
    public function all(): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'part' => (string) $row['part'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'locale' => (string) $row['locale'],
            'conditions' => self::decode((string) $row['conditions']),
        ], $this->db->all(
            'SELECT c.id, c.title, c.status, c.locale, p.part, p.conditions FROM theme_parts p JOIN content c ON c.id = p.content_id
             ORDER BY p.part, c.id DESC',
        ));
    }

    /** @return array{part: string, conditions: list<string>}|null */
    public function of(int $entryId): ?array
    {
        $row = $this->db->one('SELECT part, conditions FROM theme_parts WHERE content_id = ?', [$entryId]);

        return $row === null ? null : ['part' => (string) $row['part'], 'conditions' => self::decode((string) $row['conditions'])];
    }

    /** @param list<string> $conditions already clean() */
    public function save(int $entryId, string $part, array $conditions): void
    {
        if (!in_array($part, self::PARTS, true)) {
            throw new \InvalidArgumentException('Unknown theme part: ' . $part);
        }
        $this->db->run(
            'INSERT INTO theme_parts (content_id, part, conditions) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE part = VALUES(part), conditions = VALUES(conditions)',
            [$entryId, $part, json_encode($conditions, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * The id of the published part that shows at a place in a language, or null for the theme's own.
     *
     * @param Place $place
     */
    public function pick(string $part, string $locale, array $place): ?int
    {
        $rows = $this->db->all(
            'SELECT c.id, p.conditions FROM theme_parts p JOIN content c ON c.id = p.content_id
             WHERE p.part = ? AND c.locale = ? AND c.status = ? ORDER BY c.id DESC',
            [$part, $locale, Entries::PUBLISHED],
        );
        $best = null;
        $bestScore = 0;
        foreach ($rows as $row) {
            $score = self::score(self::decode((string) $row['conditions']), $place);
            if ($score > $bestScore) {
                [$best, $bestScore] = [(int) $row['id'], $score];
            }
        }

        return $best;
    }

    /**
     * How specifically the rules show the part at the place: 0 when they do not, else the most specific include that matches.
     *
     * @param list<string> $rules
     * @param Place        $place
     */
    public static function score(array $rules, array $place): int
    {
        $best = 0;
        foreach ($rules as $rule) {
            [$mode, $target] = explode('/', $rule, 2);
            $score = self::matches($target, $place);
            if ($score > 0 && $mode === 'exclude') {
                return 0;
            }
            if ($mode === 'include') {
                $best = max($best, $score);
            }
        }

        return $best;
    }

    /**
     * Whether a target names the place, and how specifically: 1 everywhere, 2 a kind of place, 3 one place.
     *
     * @param Place $place
     */
    private static function matches(string $target, array $place): int
    {
        $entry = $place['entry'];
        $parts = explode('/', $target);

        return match (true) {
            $target === 'general' => 1,
            $target === 'archive' => $place['archive'] ? 2 : 0,
            $target === 'singular' => $entry !== null ? 2 : 0,
            $target === 'singular/front_page' => $place['front'] ? 3 : 0,
            $target === 'singular/not_found404' => $place['missing'] ? 3 : 0,
            count($parts) === 2 => $entry?->type === $parts[1] ? 2 : 0,
            count($parts) === 3 => $entry?->type === $parts[1] && $entry->id === (int) $parts[2] ? 3 : 0,
            default => 0,
        };
    }

    /** @return list<string> */
    private static function decode(string $json): array
    {
        $rules = json_decode($json, true);

        return is_array($rules) ? array_values(array_filter($rules, 'is_string')) : [];
    }
}
