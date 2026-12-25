<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Old addresses that lead on with 301, asked only when nothing is at the address. One made when an entry moved leads
 * to that entry wherever it is now, so moving it again makes no chain; one made in the admin leads to its target, an
 * address on the site or elsewhere. An address is kept as an entry's is: its language, and the path below that
 * language's home, without a slash at the end.
 *
 * @phpstan-type Redirect array{id: int, locale: string, path: string, content_id: int|null, target: string, hits: int,
 *                              created_at: string, title: string|null}
 */
final class Redirects
{
    public const PER_PAGE = 100;

    /** The 404 log keeps the addresses asked for most recently, so a scan cannot fill the database. */
    public const MISSED_KEPT = 1000;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{id: int, content_id: int|null, target: string}|null */
    public function find(string $locale, string $path): ?array
    {
        $row = $this->db->one(
            'SELECT id, content_id, target FROM redirects WHERE locale = ? AND path = ?',
            [$locale, self::trim($path)],
        );

        return $row === null ? null : [
            'id' => (int) $row['id'],
            'content_id' => $row['content_id'] === null ? null : (int) $row['content_id'],
            'target' => (string) $row['target'],
        ];
    }

    public function hit(int $id): void
    {
        $this->db->run('UPDATE redirects SET hits = hits + 1 WHERE id = ?', [$id]);
    }

    /**
     * After entries moved: each old address leads to its entry, and an address an entry now has leads nowhere.
     *
     * @param array<int, string> $old  entry id => its path before
     * @param array<int, string> $now  entry id => its path now
     */
    public function moved(string $locale, array $old, array $now): void
    {
        foreach ($old as $id => $path) {
            $this->db->run('DELETE FROM redirects WHERE locale = ? AND path = ?', [$locale, $path]);
            $this->db->insert('redirects', [
                'locale' => $locale, 'path' => $path, 'content_id' => $id, 'target' => '', 'created_at' => Database::now(),
            ]);
        }
        foreach ($now as $path) {
            $this->db->run('DELETE FROM redirects WHERE locale = ? AND path = ?', [$locale, $path]);
        }
    }

    /**
     * Adds one made in the admin. Both addresses are written as visitors see them, with the language's prefix.
     *
     * @param list<string> $locales the site's languages, the first without a prefix
     * @throws ValidationException
     */
    public function add(array $locales, string $from, string $to): int
    {
        $from = self::trim(trim($from));
        $to = trim($to);
        if (!str_starts_with($from, '/') || $from === '/' || mb_strlen($from) > 700 || preg_match('/[\x00-\x20\x7f?#]/', $from) === 1) {
            throw new ValidationException(['from' => 'Enter the old address as a path, such as /old-page.']);
        }
        if (preg_match('#^/admin(/|$)#', $from) === 1) {
            throw new ValidationException(['from' => 'The admin\'s addresses cannot lead elsewhere.']);
        }
        // Not //host, and not /\host either, which browsers read the same way.
        $site = preg_match('#^/(?![/\\\\])#', $to) === 1;
        if (strlen($to) > 1000 || Html::url($to) === null || !($site || preg_match('#^https?://[^/\s]+#i', $to) === 1)) {
            throw new ValidationException(['to' => 'Enter a path on this site or an address that starts with https://.']);
        }
        [$locale, $path] = self::split($locales, $from);
        if ($site && self::trim($to) === $from) {
            throw new ValidationException(['to' => 'An address cannot lead to itself.']);
        }
        if ($site) {
            $next = $this->find(...self::split($locales, $to));
            if ($next !== null && $next['content_id'] === null && self::trim($next['target']) === $from) {
                throw new ValidationException(['to' => 'That address leads back here, which would make a loop.']);
            }
        }
        if ($this->find($locale, $path) !== null) {
            throw new ValidationException(['from' => 'This address already leads elsewhere.']);
        }

        return $this->db->insert('redirects', [
            'locale' => $locale, 'path' => $path, 'content_id' => null, 'target' => $to, 'created_at' => Database::now(),
        ]);
    }

    /**
     * Newest first, a page at a time, with the title of the entry each made when it moved leads to.
     *
     * @return array{items: list<Redirect>, more: bool}
     */
    public function listing(int $page): array
    {
        $rows = $this->db->all(
            'SELECT r.id, r.locale, r.path, r.content_id, r.target, r.hits, r.created_at, c.title
             FROM redirects r LEFT JOIN content c ON c.id = r.content_id ORDER BY r.id DESC
             LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . ((max(1, $page) - 1) * self::PER_PAGE),
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'locale' => (string) $row['locale'],
                'path' => (string) $row['path'],
                'content_id' => $row['content_id'] === null ? null : (int) $row['content_id'],
                'target' => (string) $row['target'],
                'hits' => (int) $row['hits'],
                'created_at' => (string) $row['created_at'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
            ], array_slice($rows, 0, self::PER_PAGE)),
            'more' => count($rows) > self::PER_PAGE,
        ];
    }

    /** Counts an address nothing was found at, for the 404 log. */
    public function missed(string $locale, string $path): void
    {
        if (mb_strlen($path) > 700 || !mb_check_encoding($path, 'UTF-8')) {
            return;
        }
        $now = Database::now();
        $added = $this->db->run(
            'INSERT INTO not_found (locale, path, hits, last_at) VALUES (?, ?, 1, ?) ON DUPLICATE KEY UPDATE hits = hits + 1, last_at = ?',
            [$locale, self::trim($path), $now, $now],
        )->rowCount() === 1;
        if ($added) {
            // ponytail: trimmed on each new address; the scheduled tasks (#75) can take this over if it shows.
            $this->db->run(
                'DELETE FROM not_found WHERE id NOT IN (SELECT id FROM (SELECT id FROM not_found ORDER BY last_at DESC, id DESC
                 LIMIT ' . self::MISSED_KEPT . ') kept)',
            );
        }
    }

    /**
     * The 404 log, most asked first, without the addresses that lead on or have an entry by now.
     *
     * @return list<array{id: int, locale: string, path: string, hits: int, last_at: string}>
     */
    public function missing(): array
    {
        $rows = $this->db->all(
            'SELECT n.id, n.locale, n.path, n.hits, n.last_at FROM not_found n
             WHERE NOT EXISTS (SELECT 1 FROM redirects r WHERE r.locale = n.locale AND r.path = n.path)
               AND NOT EXISTS (SELECT 1 FROM content c WHERE c.locale = n.locale AND c.path = n.path)
             ORDER BY n.hits DESC, n.last_at DESC, n.id DESC LIMIT ' . self::PER_PAGE,
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'locale' => (string) $row['locale'],
            'path' => (string) $row['path'],
            'hits' => (int) $row['hits'],
            'last_at' => (string) $row['last_at'],
        ], $rows);
    }

    /** Takes an address off the 404 log; it comes back if visitors ask for it again. */
    public function forget(int $id): void
    {
        $this->db->delete('not_found', ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->delete('redirects', ['id' => $id]);
    }

    /**
     * An address as visitors write it, split into its language and the path below that language's home.
     *
     * @param list<string> $locales
     * @return array{string, string}
     */
    public static function split(array $locales, string $address): array
    {
        $address = self::trim((string) strtok($address, '?#'));
        $segments = explode('/', $address, 3);
        if (in_array($segments[1] ?? '', array_slice($locales, 1), true)) {
            return [$segments[1], self::trim('/' . ($segments[2] ?? ''))];
        }

        return [$locales[0], $address];
    }

    private static function trim(string $path): string
    {
        return $path === '/' ? $path : rtrim($path, '/');
    }
}
