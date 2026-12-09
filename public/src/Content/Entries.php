<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Utils\Slug;

/**
 * Stores entries and keeps their addresses right. An entry's path is its
 * parent's path plus its own slug, unique within its language; renaming or
 * moving an entry moves everything below it too.
 *
 * Input for create() and update(), blocks already cleaned by Blocks::clean():
 * @phpstan-type EntryInput array{title?: string, slug?: string, parent_id?: int|null, blocks?: list<array<string, mixed>>, status?: string}
 */
final class Entries
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    /** First path segments that belong to Lumos itself, so no top-level entry can take them. */
    public const RESERVED = [
        'admin', 'api', 'install', 'assets', 'uploads', 'modules', 'themes', 'config', 'storage', 'src', 'views', 'lang', 'database',
    ];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** @param list<string> $locales the site's content languages, the default first */
    public function __construct(
        private readonly Database $db,
        private readonly array $locales,
    ) {
    }

    public function find(int $id): ?Entry
    {
        $row = $this->db->one('SELECT * FROM content WHERE id = :id', ['id' => $id]);

        return $row === null ? null : Entry::fromRow($row);
    }

    public function findByPath(string $locale, string $path): ?Entry
    {
        $row = $this->db->one('SELECT * FROM content WHERE locale = :locale AND path = :path', ['locale' => $locale, 'path' => $path]);

        return $row === null ? null : Entry::fromRow($row);
    }

    /** The version of an entry in another language, if it has one. */
    public function translation(Entry $entry, string $locale): ?Entry
    {
        if ($entry->locale === $locale) {
            return $entry;
        }
        if ($entry->translationGroup === null) {
            return null;
        }
        $row = $this->db->one(
            'SELECT * FROM content WHERE translation_group = :translation_group AND locale = :locale',
            ['translation_group' => $entry->translationGroup, 'locale' => $locale],
        );

        return $row === null ? null : Entry::fromRow($row);
    }

    /** @param EntryInput $input */
    public function create(string $type, string $locale, array $input, ?int $authorId): Entry
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,59}$/', $type) !== 1) {
            throw new \InvalidArgumentException('Invalid content type: ' . $type);
        }
        if (!in_array($locale, $this->locales, true)) {
            throw new ValidationException(['locale' => 'Choose one of the site languages.']);
        }
        $now = Database::now();
        $id = $this->db->insert('content', $this->values($type, $locale, $input, null) + [
            'type' => $type,
            'locale' => $locale,
            'author_id' => $authorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? throw new \LogicException('The new entry could not be read back.');
    }

    /**
     * A field left out of $input keeps its current value.
     *
     * @param EntryInput $input
     */
    public function update(Entry $entry, array $input): Entry
    {
        return $this->db->transaction(function (Database $db) use ($entry, $input): Entry {
            $values = $this->values($entry->type, $entry->locale, $input, $entry);
            $db->update('content', $values + ['updated_at' => Database::now()], ['id' => $entry->id]);
            if ($values['path'] !== $entry->path) {
                // Paths hold only a-z, 0-9, hyphens and slashes, so LIKE needs no escaping.
                $db->run('UPDATE content SET path = CONCAT(:path, SUBSTRING(path, :rest)) WHERE locale = :locale AND path LIKE :below', [
                    'path' => $values['path'],
                    'rest' => strlen($entry->path) + 1,
                    'locale' => $entry->locale,
                    'below' => $entry->path . '/%',
                ]);
            }

            return $this->find($entry->id) ?? throw new \LogicException('The entry could not be read back.');
        });
    }

    /**
     * The columns to store, checked: a title, a free address, a parent of the same type and language.
     * An empty slug is made from the title.
     *
     * @param EntryInput $input
     * @return array{parent_id: int|null, slug: string, path: string, title: string, blocks: string, status: string,
     *               published_at: string|null}
     */
    private function values(string $type, string $locale, array $input, ?Entry $current): array
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $input['title'] ?? $current->title ?? ''));
        if ($title === '' || mb_strlen($title) > 300) {
            throw new ValidationException(['title' => 'Enter a title of up to 300 characters.']);
        }
        $slug = Slug::make($input['slug'] ?? $current->slug ?? '');
        $slug = $slug === '' ? Slug::make($title) : $slug;
        if ($slug === '') {
            throw new ValidationException(['slug' => 'Enter an address with at least one letter or digit.']);
        }

        $parent = null;
        $parentId = array_key_exists('parent_id', $input) ? $input['parent_id'] : $current?->parentId;
        if ($parentId !== null) {
            $parent = $this->find($parentId);
            if ($parent === null || $parent->type !== $type || $parent->locale !== $locale) {
                throw new ValidationException(['parent_id' => 'Choose a parent of the same kind and language.']);
            }
            if ($current !== null && str_starts_with($parent->path . '/', $current->path . '/')) {
                throw new ValidationException(['parent_id' => 'An entry cannot be placed under itself or anything below it.']);
            }
        } elseif (in_array($slug, [...self::RESERVED, ...$this->locales], true)) {
            throw new ValidationException(['slug' => 'This address is used by the system. Choose another one.']);
        }

        $path = ($parent === null ? '' : $parent->path) . '/' . $slug;
        if (strlen($path) > 700) {
            throw new ValidationException(['slug' => 'The address is too long. Shorten it or move the entry higher.']);
        }
        $taken = $this->db->value('SELECT id FROM content WHERE locale = :locale AND path = :path', ['locale' => $locale, 'path' => $path]);
        if ($taken !== null && (int) $taken !== $current?->id) {
            throw new ValidationException(['slug' => 'Something else in this language already uses this address.']);
        }

        $status = $input['status'] ?? $current->status ?? self::DRAFT;
        if (!in_array($status, [self::DRAFT, self::PUBLISHED], true)) {
            throw new ValidationException(['status' => 'Choose draft or published.']);
        }

        return [
            'parent_id' => $parent?->id,
            'slug' => $slug,
            'path' => $path,
            'title' => $title,
            'blocks' => json_encode($input['blocks'] ?? $current->blocks ?? [], self::JSON),
            'status' => $status,
            // The first publishing sets the date; unpublishing and publishing again keeps it.
            'published_at' => $status === self::PUBLISHED ? ($current->publishedAt ?? Database::now()) : $current?->publishedAt,
        ];
    }
}
