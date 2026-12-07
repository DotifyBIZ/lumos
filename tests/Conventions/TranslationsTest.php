<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use PHPUnit\Framework\TestCase;

/**
 * Every interface string has a Polish translation. Strings are found where
 * they are written: t('…'), plural('…', …) and the messages of HttpException,
 * which the error page translates.
 */
final class TranslationsTest extends TestCase
{
    private const PATTERNS = [
        '/\bt\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
        '/\bplural\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
        '/new HttpException\(\s*\d+\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
        '/HttpException::forbidden\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
    ];

    public function testEveryStringHasAPolishTranslation(): void
    {
        $translations = $this->translations(LUMOS_ROOT . '/lang/pl.php');
        $missing = [];
        foreach ($this->sourceFiles() as $file) {
            foreach ($this->strings((string) file_get_contents($file)) as $string) {
                if (!array_key_exists($string, $translations)) {
                    $missing[] = $string . '   (' . substr($file, strlen(LUMOS_ROOT) + 1) . ')';
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)), 'Add these to public/lang/pl.php.');
    }

    public function testEveryLanguageFileHasANameAndOnlyStrings(): void
    {
        foreach (glob(LUMOS_ROOT . '/lang/*.php') ?: [] as $file) {
            $strings = require $file;
            self::assertIsArray($strings, basename($file));
            self::assertIsString($strings['@name'] ?? null, basename($file) . ' needs an @name.');
            foreach ($strings as $key => $value) {
                if (!is_string($key) || str_starts_with($key, '@')) {
                    continue;
                }
                self::assertTrue(is_string($value) || is_array($value), basename($file) . ": $key");
                if (is_string($value)) {
                    self::assertSame(
                        substr_count($key, '%'),
                        substr_count($value, '%'),
                        basename($file) . ": placeholders differ for \"$key\"",
                    );
                }
            }
        }
    }

    /** @return list<string> */
    private function strings(string $source): array
    {
        $found = [];
        foreach (self::PATTERNS as $pattern) {
            preg_match_all($pattern, $source, $matches);
            foreach ($matches[1] as $match) {
                $found[] = stripcslashes($match);
            }
        }

        return $found;
    }

    /** @return array<string, mixed> */
    private function translations(string $file): array
    {
        $strings = require $file;
        self::assertIsArray($strings);

        /** @var array<string, mixed> $strings */
        return $strings;
    }

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $files = [];
        foreach (['src', 'views'] as $folder) {
            $directory = new \RecursiveDirectoryIterator(LUMOS_ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS);
            $iterator = new \RecursiveIteratorIterator($directory);
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', $file->getPathname());
                }
            }
        }
        sort($files);

        return $files;
    }
}
