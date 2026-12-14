<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;

final class ThemePartsTest extends TestCase
{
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
