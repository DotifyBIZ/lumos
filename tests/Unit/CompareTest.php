<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Compare;
use PHPUnit\Framework\TestCase;

/** What changed between two versions of a page, as its history shows it. */
final class CompareTest extends TestCase
{
    public function testTextIsComparedWordByWord(): void
    {
        self::assertSame([
            'old' => [['same', 'Poznaj nasz '], ['gone', 'stary '], ['same', 'zespół.']],
            'new' => [['same', 'Poznaj nasz '], ['new', 'nowy, młody '], ['same', 'zespół.']],
        ], Compare::words('Poznaj nasz stary zespół.', 'Poznaj nasz nowy, młody zespół.'));
        self::assertSame(['old' => [], 'new' => [['new', 'Nowy']]], Compare::words('', 'Nowy'));
        $long = str_repeat('słowo ', 600);
        $whole = ['old' => [['gone', $long]], 'new' => [['new', $long . 'x']]];
        self::assertSame($whole, Compare::words($long, $long . 'x'), 'Too long: replaced whole.');
    }

    public function testWidgetsAddedRemovedAndChangedAreFound(): void
    {
        $layout = static fn (array $widgets): array => ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => $widgets],
        ]]]];
        $old = $layout([
            ['id' => 'h', 'type' => 'heading', 'content' => ['title' => 'O nas', 'tag' => 'h2']],
            ['id' => 't', 'type' => 'text', 'content' => ['html' => '<p>Jesteśmy&nbsp;<strong>tu</strong>.</p>']],
            ['id' => 'b', 'type' => 'button', 'content' => ['text' => 'Napisz', 'url' => '/kontakt']],
            ['id' => 'x', 'type' => 'spacer', 'content' => []],
        ]);
        $new = $layout([
            [
                'id' => 'h', 'type' => 'heading', 'content' => ['title' => 'O nas', 'tag' => 'h2'],
                'style' => ['desktop' => ['title.color' => '#000']],
            ],
            ['id' => 't', 'type' => 'text', 'content' => ['html' => '<p>Jesteśmy tu od lat.</p>']],
            ['id' => 'x', 'type' => 'spacer', 'content' => []],
            ['id' => 'i', 'type' => 'image', 'content' => ['media' => 5, 'alt' => 'Biuro']],
        ]);

        $changes = Compare::layouts($old, $new);
        self::assertSame(
            [['h', 'changed', true], ['t', 'changed', false], ['i', 'added', false], ['b', 'removed', false]],
            array_map(static fn (array $change): array => [$change['id'], $change['change'], $change['styled']], $changes),
            'Only what differs: a style, a text, a new image, a button gone; the spacer is the same.',
        );
        self::assertSame([], $changes[0]['texts']);
        self::assertSame(
            ['old' => [['same', 'Jesteśmy '], ['gone', 'tu.']], 'new' => [['same', 'Jesteśmy '], ['new', 'tu od lat.']]],
            $changes[1]['texts'][0],
            'HTML read as its words.',
        );
        self::assertSame([['new', '5']], $changes[2]['texts'][0]['new']);
        self::assertSame([['gone', 'Napisz']], $changes[3]['texts'][0]['old']);
    }
}
