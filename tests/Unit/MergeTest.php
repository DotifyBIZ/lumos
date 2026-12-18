<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Merge;
use PHPUnit\Framework\TestCase;

final class MergeTest extends TestCase
{
    public function testAFieldTakesTheSideThatChangedIt(): void
    {
        $merged = Merge::fields(
            ['title' => 'O nas', 'slug' => 'o-nas', 'status' => 'draft'],
            ['title' => 'O firmie', 'slug' => 'o-nas', 'status' => 'published'],
            ['title' => 'O nas', 'slug' => 'kim-jestesmy', 'status' => 'published'],
        );
        self::assertSame(
            ['values' => ['title' => 'O firmie', 'slug' => 'kim-jestesmy', 'status' => 'published'], 'conflicts' => []],
            $merged,
        );

        $clash = Merge::fields(['title' => 'A'], ['title' => 'B'], ['title' => 'C']);
        self::assertSame(['values' => ['title' => 'C'], 'conflicts' => ['title']], $clash, 'Both changed it: theirs stays.');
    }

    public function testDifferentWidgetsAndFieldsMerge(): void
    {
        $base = self::page([self::heading('h1', 'Witaj'), self::button('b1', 'Kontakt', '/kontakt')]);
        $mine = self::page([self::heading('h1', 'Dzień dobry'), self::button('b1', 'Kontakt', '/kontakt')]);
        $theirs = self::page([self::heading('h1', 'Witaj'), self::button('b1', 'Napisz', '/kontakt')]);
        $theirs['sections'][0]['style'] = ['mobile' => ['padding' => '10px']];
        $mine['sections'][0]['style'] = ['desktop' => ['padding' => '40px']];

        $merged = Merge::layout($base, $mine, $theirs);
        self::assertSame([], $merged['conflicts']);
        self::assertSame(
            self::page([self::heading('h1', 'Dzień dobry'), self::button('b1', 'Napisz', '/kontakt')]),
            self::withoutStyle($merged['document']),
        );
        self::assertSame(
            ['mobile' => ['padding' => '10px'], 'desktop' => ['padding' => '40px']],
            $merged['document']['sections'][0]['style'],
        );
    }

    public function testTheSameFieldChangedTwiceIsAConflictThatKeepsTheirs(): void
    {
        $merged = Merge::layout(
            self::page([self::heading('h1', 'Witaj')]),
            self::page([self::heading('h1', 'Moje')]),
            self::page([self::heading('h1', 'Ich')]),
        );
        self::assertSame(['h1'], $merged['conflicts']);
        self::assertSame(self::page([self::heading('h1', 'Ich')]), $merged['document']);
    }

    public function testWidgetsAddedOnBothSidesAreAllKept(): void
    {
        $base = self::page([self::heading('h1', 'A')]);
        $mine = self::page([self::heading('m1', 'Mój'), self::heading('h1', 'A'), self::heading('m2', 'Mój drugi')]);
        $theirs = self::page([self::heading('h1', 'A'), self::heading('t1', 'Ich')]);

        $merged = Merge::layout($base, $mine, $theirs);
        self::assertSame([], $merged['conflicts']);
        self::assertSame(['m1', 'h1', 'm2', 't1'], self::ids($merged['document']), 'Theirs, with mine after what they follow.');
    }

    public function testARemovedWidgetGoesUnlessTheOtherSideChangedIt(): void
    {
        $base = self::page([self::heading('h1', 'A'), self::heading('h2', 'B')]);

        $gone = Merge::layout($base, self::page([self::heading('h2', 'B')]), $base);
        self::assertSame([[], ['h2']], [$gone['conflicts'], self::ids($gone['document'])]);

        $removed = self::page([self::heading('h2', 'B')]);
        $changed = self::page([self::heading('h1', 'Zmienione'), self::heading('h2', 'B')]);

        $kept = Merge::layout($base, $removed, $changed);
        self::assertSame([['h1'], ['h1', 'h2']], [$kept['conflicts'], self::ids($kept['document'])], 'Theirs changed it: it stays.');

        $gone = Merge::layout($base, $changed, $removed);
        self::assertSame([['h1'], ['h2']], [$gone['conflicts'], self::ids($gone['document'])], 'Theirs removed it: it goes.');
    }

    public function testAColumnRemovedWhileTheOtherSideFilledItComesBack(): void
    {
        $base = self::layout([self::section('s1', [self::column('c1', []), self::column('c2', [])])]);
        $mine = self::layout([self::section('s1', [self::column('c1', [])])]);
        $theirs = self::layout([self::section('s1', [self::column('c1', []), self::column('c2', [self::heading('t1', 'Ich')])])]);

        $merged = Merge::layout($base, $mine, $theirs);
        self::assertSame(['c2'], $merged['conflicts']);
        self::assertSame($theirs, $merged['document']);
    }

    public function testAMovedWidgetKeepsTheOtherSidesEdit(): void
    {
        $base = self::layout([self::section('s1', [self::column('c1', [self::heading('h1', 'A')]), self::column('c2', [])])]);
        $mine = self::layout([self::section('s1', [self::column('c1', []), self::column('c2', [self::heading('h1', 'A')])])]);
        $theirs = self::layout([self::section('s1', [self::column('c1', [self::heading('h1', 'Nowe')]), self::column('c2', [])])]);

        $merged = Merge::layout($base, $mine, $theirs);
        self::assertSame([], $merged['conflicts']);
        self::assertSame(
            self::layout([self::section('s1', [self::column('c1', []), self::column('c2', [self::heading('h1', 'Nowe')])])]),
            $merged['document'],
        );
    }

    public function testSectionsKeepTheOrderOfTheSideThatMovedThem(): void
    {
        $one = self::section('s1', [self::column('c1', [self::heading('h1', 'A')])]);
        $two = self::section('s2', [self::column('c2', [])]);
        $edited = self::section('s1', [self::column('c1', [self::heading('h1', 'Nowe')])]);

        $merged = Merge::layout(self::layout([$one, $two]), self::layout([$two, $one]), self::layout([$edited, $two]));
        self::assertSame(self::layout([$two, $edited]), $merged['document']);
    }

    public function testSectionsMovedIntoEachOtherGoWhereTheirsHasThem(): void
    {
        $base = self::layout([self::section('s1', [self::column('c1', [])]), self::section('s2', [self::column('c2', [])])]);
        $mine = self::layout([self::section('s1', [self::column('c1', [self::section('s2', [self::column('c2', [])])])])]);
        $theirs = self::layout([self::section('s2', [self::column('c2', [self::section('s1', [self::column('c1', [])])])])]);

        $merged = Merge::layout($base, $mine, $theirs);
        self::assertSame(['s2'], $merged['conflicts']);
        self::assertSame($theirs, $merged['document'], 'Nothing is lost in a loop.');
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private static function page(array $blocks): array
    {
        return self::layout([self::section('s1', [self::column('c1', $blocks)])]);
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @return array<string, mixed>
     */
    private static function layout(array $sections): array
    {
        return ['v' => 1, 'sections' => $sections];
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return array<string, mixed>
     */
    private static function section(string $id, array $columns): array
    {
        return ['id' => $id, 'type' => 'section', 'children' => $columns];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @return array<string, mixed>
     */
    private static function column(string $id, array $children): array
    {
        return ['id' => $id, 'type' => 'column', 'children' => $children];
    }

    /** @return array<string, mixed> */
    private static function heading(string $id, string $html): array
    {
        return ['id' => $id, 'type' => 'heading', 'content' => ['html' => $html, 'tag' => 'h2']];
    }

    /** @return array<string, mixed> */
    private static function button(string $id, string $label, string $url): array
    {
        return ['id' => $id, 'type' => 'button', 'content' => ['label' => $label, 'url' => $url]];
    }

    /**
     * The block ids of the first column.
     *
     * @param array<mixed> $document
     * @return list<string>
     */
    private static function ids(array $document): array
    {
        return array_column($document['sections'][0]['children'][0]['children'], 'id');
    }

    /**
     * @param array<mixed> $document
     * @return array<mixed>
     */
    private static function withoutStyle(array $document): array
    {
        unset($document['sections'][0]['style']);

        return $document;
    }

    public function testTwoPeopleEditingDifferentParagraphsKeepBoth(): void
    {
        $base = '<p>Kawa</p><h2>Herbata</h2><ul><li>Mleko</li><li>Cukier</li></ul><p>Woda</p>';
        $mine = '<p>Kawa czarna</p><h2>Herbata</h2><ul><li>Mleko</li><li>Cukier</li></ul><p>Woda</p>';
        $theirs = '<p>Kawa</p><h2>Herbata</h2><ul><li>Mleko</li></ul><p>Woda</p><p>Sok</p>';
        self::assertSame(
            ['<p>Kawa czarna</p><h2>Herbata</h2><ul><li>Mleko</li></ul><p>Woda</p><p>Sok</p>', false],
            Merge::text($base, $mine, $theirs),
        );
        self::assertSame(
            ['<p>Kawa z mlekiem</p><p>Woda</p>', true],
            Merge::text('<p>Kawa</p><p>Woda</p>', '<p>Kawa czarna</p><p>Woda</p>', '<p>Kawa z mlekiem</p><p>Woda</p>'),
            'Both changed one paragraph: the first sent keeps it.',
        );
        self::assertSame(['<p>A<br>B</p>Tekst', false], Merge::text('<p>A<br>B</p>', '<p>A<br>B</p>Tekst', '<p>A<br>B</p>'));
        self::assertSame(['<p>Nowy</p>', false], Merge::text('', '<p>Nowy</p>', ''));
        self::assertSame(
            ['<p>A2</p><p>B2</p>', false],
            Merge::text('<p>A</p><p>B</p>', '<p>A2</p><p>B</p>', '<p>A</p><p>B2</p>'),
            'Neighbouring paragraphs, one changed by each.',
        );
    }
}
