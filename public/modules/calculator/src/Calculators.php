<?php

declare(strict_types=1);

namespace Dotify\Lumos\Calculator;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Price calculators: fields a visitor fills in and a formula that turns them into a total.
 *
 * A field is one of
 *   checkboxes  choices, each a label, a value and an optional hint; worth the sum of those ticked
 *   choice      choices as above, one picked, the first at first; worth the one picked
 *   number      worth the number written, 0 at first
 *   note        text between the fields, its addresses and links clickable; worth nothing
 *
 * @phpstan-type Choice array{label: string, value: float, hint: string}
 * @phpstan-type Field array{kind: string, name: string, label: string, choices: list<Choice>}
 * @phpstan-type Format array{currency: string, after: bool, decimals: int, point: string, thousands: string}
 * @phpstan-type Definition array{fields: list<Field>, formula: string, total: string, format: Format}
 * @phpstan-type Calculator array{id: int, name: string, definition: Definition}
 */
final class Calculators
{
    public const KINDS = ['checkboxes', 'choice', 'number', 'note'];

    public const POINTS = [',', '.'];

    public const THOUSANDS = ['', ' ', '.', ','];

    private const MAX_FIELDS = 30;

    private const MAX_CHOICES = 50;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id: int, name: string}> */
    public function all(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $this->db->all('SELECT id, name FROM calculators ORDER BY name'),
        );
    }

    /** @return Calculator|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT id, name, definition FROM calculators WHERE id = ?', [$id]);
        $definition = $row === null ? null : json_decode((string) $row['definition'], true);
        if ($row === null || !is_array($definition)) {
            return null;
        }

        /** @var Definition $definition stored by save(), after clean() */
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'definition' => $definition];
    }

    public function create(string $name): int
    {
        $name = self::name($name);

        return $this->db->insert('calculators', [
            'name' => $name,
            'definition' => json_encode(self::blank(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** @param Definition $definition cleaned */
    public function save(int $id, string $name, array $definition): void
    {
        $this->db->update('calculators', [
            'name' => self::name($name),
            'definition' => json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->delete('calculators', ['id' => $id]);
    }

    /** @return Definition */
    public static function blank(): array
    {
        return [
            'fields' => [],
            'formula' => '',
            'total' => '',
            'format' => ['currency' => '', 'after' => true, 'decimals' => 2, 'point' => ',', 'thousands' => ''],
        ];
    }

    /**
     * The definition the edit form sent, checked. A row of fields left empty is dropped.
     *
     * @param array<mixed> $input fields: list of label, kind, name, choices; formula, total, currency, after,
     *                            decimals, point, thousands
     * @return Definition
     * @throws ValidationException
     */
    public static function clean(array $input): array
    {
        $errors = [];
        $fields = [];
        foreach (array_values(is_array($input['fields'] ?? null) ? $input['fields'] : []) as $index => $row) {
            $row = is_array($row) ? $row : [];
            $label = trim(self::string($row['label'] ?? ''));
            $choices = trim(self::string($row['choices'] ?? ''));
            $name = trim(self::string($row['name'] ?? ''));
            if ($label === '' && $choices === '' && $name === '') {
                continue;
            }
            $kind = in_array($row['kind'] ?? null, self::KINDS, true) ? (string) $row['kind'] : 'checkboxes';
            $field = ['kind' => $kind, 'name' => '', 'label' => mb_substr($label, 0, $kind === 'note' ? 500 : 120), 'choices' => []];
            if ($label === '') {
                $errors['fields.' . $index] = 'Give the field a label.';
            }
            if ($kind !== 'note') {
                if (preg_match(Formula::NAME, $name) !== 1) {
                    $errors['fields.' . $index] = 'Name it for the formula: small letters, digits and _.';
                } elseif (in_array($name, array_column($fields, 'name'), true)) {
                    $errors['fields.' . $index] = 'Two fields have this name.';
                }
                $field['name'] = $name;
            }
            if ($kind === 'checkboxes' || $kind === 'choice') {
                $field['choices'] = self::choices($choices);
                if ($field['choices'] === null) {
                    $errors['fields.' . $index] = 'Write each choice as: label = value.';
                    $field['choices'] = [];
                }
            }
            $fields[] = $field;
        }
        if (count($fields) > self::MAX_FIELDS) {
            $errors['fields'] = 'A calculator has at most 30 fields.';
        }
        $formula = mb_substr(trim(self::string($input['formula'] ?? '')), 0, 500);
        $problem = Formula::problem($formula, array_values(array_filter(array_column($fields, 'name'))));
        if ($problem !== null) {
            $errors['formula'] = $problem;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $decimals = filter_var($input['decimals'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4]]);
        $point = in_array($input['point'] ?? null, self::POINTS, true) ? (string) $input['point'] : ',';
        $thousands = in_array($input['thousands'] ?? null, self::THOUSANDS, true) ? (string) $input['thousands'] : '';

        /** @var list<Field> $fields */
        return [
            'fields' => $fields,
            'formula' => $formula,
            'total' => mb_substr(trim(self::string($input['total'] ?? '')), 0, 120),
            'format' => [
                'currency' => mb_substr(trim(self::string($input['currency'] ?? '')), 0, 10),
                'after' => ($input['after'] ?? '') === '1',
                'decimals' => is_int($decimals) ? $decimals : 2,
                'point' => $point,
                'thousands' => $thousands === $point ? '' : $thousands,
            ],
        ];
    }

    /**
     * A calculator of Stylemix's Cost Calculator, from the post meta its WordPress plugin keeps: checkboxes and toggles
     * as checkboxes, radio buttons and drop-downs as choices, quantities and ranges as numbers, HTML and text as notes,
     * and its first total's formula, whose field aliases are names here already. What cannot come is named in the
     * list beside it. Its currency is in the plugin's settings, not the calculator's: it is left for the admin to set.
     *
     * @param array<string, mixed> $meta stm-fields and stm-formula
     * @return array{Definition, list<string>}
     */
    public static function fromStylemix(array $meta): array
    {
        $definition = self::blank();
        $left = [];
        $flat = static function (mixed $nodes) use (&$flat): array {
            $found = [];
            foreach (is_array($nodes) ? $nodes : [] as $node) {
                if (is_array($node)) {
                    $inner = [...$flat($node['groupElements'] ?? []), ...$flat($node['fields'] ?? [])];
                    $found = [...$found, ...($inner === [] ? [$node] : $inner)];
                }
            }

            return $found;
        };
        $text = static fn (mixed $value): string
            => trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')));
        foreach ($flat($meta['stm-fields'] ?? []) as $node) {
            $type = strtolower(is_string($node['type'] ?? null) ? $node['type'] : '');
            $kind = match (true) {
                in_array($type, ['checkbox', 'toggle', 'checkbox with image'], true) => 'checkboxes',
                in_array($type, ['radio button', 'radio', 'drop down', 'dropdown', 'drop down with image'], true) => 'choice',
                in_array($type, ['quantity', 'range button', 'range', 'multi range'], true) => 'number',
                in_array($type, ['html', 'text'], true) => 'note',
                default => null,
            };
            $label = $text($kind === 'note' ? ($node['htmlContent'] ?? $node['label'] ?? '') : ($node['label'] ?? ''));
            if ($kind === null) {
                if (!in_array($type, ['total', 'line', 'page-break', 'section'], true)) {
                    $left[] = $label === '' ? $type : $label;
                }
                continue;
            }
            $name = is_string($node['alias'] ?? null) && preg_match(Formula::NAME, $node['alias']) === 1 ? $node['alias'] : '';
            if ($label === '' || ($kind !== 'note' && $name === '')) {
                $left[] = $label === '' ? $type : $label;
                continue;
            }
            $choices = [];
            foreach (is_array($node['options'] ?? null) ? $node['options'] : [] as $option) {
                if (is_array($option) && $text($option['optionText'] ?? '') !== '') {
                    $choices[] = [
                        'label' => mb_substr($text($option['optionText']), 0, 120),
                        'value' => is_numeric($option['optionValue'] ?? null) ? (float) $option['optionValue'] : 0.0,
                        'hint' => mb_substr($text($option['optionHint'] ?? ''), 0, 300),
                    ];
                }
            }
            $definition['fields'][] = [
                'kind' => $kind,
                'name' => $kind === 'note' ? '' : $name,
                'label' => mb_substr($label, 0, $kind === 'note' ? 500 : 120),
                'choices' => in_array($kind, ['checkboxes', 'choice'], true) ? array_slice($choices, 0, self::MAX_CHOICES) : [],
            ];
        }
        $definition['fields'] = array_slice($definition['fields'], 0, self::MAX_FIELDS);
        $totals = array_values(array_filter(is_array($meta['stm-formula'] ?? null) ? $meta['stm-formula'] : [], 'is_array'));
        $formula = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($totals[0]['formula'] ?? ''))), 0, 500);
        $names = array_values(array_filter(array_column($definition['fields'], 'name')));
        if (Formula::problem($formula, $names) === null) {
            $definition['formula'] = $formula;
            $definition['total'] = mb_substr($text($totals[0]['label'] ?? ''), 0, 120);
        } else {
            $left[] = $text($totals[0]['label'] ?? '') ?: 'Total';
        }
        if (count($totals) > 1) {
            $left = [...$left, ...array_map(static fn (array $total): string => $text($total['label'] ?? ''), array_slice($totals, 1))];
        }

        /** @var Definition $definition */
        return [$definition, array_values(array_filter($left))];
    }

    /**
     * The total before the visitor changes anything: every box unticked, every choice at its first.
     *
     * @param Definition $definition
     */
    public static function start(array $definition): float
    {
        $values = [];
        foreach ($definition['fields'] as $field) {
            if ($field['kind'] !== 'note') {
                $values[$field['name']] = $field['kind'] === 'choice' ? (float) ($field['choices'][0]['value'] ?? 0) : 0.0;
            }
        }
        try {
            return Formula::evaluate($definition['formula'], $values);
        } catch (\InvalidArgumentException) {
            return 0.0;
        }
    }

    /**
     * A total as the format writes it, as 1 234,00 zł.
     *
     * @param Format $format
     */
    public static function money(float $value, array $format): string
    {
        $number = number_format($value, $format['decimals'], $format['point'], $format['thousands']);
        if ($format['currency'] === '') {
            return $number;
        }

        return $format['after'] ? $number . ' ' . $format['currency'] : $format['currency'] . ' ' . $number;
    }

    /**
     * The choices of a field, one a line as "label = value" or "label = value | hint"; null when one is not.
     *
     * @return list<Choice>|null
     */
    private static function choices(string $text): ?array
    {
        $choices = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$choice, $hint] = array_pad(explode('|', $line, 2), 2, '');
            $at = strrpos($choice, '=');
            $value = $at === false ? '' : str_replace([' ', ','], ['', '.'], trim(substr($choice, $at + 1)));
            $label = $at === false ? '' : trim(substr($choice, 0, $at));
            if ($label === '' || !is_numeric($value)) {
                return null;
            }
            $choices[] = ['label' => mb_substr($label, 0, 120), 'value' => (float) $value, 'hint' => mb_substr(trim($hint), 0, 300)];
        }

        return $choices === [] || count($choices) > self::MAX_CHOICES ? null : $choices;
    }

    private static function name(string $name): string
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            throw new ValidationException(['name' => 'Give the calculator a name.']);
        }

        return $name;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
