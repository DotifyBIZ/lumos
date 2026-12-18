<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;

/**
 * An entry edited by several people at once. Each editor sends what it changed since the state it last had (its
 * base and its own state, mine); the server merges that into the latest state, in the order changes arrive, and
 * numbers the result (seq). Editors ask every few seconds and take in what is new. Nothing here is saved to the
 * entry: saving stays each editor's own step.
 *
 * When everyone has left, the next editor to open the entry starts again from the saved entry, as a new epoch: an
 * editor still open from before learns so and sends its changes again against the saved entry it knows.
 */
final class Live
{
    /** Seconds with no editor asking after which the next editor to open the entry starts from the saved entry. */
    public const QUIET_FOR = 120;

    /** Each editor asks at least this often while open; the time is kept no more often, to spare the database. */
    private const SEEN_EVERY = 30;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{fields: array<string, mixed>, body: array<string, mixed>} $saved the entry as stored
     * @param array{0: array<string, mixed>, 1: array<string, mixed>}|null $push base and mine, both checked
     * @param \Closure(array<string, mixed>, array<string, mixed>, array<string, mixed>): array<string, mixed> $merge
     *
     * @return array{epoch: int, seq: int, state: array<string, mixed>}
     */
    public function sync(int $entryId, array $saved, ?int $epoch, ?array $push, \Closure $merge, int $now): array
    {
        return $this->db->transaction(function (Database $db) use ($entryId, $saved, $epoch, $push, $merge, $now): array {
            // The entry's row is the lock: two changes to one entry are merged one after the other.
            $db->value('SELECT id FROM content WHERE id = ? FOR UPDATE', [$entryId]);
            $row = $db->one('SELECT epoch, seq, state, updated_at FROM content_live WHERE content_id = ?', [$entryId]);
            $quiet = $row === null || strtotime($row['updated_at'] . ' UTC') < $now - self::QUIET_FOR;
            if ($row === null || ($epoch === null && $quiet)) {
                $live = ['epoch' => (int) ($row['epoch'] ?? 0) + 1, 'seq' => 0, 'state' => $saved];
                $this->store($db, $entryId, $live, $row === null, $now);

                return $live;
            }
            $live = ['epoch' => (int) $row['epoch'], 'seq' => (int) $row['seq'], 'state' => json_decode((string) $row['state'], true)];
            if (strtotime($row['updated_at'] . ' UTC') < $now - self::SEEN_EVERY) {
                $db->update('content_live', ['updated_at' => gmdate('Y-m-d H:i:s', $now)], ['content_id' => $entryId]);
            }
            // Sent against an earlier start: the editor sends again against the saved entry.
            if ($epoch !== $live['epoch'] || $push === null) {
                return $live;
            }
            $merged = $merge($push[0], $push[1], $live['state']);
            if ($merged !== $live['state']) {
                $live = ['epoch' => $live['epoch'], 'seq' => $live['seq'] + 1, 'state' => $merged];
                $this->store($db, $entryId, $live, false, $now);
            }

            return $live;
        });
    }

    /** @param array{epoch: int, seq: int, state: array<string, mixed>} $live */
    private function store(Database $db, int $entryId, array $live, bool $new, int $now): void
    {
        $data = [
            'epoch' => $live['epoch'],
            'seq' => $live['seq'],
            'state' => json_encode($live['state'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => gmdate('Y-m-d H:i:s', $now),
        ];
        if ($new) {
            $db->insert('content_live', ['content_id' => $entryId] + $data);
        } else {
            $db->update('content_live', $data, ['content_id' => $entryId]);
        }
    }
}
