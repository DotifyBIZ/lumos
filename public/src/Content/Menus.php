<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;

/**
 * The site's menus. A theme names the places it shows a menu in its
 * theme.json ("menus": {"primary": {"en": "Main menu", "pl": "Menu główne"}});
 * each place has a menu per language, stored in the settings as a flat list
 * whose depth says what sits below what. An item points at a page, so it
 * follows the page when it moves and hides while the page is not published,
 * or at an address.
 *
 * @phpstan-type Item array{label: string, entry: int|null, url: string|null, depth: int}
 * @phpstan-type Link array{label: string, href: string, current: bool, children: list<mixed>}
 */
final class Menus
{
    public const MAX_ITEMS = 200;

    /** Three levels: an item, the items below it, and the items below those. */
    public const MAX_DEPTH = 2;

    private const LOCATION = '/^[a-z][a-z0-9_-]{0,39}$/';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
    ) {
    }

    /**
     * The places a theme shows menus in, named in this language, else in English, else by their key.
     * A theme.json that cannot be read declares none.
     *
     * @return array<string, string>
     */
    public static function locations(string $themeDirectory, string $locale): array
    {
        $file = $themeDirectory . '/theme.json';
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $menus = is_array($manifest) && is_array($manifest['menus'] ?? null) ? $manifest['menus'] : [];
        $locations = [];
        foreach (array_slice($menus, 0, 20, true) as $key => $labels) {
            if (!is_string($key) || preg_match(self::LOCATION, $key) !== 1) {
                continue;
            }
            $label = is_array($labels) ? ($labels[$locale] ?? $labels['en'] ?? null) : null;
            $locations[$key] = is_string($label) && $label !== '' ? mb_substr($label, 0, 60) : $key;
        }

        return $locations;
    }

    /** @return list<Item> the stored menu of this place in this language */
    public function items(string $location, string $locale): array
    {
        return self::stored($this->settings->get(self::name($location, $locale)));
    }

    /** What the stored menu is now, for a save to say which one it started from. */
    public function version(string $location, string $locale): string
    {
        return self::hash($this->items($location, $locale));
    }

    /**
     * Checks a menu from the admin: a list of items, each with a label, a depth at most one below the item
     * before it, and either one of these pages or an address.
     *
     * @param list<int> $pages the ids of the pages an item may point at
     * @return list<Item>
     * @throws ValidationException
     */
    public static function clean(mixed $items, array $pages): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ValidationException(['items' => 'The menu could not be read. Reload the page and try again.']);
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new ValidationException(['items' => 'A menu has at most 200 items.']);
        }
        $clean = [];
        $previous = -1;
        foreach ($items as $item) {
            $label = is_array($item) ? ($item['label'] ?? null) : null;
            $depth = is_array($item) ? ($item['depth'] ?? null) : null;
            $entry = is_array($item) ? ($item['entry'] ?? null) : null;
            $url = is_array($item) ? ($item['url'] ?? null) : null;
            if (
                !is_string($label) || !is_int($depth) || $depth < 0 || $depth > min(self::MAX_DEPTH, $previous + 1)
                || !(is_int($entry) xor is_string($url))
            ) {
                throw new ValidationException(['items' => 'The menu could not be read. Reload the page and try again.']);
            }
            $label = trim($label);
            if (mb_strlen($label) > 100 || preg_match('/[\x00-\x1f\x7f]/', $label) === 1) {
                throw new ValidationException(['items' => 'A label has at most 100 characters, on one line.']);
            }
            if (is_int($entry) && !in_array($entry, $pages, true)) {
                throw new ValidationException(['items' => 'A page in the menu no longer exists. Reload the page and try again.']);
            }
            if (is_string($url)) {
                $url = Html::url($url);
                if ($url === null || strlen($url) > 2000) {
                    throw new ValidationException(['items' => 'A link must be a web address, an email link or a path on this site.']);
                }
                if ($label === '') {
                    throw new ValidationException(['items' => 'A link needs a label.']);
                }
            }
            $clean[] = ['label' => $label, 'entry' => is_int($entry) ? $entry : null, 'url' => $url, 'depth' => $depth];
            $previous = $depth;
        }

        return $clean;
    }

    /**
     * Stores a menu, cleaned, if the stored one is still the version the admin started from: the first save wins.
     *
     * @param list<Item> $items
     */
    public function save(string $location, string $locale, array $items, string $version): void
    {
        $name = self::name($location, $locale);
        $this->db->transaction(function (Database $db) use ($name, $items, $version): void {
            $row = $db->one('SELECT value FROM settings WHERE name = :name FOR UPDATE', ['name' => $name]);
            $current = $row === null ? [] : self::stored(json_decode((string) $row['value'], true));
            if (!hash_equals(self::hash($current), $version)) {
                throw new HttpException(
                    409,
                    'Someone else saved this menu after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }
            $this->settings->set($name, $items);
        });
    }

    /**
     * The menus of these places as the site shows them: pages that are not live are left out with
     * everything below them, a page without its own label shows its title, and the front page links home.
     *
     * @param list<string> $locations
     * @param \Closure(string): string $url turns a path on the site into a link
     * @return array<string, list<Link>>
     */
    public function trees(array $locations, string $locale, string $prefix, ?int $frontId, string $current, \Closure $url): array
    {
        $menus = [];
        $ids = [];
        foreach ($locations as $location) {
            $menus[$location] = $this->items($location, $locale);
            foreach ($menus[$location] as $item) {
                if ($item['entry'] !== null) {
                    $ids[] = $item['entry'];
                }
            }
        }
        $pages = [];
        if ($ids !== []) {
            $ids = array_values(array_unique($ids));
            $rows = $this->db->all(
                'SELECT id, path, title FROM content WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
                 AND locale = ? AND status = ? AND published_at <= ?',
                [...$ids, $locale, Entries::PUBLISHED, Database::now()],
            );
            foreach ($rows as $row) {
                $pages[(int) $row['id']] = ['path' => (string) $row['path'], 'title' => (string) $row['title']];
            }
        }
        $trees = [];
        foreach ($menus as $location => $items) {
            $links = [];
            $hiddenBelow = null;
            foreach ($items as $item) {
                if ($hiddenBelow !== null && $item['depth'] > $hiddenBelow) {
                    continue;
                }
                $hiddenBelow = null;
                $page = $item['entry'] === null ? null : ($pages[$item['entry']] ?? null);
                if ($item['entry'] !== null && $page === null) {
                    // Not published, or gone.
                    $hiddenBelow = $item['depth'];
                    continue;
                }
                $href = match (true) {
                    $page === null => (string) $item['url'],
                    $item['entry'] === $frontId => $url($prefix === '' ? '/' : $prefix),
                    default => $url($prefix . $page['path']),
                };
                $links[] = [
                    'label' => $item['label'] !== '' || $page === null ? $item['label'] : $page['title'],
                    'href' => $href,
                    'current' => $href === $current,
                    'depth' => $item['depth'],
                ];
            }
            $trees[$location] = self::nest($links);
        }

        return $trees;
    }

    /**
     * @param list<array{label: string, href: string, current: bool, depth: int}> $links in order, with their depth
     * @return list<Link>
     */
    private static function nest(array $links, int $depth = 0, int &$at = 0): array
    {
        $tree = [];
        while ($at < count($links) && $links[$at]['depth'] >= $depth) {
            $link = $links[$at];
            $at++;
            $children = self::nest($links, $link['depth'] + 1, $at);
            $tree[] = ['label' => $link['label'], 'href' => $link['href'], 'current' => $link['current'], 'children' => $children];
        }

        return $tree;
    }

    private static function name(string $location, string $locale): string
    {
        return 'menu.' . $location . '.' . $locale;
    }

    /** @param list<Item> $items */
    private static function hash(array $items): string
    {
        return sha1(json_encode($items, self::JSON));
    }

    /** @return list<Item> the stored items that are well formed, which they are unless the database was edited by hand */
    private static function stored(mixed $value): array
    {
        try {
            return is_array($value) ? self::clean($value, array_values(array_filter(array_column($value, 'entry'), 'is_int'))) : [];
        } catch (ValidationException) {
            return [];
        }
    }
}
