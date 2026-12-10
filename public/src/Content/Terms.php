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
