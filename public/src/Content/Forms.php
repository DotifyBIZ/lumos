<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Forms, each kept in the form block that shows it, as Elementor keeps its own; and what visitors send through
 * them (form_submissions), which the admin reads. A form block's content:
 *
 *   name     what the admin's list calls the form
 *   fields   at most 30, each an id (letters, digits, _ and -, unique in the form), a type of TYPES, a label, a
 *            placeholder, whether it is required, options (select, radio and checkbox: at most 50) and a width,
 *            100, 50 or 33 percent of the row
 *   button   the send button's label
 *   success  what the visitor reads once it is sent
 *   email    where the message about it goes: addresses, separated by commas; empty: the site's contact address
 *   subject  that message's subject
 *   labels   whether the labels show, or only the placeholders
 *   mark     whether a shown label marks its field as required with *
 *   redirect an address the visitor goes to once it is sent, instead of reading success
 *
 * @phpstan-type Field array{id: string, type: string, label: string, placeholder: string, required: bool,
 *                           options: list<string>, width: int, rows?: int}
 * @phpstan-type Form array{name: string, fields: list<Field>, button: string, success: string, email: string,
 *                          subject: string, labels: bool, mark: bool, redirect: string}
 * @phpstan-type Submission array{id: int, content_id: int|null, form: string, page: string, data: list<array{label: string,
 *                                value: string}>, created_at: string}
 */
final class Forms
{
    public const TYPES = ['text', 'email', 'tel', 'url', 'number', 'date', 'textarea', 'select', 'radio', 'checkbox', 'acceptance'];

    public const WIDTHS = [100, 50, 33];

    public const PER_PAGE = 50;

    /** The longest answer kept: a message, not a document. */
    private const MAX_ANSWER = 5000;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A form block's content as it is kept: anything else is dropped or refused.
     *
     * @param array<mixed> $content
     * @return Form
     */
    public static function clean(array $content): array
    {
        $fields = is_array($content['fields'] ?? null) && array_is_list($content['fields']) ? $content['fields'] : [];
        if (count($fields) > 30) {
            throw new ValidationException(['body' => 'A form has at most 30 fields.']);
        }
        $kept = [];
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                throw Layout::unreadable();
            }
            $id = substr((string) preg_replace('/[^a-z0-9_-]/', '', strtolower(self::text($field['id'] ?? ''))), 0, 40);
            $id = $id === '' || isset($kept[$id]) ? 'field-' . ($index + 1) : $id;
            $type = in_array($field['type'] ?? null, self::TYPES, true) ? $field['type'] : 'text';
            $options = array_slice(array_values(array_filter(array_map(
                static fn (mixed $option): string => mb_substr(self::text($option), 0, 200),
                is_array($field['options'] ?? null) ? $field['options'] : [],
            ), static fn (string $option): bool => $option !== '')), 0, 50);
            $kept[$id] = [
                'id' => $id,
                'type' => $type,
                'label' => mb_substr(self::text($field['label'] ?? ''), 0, 300),
                'placeholder' => mb_substr(self::text($field['placeholder'] ?? ''), 0, 200),
                'required' => ($field['required'] ?? false) === true,
                'options' => in_array($type, ['select', 'radio', 'checkbox'], true) ? $options : [],
                'width' => in_array($field['width'] ?? null, self::WIDTHS, true) ? $field['width'] : 100,
            ] + ($type === 'textarea' ? ['rows' => is_int($field['rows'] ?? null) ? max(2, min(20, $field['rows'])) : 5] : []);
        }
        $emails = array_filter(array_map('trim', explode(',', self::text($content['email'] ?? ''))));
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new ValidationException(['body' => 'Enter the addresses a form\'s messages go to, separated by commas.']);
            }
        }
        $redirect = self::text($content['redirect'] ?? '');
        $redirect = $redirect === '' ? '' : Html::url($redirect);
        if ($redirect === null) {
            throw new ValidationException(['body' => 'A link must be a web address, an email link or a path on this site.']);
        }

        return [
            'name' => mb_substr(self::text($content['name'] ?? ''), 0, 190),
            'fields' => array_values($kept),
            'button' => mb_substr(self::text($content['button'] ?? ''), 0, 100),
            'success' => mb_substr(self::text($content['success'] ?? ''), 0, 500),
            'email' => implode(', ', array_slice($emails, 0, 5)),
            'subject' => mb_substr(self::text($content['subject'] ?? ''), 0, 200),
            'labels' => ($content['labels'] ?? true) !== false,
            'mark' => ($content['mark'] ?? true) !== false,
            'redirect' => $redirect,
        ];
    }

    /**
     * The form block of this id in a layout, wherever it is nested.
     *
     * @return Form|null
     */
    public static function in(mixed $layout, string $id): ?array
    {
        if (!is_array($layout)) {
            return null;
        }
        if (($layout['type'] ?? null) === 'form' && ($layout['id'] ?? null) === $id && is_array($layout['content'] ?? null)) {
            return self::clean($layout['content']);
        }
        foreach ($layout as $value) {
            $found = is_array($value) ? self::in($value, $id) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What a visitor sent, field by field as the form has them, checked as the form asks.
     *
     * @param Form                 $form
     * @param array<string, mixed> $input
     * @return list<array{label: string, value: string, type: string}>
     * @throws ValidationException naming the first field that is not right
     */
    public static function answers(array $form, array $input): array
    {
        $answers = [];
        foreach ($form['fields'] as $field) {
            $given = $input[$field['id']] ?? null;
            $values = array_values(array_filter(
                array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', is_array($given) ? $given : [$given]),
                static fn (string $value): bool => $value !== '',
            ));
            $value = $field['type'] === 'textarea'
                ? trim(str_replace("\r\n", "\n", is_string($given) ? $given : ''))
                : implode(', ', array_map(static fn (string $value): string => self::text($value), $values));
            $wrong = match (true) {
                $value === '' => $field['required'],
                mb_strlen($value) > self::MAX_ANSWER => true,
                $field['type'] === 'email' => filter_var($value, FILTER_VALIDATE_EMAIL) === false,
                $field['type'] === 'url' => preg_match('#^https?://[^\s/]+#i', $value) !== 1,
                $field['type'] === 'number' => !is_numeric($value),
                $field['type'] === 'date' => \DateTimeImmutable::createFromFormat('!Y-m-d', $value) === false,
                $field['type'] === 'tel' => preg_match('/^[0-9 +()\/.-]{3,40}$/', $value) !== 1,
                in_array($field['type'], ['select', 'radio'], true) => count($values) > 1 || !in_array($value, $field['options'], true),
                $field['type'] === 'checkbox' => array_diff($values, $field['options']) !== [],
                default => false,
            };
            if ($wrong) {
                throw new ValidationException([$field['id'] => 'Check this field.']);
            }
            if ($field['type'] === 'acceptance') {
                $value = $value === '' ? '' : '✓';
            }
            $answers[] = ['label' => $field['label'] !== '' ? $field['label'] : $field['id'], 'value' => $value, 'type' => $field['type']];
        }

        return $answers;
    }

    /**
     * @param list<array{label: string, value: string, type: string}> $answers
     */
    public function store(?int $contentId, string $block, string $form, string $page, array $answers): int
    {
        return $this->db->insert('form_submissions', [
            'content_id' => $contentId,
            'block' => $block,
            'form' => mb_substr($form, 0, 190),
            'page' => mb_substr($page, 0, 300),
            'data' => json_encode(
                array_map(static fn (array $answer): array => ['label' => $answer['label'], 'value' => $answer['value']], $answers),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
            'created_at' => Database::now(),
        ]);
    }

    /**
     * A submission from the site this one replaces, with the date it was sent; $id, when an import brought it in
     * before, is updated instead of added again.
     *
     * @param list<array{label: string, value: string}> $answers
     */
    public function import(?int $id, ?int $contentId, string $block, string $form, string $page, array $answers, string $createdAt): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt);
        $row = [
            'content_id' => $contentId,
            'block' => substr($block, 0, 64),
            'form' => mb_substr($form, 0, 190),
            'page' => mb_substr($page, 0, 300),
            'data' => json_encode(
                array_map(static fn (array $answer): array => [
                    'label' => mb_substr($answer['label'], 0, 300),
                    'value' => mb_substr($answer['value'], 0, self::MAX_ANSWER),
                ], $answers),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
            'created_at' => $date === false ? Database::now() : $date->format('Y-m-d H:i:s'),
        ];
        if ($id !== null) {
            $this->db->update('form_submissions', $row, ['id' => $id]);

            return $id;
        }

        return $this->db->insert('form_submissions', $row);
    }

    /**
     * Newest first, a page at a time.
     *
     * @return array{items: list<Submission>, more: bool}
     */
    public function listing(int $page): array
    {
        $rows = $this->db->all(
            'SELECT id, content_id, form, page, data, created_at FROM form_submissions ORDER BY id DESC
             LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . ((max(1, $page) - 1) * self::PER_PAGE),
        );

        return [
            'items' => array_map(static function (array $row): array {
                $data = json_decode((string) $row['data'], true);

                return [
                    'id' => (int) $row['id'],
                    'content_id' => $row['content_id'] === null ? null : (int) $row['content_id'],
                    'form' => (string) $row['form'],
                    'page' => (string) $row['page'],
                    'data' => array_values(array_map(static fn (mixed $answer): array => [
                        'label' => is_array($answer) && is_string($answer['label'] ?? null) ? $answer['label'] : '',
                        'value' => is_array($answer) && is_string($answer['value'] ?? null) ? $answer['value'] : '',
                    ], is_array($data) ? $data : [])),
                    'created_at' => (string) $row['created_at'],
                ];
            }, array_slice($rows, 0, self::PER_PAGE)),
            'more' => count($rows) > self::PER_PAGE,
        ];
    }

    public function delete(int $id): void
    {
        $this->db->delete('form_submissions', ['id' => $id]);
    }

    /** One line of plain text. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }
}
