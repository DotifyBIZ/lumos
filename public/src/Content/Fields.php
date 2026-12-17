<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Utils\Slug;

/**
 * A content type's own fields (Types): what each is, and its values on an
 * entry, checked when the entry is saved. Values are kept as strings: text;
 * a number; one of the choices; a date as Y-m-d; a link; 1 for yes, empty
 * for no; an image's or a file's media id; and an entry's id, of the content
 * type its one option names.
 *
 * A group or a repeater holds the fields that follow it in the form marked as
 * inside it (parent): a group's values are kept under group.field, a
 * repeater's under repeater.row.field, its rows counted from 0.
 *
 * @phpstan-import-type Item from Media
 * @phpstan-type Field array{key: string, label: string, kind: string, options: list<string>, required: bool, parent: string}
 * @phpstan-type Input array{key: string, label: string, kind: string, options: list<string>, required: bool, parent: string,
 *                           name: string, row: int|null, in: string}
 * @phpstan-type Shown array{key: string, label: string, kind: string, value: string, src: string, width: int|null, height: int|null}
 */
final class Fields
{
    public const KINDS = ['text', 'number', 'choice', 'date', 'link', 'bool', 'image', 'file', 'entry', 'group', 'repeater'];

    /** Kinds that hold other fields. */
    public const HOLDERS = ['group', 'repeater'];

    public const MAX = 30;

    /** A repeater's rows, at most. */
    public const ROWS = 50;

    /**
     * The fields of the types form, its rows in order; a row without a label is left out. A field keeps its key,
     * and so its values, when its label changes. An entry field's kind is sent as entry:<type>; a row marked inside
     * belongs to the group or repeater above it.
     *
     * @param list<array{key?: string, label?: string, kind?: string, options?: string, required?: bool, inside?: bool}> $rows
     * @param list<string> $types the content types an entry field may point to
     * @return list<Field>
     * @throws ValidationException
     */
    public static function define(array $rows, array $types = []): array
    {
        $fields = [];
        $holder = '';
        foreach ($rows as $row) {
            $label = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['label'] ?? '')));
            if ($label === '') {
                continue;
            }
            $kind = (string) ($row['kind'] ?? '');
            $target = str_starts_with($kind, 'entry:') ? substr($kind, 6) : null;
            $kind = $target === null ? $kind : 'entry';
            $holds = in_array($kind, self::HOLDERS, true);
            $parent = !$holds && ($row['inside'] ?? false) === true ? $holder : '';
            $key = (string) ($row['key'] ?? '');
            $key = preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $key) === 1 ? $key : str_replace('-', '_', Slug::make($label, 40));
            $key = preg_match('/^[a-z]/', $key) === 1 ? $key : 'field_' . $key;
            while (isset($fields[$key])) {
                $key .= '_2';
            }
            $options = array_values(array_unique(array_filter(
                array_map(static fn (string $option): string => trim($option), explode(',', (string) ($row['options'] ?? ''))),
                static fn (string $option): bool => $option !== '',
            )));
            $error = match (true) {
                mb_strlen($label) > 60 => 'Enter a name of up to 60 characters.',
                !in_array($kind, self::KINDS, true) => 'Choose what the field holds.',
                $kind === 'choice' && ($options === [] || count($options) > 50) => 'Enter between 1 and 50 choices, separated by commas.',
                $kind === 'entry' && !in_array($target, $types, true) => 'Choose what the field holds.',
                count($fields) >= self::MAX => 'A content type has at most 30 fields.',
                default => null,
            };
            if ($error !== null) {
                throw new ValidationException(['fields' => $error]);
            }
            $fields[$key] = [
                'key' => $key,
                'label' => $label,
                'kind' => $kind,
                'options' => match ($kind) {
                    'choice' => array_map(static fn (string $option): string => mb_substr($option, 0, 100), $options),
                    'entry' => [(string) $target],
                    default => [],
                },
                'required' => !$holds && ($row['required'] ?? false) === true,
                'parent' => $parent,
            ];
            $holder = $holds ? $key : $holder;
        }

        return array_values($fields);
    }

    /**
     * Fields as the types form's rows, as define() takes them back.
     *
     * @param list<Field> $fields
     * @return list<array{key: string, label: string, kind: string, options: string, required: bool, inside: bool}>
     */
    public static function rows(array $fields): array
    {
        return array_map(static fn (array $field): array => [
            'key' => $field['key'],
            'label' => $field['label'],
            'kind' => $field['kind'] === 'entry' ? 'entry:' . $field['options'][0] : $field['kind'],
            'options' => $field['kind'] === 'entry' ? '' : implode(', ', $field['options']),
            'required' => $field['required'],
            'inside' => $field['parent'] !== '',
        ], $fields);
    }

    /**
     * An entry's values from its form, each checked against its field; errors are keyed field_<name>, as the form
     * named the input. A repeater's empty rows are left out and the others counted again from 0.
     *
     * @param list<Field>             $fields
     * @param array<mixed>            $input  input name => what was sent
     * @param \Closure(int): (array{mime: string}|null) $media finds a file of the library
     * @param \Closure(int): (string|null) $entries an entry's content type
     * @return array<string, string> only the fields that have a value
     * @throws ValidationException
     */
    public static function values(array $fields, array $input, \Closure $media, \Closure $entries): array
    {
        $inputs = self::inputs($fields, $input);
        $sent = static function (array $field) use ($input): string {
            $sent = $input[$field['name']] ?? '';
            $value = is_scalar($sent) ? trim((string) $sent) : '';

            return $field['kind'] === 'bool' ? ($value === '1' ? '1' : '') : $value;
        };
        // The rows with something in them, as they will be numbered.
        $rows = [];
        foreach ($inputs as $field) {
            if ($field['row'] !== null && $sent($field) !== '' && !isset($rows[$field['in']][$field['row']])) {
                $rows[$field['in']][$field['row']] = count($rows[$field['in']] ?? []);
            }
        }
        $values = [];
        $errors = [];
        foreach ($inputs as $field) {
            $key = $field['name'];
            if ($field['row'] !== null) {
                if (!isset($rows[$field['in']][$field['row']])) {
                    continue;
                }
                $key = $field['in'] . '.' . $rows[$field['in']][$field['row']] . '.' . $field['key'];
            }
            $value = $sent($field);
            if ($value === '') {
                if ($field['required']) {
                    $errors['field_' . $field['name']] = 'Fill in this field.';
                }
                continue;
            }
            $kept = self::check($field, $value, $media, $entries);
            if ($kept === null) {
                $errors['field_' . $field['name']] = match ($field['kind']) {
                    'number' => 'Enter a number.',
                    'choice' => 'Choose one of the choices.',
                    'date' => 'Enter a valid date.',
                    'link' => 'A link must be a web address, an email link or a path on this site.',
                    'image' => 'Choose an image from the media library.',
                    'file' => 'Choose a file from the media library.',
                    'entry' => 'Choose one of the entries.',
                    default => 'Enter at most 1000 characters.',
                };
                continue;
            }
            $values[$key] = $kept;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $values;
    }

    /**
     * Every input the entry's form has, in order: a group's fields under its key, and a repeater's for each row the
     * values have and one more, empty, to add a row with. in names the group or repeater; row the repeater's row.
     *
     * @param list<Field>  $fields
     * @param array<mixed> $values by input name
     * @return list<Input>
     */
    public static function inputs(array $fields, array $values): array
    {
        $inputs = [];
        foreach ($fields as $field) {
            if ($field['parent'] !== '') {
                continue;
            }
            $inside = array_filter($fields, static fn (array $sub): bool => $sub['parent'] === $field['key']);
            if ($field['kind'] === 'group') {
                foreach ($inside as $sub) {
                    $inputs[] = ['name' => $field['key'] . '.' . $sub['key'], 'row' => null, 'in' => $field['key']] + $sub;
                }
            } elseif ($field['kind'] === 'repeater') {
                $count = 0;
                foreach (array_keys($values) as $name) {
                    if (preg_match('/^' . $field['key'] . '\.(\d{1,2})\./', (string) $name, $match) === 1 && (int) $match[1] < self::ROWS) {
                        $count = max($count, (int) $match[1] + 1);
                    }
                }
                for ($row = 0; $row <= min($count, self::ROWS - 1); $row++) {
                    foreach ($inside as $sub) {
                        $inputs[] = ['name' => $field['key'] . '.' . $row . '.' . $sub['key'], 'row' => $row, 'in' => $field['key']] + $sub;
                    }
                }
            } else {
                $inputs[] = ['name' => $field['key'], 'row' => null, 'in' => ''] + $field;
            }
        }

        return $inputs;
    }

    /**
     * The filled fields as a template shows them: the label, the kind, the value as stored, for an image or a
     * file its address and, for an image, its size, and for an entry its title and address, empty when it has no
     * page. A group has one row of its filled fields, a repeater one for each row.
     *
     * @param list<Field>           $fields
     * @param array<string, string> $values
     * @param \Closure(int): (Item|null) $media finds a file of the library
     * @param \Closure(int): (array{title: string, path: string}|null) $entries finds a published entry
     * @return list<array{key: string, label: string, kind: string, value: string, src: string, width: int|null, height: int|null,
     *                    rows: list<list<Shown>>}>
     */
    public static function shown(array $fields, array $values, \Closure $media, \Closure $entries): array
    {
        $shown = [];
        foreach ($fields as $field) {
            if ($field['parent'] !== '') {
                continue;
            }
            if (!in_array($field['kind'], self::HOLDERS, true)) {
                $one = self::one($field, $values[$field['key']] ?? '', $media, $entries);
                if ($one !== null) {
                    $shown[] = $one + ['rows' => []];
                }
                continue;
            }
            $inside = array_filter($fields, static fn (array $sub): bool => $sub['parent'] === $field['key']);
            $rows = [];
            $prefixes = $field['kind'] === 'group'
                ? [$field['key'] . '.']
                : array_map(static fn (int $row): string => $field['key'] . '.' . $row . '.', range(0, self::ROWS - 1));
            foreach ($prefixes as $prefix) {
                $row = [];
                foreach ($inside as $sub) {
                    $one = self::one($sub, $values[$prefix . $sub['key']] ?? '', $media, $entries);
                    if ($one !== null) {
                        $row[] = $one;
                    }
                }
                if ($row !== []) {
                    $rows[] = $row;
                }
            }
            if ($rows !== []) {
                $shown[] = ['key' => $field['key'], 'label' => $field['label'], 'kind' => $field['kind'], 'value' => '', 'src' => '',
                    'width' => null, 'height' => null, 'rows' => $rows];
            }
        }

        return $shown;
    }

    /**
     * @param Field $field
     * @param \Closure(int): (Item|null) $media
     * @param \Closure(int): (array{title: string, path: string}|null) $entries
     * @return Shown|null
     */
    private static function one(array $field, string $value, \Closure $media, \Closure $entries): ?array
    {
        if ($value === '') {
            return null;
        }
        $item = in_array($field['kind'], ['image', 'file'], true) ? $media((int) $value) : null;
        $entry = $field['kind'] === 'entry' ? $entries((int) $value) : null;
        if ((in_array($field['kind'], ['image', 'file'], true) && $item === null) || ($field['kind'] === 'entry' && $entry === null)) {
            return null;
        }

        return [
            'key' => $field['key'],
            'label' => $field['label'],
            'kind' => $field['kind'],
            'value' => $entry['title'] ?? ($item === null ? $value : $item['filename']),
            'src' => $entry['path'] ?? ($item === null ? '' : Media::urlPath($item)),
            'width' => $item['width'] ?? null,
            'height' => $item['height'] ?? null,
        ];
    }

    /**
     * @param Field $field
     * @param \Closure(int): (array{mime: string}|null) $media
     * @param \Closure(int): (string|null) $entries
     */
    private static function check(array $field, string $value, \Closure $media, \Closure $entries): ?string
    {
        switch ($field['kind']) {
            case 'number':
                return is_numeric($value) && abs((float) $value) < 1e15 ? $value : null;
            case 'choice':
                return in_array($value, $field['options'], true) ? $value : null;
            case 'date':
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

                return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
            case 'link':
                return strlen($value) <= 2000 ? Html::url($value) : null;
            case 'image':
            case 'file':
                $item = ctype_digit($value) ? $media((int) $value) : null;
                $image = str_starts_with($item['mime'] ?? '', 'image/');

                return $item !== null && ($field['kind'] === 'file' || $image) ? $value : null;
            case 'entry':
                return ctype_digit($value) && $entries((int) $value) === $field['options'][0] ? $value : null;
            case 'bool':
                return $value;
            default:
                return mb_strlen($value) <= 1000 && mb_check_encoding($value, 'UTF-8') ? $value : null;
        }
    }
}
