<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/** One language version of a page, post or other content, as stored. */
final class Entry
{
    /** @param array<mixed> $body the layout, as Layout::clean() keeps it */
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly string $locale,
        public readonly ?int $translationGroup,
        public readonly ?int $parentId,
        public readonly string $slug,
        public readonly string $path,
        public readonly string $title,
        public readonly array $body,
        public readonly string $status,
        public readonly ?int $authorId,
        public readonly ?string $publishedAt,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        public readonly string $excerpt = '',
        public readonly ?int $imageId = null,
        /** theme, full or canvas: see Entries::FRAMES */
        public readonly string $frame = 'theme',
        public readonly bool $showTitle = true,
        /** The author's name when that is not one of the site's people, as an imported post's; empty otherwise. */
        public readonly string $authorName = '',
        /** @var array<string, string> the values of its type's fields (Fields), by key */
        public readonly array $fields = [],
        /** @var array<string, mixed>|null a change that waits for a reviewer: the editor's input (Entries::update) */
        public readonly ?array $pending = null,
        public readonly ?int $pendingBy = null,
        public readonly ?string $pendingAt = null,
        /** It takes comments, when the site does (Comments). */
        public readonly bool $comments = true,
        /** @var array{title?: string, description?: string, image?: int, noindex?: bool, keyword?: string} what search engines and link previews show */
        public readonly array $seo = [],
        /** Only visitors signed in to an account see it (Members). */
        public readonly bool $membersOnly = false,
        /** UTC: when the task runner publishes it, and when it takes it down again (Schedule). */
        public readonly ?string $publishAt = null,
        public readonly ?string $unpublishAt = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $body = json_decode((string) $row['body'], true);
        $fields = json_decode((string) ($row['fields'] ?? ''), true);

        return new self(
            (int) $row['id'],
            (string) $row['type'],
            (string) $row['locale'],
            $row['translation_group'] === null ? null : (int) $row['translation_group'],
            $row['parent_id'] === null ? null : (int) $row['parent_id'],
            (string) $row['slug'],
            (string) $row['path'],
            (string) $row['title'],
            is_array($body) && is_array($body['sections'] ?? null) ? $body : Layout::EMPTY,
            (string) $row['status'],
            $row['author_id'] === null ? null : (int) $row['author_id'],
            $row['published_at'] === null ? null : (string) $row['published_at'],
            (string) $row['created_at'],
            (string) $row['updated_at'],
            (string) ($row['excerpt'] ?? ''),
            isset($row['image_id']) ? (int) $row['image_id'] : null,
            in_array($row['frame'] ?? null, Entries::FRAMES, true) ? (string) $row['frame'] : 'theme',
            (bool) ($row['show_title'] ?? true),
            (string) ($row['author_name'] ?? ''),
            is_array($fields) ? array_map(strval(...), array_filter($fields, is_scalar(...))) : [],
            is_array($pending = json_decode((string) ($row['pending'] ?? ''), true)) ? $pending : null,
            isset($row['pending_by']) ? (int) $row['pending_by'] : null,
            isset($row['pending_at']) ? (string) $row['pending_at'] : null,
            (bool) ($row['comments'] ?? true),
            Entries::seo(json_decode((string) ($row['seo'] ?? ''), true)),
            (bool) ($row['members_only'] ?? false),
            isset($row['publish_at']) ? (string) $row['publish_at'] : null,
            isset($row['unpublish_at']) ? (string) $row['unpublish_at'] : null,
        );
    }

    /**
     * The entry as its change waiting for review would leave it, as the editor shows it to the one who made it and to
     * the reviewer; itself when nothing waits. Visitors never see this.
     */
    public function proposed(): self
    {
        $p = $this->pending;
        if ($p === null) {
            return $this;
        }
        $parent = array_key_exists('parent_id', $p) ? $p['parent_id'] : $this->parentId;

        return new self(
            $this->id,
            $this->type,
            $this->locale,
            $this->translationGroup,
            is_int($parent) ? $parent : null,
            is_string($p['slug'] ?? null) ? $p['slug'] : $this->slug,
            $this->path,
            is_string($p['title'] ?? null) ? $p['title'] : $this->title,
            is_array($p['body'] ?? null) && is_array($p['body']['sections'] ?? null) ? $p['body'] : $this->body,
            is_string($p['status'] ?? null) ? $p['status'] : $this->status,
            $this->authorId,
            $this->publishedAt,
            $this->createdAt,
            $this->pendingAt ?? $this->updatedAt,
            $this->excerpt,
            $this->imageId,
            in_array($p['frame'] ?? null, Entries::FRAMES, true) ? (string) $p['frame'] : $this->frame,
            is_bool($p['show_title'] ?? null) ? $p['show_title'] : $this->showTitle,
            $this->authorName,
            $this->fields,
            $p,
            $this->pendingBy,
            $this->pendingAt,
            $this->comments,
            is_array($p['seo'] ?? null) ? Entries::seo($p['seo']) : $this->seo,
            is_bool($p['members_only'] ?? null) ? $p['members_only'] : $this->membersOnly,
            $this->publishAt,
            $this->unpublishAt,
        );
    }

    /** Visitors see it: published, and the publishing time has come. */
    public function isLive(string $now): bool
    {
        return $this->status === Entries::PUBLISHED && $this->publishedAt !== null && $this->publishedAt <= $now;
    }
}
