<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;
use Dotify\Lumos\Utils\Slug;

/**
 * The content types admins add beside pages and posts, such as events. Each
 * has a key its entries are stored under, which never changes; a name and a
 * plural for the admin; a base, the first part of its entries' addresses
 * (/events/<slug>); and whether it is public: a public type's entries have
 * pages on the site and its base lists them, newest first. An internal
 * type's entries are kept in the admin only. Its fields (Fields) are what
 * its entries hold beside their title and text.
 *
 * @phpstan-import-type Field from Fields
 * @phpstan-type Type array{key: string, name: string, plural: string, base: string, public: bool, fields: list<Field>}
 */
final class Types
{
    public const SETTING = 'content.types';

    /** The fields of posts and pages, by type: they are not added types, so they are kept apart. */
    public const BUILT_IN_FIELDS = 'content.fields';

    /** The keys Lumos itself stores entries under. */
    public const BUILT_IN = ['page', 'post', 'template'];

    public const MAX = 30;

    /**
     * What visitors may open, and so find: pages, posts and the public types' entries.
     *
     * @return list<string>
     */
    public static function public(Settings $settings): array
    {
        return ['page', 'post', ...array_keys(array_filter(self::all($settings), static fn (array $type): bool => $type['public']))];
    }

    /**
     * Every type, by key.
     *
     * @return array<string, Type>
     */
    public static function all(Settings $settings): array
    {
        $types = [];
        $stored = $settings->get(self::SETTING);
        foreach (is_array($stored) ? $stored : [] as $type) {
            if (
                is_array($type) && is_string($type['key'] ?? null) && is_string($type['name'] ?? null)
                && is_string($type['plural'] ?? null) && is_string($type['base'] ?? null)
            ) {
                $types[$type['key']] = [
                    'key' => $type['key'], 'name' => $type['name'], 'plural' => $type['plural'], 'base' => $type['base'],
                    'public' => ($type['public'] ?? false) === true,
                    'fields' => self::fields($type['fields'] ?? []),
                ];
            }
        }

        return $types;
    }

    /**
     * The fields of a type: an added type's, or those of posts and pages.
     *
     * @return list<Field>
     */
    public static function fieldsOf(Settings $settings, string $key): array
    {
        if (!in_array($key, ['page', 'post'], true)) {
            return self::find($settings, $key)['fields'] ?? [];
        }
        $stored = $settings->get(self::BUILT_IN_FIELDS);

        return self::fields(is_array($stored) ? $stored[$key] ?? [] : []);
    }

    /**
     * Sets the fields of posts or of pages.
     *
     * @param list<array<string, mixed>> $rows as Fields::define() takes them
     * @return list<Field>
     * @throws ValidationException
     */
    public static function saveFields(Settings $settings, string $key, array $rows): array
    {
        $fields = Fields::define($rows, ['page', 'post', ...array_keys(self::all($settings))]);
        $stored = $settings->get(self::BUILT_IN_FIELDS);
        $settings->set(self::BUILT_IN_FIELDS, array_merge(is_array($stored) ? $stored : [], [$key => $fields]));

        return $fields;
    }

    /** @return Type|null */
    public static function find(Settings $settings, string $key): ?array
    {
        return self::all($settings)[$key] ?? null;
    }

    /**
     * The base of every type, by key, as Entries places their entries.
     *
     * @return array<string, string>
     */
    public static function bases(Settings $settings): array
    {
        return array_map(static fn (array $type): string => $type['base'], self::all($settings));
    }

    /**
     * Changes the type with this key, or adds one: under this key when no type has it, else under a key made from
     * its name. Its base stays while it has entries, as their addresses start with it.
     *
     * @param array{name: string, plural: string, base: string, public: bool, fields?: list<array<string, mixed>>} $input
     *        fields: the rows of the fields form, as Fields::define() takes them
     * @param list<string> $languages the site's language codes
     * @return Type
     * @throws ValidationException
     */
    public static function save(Settings $settings, ?string $key, array $input, bool $hasEntries, array $languages): array
    {
        $types = self::all($settings);
        $name = trim((string) preg_replace('/\s+/u', ' ', $input['name']));
        $plural = trim((string) preg_replace('/\s+/u', ' ', $input['plural']));
        $errors = [];
        if ($name === '' || mb_strlen($name) > 60) {
            $errors['name'] = 'Enter a name of up to 60 characters.';
        }
        if ($plural === '' || mb_strlen($plural) > 60) {
            $errors['plural'] = 'Enter a name of up to 60 characters.';
        }
        $base = Slug::make($input['base'] === '' ? $plural : $input['base'], 40);
        $current = $key === null ? null : $types[$key] ?? null;
        $taken = array_column(array_filter($types, static fn (array $type): bool => $type['key'] !== $key), 'base');
        if ($current !== null && $hasEntries && $base !== $current['base']) {
            $errors['base'] = 'The address cannot change while it has entries.';
        } elseif ($base === '' || in_array($base, [...Entries::RESERVED, ...$languages, 'category', 'tag', 'feed'], true)) {
            $errors['base'] = 'This address is used by the system. Choose another one.';
        } elseif (in_array($base, $taken, true)) {
            $errors['base'] = 'Another content type already uses this address.';
        }
        if ($current === null && $key !== null && preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $key) === 1) {
            // A new type under the key asked for, as an import keeps a WordPress type's.
            if (isset($types[$key]) || in_array($key, self::BUILT_IN, true) || count($types) >= self::MAX) {
                $errors['name'] = 'Another content type already has this name.';
            }
        } elseif ($current === null) {
            $key = Slug::make($name, 40);
            if ($key === '' || in_array($key, self::BUILT_IN, true) || isset($types[$key])) {
                $key = $base;
            }
            // As Entries stores a type: starting with a letter.
            $key = preg_match('/^[a-z]/', $key) === 1 ? $key : 'type-' . $key;
            if (count($types) >= self::MAX) {
                $errors['name'] = 'A site has at most 30 content types.';
            } elseif (isset($types[$key]) || in_array($key, self::BUILT_IN, true)) {
                $errors['name'] = 'Another content type already has this name.';
            }
        }
        try {
            // An entry field points to pages, posts or a content type's entries, this one's too.
            $fields = Fields::define($input['fields'] ?? [], ['page', 'post', ...array_keys($types), (string) $key]);
        } catch (ValidationException $exception) {
            $errors += $exception->errors;
            $fields = [];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $type = [
            'key' => (string) $key, 'name' => $name, 'plural' => $plural, 'base' => $base, 'public' => $input['public'],
            'fields' => $fields,
        ];
        $types[$type['key']] = $type;
        $settings->set(self::SETTING, array_values($types));

        return $type;
    }

    /** The key a WordPress post type comes in under: its own name when Lumos can keep it. */
    public static function keyOf(string $wordpress): string
    {
        $key = strtolower($wordpress);
        if (preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $key) === 1 && !in_array($key, self::BUILT_IN, true)) {
            return $key;
        }
        $slug = Slug::make($wordpress, 34);

        return 'type-' . ($slug === '' ? substr(md5($wordpress), 0, 8) : $slug);
    }

    /**
     * The stored fields that have the shape Fields::define() gives them.
     *
     * @return list<Field>
     */
    private static function fields(mixed $stored): array
    {
        $fields = [];
        foreach (is_array($stored) ? $stored : [] as $field) {
            if (
                is_array($field) && is_string($field['key'] ?? null) && is_string($field['label'] ?? null)
                && in_array($field['kind'] ?? null, Fields::KINDS, true) && is_array($field['options'] ?? null)
            ) {
                $fields[] = [
                    'key' => $field['key'], 'label' => $field['label'], 'kind' => (string) $field['kind'],
                    'options' => array_values(array_filter($field['options'], is_string(...))),
                    'required' => ($field['required'] ?? false) === true,
                    'parent' => is_string($field['parent'] ?? null) ? $field['parent'] : '',
                ];
            }
        }

        return $fields;
    }

    public static function delete(Settings $settings, string $key): void
    {
        $types = self::all($settings);
        unset($types[$key]);
        $settings->set(self::SETTING, array_values($types));
    }
}
