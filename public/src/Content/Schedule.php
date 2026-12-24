<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\App;

/**
 * Publishes and unpublishes entries on the dates their editors set (publish_at, unpublish_at, in UTC): the task
 * runner calls apply(). It goes through Entries::update() as a manual publish does, with the entry's author as the
 * one who saves: with reviews on, an author who may not publish has the change wait for a reviewer instead. A date
 * that has been applied or held is cleared. An entry with a change already waiting for review is left for a later run.
 */
final class Schedule
{
    public function __construct(private readonly App $app)
    {
    }

    /** Applies what is due at $now (UTC); returns how many entries changed or were held. */
    public function apply(string $now): int
    {
        $db = $this->app->db();
        $done = 0;
        foreach (['publish_at' => Entries::PUBLISHED, 'unpublish_at' => Entries::DRAFT] as $column => $status) {
            $due = $db->all("SELECT id FROM content WHERE $column IS NOT NULL AND $column <= :now ORDER BY $column, id", ['now' => $now]);
            foreach ($due as $row) {
                $entry = $this->app->entries()->find((int) $row['id']);
                if ($entry === null || $entry->pending !== null) {
                    continue;
                }
                $done += $this->change($entry, $column, $status) ? 1 : 0;
            }
        }
        if ($done > 0) {
            // A task is not a request, which would have cleared the pages kept for visitors.
            $this->app->pageCache?->clear();
        }

        return $done;
    }

    private function change(Entry $entry, string $column, string $status): bool
    {
        $at = $column === 'publish_at' ? $entry->publishAt : $entry->unpublishAt;
        // Taking down what is not live, or publishing what is, only clears the date.
        if ($entry->status === $status) {
            $this->app->db()->update('content', [$column => null], ['id' => $entry->id]);

            return false;
        }
        $author = $entry->authorId === null ? null : $this->app->users()->find($entry->authorId);
        $held = $this->app->settings()->bool('content.review') && $author !== null && !$author->can('content.publish');
        $cleared = $column === 'publish_at' ? ['publish_at' => null] : ['unpublish_at' => null];
        $input = $status === Entries::PUBLISHED ? ['status' => $status, 'published_at' => $at] : ['status' => $status];
        $saved = $this->app->entries()->update(
            $entry,
            $held ? ['status' => $status] : $input + $cleared,
            null,
            $entry->authorId,
            $held ? static fn (): bool => true : null,
        );
        if ($held) {
            // Waits as the author's own wish would: the date is not applied again.
            $this->app->db()->update('content', [$column => null], ['id' => $entry->id]);
        }
        $kind = match ($entry->type) {
            'page' => 'page.',
            'post' => 'post.',
            default => 'entry.',
        };
        $this->app->audit()->record(
            null,
            $kind . ($held ? 'submitted' : ($status === Entries::PUBLISHED ? 'published' : 'unpublished')),
            'content:' . $saved->id,
            '',
            ['path' => $saved->path, 'scheduled' => 1],
        );

        return true;
    }
}
