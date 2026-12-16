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
        );
    }

    /** Visitors see it: published, and the publishing time has come. */
    public function isLive(string $now): bool
    {
        return $this->status === Entries::PUBLISHED && $this->publishedAt !== null && $this->publishedAt <= $now;
    }
}
