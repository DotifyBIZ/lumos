<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;
use Dotify\Lumos\Utils\Slug;

/**
 * The site's menus. A theme names the places it shows a menu in its
 * theme.json ("menus": {"primary": {"en": "Main menu", "pl": "Menu główne"}});
 * each place has a menu per language, stored in the settings as a flat list
 * whose depth says what sits below what. An item points at a page, so it
 * follows the page when it moves and hides while the page is not published,
 * or at an address. The site may add menus of its own beside the theme's
 * places (add()), which a menu block in a layout shows.
 *
 * @phpstan-type Item array{id: string, label: string, entry: int|null, url: string|null, depth: int}
 * @phpstan-type Link array{label: string, href: string, current: bool, children: list<mixed>}
 */
final class Menus
{
    public const MAX_ITEMS = 200;

    /** Three levels: an item, the items below it, and the items below those. */
    public const MAX_DEPTH = 2;

    /** Menus of the site's own, at most. */
    public const MAX_OWN = 20;

    public const LOCATION = '/^[a-z][a-z0-9_-]{0,39}$/D';

    private const ID = '/^[a-z0-9]{1,16}$/D';

    /** The site's own menus, key => name. */
    private const OWN = 'menus.own';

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

    /**
     * Every menu the site can show: the theme's places, then the site's own.
     *
     * @return array<string, string> key => name
     */
    public function all(string $themeDirectory, string $locale): array
    {
        return self::locations($themeDirectory, $locale) + $this->own();
    }

    /** @return array<string, string> the site's own menus, key => name */
    public function own(): array
    {
        return self::ownOf($this->settings->get(self::OWN));
    }

    /** A menu key made of a name or an old site's slug: what LOCATION allows, starting with a letter. */
    public static function key(string $text): string
    {
        // Short enough for a number after it: menu-, 30 characters and -20 fit in 40.
        $key = Slug::make($text, 30);

        return preg_match('/^[a-z]/', $key) === 1 ? $key : rtrim('menu-' . $key, '-');
    }

    /**
     * Adds a menu of the site's own and returns its key, made of its name and kept apart from the menus already
     * there. With a key, as an import gives the old site's, a menu with that key already there is the one returned.
     *
     * @param array<string, string> $theme the theme's places
     * @throws ValidationException
     */
    public function add(string $name, array $theme, ?string $key = null): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 60) {
            throw new ValidationException(['name' => 'Enter the menu\'s name, at most 60 characters.']);
        }

        return $this->db->transaction(function (Database $db) use ($name, $theme, $key): string {
            $own = $this->lockOwn($db);
            if ($key !== null && (isset($own[$key]) || isset($theme[$key]))) {
                return $key;
            }
            if (count($own) >= self::MAX_OWN) {
                throw new ValidationException(['name' => 'A site has at most 20 menus of its own. Delete one first.']);
            }
            $base = $key ?? self::key($name);
            for ($new = $base, $number = 2; isset($own[$new]) || isset($theme[$new]); $number++) {
                $new = $base . '-' . $number;
            }
            $own[$new] = $name;
            $this->settings->set(self::OWN, $own);

            return $new;
        });
    }

    /** Deletes a menu of the site's own, in every language. */
    public function remove(string $key): void
    {
        $this->db->transaction(function (Database $db) use ($key): void {
            $own = $this->lockOwn($db);
            if (!isset($own[$key])) {
                throw HttpException::notFound();
            }
            unset($own[$key]);
            $this->settings->set(self::OWN, $own);
            $db->run('DELETE FROM settings WHERE name LIKE :name', ['name' => addcslashes(self::name($key, ''), '%_\\') . '%']);
        });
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
     * Checks a menu from the admin: a list of items, each with its own id (a new item without one gets one),
     * a label, a depth at most one below the item before it, and either one of these pages or an address.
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
        $ids = [];
        $previous = -1;
        foreach ($items as $item) {
            $id = is_array($item) ? ($item['id'] ?? bin2hex(random_bytes(4))) : null;
            $label = is_array($item) ? ($item['label'] ?? null) : null;
            $depth = is_array($item) ? ($item['depth'] ?? null) : null;
            $entry = is_array($item) ? ($item['entry'] ?? null) : null;
            $url = is_array($item) ? ($item['url'] ?? null) : null;
            if (
                !is_string($id) || preg_match(self::ID, $id) !== 1 || isset($ids[$id])
                || !is_string($label) || !is_int($depth) || $depth < 0 || $depth > min(self::MAX_DEPTH, $previous + 1)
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
            $ids[$id] = true;
            $clean[] = ['id' => $id, 'label' => $label, 'entry' => is_int($entry) ? $entry : null, 'url' => $url, 'depth' => $depth];
            $previous = $depth;
        }

        return $clean;
    }

    /**
     * Stores a menu, cleaned. If someone else saved it since the version the admin started from, the two
     * saves merge item by item from $base, the menu as the admin opened it: each item's label, link and
     * place is a field (Merge::tree). Where both changed the same item, nothing is stored.
     *
     * @param list<Item> $items
     * @return array{items: list<Item>, conflicts: list<string>, merged: bool, stored: list<Item>}
     *         what is stored now, or the merge held back with the ids of the items that clashed; and the menu as it was stored
     * @throws ValidationException
     */
    public function save(string $location, string $locale, array $items, string $version, mixed $base = null): array
    {
        $name = self::name($location, $locale);

        return $this->db->transaction(function (Database $db) use ($name, $items, $version, $base): array {
            $row = $db->one('SELECT value FROM settings WHERE name = :name FOR UPDATE', ['name' => $name]);
            $current = $row === null ? [] : self::stored(json_decode((string) $row['value'], true));
            $conflicts = [];
            $merged = !hash_equals(self::hash($current), $version);
            try {
                $opened = $merged ? self::clean($base, self::pages($base)) : [];
            } catch (ValidationException) {
                throw new HttpException(
                    409,
                    'Someone else saved this menu after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }
            if ($merged) {
                $tree = Merge::tree(self::flat($opened), self::flat($items), self::flat($current));
                $items = self::unflat($tree['nodes'], $tree['order']);
                $items = self::clean($items, self::pages($items));
                $conflicts = $tree['conflicts'];
            }
            if ($conflicts === []) {
                $this->settings->set($name, $items);
            }

            return ['items' => $items, 'conflicts' => $conflicts, 'merged' => $merged, 'stored' => $current];
        });
    }

    /**
     * The menus of these places as the site shows them: pages that are not live are left out with
     * everything below them, a page without its own label shows its title, and the front page links home.
     * Each comes with its name, as views share them ("menus").
     *
     * @param array<string, string> $locations key => name, as all() gives them
     * @param \Closure(string): string $url turns a path on the site into a link
     * @return array<string, array{label: string, items: list<Link>}>
     */
    public function trees(array $locations, string $locale, string $prefix, ?int $frontId, string $current, \Closure $url): array
    {
        $menus = [];
        $ids = [];
        foreach (array_keys($locations) as $location) {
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
            $trees[$location] = ['label' => $locations[$location], 'items' => self::nest($links)];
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

    /**
     * The site's own menus as stored now, locked until the transaction ends.
     *
     * @return array<string, string>
     */
    private function lockOwn(Database $db): array
    {
        $row = $db->one('SELECT value FROM settings WHERE name = :name FOR UPDATE', ['name' => self::OWN]);

        return self::ownOf($row === null ? null : json_decode((string) $row['value'], true));
    }

    /** @return array<string, string> */
    private static function ownOf(mixed $value): array
    {
        $own = [];
        foreach (is_array($value) ? $value : [] as $key => $name) {
            if (is_string($key) && preg_match(self::LOCATION, $key) === 1 && is_string($name) && $name !== '') {
                $own[$key] = $name;
            }
        }

        return $own;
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

    /**
     * The stored items that are well formed, which they are unless the database was edited by hand. Items stored
     * before they had ids are numbered by place, the same for everyone who opens the menu, until it is saved.
     *
     * @return list<Item>
     */
    private static function stored(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        foreach ($value as $index => $item) {
            if (is_array($item) && !isset($item['id'])) {
                $value[$index]['id'] = 'm' . $index;
            }
        }
        try {
            return self::clean($value, self::pages($value));
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * The pages a menu points at, for checking a menu that comes from storage rather than from the admin.
     *
     * @return list<int>
     */
    private static function pages(mixed $items): array
    {
        return is_array($items) ? array_values(array_filter(array_column(array_filter($items, 'is_array'), 'entry'), 'is_int')) : [];
    }

    /**
     * A menu as Merge::tree takes it: each item's place (the item above it at one level less), label and link.
     *
     * @param list<Item> $items
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<string>>}
     */
    private static function flat(array $items): array
    {
        $nodes = [];
        $order = [];
        $above = [];
        foreach ($items as $item) {
            $parent = $item['depth'] === 0 ? '' : $above[$item['depth'] - 1];
            $above[$item['depth']] = $item['id'];
            $target = $item['entry'] !== null ? 'page:' . $item['entry'] : 'url:' . $item['url'];
            $nodes[$item['id']] = ['parent' => $parent, 'label' => $item['label'], 'target' => $target];
            $order[$parent][] = $item['id'];
        }

        return [$nodes, $order];
    }

    /**
     * A merged menu back as a list, each item followed by those below it.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, list<string>>         $order
     * @return list<array{id: string, label: string, entry: int|null, url: string|null, depth: int}>
     */
    private static function unflat(array $nodes, array $order, string $parent = '', int $depth = 0): array
    {
        $items = [];
        foreach ($order[$parent] ?? [] as $id) {
            $target = (string) $nodes[$id]['target'];
            $page = str_starts_with($target, 'page:');
            $items[] = [
                'id' => $id,
                'label' => (string) $nodes[$id]['label'],
                'entry' => $page ? (int) substr($target, 5) : null,
                'url' => $page ? null : substr($target, 4),
                // ponytail: items moved below others on both sides can end up too deep; they stay at the deepest level.
                'depth' => min($depth, self::MAX_DEPTH),
            ];
            array_push($items, ...self::unflat($nodes, $order, $id, $depth + 1));
        }

        return $items;
    }
}
