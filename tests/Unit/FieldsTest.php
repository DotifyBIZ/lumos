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
            ['key' => 'miejsce_spotkania', 'label' => 'Miejsce spotkania', 'kind' => 'text', 'options' => [], 'required' => false],
            ['key' => 'cena', 'label' => 'Cena biletu', 'kind' => 'number', 'options' => [], 'required' => true],
            ['key' => 'rodzaj', 'label' => 'Rodzaj', 'kind' => 'choice', 'options' => ['Zlot', 'Warsztat'], 'required' => false],
            ['key' => 'field_2026', 'label' => '2026', 'kind' => 'date', 'options' => [], 'required' => false],
            ['key' => 'rodzaj_2', 'label' => 'Rodzaj', 'kind' => 'bool', 'options' => [], 'required' => false],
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

        self::assertSame(
            ['opis' => 'W lesie', 'cena' => '12.50', 'rodzaj' => 'Zlot', 'dzien' => '2026-06-21', 'strona' => 'https://example.com/zlot',
                'darmowe' => '1', 'plakat' => '7', 'regulamin' => '8'],
            Fields::values($fields, [
                'opis' => ' W lesie ', 'cena' => '12.50', 'rodzaj' => 'Zlot', 'dzien' => '2026-06-21',
                'strona' => 'https://example.com/zlot',
                'darmowe' => '1', 'plakat' => '7', 'regulamin' => '8', 'inne' => 'nie',
            ], $media),
            'Only its own fields.',
        );
        $some = Fields::values($fields, ['cena' => '0', 'darmowe' => 'tak', 'opis' => ['x']], $media);
        self::assertSame(['cena' => '0'], $some, 'Empty ones are left out.');

        try {
            Fields::values($fields, [
                'cena' => '', 'rodzaj' => 'Koncert', 'dzien' => '2026-02-30', 'strona' => 'javascript:alert(1)',
                'plakat' => '8', 'regulamin' => '9',
                'opis' => str_repeat('x', 1001),
            ], $media);
            self::fail('Accepted.');
        } catch (ValidationException $exception) {
            self::assertSame(
                ['field_opis', 'field_cena', 'field_rodzaj', 'field_dzien', 'field_strona', 'field_plakat', 'field_regulamin'],
                array_keys($exception->errors),
                'A required field, an unknown choice, no such day, an unsafe link, a file for an image, a missing file, too much text.',
            );
        }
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

        self::assertSame([
            ['key' => 'opis', 'label' => 'Opis', 'kind' => 'text', 'value' => 'W lesie', 'src' => '', 'width' => null, 'height' => null],
            ['key' => 'plakat', 'label' => 'Plakat', 'kind' => 'image', 'value' => 'plakat.jpg', 'src' => '/uploads/2026/06/plakat.jpg',
                'width' => 800, 'height' => 600],
        ], Fields::shown($fields, ['opis' => 'W lesie', 'plakat' => '7', 'regulamin' => '9'], $media), 'A deleted file is not shown.');
    }
}
