<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;

/**
 * Each editor's own copy of their unsaved changes to an entry, one per entry and person: the editor keeps it every
 * half minute while there are changes, and offers it again when the entry is reopened. Nothing here changes the
 * entry. Saving or discarding removes the copy; the daily privacy clean-up removes those older than KEEP_FOR.
 */
final class Drafts
{
    /** Seconds a copy is kept after it was last written. */
    public const KEEP_FOR = 30 * 86400;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $state what the editor sent, checked */
    public function keep(int $entryId, int $userId, array $state): void
    {
        $this->db->run(
            'INSERT INTO content_drafts (content_id, user_id, state, saved_at) VALUES (:entry, :user, :state, :now)
             ON DUPLICATE KEY UPDATE state = VALUES(state), saved_at = VALUES(saved_at)',
            [
                'entry' => $entryId,
                'user' => $userId,
                'state' => json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'now' => Database::now(),
            ],
        );
    }

    /** @return array{state: array<string, mixed>, saved_at: string}|null this person's copy, if one is kept */
    public function find(int $entryId, int $userId): ?array
    {
        $row = $this->db->one(
            'SELECT state, saved_at FROM content_drafts WHERE content_id = ? AND user_id = ? AND saved_at >= ?',
            [$entryId, $userId, gmdate('Y-m-d H:i:s', time() - self::KEEP_FOR)],
        );
        $state = $row === null ? null : json_decode((string) $row['state'], true);

        return is_array($state) ? ['state' => $state, 'saved_at' => (string) $row['saved_at']] : null;
    }

    public function forget(int $entryId, int $userId): void
    {
        $this->db->delete('content_drafts', ['content_id' => $entryId, 'user_id' => $userId]);
    }
}
