<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;

/**
 * After an import: finds the links and images in published entries that lead nowhere here, and the addresses that
 * still point at the old WordPress site (its host as import_map names it, or ?p=, /wp-content/ and the like). Nothing is
 * fetched: an address on this site is resolved with the same lookups the router makes. A batch of entries at a time,
 * from where the last one stopped (setting "linkcheck.cursor"), so a run stays small on shared hosting.
 */
final class LinkCheck
{
    public const BROKEN_LINK = 'broken_link';
    public const BROKEN_IMAGE = 'broken_image';
    public const OLD_ADDRESS = 'old_address';

    public const CURSOR = 'linkcheck.cursor';

    /** How many findings the admin lists. */
    public const LISTED = 500;

    /** First path segments Lumos answers itself, which this check does not look up. */
    private const OWN = ['admin', 'api', 'install', 'feed', 'sitemap.xml', 'robots.txt', 'search', 'category', 'tag'];

    private const OLD = '~[?&](?:p|page_id|attachment_id)=\d+|/wp-(?:content|admin|includes|json)/~i';

    /** @var list<string>|null */
    private ?array $hosts = null;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Checks the next $count published entries, and the first ones again once the last is done.
     *
     * @return bool whether that was the last of them
     */
    public function scan(int $count): bool
    {
        $settings = $this->app->settings();
        $ids = array_map(intval(...), array_column($this->app->db()->all(
            "SELECT id FROM content WHERE status = 'published' AND id > ? ORDER BY id LIMIT " . max(1, $count),
            [$settings->int(self::CURSOR)],
        ), 'id'));
        foreach ($ids as $id) {
            $this->check($id);
        }
        $done = count($ids) < max(1, $count);
        $settings->set(self::CURSOR, $done ? 0 : end($ids));

        return $done;
    }

    /** Checks one entry again; findings the editor dismissed stay dismissed, and those no longer true go. */
    public function check(int $id): void
    {
        $entry = $this->app->entries()->find($id);
        if ($entry === null) {
            return;
        }
        $db = $this->app->db();
        $found = [];
        $this->walk($entry->body, null, $found);
        $db->delete('link_findings', ['content_id' => $id, 'dismissed' => 0]);
        foreach ($found as [$kind, $address]) {
            $db->run(
                'INSERT IGNORE INTO link_findings (content_id, kind, address, suggestion, dismissed, found_at) VALUES (?, ?, ?, ?, 0, ?)',
                [$id, $kind, $address, $this->suggest($address), Database::now()],
            );
        }
    }

    /** How many findings wait, as the list shows them. */
    public function count(): int
    {
        return (int) $this->app->db()->value(
            "SELECT COUNT(*) FROM link_findings f JOIN content c ON c.id = f.content_id WHERE f.dismissed = 0 AND c.status = 'published'",
        );
    }

    /**
     * What the check found and nobody dismissed, entry by entry.
     *
     * @return list<array{id: int, content_id: int, kind: string, address: string, suggestion: string|null, title: string}>
     */
    public function findings(): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'content_id' => (int) $row['content_id'], 'kind' => (string) $row['kind'],
            'address' => (string) $row['address'], 'suggestion' => $row['suggestion'] === null ? null : (string) $row['suggestion'],
            'title' => (string) $row['title'],
        ], $this->app->db()->all(
            "SELECT f.id, f.content_id, f.kind, f.address, f.suggestion, c.title FROM link_findings f
             JOIN content c ON c.id = f.content_id WHERE f.dismissed = 0 AND c.status = 'published'
             ORDER BY c.title, c.id, f.id LIMIT " . self::LISTED,
        ));
    }

    public function dismiss(int $id): void
    {
        $this->app->db()->update('link_findings', ['dismissed' => 1], ['id' => $id]);
    }

    /**
     * Makes the redirect from the old address of a finding to what was suggested, and takes the finding off the list.
     *
     * @throws ValidationException when there is nothing to lead from or to, or the redirect is refused
     */
    public function redirect(int $id): void
    {
        $row = $this->app->db()->one('SELECT address, suggestion FROM link_findings WHERE id = ?', [$id]);
        $from = $row === null ? null : self::from((string) $row['address']);
        if ($row === null || $from === null || $row['suggestion'] === null) {
            throw new ValidationException(['from' => 'There is no address to redirect from, or none to redirect to.']);
        }
        $this->app->redirects()->add($this->app->contentLocales(), $from, (string) $row['suggestion']);
        $this->app->db()->delete('link_findings', ['id' => $id]);
    }

    /** The path a redirect can lead from: that of the address, when it has no query to tell it apart by. */
    public static function from(string $address): ?string
    {
        $parts = parse_url($address);
        $path = rawurldecode((string) ($parts['path'] ?? ''));

        return $parts === false || isset($parts['query']) || $path === '' || $path === '/' ? null : $path;
    }

    /**
     * Each address in a layout, with what it is: links by their "url", "link" and "href", images by "src", and both
     * inside the HTML of text.
     *
     * @param list<array{string, string}> $found kind and address
     */
    private function walk(mixed $node, ?string $key, array &$found): void
    {
        if (is_array($node)) {
            foreach ($node as $name => $child) {
                $this->walk($child, is_string($name) ? $name : null, $found);
            }

            return;
        }
        if (!is_string($node)) {
            return;
        }
        if (in_array($key, ['url', 'link', 'href', 'src'], true)) {
            $this->add($node, $key === 'src', $found);
        }
        if (str_contains($node, '<')) {
            preg_match_all('~\b(href|src)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $node, $match, PREG_SET_ORDER);
            foreach ($match as $attribute) {
                [, $name, $double, $single] = array_pad($attribute, 4, '');
                $this->add(html_entity_decode($double . $single), strtolower($name) === 'src', $found);
            }
        }
    }

    /** @param list<array{string, string}> $found */
    private function add(string $address, bool $image, array &$found): void
    {
        $address = trim($address);
        $internal = str_starts_with($address, '/') && !str_starts_with($address, '//');
        if (mb_strlen($address) > 500 || !($internal || preg_match('~^https?://~i', $address) === 1)) {
            return;
        }
        $kind = $this->classify($address, $image);
        if ($kind !== null && !in_array([$kind, $address], $found, true)) {
            $found[] = [$kind, $address];
        }
    }

    private function classify(string $address, bool $image): ?string
    {
        $host = parse_url($address, PHP_URL_HOST);
        if (is_string($host)) {
            return in_array(self::bare($host), $this->hosts(), true) ? self::OLD_ADDRESS : null;
        }
        if (preg_match(self::OLD, $address) === 1) {
            return self::OLD_ADDRESS;
        }

        $path = rawurldecode((string) parse_url($address, PHP_URL_PATH));

        return $this->resolves($path) ? null : ($image ? self::BROKEN_IMAGE : self::BROKEN_LINK);
    }

    /** Whether a path on this site leads somewhere: an entry, a redirect, a type's list, a media or other file, or a route of Lumos. */
    private function resolves(string $path): bool
    {
        $path = $path === '/' ? $path : rtrim($path, '/');
        $first = explode('/', ltrim($path, '/'))[0];
        if ($path === '' || $path === '/' || in_array($first, self::OWN, true)) {
            return true;
        }
        $db = $this->app->db();
        $stored = $first === 'uploads' && $db->value('SELECT 1 FROM media WHERE path = ?', [substr($path, 9)]) !== null;
        if ($stored || (!str_contains($path, '..') && is_file($this->app->root . $path))) {
            return true;
        }
        [$locale, $inside] = Redirects::split($this->app->contentLocales(), $path);
        if ($inside === '/') {
            return true;
        }
        $entry = $this->app->entries()->findByPath($locale, $inside);
        if (($entry !== null && $entry->status === 'published') || $this->app->redirects()->find($locale, $inside) !== null) {
            return true;
        }
        foreach (Types::all($this->app->settings()) as $type) {
            if ($type['public'] && $inside === '/' . $type['base']) {
                return true;
            }
        }

        return false;
    }

    /** An address on this site that the old one probably became, or null. */
    private function suggest(string $address): ?string
    {
        $parts = parse_url($address);
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        $db = $this->app->db();
        if (preg_match('~(?:^|&)(?:p|page_id)=(\d+)~', (string) ($parts['query'] ?? ''), $id) === 1) {
            $target = $db->value(
                "SELECT target_id FROM import_map WHERE kind IN ('page', 'post', 'entry') AND source_id = ? ORDER BY id DESC LIMIT 1",
                [(int) $id[1]],
            );

            return $target === null ? null : $this->where((int) $target);
        }
        if (preg_match('~/wp-content/uploads/.*?([^/]+)$~i', $path, $file) === 1) {
            // photo-300x200.jpg was made from photo.jpg
            $name = (string) preg_replace('~-\d+x\d+(\.[a-z0-9]+)$~i', '$1', rawurldecode($file[1]));
            $like = '%/' . addcslashes($name, '%_|');
            $found = $db->value('SELECT path FROM media WHERE filename = ? ORDER BY id LIMIT 1', [$name])
                ?? $db->value("SELECT path FROM media WHERE path LIKE ? ESCAPE '|' ORDER BY id LIMIT 1", [$like]);

            return $found === null ? null : '/uploads/' . $found;
        }
        $plain = rtrim((string) preg_replace('~[?#].*$~', '', $address), '/');
        $target = $db->value(
            "SELECT target_id FROM import_map WHERE kind IN ('page', 'post', 'entry')
             AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.address')) IN (?, ?) ORDER BY id DESC LIMIT 1",
            [$plain, $plain . '/'],
        );
        if ($target !== null) {
            return $this->where((int) $target);
        }
        $slug = basename(rtrim($path, '/'));
        $same = $slug === '' ? [] : $db->all("SELECT id FROM content WHERE slug = ? AND status = 'published' LIMIT 2", [$slug]);

        return count($same) === 1 ? $this->where((int) $same[0]['id']) : null;
    }

    private function where(int $id): ?string
    {
        $entry = $this->app->entries()->find($id);
        if ($entry === null || $entry->status !== 'published') {
            return null;
        }
        $locales = $this->app->contentLocales();

        return ($entry->locale === $locales[0] ? '' : '/' . $entry->locale) . $entry->path;
    }

    /** @return list<string> the hosts of the sites imported from, without "www." */
    private function hosts(): array
    {
        return $this->hosts ??= array_values(array_unique(array_map(
            static fn (array $row): string => self::bare(explode(':', explode('/', (string) $row['site'])[0])[0]),
            $this->app->db()->all('SELECT DISTINCT site FROM import_map'),
        )));
    }

    private static function bare(string $host): string
    {
        return (string) preg_replace('~^www\.~', '', strtolower($host));
    }
}
