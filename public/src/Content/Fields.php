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
 * for no; and an image's or a file's media id.
 *
 * @phpstan-import-type Item from Media
 * @phpstan-type Field array{key: string, label: string, kind: string, options: list<string>, required: bool}
 */
final class Fields
{
    public const KINDS = ['text', 'number', 'choice', 'date', 'link', 'bool', 'image', 'file'];

    public const MAX = 30;

    /**
     * The fields of the types form, its rows in order; a row without a label is left out. A field keeps its key,
     * and so its values, when its label changes.
     *
     * @param list<array{key?: string, label?: string, kind?: string, options?: string, required?: bool}> $rows
     * @return list<Field>
     * @throws ValidationException
     */
    public static function define(array $rows): array
    {
        $fields = [];
        foreach ($rows as $row) {
            $label = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['label'] ?? '')));
            if ($label === '') {
                continue;
            }
            $kind = (string) ($row['kind'] ?? '');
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
                'options' => $kind === 'choice'
                    ? array_map(static fn (string $option): string => mb_substr($option, 0, 100), $options)
                    : [],
                'required' => ($row['required'] ?? false) === true,
            ];
        }

        return array_values($fields);
    }

    /**
     * An entry's values from its form, each checked against its field; errors are keyed field_<key>.
     *
     * @param list<Field>             $fields
     * @param array<mixed>            $input  field key => what was sent
     * @param \Closure(int): (array{mime: string}|null) $media finds a file of the library
     * @return array<string, string> only the fields that have a value
     * @throws ValidationException
     */
    public static function values(array $fields, array $input, \Closure $media): array
    {
        $values = [];
        $errors = [];
        foreach ($fields as $field) {
            $sent = $input[$field['key']] ?? '';
            $value = is_scalar($sent) ? trim((string) $sent) : '';
            if ($field['kind'] === 'bool') {
                $value = $value === '1' ? '1' : '';
            }
            if ($value === '') {
                if ($field['required']) {
                    $errors['field_' . $field['key']] = 'Fill in this field.';
                }
                continue;
            }
            $kept = self::check($field, $value, $media);
            if ($kept === null) {
                $errors['field_' . $field['key']] = match ($field['kind']) {
                    'number' => 'Enter a number.',
                    'choice' => 'Choose one of the choices.',
                    'date' => 'Enter a valid date.',
                    'link' => 'A link must be a web address, an email link or a path on this site.',
                    'image' => 'Choose an image from the media library.',
                    'file' => 'Choose a file from the media library.',
                    default => 'Enter at most 1000 characters.',
                };
                continue;
            }
            $values[$field['key']] = $kept;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $values;
    }

    /**
     * The filled fields as a template shows them: the label, the kind, the value as stored, and for an image or a
     * file its address and, for an image, its size.
     *
     * @param list<Field>           $fields
     * @param array<string, string> $values
     * @param \Closure(int): (Item|null) $media finds a file of the library
     * @return list<array{key: string, label: string, kind: string, value: string, src: string, width: int|null, height: int|null}>
     */
    public static function shown(array $fields, array $values, \Closure $media): array
    {
        $shown = [];
        foreach ($fields as $field) {
            $value = $values[$field['key']] ?? '';
            if ($value === '') {
                continue;
            }
            $item = in_array($field['kind'], ['image', 'file'], true) ? $media((int) $value) : null;
            if (in_array($field['kind'], ['image', 'file'], true) && $item === null) {
                continue;
            }
            $shown[] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'kind' => $field['kind'],
                'value' => $item === null ? $value : $item['filename'],
                'src' => $item === null ? '' : Media::urlPath($item),
                'width' => $item['width'] ?? null,
                'height' => $item['height'] ?? null,
            ];
        }

        return $shown;
    }

    /**
     * @param Field $field
     * @param \Closure(int): (array{mime: string}|null) $media
     */
    private static function check(array $field, string $value, \Closure $media): ?string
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
            case 'bool':
                return $value;
            default:
                return mb_strlen($value) <= 1000 && mb_check_encoding($value, 'UTF-8') ? $value : null;
        }
    }
}
