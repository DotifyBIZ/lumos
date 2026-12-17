<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;

final class ThemePartsTest extends TestCase
{
    public function testAThemeOffersItsReadySectionsInThePagesLanguage(): void
    {
        $theme = sys_get_temp_dir() . '/lumos-theme-' . bin2hex(random_bytes(4));
        mkdir($theme . '/sections', 0777, true);
        file_put_contents($theme . '/theme.json', (string) json_encode(['sections' => [
            'hero' => ['en' => 'Hero', 'pl' => 'Baner'],
            'broken' => ['en' => 'Broken'], 'gone' => ['en' => 'Gone'], '../x' => ['en' => 'X'],
        ]]));
        $heading = ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => ['en' => 'Welcome', 'pl' => 'Witaj'], 'tag' => 'h1']];
        $hero = ['id' => 's1', 'type' => 'section', 'children' => [['id' => 'c1', 'type' => 'column', 'children' => [$heading]]]];
        file_put_contents($theme . '/sections/hero.json', (string) json_encode($hero));
        file_put_contents($theme . '/sections/broken.json', '{"id": "s1", "type": "column"}');

        $pl = ThemeParts::ready($theme, 'pl');
        self::assertSame(['Baner'], array_column($pl, 'title'), 'Only what reads, by a key that names a file.');
        self::assertSame('Witaj', $pl[0]['section']['children'][0]['children'][0]['content']['html'] ?? null);
        $de = ThemeParts::ready($theme, 'de');
        self::assertSame('Hero', $de[0]['title'] ?? null);
        self::assertSame('Welcome', $de[0]['section']['children'][0]['children'][0]['content']['html'] ?? null, 'Else English.');
        array_map('unlink', [...(glob($theme . '/sections/*') ?: []), $theme . '/theme.json']);
        rmdir($theme . '/sections');
        rmdir($theme);

        $default = ThemeParts::ready(LUMOS_ROOT . '/themes/default', 'pl');
        self::assertSame(['Nagłówek strony', 'Trzy zalety'], array_column($default, 'title'), 'The default theme\'s all read.');
    }

    public function testThePartShowsWhereItsMostSpecificIncludeMatchesAndNoExcludeDoes(): void
    {
        $page = self::place(self::entry('page', 12));
        $post = self::place(self::entry('post', 34));

        self::assertSame(1, ThemeParts::score(['include/general'], $page));
        self::assertSame(2, ThemeParts::score(['include/general', 'include/singular/page'], $page));
        self::assertSame(3, ThemeParts::score(['include/singular/page/12'], $page));
        self::assertSame(0, ThemeParts::score(['include/singular/page/13'], $page));
        self::assertSame(0, ThemeParts::score(['include/general', 'exclude/singular/page/12'], $page), 'Excluded.');
        self::assertSame(1, ThemeParts::score(['include/general', 'exclude/singular/page'], $post));
        self::assertSame(2, ThemeParts::score(['include/singular'], $post));
        self::assertSame(3, ThemeParts::score(['include/singular/front_page'], ['front' => true] + $page));
        $nowhere = ['entry' => null, 'front' => false, 'archive' => false, 'missing' => false];
        self::assertSame(2, ThemeParts::score(['include/archive'], ['archive' => true] + $nowhere));
        self::assertSame(3, ThemeParts::score(['include/singular/not_found404'], ['missing' => true] + $nowhere));
        self::assertSame(0, ThemeParts::score([], $page), 'No condition: nowhere.');
    }

    public function testOnlyConditionsAsElementorWritesThemAreKept(): void
    {
        $kept = ThemeParts::clean(['include/general', 'exclude/singular/page/7', 'include/general']);
        self::assertSame(['include/general', 'exclude/singular/page/7'], $kept, 'Each once.');
        foreach (['include/everything', 'show/general', 'include/singular/page/x', 'include/general/../x', 42] as $bad) {
            try {
                ThemeParts::clean([$bad]);
                self::fail('Kept: ' . var_export($bad, true));
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private static function entry(string $type, int $id): Entry
    {
        return new Entry($id, $type, 'pl', null, null, 'a', '/a', 'A', ['v' => 1, 'sections' => []], 'published', null, null, '', '');
    }

    /** @return array{entry: Entry|null, front: bool, archive: bool, missing: bool} */
    private static function place(Entry $entry): array
    {
        return ['entry' => $entry, 'front' => false, 'archive' => false, 'missing' => false];
    }
}
