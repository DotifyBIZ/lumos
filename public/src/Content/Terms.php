<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Utils\Slug;

/**
 * Categories and tags. A term has a name in one language and an address of
 * its own, /category/<slug> or /tag/<slug>, below that language's prefix.
 * Typing a name that is already there files the entry under that term.
 * A renamed term keeps its old addresses, as does one merged into another
 * (term_slugs): they lead to its address now.
 *
 * @phpstan-type Term array{id: int, taxonomy: string, name: string, slug: string}
 */
final class Terms
{
    public const TAXONOMIES = ['category', 'tag'];

    /** Per entry and taxonomy. */
    private const MAX = 20;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every term of a taxonomy in a language, by name.
     *
     * @return list<Term>
     */
    public function all(string $taxonomy, string $locale): array
    {
        return array_map(self::term(...), $this->db->all(
            'SELECT id, taxonomy, name, slug FROM terms WHERE taxonomy = ? AND locale = ? ORDER BY name, id',
            [$taxonomy, $locale],
        ));
    }

    /**
     * The terms an entry is filed under: categories first, each taxonomy by name.
     *
     * @return list<Term>
     */
    public function of(int $contentId): array
    {
        return array_map(self::term(...), $this->db->all(
            'SELECT t.id, t.taxonomy, t.name, t.slug FROM terms t JOIN content_terms ct ON ct.term_id = t.id
             WHERE ct.content_id = ? ORDER BY t.taxonomy, t.name, t.id',
            [$contentId],
        ));
    }

    /** @return Term|null */
    public function find(string $taxonomy, string $locale, string $slug): ?array
    {
        $row = $this->db->one(
            'SELECT id, taxonomy, name, slug FROM terms WHERE taxonomy = ? AND locale = ? AND slug = ?',
            [$taxonomy, $locale, $slug],
        );

        return $row === null ? null : self::term($row);
    }

    /**
     * What a form sent for one taxonomy, checked before the entry is saved: ids of terms in the
     * entry's language, and names, each made one line, without the ones that give the same address.
     *
     * @param list<mixed>  $ids
     * @param list<string> $names
     * @return array{ids: list<int>, names: list<string>}
     * @throws ValidationException
     */
    public function check(string $taxonomy, string $locale, array $ids, array $names): array
    {
        $field = $taxonomy === 'category' ? 'categories' : 'tags';
        $known = array_column($this->all($taxonomy, $locale), 'id');
        $chosen = [];
        foreach ($ids as $id) {
            $id = is_string($id) && ctype_digit($id) ? (int) $id : 0;
            if (!in_array($id, $known, true)) {
                throw new ValidationException([$field => 'Choose from the list, in the post\'s language.']);
            }
            $chosen[$id] = $id;
        }
        $kept = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > 100 || Slug::make($name, 100) === '') {
                throw new ValidationException([$field => 'A name needs a letter or a digit and at most 100 characters.']);
            }
            $kept[Slug::make($name, 100)] ??= $name;
        }
        if (count($chosen) + count($kept) > self::MAX) {
            throw new ValidationException([$field => 'File a post under at most 20 categories and 20 tags.']);
        }

        return ['ids' => array_values($chosen), 'names' => array_values($kept)];
    }

    /**
     * Files an entry under the terms check() gave, in place of the ones it had in that taxonomy.
     *
     * @param array{ids: list<int>, names: list<string>} $checked
     */
    public function file(int $contentId, string $locale, string $taxonomy, array $checked): void
    {
        $this->db->transaction(function (Database $db) use ($contentId, $locale, $taxonomy, $checked): void {
            $ids = $checked['ids'];
            foreach ($checked['names'] as $name) {
                $slug = Slug::make($name, 100);
                $address = [$taxonomy, $locale, $slug];
                $db->run('INSERT IGNORE INTO terms (taxonomy, locale, slug, name) VALUES (?, ?, ?, ?)', [...$address, $name]);
                $ids[] = (int) $db->value('SELECT id FROM terms WHERE taxonomy = ? AND locale = ? AND slug = ?', $address);
            }
            $db->run(
                'DELETE ct FROM content_terms ct JOIN terms t ON t.id = ct.term_id WHERE ct.content_id = ? AND t.taxonomy = ?',
                [$contentId, $taxonomy],
            );
            foreach (array_unique($ids) as $id) {
                $db->insert('content_terms', ['content_id' => $contentId, 'term_id' => $id]);
            }
        });
    }

    /**
     * The categories and tags with a live post filed under them: the archives worth listing for search engines.
     *
     * @return list<array{taxonomy: string, locale: string, slug: string}>
     */
    public function used(): array
    {
        return array_map(static fn (array $row): array => [
            'taxonomy' => (string) $row['taxonomy'], 'locale' => (string) $row['locale'], 'slug' => (string) $row['slug'],
        ], $this->db->all(
            "SELECT DISTINCT t.taxonomy, t.locale, t.slug FROM terms t
             JOIN content_terms ct ON ct.term_id = t.id JOIN content c ON c.id = ct.content_id
             WHERE c.type = 'post' AND c.status = 'published' AND c.published_at <= :now ORDER BY t.locale, t.taxonomy, t.slug",
            ['now' => Database::now()],
        ));
    }

    /**
     * Every term in every language, for the screen that manages them: by language, categories first, by name.
     *
     * @return list<array{id: int, taxonomy: string, locale: string, name: string, slug: string, entries: int}>
     */
    public function listing(): array
    {
        return array_map(static fn (array $row): array => self::term($row) + [
            'locale' => (string) $row['locale'],
            'entries' => (int) $row['entries'],
        ], $this->db->all(
            'SELECT t.id, t.taxonomy, t.locale, t.name, t.slug, COUNT(ct.content_id) AS entries
             FROM terms t LEFT JOIN content_terms ct ON ct.term_id = t.id
             GROUP BY t.id, t.taxonomy, t.locale, t.name, t.slug ORDER BY t.locale, t.taxonomy, t.name, t.id',
        ));
    }

    /** @return array{id: int, taxonomy: string, locale: string, name: string, slug: string}|null */
    public function get(int $id): ?array
    {
        $row = $this->db->one('SELECT id, taxonomy, locale, name, slug FROM terms WHERE id = ?', [$id]);

        return $row === null ? null : self::term($row) + ['locale' => (string) $row['locale']];
    }

    /**
     * The term an address led to before it was renamed or merged; null if none.
     *
     * @return Term|null
     */
    public function moved(string $taxonomy, string $locale, string $slug): ?array
    {
        $row = $this->db->one(
            'SELECT t.id, t.taxonomy, t.name, t.slug FROM term_slugs s JOIN terms t ON t.id = s.term_id
             WHERE s.taxonomy = ? AND s.locale = ? AND s.slug = ?',
            [$taxonomy, $locale, $slug],
        );

        return $row === null ? null : self::term($row);
    }

    /**
     * A new name and address; the old address leads to the new one. An empty address is made from the name.
     *
     * @throws ValidationException
     */
    public function rename(int $id, string $name, string $slug): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $slug = Slug::make($slug === '' ? $name : $slug, 100);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ValidationException(['name' => 'Enter a name of at most 100 characters.']);
        }
        if ($slug === '') {
            throw new ValidationException(['slug' => 'An address needs a letter or a digit.']);
        }
        $this->db->transaction(function (Database $db) use ($id, $name, $slug): void {
            $term = $this->lock($id);
            $taken = $db->value('SELECT id FROM terms WHERE taxonomy = ? AND locale = ? AND slug = ? AND id <> ?', [
                $term['taxonomy'], $term['locale'], $slug, $id,
            ]);
            if ($taken !== null) {
                throw new ValidationException(['slug' => 'Another one has this address. Merge them instead.']);
            }
            $db->update('terms', ['name' => $name, 'slug' => $slug], ['id' => $id]);
            if ($slug !== $term['slug']) {
                $this->keep($term, $id);
                // The new address is its own now, not one that leads elsewhere.
                $db->run('DELETE FROM term_slugs WHERE taxonomy = ? AND locale = ? AND slug = ?', [
                    $term['taxonomy'], $term['locale'], $slug,
                ]);
            }
        });
    }

    /**
     * Files everything under one term under another of the same kind and language, then deletes it: its
     * addresses lead to the other one.
     *
     * @throws ValidationException
     */
    public function merge(int $from, int $into): void
    {
        $this->db->transaction(function (Database $db) use ($from, $into): void {
            $term = $this->lock($from);
            $target = $this->lock($into);
            if ($from === $into || $target['taxonomy'] !== $term['taxonomy'] || $target['locale'] !== $term['locale']) {
                throw new ValidationException(['into' => 'Choose another one of the same kind and language.']);
            }
            $db->run(
                'INSERT IGNORE INTO content_terms (content_id, term_id) SELECT content_id, ? FROM content_terms WHERE term_id = ?',
                [$into, $from],
            );
            $db->run('UPDATE term_slugs SET term_id = ? WHERE term_id = ?', [$into, $from]);
            $this->keep($term, $into);
            $db->delete('terms', ['id' => $from]);
        });
    }

    /** Deletes a term; its entries stay, filed under it no longer. */
    public function delete(int $id): void
    {
        $this->db->delete('terms', ['id' => $id]);
    }

    /**
     * A term's address, kept as leading to \$to.
     *
     * @param array{taxonomy: string, locale: string, slug: string} $term
     */
    private function keep(array $term, int $to): void
    {
        $this->db->run(
            'INSERT INTO term_slugs (taxonomy, locale, slug, term_id) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE term_id = VALUES(term_id)',
            [$term['taxonomy'], $term['locale'], $term['slug'], $to],
        );
    }

    /** @return array{id: int, taxonomy: string, locale: string, name: string, slug: string} */
    private function lock(int $id): array
    {
        $row = $this->db->one('SELECT id, taxonomy, locale, name, slug FROM terms WHERE id = ? FOR UPDATE', [$id]);
        if ($row === null) {
            throw new ValidationException(['into' => 'It is no longer there. Reload the page.']);
        }

        return self::term($row) + ['locale' => (string) $row['locale']];
    }

    /**
     * @param array<string, mixed> $row
     * @return Term
     */
    private static function term(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'taxonomy' => (string) $row['taxonomy'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
        ];
    }
}
