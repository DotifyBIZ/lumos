<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;
use Dotify\Lumos\Utils\Slug;

/**
 * The site's brand colours. Each is a CSS variable, --l-c-<key>, which styles
 * use as var(--l-c-<key>): a colour changed here changes wherever it is used.
 * An import brings in the Elementor kit's global colours by their ids.
 *
 * @phpstan-type Color array{key: string, name: string, value: string}
 */
final class Palette
{
    public const SETTING = 'brand.colors';

    public const MAX = 24;

    private const KEY = '/^[a-z0-9-]{1,30}$/D';

    private const VALUE = '/^(?:#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})|rgba?\([0-9., %\/]{1,40}\))$/D';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** A colour's key made of an id or a name: lower case letters, digits and dashes; null when nothing is left. */
    public static function key(string $text): ?string
    {
        $key = Slug::make($text, 30);

        return preg_match(self::KEY, $key) === 1 ? $key : null;
    }

    public static function valid(string $value): bool
    {
        return preg_match(self::VALUE, $value) === 1;
    }

    /** @return list<Color> */
    public function all(): array
    {
        $saved = $this->settings->get(self::SETTING, []);
        $colors = [];
        foreach (is_array($saved) ? $saved : [] as $color) {
            if (
                is_array($color) && is_string($color['key'] ?? null) && preg_match(self::KEY, $color['key']) === 1
                && is_string($color['name'] ?? null) && is_string($color['value'] ?? null) && preg_match(self::VALUE, $color['value']) === 1
            ) {
                $colors[] = ['key' => $color['key'], 'name' => $color['name'], 'value' => $color['value']];
            }
        }

        return $colors;
    }

    /**
     * Keeps these colours, as an admin or an import sent them: a colour without a name goes; a new one gets a key
     * made of its name, a known one keeps its own, so what uses it keeps its colour.
     *
     * @param list<mixed> $sent each [key, name, value]
     * @throws ValidationException
     */
    public function save(array $sent): void
    {
        $colors = [];
        foreach ($sent as $color) {
            $name = is_array($color) && is_string($color['name'] ?? null) ? trim($color['name']) : '';
            if ($name === '') {
                continue;
            }
            $value = is_string($color['value'] ?? null) ? trim($color['value']) : '';
            if (mb_strlen($name) > 60 || preg_match(self::VALUE, $value) !== 1) {
                throw new ValidationException(['colors' => 'A colour could not be read. Give each a name and a colour.']);
            }
            $known = is_string($color['key'] ?? null) && preg_match(self::KEY, $color['key']) === 1 ? $color['key'] : null;
            $key = $known ?? self::key($name) ?? 'color';
            $base = $key;
            for ($n = 2; isset($colors[$key]); $n++) {
                $key = substr($base, 0, 26) . '-' . $n;
            }
            $colors[$key] = ['key' => $key, 'name' => $name, 'value' => $value];
        }
        if (count($colors) > self::MAX) {
            throw new ValidationException(['colors' => 'The site has at most 24 colours.']);
        }
        $this->settings->set(self::SETTING, array_values($colors));
    }

    /** The colours as CSS variables, for every page. */
    public function css(): string
    {
        $css = '';
        foreach ($this->all() as $color) {
            $css .= '--l-c-' . $color['key'] . ':' . $color['value'] . ';';
        }

        return $css === '' ? '' : ':root{' . $css . '}';
    }
}
