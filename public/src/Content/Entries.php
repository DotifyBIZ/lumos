<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Translator;
use Dotify\Lumos\Utils\Slug;

/**
 * Stores entries and keeps their addresses right. An entry's path is its
 * parent's path plus its own slug, unique within its language; renaming or
 * moving an entry moves everything below it too.
 *
 * Input for create() and update(), the body already cleaned by Layout::clean():
 * @phpstan-type EntryInput array{title?: string, slug?: string, parent_id?: int|null, body?: array<string, mixed>, status?: string,
 *                                 excerpt?: string, image_id?: int|null, published_at?: string|null, frame?: string,
 *                                 show_title?: bool, author_name?: string, fields?: array<string, string>, comments?: bool,
 *                                 members_only?: bool, seo?: array<string, mixed>, publish_at?: string|null, unpublish_at?: string|null}
 */
final class Entries
{
    /** The orders a list of entries may take. */
    public const ORDERS = ['newest', 'oldest', 'title', 'random'];

    /** Where a language's post template is kept: entries of type template are never shown on their own. */
    public const POST_TEMPLATE = '/lumos-post-template';

    /** The template a missing address shows once it is published (SiteController::notFound()). */
    public const NOT_FOUND = '/lumos-not-found';

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    /**
     * How the theme frames an entry: in its own column with its header and footer (theme), across the whole width
     * (full), or alone, without its header and footer (canvas). As Elementor's default, Full Width and Canvas.
     */
    public const FRAMES = ['theme', 'full', 'canvas'];

    /** How many revisions each entry keeps. */
    public const KEEP = 50;

    /** A card's author and its first category by name, for a list on the site; the query joins users as u. */
    private const CARD = "COALESCE(NULLIF(c.author_name, ''), u.name, '') AS author,
        COALESCE((SELECT t.name FROM content_terms ct JOIN terms t ON t.id = ct.term_id
            WHERE ct.content_id = c.id AND t.taxonomy = 'category' ORDER BY t.name LIMIT 1), '') AS category";

    /** How long, in seconds, someone counts as editing an entry after their editor last checked in. */
    public const EDITING_FOR = 90;

    /** The largest layout an entry may store, in bytes of JSON. */
    public const MAX_BODY = 1_000_000;

    /** Said when another entry has the address. */
    public const ADDRESS_TAKEN = 'Something else in this language already uses this address.';

    /** First path segments that belong to Lumos itself, so no top-level entry can take them. */
    public const RESERVED = [
        'admin', 'api', 'install', 'assets', 'uploads', 'modules', 'themes', 'config', 'storage', 'src', 'views', 'lang', 'database',
        'scripts', 'vendor',
    ];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param list<string> $locales the site's content languages, the default first, until the settings name them
     * @param (\Closure(): array<string, string>)|null $bases type => the first part of its entries' addresses, for the types
     *                                                     admins add (Types); asked each time, as types change
     */
    public function __construct(
        private readonly Database $db,
        private readonly array $locales,
        private readonly ?\Closure $bases = null,
    ) {
    }

    public function find(int $id): ?Entry
    {
        $row = $this->db->one('SELECT * FROM content WHERE id = :id', ['id' => $id]);

        return $row === null ? null : Entry::fromRow($row);
    }

    public function findByPath(string $locale, string $path): ?Entry
    {
        // Paths hold only what Slug::make() gives, so anything else, such as non-ASCII text, is no entry.
        if (preg_match('#^(/[a-z0-9-]+)+$#D', $path) !== 1) {
            return null;
        }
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

    /**
     * Every language's version of an entry, itself included, by language.
     *
     * @return array<string, Entry>
     */
    public function translations(Entry $entry): array
    {
        if ($entry->translationGroup === null) {
            return [$entry->locale => $entry];
        }
        $all = [];
        foreach ($this->db->all('SELECT * FROM content WHERE translation_group = :group', ['group' => $entry->translationGroup]) as $row) {
            $one = Entry::fromRow($row);
            $all[$one->locale] = $one;
        }

        return $all;
    }

    /**
     * Makes $other the entry's version in its language, or, with null, leaves the entry without one there. The
     * version it had there before, and $other's own versions, stay as they are, apart from each other.
     *
     * @throws ValidationException
     */
    public function link(Entry $entry, string $locale, ?Entry $other): void
    {
        if (
            $locale === $entry->locale || !in_array($locale, $this->languages(), true)
            || ($other !== null && ($other->locale !== $locale || $other->type !== $entry->type))
        ) {
            throw new ValidationException(['translations' => 'Choose an entry of the same kind in that language.']);
        }
        $this->db->transaction(function (Database $db) use ($entry, $locale, $other): void {
            $current = $this->lock($entry->id) ?? throw new \LogicException('The entry is gone: ' . $entry->id);
            // A new group gets a number no group has: an entry that left a group may have named it.
            $group = $current->translationGroup
                ?? (int) $db->value('SELECT COALESCE(MAX(translation_group), 0) + 1 FROM content FOR UPDATE');
            $db->run('UPDATE content SET translation_group = :group WHERE id = :id', ['group' => $group, 'id' => $current->id]);
            $db->run(
                'UPDATE content SET translation_group = NULL WHERE translation_group = :group AND locale = :locale',
                ['group' => $group, 'locale' => $locale],
            );
            if ($other !== null) {
                $db->run('UPDATE content SET translation_group = :group WHERE id = :id', ['group' => $group, 'id' => $other->id]);
            }
        });
    }

    /**
     * Entries of a type, newest first by their publishing date (or, for drafts never published, creation), a page at a time.
     *
     * @return array{items: list<array{id: int, locale: string, title: string, status: string, author_id: int|null, author: string|null,
     *                                  published_at: string|null, updated_at: string, pending: bool}>, more: bool}
     */
    public function newest(string $type, int $page, int $perPage): array
    {
        $rows = $this->db->all(
            'SELECT c.id, c.locale, c.title, c.status, c.author_id, COALESCE(NULLIF(c.author_name, \'\'), u.name) AS name,
             c.published_at, c.updated_at, c.pending_at FROM content c LEFT JOIN users u ON u.id = c.author_id WHERE c.type = :type
             ORDER BY COALESCE(c.published_at, c.created_at) DESC, c.id DESC
             LIMIT ' . ($perPage + 1) . ' OFFSET ' . (($page - 1) * $perPage),
            ['type' => $type],
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'locale' => (string) $row['locale'],
                'title' => (string) $row['title'],
                'status' => (string) $row['status'],
                'author_id' => $row['author_id'] === null ? null : (int) $row['author_id'],
                'author' => $row['name'] === null ? null : (string) $row['name'],
                'published_at' => $row['published_at'] === null ? null : (string) $row['published_at'],
                'updated_at' => (string) $row['updated_at'],
                'pending' => $row['pending_at'] !== null,
            ], array_slice($rows, 0, $perPage)),
            'more' => count($rows) > $perPage,
        ];
    }

    /**
     * The live entries just before and after $entry by publishing date, of its type and language, for links to the
     * previous and the next post; with $sameCategory, only those filed under one of its categories.
     *
     * @return array{previous: array{title: string, path: string}|null, next: array{title: string, path: string}|null}
     */
    public function neighbours(Entry $entry, bool $sameCategory): array
    {
        $found = ['previous' => null, 'next' => null];
        if ($entry->publishedAt === null) {
            return $found;
        }
        $params = [
            'type' => $entry->type, 'locale' => $entry->locale, 'status' => self::PUBLISHED, 'now' => Database::now(),
            'at' => $entry->publishedAt, 'same' => $entry->publishedAt, 'id' => $entry->id,
        ];
        $category = '';
        if ($sameCategory) {
            $category = ' AND c.id IN (SELECT ct.content_id FROM content_terms ct JOIN content_terms mine ON mine.term_id = ct.term_id
                JOIN terms t ON t.id = ct.term_id WHERE t.taxonomy = :taxonomy AND mine.content_id = :mine)';
            $params += ['taxonomy' => 'category', 'mine' => $entry->id];
        }
        foreach (['previous' => ['<', 'DESC'], 'next' => ['>', 'ASC']] as $side => [$than, $order]) {
            $row = $this->db->one(
                'SELECT c.title, c.path FROM content c
                 WHERE c.type = :type AND c.locale = :locale AND c.status = :status AND c.published_at <= :now'
                . " AND (c.published_at $than :at OR (c.published_at = :same AND c.id $than :id))" . $category
                . " ORDER BY c.published_at $order, c.id $order LIMIT 1",
                $params,
            );
            $found[$side] = $row === null ? null : ['title' => (string) $row['title'], 'path' => (string) $row['path']];
        }

        return $found;
    }

    /**
     * The newest live entries of a type in one language, with their main image, for a list on the site;
     * with a term, only the entries filed under it; none filed under a term of $leave.
     *
     * @param list<int> $leave
     * @return list<array{title: string, path: string, published_at: string, excerpt: string, author: string, category: string,
     *                    image: array{src: string, media: int, width: int|null, height: int|null}|null}>
     */
    public function latest(
        string $type,
        string $locale,
        int $count,
        ?int $termId = null,
        int $offset = 0,
        string $order = 'newest',
        array $leave = [],
    ): array {
        $params = ['type' => $type, 'locale' => $locale, 'status' => self::PUBLISHED, 'now' => Database::now()];
        $in = '';
        // A list of a category has its subcategories' posts too; one that leaves a category out, theirs as well.
        if ($termId !== null) {
            $in = ' AND c.id IN (SELECT content_id FROM content_terms WHERE term_id IN ('
                . implode(', ', $this->withBelow([$termId])) . '))';
        }
        $leave = array_values(array_filter($leave, static fn (int $id): bool => $id > 0));
        if ($leave !== []) {
            $in .= ' AND c.id NOT IN (SELECT content_id FROM content_terms WHERE term_id IN ('
                . implode(', ', $this->withBelow($leave)) . '))';
        }
        $rows = $this->db->all(
            'SELECT c.title, c.path, c.published_at, c.excerpt, m.path AS image, m.id AS media, m.width, m.height, ' . self::CARD . '
             FROM content c LEFT JOIN media m ON m.id = c.image_id LEFT JOIN users u ON u.id = c.author_id
             WHERE c.type = :type AND c.locale = :locale AND c.status = :status AND c.published_at <= :now'
            . $in
            . ' ORDER BY ' . match ($order) {
                'oldest' => 'c.published_at, c.id',
                'title' => 'c.title, c.id',
                'random' => 'RAND()',
                default => 'c.published_at DESC, c.id DESC',
            } . ' LIMIT ' . max(0, $count) . ' OFFSET ' . max(0, $offset),
            $params,
        );

        return array_map(self::card(...), $rows);
    }

    /**
     * Terms and the terms below them, as far down as they go.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function withBelow(array $ids): array
    {
        for ($level = $ids, $hops = 0; $level !== [] && $hops < 20; $hops++) {
            $rows = $this->db->all('SELECT id FROM terms WHERE parent_id IN (' . implode(', ', $level) . ')');
            $level = array_values(array_diff(array_map(static fn (array $row): int => (int) $row['id'], $rows), $ids));
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /**
     * These entries for a list on the site, in the order given, as latest() gives them.
     *
     * @param list<int> $ids
     * @return list<array{title: string, path: string, published_at: string, excerpt: string, author: string, category: string,
     *                    image: array{src: string, media: int, width: int|null, height: int|null}|null}>
     */
    public function cards(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT c.id, c.title, c.path, c.published_at, c.excerpt, m.path AS image, m.id AS media, m.width, m.height, ' . self::CARD . '
             FROM content c LEFT JOIN media m ON m.id = c.image_id LEFT JOIN users u ON u.id = c.author_id
             WHERE c.id IN (' . implode(', ', array_map(intval(...), $ids)) . ')',
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = self::card($row);
        }
        $cards = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $cards[] = $byId[$id];
            }
        }

        return $cards;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{title: string, path: string, published_at: string, excerpt: string, author: string, category: string,
     *               image: array{src: string, media: int, width: int|null, height: int|null}|null}
     */
    private static function card(array $row): array
    {
        return [
            'title' => (string) $row['title'],
            'path' => (string) $row['path'],
            'published_at' => (string) $row['published_at'],
            'excerpt' => (string) $row['excerpt'],
            'author' => (string) ($row['author'] ?? ''),
            'category' => (string) ($row['category'] ?? ''),
            'image' => $row['image'] === null ? null : [
                'src' => '/uploads/' . $row['image'],
                'media' => (int) $row['media'],
                'width' => $row['width'] === null ? null : (int) $row['width'],
                'height' => $row['height'] === null ? null : (int) $row['height'],
            ],
        ];
    }

    /**
     * Every entry of a type, for a list: parents before what is below them.
     *
     * @return list<array{id: int, locale: string, parent_id: int|null, path: string, title: string, status: string,
     *                    author_id: int|null, updated_at: string, pending: bool}>
     */
    public function listing(string $type): array
    {
        $rows = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'locale' => (string) $row['locale'],
            'parent_id' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
            'path' => (string) $row['path'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'author_id' => $row['author_id'] === null ? null : (int) $row['author_id'],
            'updated_at' => (string) $row['updated_at'],
            'pending' => $row['pending_at'] !== null,
        ], $this->db->all(
            'SELECT id, locale, parent_id, path, title, status, author_id, updated_at, pending_at FROM content WHERE type = :type',
            ['type' => $type],
        ));
        // A slash sorts after a hyphen, which would put /a-b between /a and /a/b; a space sorts first.
        usort($rows, static fn (array $a, array $b): int => strcmp($a['locale'], $b['locale'])
            ?: strcmp(strtr($a['path'], '/', ' '), strtr($b['path'], '/', ' ')));

        return $rows;
    }

    /**
     * Entries of any type and status whose title or address holds $query, the last changed first: the admin's search.
     *
     * @return list<array{id: int, type: string, locale: string, title: string, path: string, status: string, author_id: int|null}>
     */
    public function matching(string $query, int $limit): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'locale' => (string) $row['locale'],
            'title' => (string) $row['title'],
            'path' => (string) $row['path'],
            'status' => (string) $row['status'],
            'author_id' => $row['author_id'] === null ? null : (int) $row['author_id'],
        ], $this->db->all(
            // The address is ASCII: converted, a query with other letters is compared rather than refused.
            'SELECT id, type, locale, title, path, status, author_id FROM content
             WHERE title LIKE :title OR CONVERT(path USING utf8mb4) LIKE :path ORDER BY updated_at DESC, id DESC LIMIT ' . $limit,
            ['title' => $like, 'path' => $like],
        ));
    }

    /** When the next entry published for later goes live (UTC), if one is waiting. */
    public function nextLive(string $now): ?string
    {
        $at = $this->db->value('SELECT MIN(published_at) FROM content WHERE status = ? AND published_at > ?', [self::PUBLISHED, $now]);

        return $at === null ? null : (string) $at;
    }

    /** @return array<string, int> how many entries of any type each language has */
    public function locales(): array
    {
        $counts = [];
        foreach ($this->db->all('SELECT locale, COUNT(*) AS entries FROM content GROUP BY locale') as $row) {
            $counts[(string) $row['locale']] = (int) $row['entries'];
        }

        return $counts;
    }

    /** @param EntryInput $input */
    public function create(string $type, string $locale, array $input, ?int $authorId): Entry
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,59}$/', $type) !== 1) {
            throw new \InvalidArgumentException('Invalid content type: ' . $type);
        }
        return $this->db->transaction(function (Database $db) use ($type, $locale, $input, $authorId): Entry {
            if (!in_array($locale, $this->languages(), true)) {
                throw new ValidationException(['locale' => 'Choose one of the site languages.']);
            }
            $now = Database::now();
            $id = $db->insert('content', $this->values($type, $locale, $input, null) + [
                'type' => $type,
                'locale' => $locale,
                'author_id' => $authorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $entry = $this->find($id) ?? throw new \LogicException('The new entry could not be read back.');
            $this->keepRevision($entry, $authorId);

            return $entry;
        });
    }

    /**
     * A field left out of $input keeps its current value. $guard sees the
     * stored entry while it is locked, before anything changes: it refuses
     * the change by throwing, or returns the input to store instead, such as
     * one merged with the stored entry. The guard sees the entry with its
     * change waiting for review, if any (Entry::proposed()). The saved title
     * and layout become a revision by $savedBy, while the entry is still
     * locked, and nothing waits for review any more.
     *
     * When $held says so, the checked input is not stored but waits for
     * review, by $savedBy, in place of anything waiting before; or what
     * $held gives in its place, such as the form it came from.
     *
     * @param EntryInput                                 $input
     * @param (\Closure(Entry): (EntryInput|null))|null $guard
     * @param (\Closure(Entry, EntryInput): (bool|array<string, mixed>))|null $held sees the stored entry and the input
     */
    public function update(Entry $entry, array $input, ?\Closure $guard = null, ?int $savedBy = null, ?\Closure $held = null): Entry
    {
        return $this->db->transaction(function (Database $db) use ($entry, $input, $guard, $savedBy, $held): Entry {
            // The caller's copy may be stale: work from the stored row.
            $current = $this->lock($entry->id) ?? throw new \LogicException('The entry is gone: ' . $entry->id);
            if ($guard !== null) {
                $input = $guard($current->proposed()) ?? $input;
            }
            $values = $this->values($current->type, $current->locale, $input, $current);
            $waits = $held === null ? false : $held($current, $input);
            if ($waits !== false) {
                $db->update('content', [
                    'pending' => json_encode($waits === true ? $input : $waits, self::JSON),
                    'pending_by' => $savedBy,
                    'pending_at' => Database::now(),
                ], ['id' => $current->id]);

                return $this->find($current->id) ?? throw new \LogicException('The entry could not be read back.');
            }
            // A published entry's old address, and those below it, lead to where each is now (Redirects).
            $moves = $values['path'] !== $current->path && $current->status === self::PUBLISHED;
            // Only its own children move with it: another type may share the base address.
            $own = $values['path'] !== $current->path ? $this->descendants($current->id) : [];
            $before = $moves
                ? array_column(
                    $db->all('SELECT id, path FROM content WHERE id IN (' . implode(', ', [$current->id, ...$own]) . ')'),
                    'path',
                    'id',
                )
                : [];
            $db->update('content', $values + [
                'updated_at' => Database::now(), 'pending' => null, 'pending_by' => null, 'pending_at' => null,
            ], ['id' => $current->id]);
            if ($own !== []) {
                // In the column's own collation: MySQL 8 refuses to CONCAT a utf8mb4 parameter with ascii_bin.
                $db->run('UPDATE content SET path = CONCAT(CONVERT(:path USING ascii) COLLATE ascii_bin, SUBSTRING(path, :rest))
                    WHERE id IN (' . implode(', ', $own) . ')', [
                    'path' => $values['path'],
                    'rest' => strlen($current->path) + 1,
                ]);
            }
            if ($before !== []) {
                $now = $db->all(
                    'SELECT id, path FROM content WHERE id IN (' . implode(', ', array_map(intval(...), array_keys($before))) . ')',
                );
                (new Redirects($db))->moved($current->locale, array_map(strval(...), $before), array_column($now, 'path', 'id'));
            }

            $saved = $this->find($current->id) ?? throw new \LogicException('The entry could not be read back.');
            $this->keepRevision($saved, $savedBy);

            return $saved;
        });
    }

    /**
     * Checks input as create() or update() would, and stores nothing: an import's dry run.
     *
     * @param EntryInput $input
     * @throws ValidationException
     */
    public function check(string $type, string $locale, array $input, ?Entry $current): void
    {
        $this->values($current->type ?? $type, $current->locale ?? $locale, $input, $current);
    }

    /** Lets go of the change waiting for review, if it is still the one made at $at; false if it is not. */
    public function dismiss(Entry $entry, string $at): bool
    {
        return $this->db->run(
            'UPDATE content SET pending = NULL, pending_by = NULL, pending_at = NULL WHERE id = :id AND pending_at = :at',
            ['id' => $entry->id, 'at' => $at],
        )->rowCount() === 1;
    }

    /** Deletes an entry with nothing below it; false if it was already gone. */
    public function delete(Entry $entry): bool
    {
        return $this->db->transaction(function (Database $db) use ($entry): bool {
            // Locked first: placing an entry below this one locks it too, so the two take turns.
            if ($this->lock($entry->id) === null) {
                return false;
            }
            if ($db->value('SELECT id FROM content WHERE parent_id = :id LIMIT 1', ['id' => $entry->id]) !== null) {
                throw new ValidationException(['entry' => 'Move or delete the pages below it first.']);
            }
            $db->delete('content', ['id' => $entry->id]);

            return true;
        });
    }

    /** Whether a published entry sits anywhere below this one. */
    public function hasPublishedBelow(Entry $entry): bool
    {
        return $this->db->value(
            'SELECT id FROM content WHERE locale = :locale AND path LIKE :below AND status = :published LIMIT 1',
            ['locale' => $entry->locale, 'below' => self::below($entry), 'published' => self::PUBLISHED],
        ) !== null;
    }

    /**
     * Keeps the entry's title and layout as a revision, unless the newest
     * revision already holds them, and lets the oldest go past KEEP.
     */
    private function keepRevision(Entry $entry, ?int $savedBy): void
    {
        $body = json_encode($entry->body, self::JSON);
        $newest = $this->db->one(
            'SELECT title, body FROM content_revisions WHERE content_id = :id ORDER BY id DESC LIMIT 1',
            ['id' => $entry->id],
        );
        if ($newest !== null && $newest['title'] === $entry->title && $newest['body'] === $body) {
            return;
        }
        $this->db->insert('content_revisions', [
            'content_id' => $entry->id,
            'title' => $entry->title,
            'body' => $body,
            'saved_by' => $savedBy,
            'created_at' => Database::now(),
        ]);
        $oldest = $this->db->value(
            'SELECT id FROM content_revisions WHERE content_id = :id ORDER BY id DESC LIMIT 1 OFFSET ' . (self::KEEP - 1),
            ['id' => $entry->id],
        );
        if ($oldest !== null) {
            $this->db->run(
                'DELETE FROM content_revisions WHERE content_id = :id AND id < :oldest',
                ['id' => $entry->id, 'oldest' => $oldest],
            );
        }
    }

    /** @return list<array{id: int, title: string, saved_by: string|null, created_at: string}> newest first */
    public function revisions(Entry $entry): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'saved_by' => $row['name'] === null ? null : (string) $row['name'],
            'created_at' => (string) $row['created_at'],
        ], $this->db->all(
            'SELECT r.id, r.title, r.created_at, u.name FROM content_revisions r LEFT JOIN users u ON u.id = r.saved_by
             WHERE r.content_id = :id ORDER BY r.id DESC',
            ['id' => $entry->id],
        ));
    }

    /** @return array{title: string, body: array<mixed>}|null one revision of this entry */
    public function revision(Entry $entry, int $id): ?array
    {
        $row = $this->db->one(
            'SELECT title, body FROM content_revisions WHERE id = :id AND content_id = :entry',
            ['id' => $id, 'entry' => $entry->id],
        );
        $body = $row === null ? null : json_decode((string) $row['body'], true);

        return is_array($body) ? ['title' => (string) $row['title'], 'body' => $body] : null;
    }

    /**
     * Notes that this user has the entry open in the editor.
     *
     * @return list<string> the names of everyone else who has it open
     */
    public function editing(Entry $entry, int $userId): array
    {
        $this->db->run(
            'INSERT INTO content_editors (content_id, user_id, seen_at) VALUES (:entry, :user, :now)
             ON DUPLICATE KEY UPDATE seen_at = VALUES(seen_at)',
            ['entry' => $entry->id, 'user' => $userId, 'now' => Database::now()],
        );

        return $this->editors($userId)[$entry->id] ?? [];
    }

    /** Notes that this user closed the entry. */
    public function leave(Entry $entry, int $userId): void
    {
        $this->db->delete('content_editors', ['content_id' => $entry->id, 'user_id' => $userId]);
    }

    /** @return array<int, list<string>> by entry id, the names of everyone but this user who has it open now */
    public function editors(int $exceptUser): array
    {
        $editors = [];
        $rows = $this->db->all(
            'SELECT e.content_id, u.name FROM content_editors e JOIN users u ON u.id = e.user_id
             WHERE e.user_id <> :user AND e.seen_at >= :since ORDER BY u.name',
            ['user' => $exceptUser, 'since' => gmdate('Y-m-d H:i:s', time() - self::EDITING_FOR)],
        );
        foreach ($rows as $row) {
            $editors[(int) $row['content_id']][] = (string) $row['name'];
        }

        return $editors;
    }

    /**
     * The site's languages as stored now, read with a shared lock: saving the
     * languages waits for this transaction, and this one for a save already
     * under way, so neither checks against what the other is changing.
     *
     * @return list<string>
     */
    private function languages(): array
    {
        $stored = $this->db->value("SELECT value FROM settings WHERE name = 'content.locales' LOCK IN SHARE MODE");
        $locales = is_string($stored) ? json_decode($stored, true) : null;
        $valid = static fn (mixed $code): bool => is_string($code) && Translator::isLocaleCode($code);
        $locales = is_array($locales) ? array_values(array_filter($locales, $valid)) : [];

        return $locales === [] ? $this->locales : $locales;
    }

    /**
     * The stored entry, locked until the transaction ends, so two saves that
     * touch the same entries take turns and each sees the other's result.
     *
     * ponytail: two moves that cross at the same moment can deadlock, and the
     * database then fails one of them; retry the save if editors ever hit it.
     */
    private function lock(int $id): ?Entry
    {
        $row = $this->db->one('SELECT * FROM content WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : Entry::fromRow($row);
    }

    /** @return list<int> the entries below this one by parent, at any depth */
    private function descendants(int $id): array
    {
        $rows = $this->db->all(
            'WITH RECURSIVE tree (id) AS (SELECT id FROM content WHERE parent_id = :id
                UNION ALL SELECT c.id FROM content c JOIN tree t ON c.parent_id = t.id) SELECT id FROM tree',
            ['id' => $id],
        );

        return array_map(intval(...), array_column($rows, 'id'));
    }

    /** A LIKE pattern for everything below an entry. Paths hold only a-z, 0-9, hyphens and slashes, so it needs no escaping. */
    private static function below(Entry $entry): string
    {
        return $entry->path . '/%';
    }

    /**
     * The columns to store, checked: a title, a free address, a parent of the same type and language.
     * An empty slug is made from the title.
     *
     * @param EntryInput $input
     * @return array{parent_id: int|null, slug: string, path: string, title: string, body: string, status: string,
     *               published_at: string|null, excerpt: string, image_id: int|null}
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
        $bases = $this->bases === null ? [] : ($this->bases)();
        $base = isset($bases[$type]) ? '/' . $bases[$type] : '';
        if ($base !== '' && $parentId !== null) {
            throw new ValidationException(['parent_id' => 'Choose a parent of the same kind and language.']);
        }
        if ($parentId !== null) {
            $parent = $this->lock($parentId);
            if ($parent === null || $parent->type !== $type || $parent->locale !== $locale) {
                throw new ValidationException(['parent_id' => 'Choose a parent of the same kind and language.']);
            }
            if ($current !== null && str_starts_with($parent->path . '/', $current->path . '/')) {
                throw new ValidationException(['parent_id' => 'An entry cannot be placed under itself or anything below it.']);
            }
        } elseif ($base === '' && in_array($slug, [...self::RESERVED, ...$this->languages()], true)) {
            throw new ValidationException(['slug' => 'This address is used by the system. Choose another one.']);
        }

        $path = ($parent === null ? $base : $parent->path) . '/' . $slug;
        $longest = strlen($path);
        if ($current !== null && $path !== $current->path) {
            // Everything below moves too, and must still fit.
            $deepest = $this->db->value(
                'SELECT MAX(LENGTH(path)) FROM content WHERE locale = :locale AND path LIKE :below',
                ['locale' => $locale, 'below' => self::below($current)],
            );
            $longest += $deepest === null ? 0 : (int) $deepest - strlen($current->path);
        }
        if ($longest > 700) {
            throw new ValidationException(['slug' => 'The address is too long. Shorten it or move the entry higher.']);
        }
        $taken = $this->db->value('SELECT id FROM content WHERE locale = :locale AND path = :path', ['locale' => $locale, 'path' => $path]);
        if ($taken !== null && (int) $taken !== $current?->id) {
            throw new ValidationException(['slug' => self::ADDRESS_TAKEN]);
        }

        $status = $input['status'] ?? $current->status ?? self::DRAFT;
        if (!in_array($status, [self::DRAFT, self::PUBLISHED], true)) {
            throw new ValidationException(['status' => 'Choose draft or published.']);
        }

        // Each save is also kept as a revision, so a page may not grow without bound.
        $body = json_encode($input['body'] ?? $current->body ?? Layout::EMPTY, self::JSON);
        if (strlen($body) > self::MAX_BODY) {
            throw new ValidationException(['body' => 'The page is too large to save. Split it into smaller pages.']);
        }

        $excerpt = trim((string) preg_replace('/\s+/u', ' ', $input['excerpt'] ?? $current->excerpt ?? ''));
        if (mb_strlen($excerpt) > 1000) {
            throw new ValidationException(['excerpt' => 'Keep the summary to 1000 characters.']);
        }
        $publishedAt = array_key_exists('published_at', $input) ? $input['published_at'] : $current?->publishedAt;
        $parsed = $publishedAt === null ? null : \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $publishedAt);
        if ($parsed === false || $parsed?->format('Y-m-d H:i:s') !== $publishedAt) {
            throw new ValidationException(['published_at' => 'Enter a valid date and time.']);
        }

        $dates = [];
        foreach (['publish_at' => $current?->publishAt, 'unpublish_at' => $current?->unpublishAt] as $key => $kept) {
            $dates[$key] = array_key_exists($key, $input) ? $input[$key] : $kept;
            $at = $dates[$key] === null ? null : \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dates[$key]);
            if ($at === false || $at?->format('Y-m-d H:i:s') !== $dates[$key]) {
                throw new ValidationException([$key => 'Enter a valid date and time.']);
            }
        }
        if ($dates['publish_at'] !== null && $dates['unpublish_at'] !== null && $dates['unpublish_at'] <= $dates['publish_at']) {
            throw new ValidationException(['unpublish_at' => 'Choose a time after the publishing time.']);
        }

        $frame = $input['frame'] ?? $current->frame ?? 'theme';
        if (!in_array($frame, self::FRAMES, true)) {
            throw new ValidationException(['frame' => 'Choose how the theme frames the page.']);
        }

        // Checked by the caller against the entry's type (Fields::values()).
        $fields = $input['fields'] ?? $current->fields ?? [];

        $seo = self::seo($input['seo'] ?? $current->seo ?? []);
        if (mb_strlen($seo['title'] ?? '') > 190) {
            throw new ValidationException(['seo_title' => 'Keep the search title to 190 characters.']);
        }
        if (mb_strlen($seo['description'] ?? '') > 320) {
            throw new ValidationException(['seo_description' => 'Keep the description to 320 characters.']);
        }
        if (mb_strlen($seo['keyword'] ?? '') > 100) {
            throw new ValidationException(['seo_keyword' => 'Keep the focus keyword to 100 characters.']);
        }
        if (isset($seo['image']) && $this->db->value('SELECT id FROM media WHERE id = :id', ['id' => $seo['image']]) === null) {
            throw new ValidationException(['seo_image' => 'Choose an image from the media library.']);
        }

        return [
            'parent_id' => $parent?->id,
            'slug' => $slug,
            'path' => $path,
            'title' => $title,
            'body' => $body,
            'status' => $status,
            // The first publishing sets the date unless one is given; unpublishing and publishing again keeps it.
            'published_at' => $status === self::PUBLISHED ? ($publishedAt ?? Database::now()) : $publishedAt,
            'publish_at' => $dates['publish_at'],
            'unpublish_at' => $dates['unpublish_at'],
            'excerpt' => $excerpt,
            'image_id' => array_key_exists('image_id', $input) ? $input['image_id'] : $current?->imageId,
            'frame' => $frame,
            'show_title' => ($input['show_title'] ?? $current->showTitle ?? true) ? 1 : 0,
            'comments' => ($input['comments'] ?? $current->comments ?? true) ? 1 : 0,
            'members_only' => ($input['members_only'] ?? $current->membersOnly ?? false) ? 1 : 0,
            'author_name' => mb_substr(
                trim((string) preg_replace('/\s+/u', ' ', $input['author_name'] ?? $current->authorName ?? '')),
                0,
                190,
            ),
            'fields' => $fields === [] ? null : json_encode($fields, self::JSON),
            'seo' => $seo === [] ? null : json_encode($seo, self::JSON),
        ];
    }


    /**
     * Every live entry of these types that search engines may index, by language and address.
     *
     * @param list<string> $types
     * @return list<array{id: int, type: string, locale: string, path: string, published_at: string, updated_at: string}>
     */
    public function indexable(array $types): array
    {
        $rows = $this->db->all(
            'SELECT id, type, locale, path, published_at, updated_at, seo FROM content
             WHERE status = :status AND published_at <= :now AND members_only = 0 ORDER BY locale, path',
            ['status' => self::PUBLISHED, 'now' => Database::now()],
        );
        $found = [];
        foreach ($rows as $row) {
            if (in_array($row['type'], $types, true) && !(self::seo(json_decode((string) $row['seo'], true))['noindex'] ?? false)) {
                $found[] = [
                    'id' => (int) $row['id'], 'type' => (string) $row['type'], 'locale' => (string) $row['locale'],
                    'path' => (string) $row['path'], 'published_at' => (string) $row['published_at'],
                    'updated_at' => (string) $row['updated_at'],
                ];
            }
        }

        return $found;
    }

    /**
     * An entry's search settings as stored: its own search title, description, social image, noindex and focus
     * keyword, each only when set, whatever shape they came in.
     *
     * @return array{title?: string, description?: string, image?: int, noindex?: bool, keyword?: string}
     */
    public static function seo(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $text = static fn (mixed $text): string => is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
        $image = $value['image'] ?? null;

        return array_filter([
            'title' => $text($value['title'] ?? null),
            'description' => $text($value['description'] ?? null),
            'image' => is_int($image) || (is_string($image) && ctype_digit($image)) ? (int) $image : 0,
            'noindex' => ($value['noindex'] ?? false) === true,
            'keyword' => $text($value['keyword'] ?? null),
        ]);
    }
}
