<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Imported pages beside the old ones: import_map says which old page became which entry, import_checks what a person
 * found when they looked at both. Only what an import brought in is listed; a dry run (a site key that starts with
 * "dry:") brought in nothing.
 *
 * @phpstan-type Row array{id: int, title: string, locale: string, path: string, old: string, state: string, note: string,
 *                         by: string|null, at: string|null}
 */
final class Compare
{
    public const MATCHES = 'matches';

    public const NEEDS_WORK = 'needs_work';

    /** What was not looked at yet has no row of its own. */
    public const OPEN = 'open';

    public const PER_PAGE = 50;

    private const KINDS = "'page', 'post', 'entry'";

    private const FROM = "FROM import_map m JOIN content c ON c.id = m.target_id
        LEFT JOIN import_checks k ON k.content_id = c.id LEFT JOIN users u ON u.id = k.user_id
        WHERE m.kind IN (" . self::KINDS . ") AND m.site NOT LIKE 'dry:%'";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{items: list<Row>, more: bool}
     */
    public function listing(string $state, int $page): array
    {
        $rows = $this->db->all(
            'SELECT c.id, c.title, c.locale, c.path, m.site, m.data, k.state, k.note, k.updated_at, u.name AS by_name '
            . self::FROM . $this->where($state) . ' ORDER BY c.title, c.id LIMIT ' . (self::PER_PAGE + 1)
            . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
        );
        $more = count($rows) > self::PER_PAGE;

        return ['items' => array_map($this->row(...), array_slice($rows, 0, self::PER_PAGE)), 'more' => $more];
    }

    /** @return Row|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one(
            'SELECT c.id, c.title, c.locale, c.path, m.site, m.data, k.state, k.note, k.updated_at, u.name AS by_name '
            . self::FROM . ' AND c.id = ? LIMIT 1',
            [$id],
        );

        return $row === null ? null : $this->row($row);
    }

    /** The next entry still to look at, after this one and then from the start. */
    public function nextOpen(int $after): ?int
    {
        $sql = 'SELECT c.id ' . self::FROM . $this->where(self::OPEN);
        $next = $this->db->value($sql . ' AND c.id <> ? ORDER BY c.id > ? DESC, c.id LIMIT 1', [$after, $after]);

        return $next === null ? null : (int) $next;
    }

    /** @return array{total: int, signed_off: int, needs_work: int} */
    public function counts(): array
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS total, COALESCE(SUM(k.state = 'matches'), 0) AS signed_off,
                    COALESCE(SUM(k.state = 'needs_work'), 0) AS needs_work " . self::FROM,
        ) ?? [];

        return [
            'total' => (int) ($row['total'] ?? 0),
            'signed_off' => (int) ($row['signed_off'] ?? 0),
            'needs_work' => (int) ($row['needs_work'] ?? 0),
        ];
    }

    /** @throws ValidationException */
    public function set(int $id, string $state, string $note, int $userId): void
    {
        if (!in_array($state, [self::MATCHES, self::NEEDS_WORK], true)) {
            throw new ValidationException(['state' => 'Choose Matches or Needs work.']);
        }
        $this->db->run(
            'INSERT INTO import_checks (content_id, state, note, user_id, updated_at) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE state = VALUES(state), note = VALUES(note), user_id = VALUES(user_id),
                updated_at = VALUES(updated_at)',
            [$id, $state, mb_substr(trim($note), 0, 500), $userId, Database::now()],
        );
    }

    private function where(string $state): string
    {
        return match ($state) {
            self::MATCHES => " AND k.state = 'matches'",
            self::NEEDS_WORK => " AND k.state = 'needs_work'",
            self::OPEN => ' AND k.content_id IS NULL',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return Row
     */
    private function row(array $row): array
    {
        $item = json_decode((string) $row['data'], true);
        $address = is_array($item) && is_string($item['address'] ?? null) ? $item['address'] : '';
        $scheme = strtolower((string) parse_url($address, PHP_URL_SCHEME));

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'locale' => (string) $row['locale'],
            'path' => (string) $row['path'],
            // Only an http(s) address is ever put in a link or a frame.
            'old' => in_array($scheme, ['http', 'https'], true) ? $address : '',
            'state' => is_string($row['state']) ? $row['state'] : self::OPEN,
            'note' => (string) ($row['note'] ?? ''),
            'by' => is_string($row['by_name'] ?? null) ? $row['by_name'] : null,
            'at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }
}
