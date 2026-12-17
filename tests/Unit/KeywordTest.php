<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Keyword;
use PHPUnit\Framework\TestCase;

/** How well an entry uses its focus keyword, in Polish and English. */
final class KeywordTest extends TestCase
{
    public function testAPolishPageThatUsesItsKeywordWellPassesEveryCheck(): void
    {
        // Inflected forms count: "kawy", "kawę", "parzenia".
        $text = '<p>Parzenie kawy w domu jest proste.</p><h2>Jak zacząć parzenie kawy</h2>'
            . '<p>' . str_repeat('Dobra woda i świeże ziarna dają smak. ', 45) . 'Parzenie kawę zmienia.</p>';
        self::assertSame(array_fill_keys(Keyword::CHECKS, true), Keyword::check('parzenie kawy', [
            'title' => 'Parzenie kawy krok po kroku',
            'description' => 'Wszystko o parzeniu kawy w domu.',
            'slug' => 'parzenie-kawy',
            'html' => $text,
        ]));
    }

    public function testAnEnglishPageThatMissesItsKeywordFailsTheChecks(): void
    {
        $checks = Keyword::check('cold brew', [
            'title' => 'Our menu',
            'description' => '',
            'slug' => 'menu',
            'html' => '<p>We serve tea.</p><h2>Prices</h2><p>' . str_repeat('cold brew ', 20) . '</p>',
        ]);
        self::assertSame(array_fill_keys(Keyword::CHECKS, false), $checks, 'Too often in too short a text, and nowhere else.');

        $checks = Keyword::check('Coffee', [
            'title' => 'Coffees of the world',
            'description' => 'Every coffee we roast.',
            'slug' => 'coffee',
            'html' => '<p>Welcome.</p><h3>Our coffees</h3><p>' . str_repeat('Beans from small farms. ', 100) . 'Coffee.</p>',
        ]);
        self::assertSame(
            ['title' => true, 'description' => true, 'address' => true, 'intro' => false, 'headings' => true, 'density' => false,
                'length' => true],
            $checks,
            'Not in the first paragraph; twice in 400 words is under half a percent.',
        );
    }

    public function testShortWordsMatchOnlyThemselvesAndNoKeywordChecksNothing(): void
    {
        $page = ['title' => 'Wino i ser', 'description' => '', 'slug' => '', 'html' => ''];
        self::assertTrue(Keyword::check('i ser', $page)['title']);
        self::assertFalse(Keyword::check('in ser', $page)['title'], 'Not "i" for "in".');
        self::assertSame([], Keyword::check(' – ', $page));
    }

    public function testALayoutGivesItsHeadingsAndTextInOrder(): void
    {
        $layout = ['sections' => [['type' => 'section', 'children' => [['type' => 'column', 'children' => [
            ['type' => 'heading', 'content' => ['html' => 'Tytuł', 'tag' => 'h3']],
            ['type' => 'image', 'content' => ['alt' => 'x']],
            ['type' => 'text', 'content' => ['html' => '<p>Tekst</p>']],
        ]]]]]];
        self::assertSame('<h3>Tytuł</h3><p>Tekst</p>', Keyword::html($layout));
    }
}
