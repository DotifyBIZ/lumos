<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * A theme's header, footer, popups and synced sections built in the page editor,
 * as Elementor's Theme Builder builds them. Each is an entry of type template with a row in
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
 * Every popup that matches is on the page, closed until a link to #popup-<id>
 * opens it, or the page loads if its settings say so. A synced section has no
 * conditions: it shows where a layout places it (Layout).
 *
 * @phpstan-type Place array{entry: Entry|null, front: bool, archive: bool, missing: bool}
 * @phpstan-type Popup array{trigger: string, delay: int, times: int, width: int, place: string, full: bool, backdrop: bool, close: bool}
 */
final class ThemeParts
{
    public const PARTS = ['header', 'footer', 'popup', 'section'];

    /**
     * A popup's settings: link (opened by a link to it) or load (opened when the page loads, after delay seconds);
     * times, how many times a visitor sees it on load, 0 for every visit; width in pixels, or the full width; place,
     * top, middle or bottom of the window; backdrop, whether it dims the page and keeps it from use while open; close,
     * whether it has a close button.
     */
    public const POPUP = [
        'trigger' => 'link', 'delay' => 0, 'times' => 0, 'width' => 640, 'place' => 'middle', 'full' => false, 'backdrop' => true,
        'close' => true,
    ];

    public const PLACES = ['top', 'middle', 'bottom'];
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
     * A popup's settings as an admin or an import sent them, within bounds; a number or place that is missing takes
     * POPUP's, and a switch that is missing is off, as a form sends it.
     *
     * @param array<mixed> $sent
     * @return Popup
     */
    public static function popup(array $sent): array
    {
        $number = static fn (string $key, int $min, int $max, int $default): int
            => is_numeric($sent[$key] ?? null) ? max($min, min($max, (int) $sent[$key])) : $default;

        return [
            'trigger' => ($sent['trigger'] ?? '') === 'load' ? 'load' : 'link',
            'delay' => $number('delay', 0, 600, self::POPUP['delay']),
            'times' => $number('times', 0, 100, self::POPUP['times']),
            'width' => $number('width', 200, 1600, self::POPUP['width']),
            'place' => in_array($sent['place'] ?? null, self::PLACES, true) ? $sent['place'] : self::POPUP['place'],
            'full' => in_array($sent['full'] ?? null, [true, '1'], true),
            'backdrop' => in_array($sent['backdrop'] ?? null, [true, '1'], true),
            'close' => in_array($sent['close'] ?? null, [true, '1'], true),
        ];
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

    /** @return array{part: string, conditions: list<string>, settings: Popup}|null */
    public function of(int $entryId): ?array
    {
        $row = $this->db->one('SELECT part, conditions, settings FROM theme_parts WHERE content_id = ?', [$entryId]);

        return $row === null ? null : [
            'part' => (string) $row['part'],
            'conditions' => self::decode((string) $row['conditions']),
            'settings' => self::popup(self::settings($row['settings']) + self::POPUP),
        ];
    }

    /**
     * @param list<string>                                                      $conditions already clean()
     * @param Popup|null $settings   a popup's, from popup(); null keeps them
     */
    public function save(int $entryId, string $part, array $conditions, ?array $settings = null): void
    {
        if (!in_array($part, self::PARTS, true)) {
            throw new \InvalidArgumentException('Unknown theme part: ' . $part);
        }
        $this->db->run(
            'INSERT INTO theme_parts (content_id, part, conditions, settings) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE part = VALUES(part), conditions = VALUES(conditions), settings = COALESCE(VALUES(settings), settings)',
            [
                $entryId, $part, json_encode($conditions, JSON_THROW_ON_ERROR),
                $settings === null ? null : json_encode($settings, JSON_THROW_ON_ERROR),
            ],
        );
    }

    /**
     * The published popups that show at a place in a language, oldest first, with their settings.
     *
     * @param Place $place
     * @return list<array{id: int, settings: Popup}>
     */
    public function popups(string $locale, array $place): array
    {
        $rows = $this->db->all(
            "SELECT c.id, p.conditions, p.settings FROM theme_parts p JOIN content c ON c.id = p.content_id
             WHERE p.part = 'popup' AND c.locale = ? AND c.status = ? ORDER BY c.id",
            [$locale, Entries::PUBLISHED],
        );
        $shown = [];
        foreach ($rows as $row) {
            if (self::score(self::decode((string) $row['conditions']), $place) > 0) {
                $shown[] = ['id' => (int) $row['id'], 'settings' => self::popup(self::settings($row['settings']) + self::POPUP)];
            }
        }

        return $shown;
    }

    /**
     * The layout of a published synced section, or null.
     *
     * @return array<mixed>|null
     */
    public function section(int $id): ?array
    {
        $row = $this->db->one(
            "SELECT c.body FROM theme_parts p JOIN content c ON c.id = p.content_id WHERE p.part = 'section' AND c.id = ? AND c.status = ?",
            [$id, Entries::PUBLISHED],
        );
        $body = $row === null ? null : json_decode((string) $row['body'], true);

        return is_array($body) ? $body : null;
    }

    /**
     * The entries whose layout places a synced section, by title.
     *
     * @return list<array{id: int, type: string, path: string, title: string}>
     */
    public function uses(int $id): array
    {
        // As Layout::clean() keeps the node and Entries stores it, so a longer id never matches.
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'type' => (string) $row['type'], 'path' => (string) $row['path'], 'title' => (string) $row['title'],
        ], $this->db->all(
            'SELECT id, type, path, title FROM content WHERE body LIKE ? ORDER BY title, id',
            ['%"type":"synced","content":{"entry":' . $id . '}%'],
        ));
    }

    /**
     * The sections a theme offers to place, in this language: each key its theme.json names under "sections"
     * ({"hero": {"en": "Hero", "pl": "…"}}) is a section in sections/<key>.json, whose texts may be given per
     * language the same way. A section clean() would not keep is left out.
     *
     * @return list<array{title: string, section: array<string, mixed>}>
     */
    public static function ready(string $themeDirectory, string $locale): array
    {
        $file = $themeDirectory . '/theme.json';
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $names = is_array($manifest) && is_array($manifest['sections'] ?? null) ? $manifest['sections'] : [];
        $ready = [];
        foreach (array_slice($names, 0, 50, true) as $key => $name) {
            $file = $themeDirectory . '/sections/' . $key . '.json';
            if (!is_string($key) || preg_match('/^[a-z0-9-]{1,40}$/D', $key) !== 1 || !is_file($file)) {
                continue;
            }
            $section = self::translate(json_decode((string) file_get_contents($file), true), $locale);
            try {
                $body = Layout::clean(['v' => 1, 'sections' => [$section]], null, true, false, static fn (int $id): ?array => null);
            } catch (ValidationException) {
                continue;
            }
            $name = self::translate($name, $locale);
            if (in_array($body['sections'][0]['type'] ?? null, ['section', 'container'], true)) {
                $ready[] = ['title' => is_string($name) ? mb_substr($name, 0, 60) : $key, 'section' => $body['sections'][0]];
            }
        }

        return $ready;
    }

    /** A value with every text given per language ({"en": …, "pl": …}) in this one, else in English. */
    private static function translate(mixed $value, string $locale): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (is_string($value['en'] ?? null)) {
            return is_string($value[$locale] ?? null) ? $value[$locale] : $value['en'];
        }

        return array_map(static fn (mixed $item): mixed => self::translate($item, $locale), $value);
    }

    /** @return array<mixed> */
    private static function settings(mixed $json): array
    {
        $settings = is_string($json) ? json_decode($json, true) : null;

        return is_array($settings) ? $settings : [];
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
