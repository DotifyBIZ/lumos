<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * PSR-4 class loader. Lumos has no runtime Composer dependencies, so it loads
 * its own classes. Modules register their namespace from module.json.
 */
final class ClassLoader
{
    /** @var array<string, string> namespace prefix => directory, longest prefix first */
    private static array $prefixes = [];

    private static bool $registered = false;

    public static function register(string $prefix, string $directory): void
    {
        self::$prefixes[rtrim($prefix, '\\') . '\\'] = rtrim($directory, '/\\');
        uksort(self::$prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if (!self::$registered) {
            spl_autoload_register([self::class, 'load']);
            self::$registered = true;
        }
    }

    public static function load(string $class): void
    {
        foreach (self::$prefixes as $prefix => $directory) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }
            $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
                return;
            }
        }
    }
}
