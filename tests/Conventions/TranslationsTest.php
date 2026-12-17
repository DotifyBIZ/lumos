<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * Every interface string has a Polish translation. Strings are found where
 * they are written: t('…'), plural('…', …), the messages of HttpException and
 * ValidationException, which are translated where they are shown, and the
 * names of the built-in permissions and roles, and the summary of each
 * migration, which the database update screen shows.
 */
final class TranslationsTest extends TestCase
{
    private const STRING = '\'((?:[^\'\\\\]|\\\\.)*)\'';
    private const PATTERNS = [
        '/\bt\(\s*' . self::STRING . '/',
        '/\bplural\(\s*' . self::STRING . '/',
        '/new HttpException\(\s*\d+\s*,\s*' . self::STRING . '/',
        '/HttpException::forbidden\(\s*' . self::STRING . '/',
        '/new ValidationException\(\[\s*' . self::STRING . '\s*=>\s*' . self::STRING . '/',
    ];

    /** Merged before migrations had summaries; a merged migration is never edited. */
    private const MIGRATIONS_BEFORE_SUMMARIES = [
        '20261207000000_create_settings_table',
        '20261207000100_create_users_and_roles',
        '20261207000200_create_sign_in_tables',
        '20261209000100_create_media_table',
        '20261209000200_create_content_table',
        '20261209000300_rename_content_blocks_to_body',
    ];

    public function testEveryMigrationSaysWhatItChangesInBothLanguages(): void
    {
        $polish = $this->translations(LUMOS_ROOT . '/lang/pl.php');
        foreach (Migrator::files(LUMOS_ROOT . '/database/migrations') as $name => $file) {
            if (in_array($name, self::MIGRATIONS_BEFORE_SUMMARIES, true)) {
                continue;
            }
            $summary = Migrator::summary($file);
            self::assertNotNull($summary, $name . ' needs a "-- Summary: …" line that says what changes, for an administrator.');
            self::assertArrayHasKey($summary, $polish, 'Add the summary of ' . $name . ' to public/lang/pl.php.');
        }
    }

    public function testPermissionsAndBuiltInRolesHaveAPolishTranslation(): void
    {
        $strings = [];
        foreach (Permissions::CORE as $group => $permissions) {
            $strings = [...$strings, $group, ...array_values($permissions)];
        }
        foreach ([Roles::OWNER_ROLE, ...array_values(Permissions::DEFAULT_ROLES)] as $role) {
            $strings = [...$strings, $role['name'], $role['description']];
        }

        $missing = array_diff($strings, array_keys($this->translations(LUMOS_ROOT . '/lang/pl.php')));
        self::assertSame([], array_values($missing), 'Add these to public/lang/pl.php.');
    }

    public function testEveryStringHasAPolishTranslation(): void
    {
        $core = $this->translations(LUMOS_ROOT . '/lang/pl.php');
        $missing = [];
        foreach ($this->sourceFiles() as $file) {
            // A module's strings may also be in its own lang/pl.php.
            $module = preg_match('#/modules/([^/]+)/#', $file, $match) === 1 ? LUMOS_ROOT . '/modules/' . $match[1] . '/lang/pl.php' : null;
            $translations = $module !== null && is_file($module) ? $core + $this->translations($module) : $core;
            foreach ($this->strings((string) file_get_contents($file)) as $string) {
                if (!array_key_exists($string, $translations)) {
                    $missing[] = $string . '   (' . substr($file, strlen(LUMOS_ROOT) + 1) . ')';
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)), 'Add these to public/lang/pl.php.');
    }

    /** A module's language file adds strings; one the core has would change it on every screen. */
    public function testModulesAddStringsWithoutChangingTheCore(): void
    {
        $core = $this->translations(LUMOS_ROOT . '/lang/pl.php');
        foreach (glob(LUMOS_ROOT . '/modules/*/lang/pl.php') ?: [] as $file) {
            $strings = $this->translations($file);
            self::assertSame([], array_keys(array_intersect_key($strings, $core)), $file . ' repeats strings of public/lang/pl.php.');
            foreach ($strings as $key => $value) {
                self::assertSame(substr_count((string) $key, '%'), substr_count(is_string($value) ? $value : '', '%'), $file . ': ' . $key);
            }
            foreach (glob(dirname($file, 2) . '/database/migrations/*.sql') ?: [] as $migration) {
                $summary = Migrator::summary($migration);
                self::assertNotNull($summary, basename($migration) . ' needs a "-- Summary: …" line.');
                self::assertArrayHasKey($summary, $strings + $core, 'Add the summary of ' . basename($migration) . ' to ' . $file . '.');
            }
        }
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
                // A plural has one string per form, and each keeps the placeholders.
                foreach (is_array($value) ? $value : [$value] as $form) {
                    self::assertIsString($form, basename($file) . ": $key");
                    self::assertSame(
                        substr_count($key, '%'),
                        substr_count($form, '%'),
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
            // The message is the last group: ValidationException has the field before it.
            foreach (end($matches) as $match) {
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
        foreach (['src', 'views', 'themes', 'modules'] as $folder) {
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
