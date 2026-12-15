<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use PHPUnit\Framework\TestCase;

/**
 * Every icon the admin names is in its sprite, public/assets/icons.svg: a missing one draws nothing.
 */
final class AdminIconsTest extends TestCase
{
    public function testEveryIconTheAdminNamesIsInItsSprite(): void
    {
        $public = dirname(__DIR__, 2) . '/public';
        $sprite = (string) file_get_contents($public . '/assets/icons.svg');
        $editor = (string) file_get_contents($public . '/assets/editor.js');
        $code = $editor;
        foreach (['views', 'src'] as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($public . '/' . $folder, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                $code .= (string) file_get_contents((string) $file);
            }
        }
        preg_match_all("/\\bicon\\('([a-z0-9-]+)'/", $code, $named);
        preg_match('/const WIDGETS = \[(.*?)\];/s', $editor, $widgets);
        preg_match_all("/\\['[a-z-]+', '([a-z0-9-]+)'\\]/", $widgets[1] ?? '', $glyphs);
        $names = array_unique([...$named[1], ...$glyphs[1]]);
        self::assertGreaterThan(20, count($names));

        $missing = array_filter($names, static fn (string $name): bool => !str_contains($sprite, '<symbol id="' . $name . '"'));
        self::assertSame([], array_values($missing));
    }
}
