<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;

/** A content type's own fields: how they are defined, and the values an entry may hold. */
final class FieldsTest extends TestCase
{
    public function testFieldsAreDefinedFromTheFormsRows(): void
    {
        $fields = Fields::define([
            ['label' => ' Miejsce  spotkania ', 'kind' => 'text'],
            ['label' => '', 'kind' => 'number'],
            ['key' => 'cena', 'label' => 'Cena biletu', 'kind' => 'number', 'required' => true],
            ['label' => 'Rodzaj', 'kind' => 'choice', 'options' => 'Zlot, Warsztat, ,Zlot'],
            ['label' => '2026', 'kind' => 'date'],
            ['label' => 'Rodzaj', 'kind' => 'bool'],
        ]);
        self::assertSame([
            ['key' => 'miejsce_spotkania', 'label' => 'Miejsce spotkania', 'kind' => 'text', 'options' => [], 'required' => false,
                'parent' => ''],
            ['key' => 'cena', 'label' => 'Cena biletu', 'kind' => 'number', 'options' => [], 'required' => true, 'parent' => ''],
            ['key' => 'rodzaj', 'label' => 'Rodzaj', 'kind' => 'choice', 'options' => ['Zlot', 'Warsztat'], 'required' => false,
                'parent' => ''],
            ['key' => 'field_2026', 'label' => '2026', 'kind' => 'date', 'options' => [], 'required' => false, 'parent' => ''],
            ['key' => 'rodzaj_2', 'label' => 'Rodzaj', 'kind' => 'bool', 'options' => [], 'required' => false, 'parent' => ''],
        ], $fields, 'A label left empty is no field; a renamed one keeps its key; keys are unique and start with a letter.');

        $bad = [
            ['label' => 'X', 'kind' => 'colour'], ['label' => 'X', 'kind' => 'choice', 'options' => ' , '],
            ['label' => str_repeat('x', 61), 'kind' => 'text'],
        ];
        foreach ($bad as $row) {
            try {
                Fields::define([$row]);
                self::fail('Accepted: ' . json_encode($row));
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('fields', $exception->errors);
            }
        }
    }

    public function testAnEntrysValuesAreCheckedAgainstTheirFields(): void
    {
        $fields = Fields::define([
            ['label' => 'Opis', 'kind' => 'text'], ['label' => 'Cena', 'kind' => 'number', 'required' => true],
            ['label' => 'Rodzaj', 'kind' => 'choice', 'options' => 'Zlot, Warsztat'], ['label' => 'Dzień', 'kind' => 'date'],
            ['label' => 'Strona', 'kind' => 'link'], ['label' => 'Darmowe', 'kind' => 'bool'],
            ['label' => 'Plakat', 'kind' => 'image'], ['label' => 'Regulamin', 'kind' => 'file'],
        ]);
        $media = static fn (int $id): ?array => [7 => ['mime' => 'image/jpeg'], 8 => ['mime' => 'application/pdf']][$id] ?? null;
        $entries = static fn (int $id): ?string => null;

        self::assertSame(
            ['opis' => 'W lesie', 'cena' => '12.50', 'rodzaj' => 'Zlot', 'dzien' => '2026-06-21', 'strona' => 'https://example.com/zlot',
                'darmowe' => '1', 'plakat' => '7', 'regulamin' => '8'],
            Fields::values($fields, [
                'opis' => ' W lesie ', 'cena' => '12.50', 'rodzaj' => 'Zlot', 'dzien' => '2026-06-21',
                'strona' => 'https://example.com/zlot',
                'darmowe' => '1', 'plakat' => '7', 'regulamin' => '8', 'inne' => 'nie',
            ], $media, $entries),
            'Only its own fields.',
        );
        $some = Fields::values($fields, ['cena' => '0', 'darmowe' => 'tak', 'opis' => ['x']], $media, $entries);
        self::assertSame(['cena' => '0'], $some, 'Empty ones are left out.');

        try {
            Fields::values($fields, [
                'cena' => '', 'rodzaj' => 'Koncert', 'dzien' => '2026-02-30', 'strona' => 'javascript:alert(1)',
                'plakat' => '8', 'regulamin' => '9',
                'opis' => str_repeat('x', 1001),
            ], $media, $entries);
            self::fail('Accepted.');
        } catch (ValidationException $exception) {
            self::assertSame(
                ['field_opis', 'field_cena', 'field_rodzaj', 'field_dzien', 'field_strona', 'field_plakat', 'field_regulamin'],
                array_keys($exception->errors),
                'A required field, an unknown choice, no such day, an unsafe link, a file for an image, a missing file, too much text.',
            );
        }
    }

    public function testARepeaterOfGroupsWithARelationKeepsItsRowsInOrder(): void
    {
        $fields = Fields::define([
            ['label' => 'Prelegenci', 'kind' => 'repeater'],
            ['label' => 'Imię', 'kind' => 'text', 'required' => true, 'inside' => true],
            ['label' => 'Wykład', 'kind' => 'entry:post', 'inside' => true],
            ['label' => 'Miejsce', 'kind' => 'group', 'required' => true],
            ['label' => 'Miasto', 'kind' => 'text', 'inside' => true],
            ['label' => 'Cena', 'kind' => 'number'],
            // Inside nothing: no group above it.
        ], ['page', 'post']);
        self::assertSame(
            [['prelegenci', 'repeater', [], false, ''], ['imie', 'text', [], true, 'prelegenci'],
                ['wyklad', 'entry', ['post'], false, 'prelegenci'],
                ['miejsce', 'group', [], false, ''], ['miasto', 'text', [], false, 'miejsce'], ['cena', 'number', [], false, '']],
            array_map(
                static fn (array $field): array => [$field['key'], $field['kind'], $field['options'], $field['required'], $field['parent']],
                $fields,
            ),
            'A group or a repeater is never required, and holds what is marked inside it, up to the next one.',
        );
        try {
            Fields::define([['label' => 'Wydarzenie', 'kind' => 'entry:wydarzenie']], ['page', 'post']);
            self::fail('An entry of no such type.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('fields', $exception->errors);
        }

        $media = static fn (int $id): ?array => null;
        $entries = static fn (int $id): ?string => [20 => 'post', 10 => 'page'][$id] ?? null;
        $values = Fields::values($fields, [
            'prelegenci.0.imie' => 'Anna', 'prelegenci.0.wyklad' => '20',
            // An empty row in between, left out; the next one counted again.
            'prelegenci.1.imie' => ' ', 'prelegenci.2.imie' => 'Jan',
            'miejsce.miasto' => 'Kraków', 'cena' => '10',
        ], $media, $entries);
        self::assertSame(
            ['prelegenci.0.imie' => 'Anna', 'prelegenci.0.wyklad' => '20', 'prelegenci.1.imie' => 'Jan', 'miejsce.miasto' => 'Kraków',
                'cena' => '10'],
            $values,
        );
        self::assertSame(
            ['prelegenci.0.imie', 'prelegenci.0.wyklad', 'prelegenci.1.imie', 'prelegenci.1.wyklad', 'prelegenci.2.imie',
                'prelegenci.2.wyklad',
                'miejsce.miasto', 'cena'],
            array_column(Fields::inputs($fields, $values), 'name'),
            'The form has the rows there are and one more.',
        );
        try {
            $sent = ['prelegenci.0.wyklad' => '10', 'prelegenci.3.imie' => 'Ewa', 'prelegenci.3.wyklad' => '99'];
            Fields::values($fields, $sent, $media, $entries);
            self::fail('Accepted.');
        } catch (ValidationException $exception) {
            self::assertSame(
                ['field_prelegenci.0.imie', 'field_prelegenci.0.wyklad', 'field_prelegenci.3.wyklad'],
                array_keys($exception->errors),
                'A filled row needs its required fields; an entry must be of the type, and exist; keyed as the form named them.',
            );
        }

        $linked = static fn (int $id): ?array => $id === 20 ? ['title' => 'O lesie', 'path' => '/o-lesie'] : null;
        $shown = Fields::shown($fields, $values + ['prelegenci.2.wyklad' => '21'], $media, $linked);
        self::assertSame(['prelegenci', 'miejsce', 'cena'], array_column($shown, 'key'));
        self::assertSame(
            [[['imie', 'Anna', ''], ['wyklad', 'O lesie', '/o-lesie']], [['imie', 'Jan', '']]],
            array_map(static fn (array $row): array => array_map(
                static fn (array $one): array => [$one['key'], $one['value'], $one['src']],
                $row,
            ), $shown[0]['rows']),
            'Each row, its entry by title and address; one not published is left out, and so is a row past those kept.',
        );
        self::assertSame([[['miasto', 'Kraków', '']]], array_map(static fn (array $row): array => array_map(
            static fn (array $one): array => [$one['key'], $one['value'], $one['src']],
            $row,
        ), $shown[1]['rows']), 'A group has one row.');
    }

    public function testATemplateGetsTheFilledFields(): void
    {
        $fields = Fields::define([
            ['label' => 'Opis', 'kind' => 'text'], ['label' => 'Cena', 'kind' => 'number'], ['label' => 'Plakat', 'kind' => 'image'],
            ['label' => 'Regulamin', 'kind' => 'file'],
        ]);
        $item = ['id' => 7, 'path' => '2026/06/plakat.jpg', 'filename' => 'plakat.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 800, 'height' => 600, 'alt' => '', 'uploaded_by' => null, 'created_at' => '2026-06-01 10:00:00'];
        $media = static fn (int $id): ?array => $id === 7 ? $item : null;

        $values = ['opis' => 'W lesie', 'plakat' => '7', 'regulamin' => '9'];
        $shown = Fields::shown($fields, $values, $media, static fn (int $id): ?array => null);
        self::assertSame([
            ['key' => 'opis', 'label' => 'Opis', 'kind' => 'text', 'value' => 'W lesie', 'src' => '', 'width' => null, 'height' => null,
                'rows' => []],
            ['key' => 'plakat', 'label' => 'Plakat', 'kind' => 'image', 'value' => 'plakat.jpg', 'src' => '/uploads/2026/06/plakat.jpg',
                'width' => 800, 'height' => 600, 'rows' => []],
        ], $shown, 'A deleted file is not shown.');
    }
}
