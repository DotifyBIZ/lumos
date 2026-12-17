<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * Translations keyed by their English text. A language is one file,
 * lang/<code>.php, in the core, a module or a theme: drop a file in and the
 * language appears. Missing strings fall back to English.
 *
 * A language file returns an array:
 *   '@name'   => 'Polski'                       the language's own name
 *   '@plural' => fn (int $n): int => …          which plural form to use
 *   'Save'    => 'Zapisz'
 *   '%d page' => ['%d strona', '%d strony', '%d stron']   plural forms
 */
final class Translator
{
    /** @var array<string, string|list<string>> */
    private array $strings = [];

    /** @var \Closure(int): int */
    private \Closure $pluralRule;

    /** @param list<string> $directories lang folders, later ones override earlier ones */
    public function __construct(private readonly string $locale, array $directories)
    {
        $this->pluralRule = static fn (int $n): int => $n === 1 ? 0 : 1;
        if ($locale === 'en') {
            return;
        }
        foreach ($directories as $directory) {
            $file = $directory . '/' . $locale . '.php';
            if (!self::isLocaleCode($locale) || !is_file($file)) {
                continue;
            }
            $strings = require $file;
            if (!is_array($strings)) {
                continue;
            }
            if (($strings['@plural'] ?? null) instanceof \Closure) {
                $this->pluralRule = $strings['@plural'];
            }
            foreach ($strings as $key => $value) {
                if (is_string($key) && !str_starts_with($key, '@') && (is_string($value) || is_array($value))) {
                    $this->strings[$key] = is_array($value) ? array_values(array_map('strval', $value)) : $value;
                }
            }
        }
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /** Translates and, when arguments are given, formats with sprintf. */
    public function t(string $text, string|int|float ...$args): string
    {
        $translated = $this->strings[$text] ?? $text;
        if (is_array($translated)) {
            $translated = $translated[0] ?? $text;
        }

        return $args === [] ? $translated : vsprintf($translated, $args);
    }

    /** Picks the plural form for $count; $count is also the first sprintf argument. */
    public function plural(string $singular, string $plural, int $count, string|int|float ...$args): string
    {
        $forms = $this->strings[$singular] ?? null;
        if (is_array($forms) && $forms !== []) {
            $index = ($this->pluralRule)($count);
            $text = $forms[$index] ?? $forms[count($forms) - 1];
        } else {
            $text = $count === 1 ? $singular : $plural;
        }

        return vsprintf($text, [$count, ...$args]);
    }

    /**
     * Every language found in the given folders, English included.
     *
     * @param list<string> $directories
     * @return array<string, string> code => the language's own name
     */
    public static function available(array $directories): array
    {
        $languages = ['en' => 'English'];
        foreach ($directories as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                $code = basename($file, '.php');
                if (!self::isLocaleCode($code) || isset($languages[$code])) {
                    continue;
                }
                $strings = require $file;
                $name = is_array($strings) ? ($strings['@name'] ?? $code) : $code;
                $languages[$code] = is_string($name) ? $name : $code;
            }
        }
        ksort($languages);

        return $languages;
    }

    /** "pl", "en", "pt-BR": what a language file may be called. */
    public static function isLocaleCode(string $code): bool
    {
        return preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $code) === 1;
    }
}
