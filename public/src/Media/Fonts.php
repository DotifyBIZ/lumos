<?php

declare(strict_types=1);

namespace Dotify\Lumos\Media;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Settings;
use Dotify\Lumos\Utils\Slug;

/**
 * The site's own fonts. A family is downloaded once from Google Fonts, its
 * latin and latin-ext files only, into uploads/fonts/; the site serves them
 * with @font-face, so visitors never load anything from Google.
 *
 * @phpstan-type Face array{style: string, weight: string, range: string, file: string}
 * @phpstan-type Family array{family: string, faces: list<Face>}
 */
final class Fonts
{
    public const SETTING = 'brand.fonts';

    /** The scripts kept: enough for English, Polish and the other languages written in Latin letters. */
    private const SUBSETS = ['latin', 'latin-ext'];

    private const FAMILY = '/^[A-Za-z0-9][A-Za-z0-9 ]{0,59}$/D';

    private const MAX_FILE = 2 * 1048576;

    /** Asked in turn until Google answers: variable fonts with italics, without, then the common static weights. */
    private const AXES = [':ital,wght@0,100..900;1,100..900', ':wght@100..900', ':ital,wght@0,400;0,700;1,400;1,700', ':wght@400;700', ''];

    /** @param \Closure(string): ?string $fetch the body of an address on Google Fonts, null when it gives none */
    public function __construct(private readonly Settings $settings, private readonly string $uploadsRoot, private readonly \Closure $fetch)
    {
    }

    /**
     * A family's name as typed, tidied; null when it cannot be one.
     */
    public static function name(string $typed): ?string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', trim($typed, " \t\"'")));

        return preg_match(self::FAMILY, $name) === 1 ? $name : null;
    }

    /** @return list<Family> */
    public function all(): array
    {
        $saved = $this->settings->get(self::SETTING, []);
        $families = [];
        foreach (is_array($saved) ? $saved : [] as $family) {
            if (is_array($family) && is_string($family['family'] ?? null) && is_array($family['faces'] ?? null)) {
                /** @var list<Face> $faces */
                $faces = array_values(array_filter($family['faces'], static fn (mixed $face): bool => is_array($face)
                    && is_string($face['style'] ?? null) && is_string($face['weight'] ?? null) && is_string($face['range'] ?? null)
                    && is_string($face['file'] ?? null)));
                $families[] = ['family' => $family['family'], 'faces' => $faces];
            }
        }

        return $families;
    }

    public function has(string $family): bool
    {
        $saved = array_map(static fn (array $font): string => strtolower($font['family']), $this->all());

        return in_array(strtolower($family), $saved, true);
    }

    /**
     * Downloads a family from Google Fonts, unless the site has it.
     *
     * @throws ValidationException
     */
    public function add(string $typed): string
    {
        $family = self::name($typed) ?? throw new ValidationException(['family' => 'Enter the name of a font as Google Fonts writes it.']);
        if ($this->has($family)) {
            return $family;
        }
        $faces = [];
        foreach (self::AXES as $axes) {
            $css = ($this->fetch)('https://fonts.googleapis.com/css2?family=' . str_replace(' ', '+', $family) . $axes . '&display=swap');
            $faces = $css === null ? [] : self::faces($css);
            if ($faces !== []) {
                break;
            }
        }
        if ($faces === []) {
            throw new ValidationException(['family' => 'Google Fonts has no font by this name.']);
        }
        $folder = $this->uploadsRoot . '/fonts';
        if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw new ValidationException(['family' => 'The server could not save the file.']);
        }
        $saved = [];
        foreach ($faces as $face) {
            $data = ($this->fetch)($face['src']);
            if ($data === null || strlen($data) > self::MAX_FILE || !str_starts_with($data, 'wOF2')) {
                throw new ValidationException(['family' => 'The font could not be downloaded. Try again in a moment.']);
            }
            $file = 'fonts/' . Slug::make($family, 60) . '-' . substr(hash('sha256', $data), 0, 12) . '.woff2';
            if (file_put_contents($this->uploadsRoot . '/' . $file, $data) === false) {
                throw new ValidationException(['family' => 'The server could not save the file.']);
            }
            $saved[] = ['style' => $face['style'], 'weight' => $face['weight'], 'range' => $face['range'], 'file' => $file];
        }
        $families = $this->all();
        $families[] = ['family' => $family, 'faces' => $saved];
        $this->settings->set(self::SETTING, $families);

        return $family;
    }

    /** Forgets a family and deletes its files. */
    public function remove(string $family): void
    {
        $kept = [];
        foreach ($this->all() as $saved) {
            if ($saved['family'] !== $family) {
                $kept[] = $saved;
                continue;
            }
            foreach ($saved['faces'] as $face) {
                $path = $this->uploadsRoot . '/' . $face['file'];
                if (str_starts_with($face['file'], 'fonts/') && !str_contains($face['file'], '..') && is_file($path)) {
                    unlink($path);
                }
            }
        }
        $this->settings->set(self::SETTING, $kept);
    }

    /**
     * The @font-face rules of every family, its files at $uploads (the address of the uploads folder).
     */
    public function css(string $uploads): string
    {
        $css = '';
        foreach ($this->all() as $family) {
            foreach ($family['faces'] as $face) {
                // Checked again, as they are printed into CSS.
                if (
                    self::name($family['family']) === null || preg_match('/^(normal|italic)$/D', $face['style']) !== 1
                    || preg_match('/^\d{3}( \d{3})?$/D', $face['weight']) !== 1
                    || preg_match('/^[U+0-9A-Fa-f, -]{1,2000}$/D', $face['range']) !== 1
                    || preg_match('#^fonts/[a-z0-9-]{1,80}\.woff2$#D', $face['file']) !== 1
                ) {
                    continue;
                }
                $css .= '@font-face{font-family:"' . $family['family'] . '";font-style:' . $face['style']
                    . ';font-weight:' . $face['weight'] . ';font-display:swap;src:url("' . $uploads . '/' . $face['file']
                    . '") format("woff2");unicode-range:' . $face['range'] . '}';
            }
        }

        return $css;
    }

    /**
     * The faces of Google's CSS in the scripts kept: each one's style, weight, characters and file.
     *
     * @return list<array{style: string, weight: string, range: string, src: string}>
     */
    public static function faces(string $css): array
    {
        preg_match_all('~/\*\s*([a-z-]+)\s*\*/\s*@font-face\s*\{([^}]*)\}~', $css, $blocks, PREG_SET_ORDER);
        $faces = [];
        foreach ($blocks as [, $subset, $rules]) {
            if (
                in_array($subset, self::SUBSETS, true)
                && preg_match('/font-style:\s*(normal|italic)\s*;/', $rules, $style) === 1
                && preg_match('/font-weight:\s*(\d{3}(?: \d{3})?)\s*;/', $rules, $weight) === 1
                && preg_match('#src:\s*url\((https://fonts\.gstatic\.com/[A-Za-z0-9/._-]{1,300}\.woff2)\)#', $rules, $src) === 1
                && preg_match('/unicode-range:\s*([U+0-9A-Fa-f, -]{1,2000});/', $rules, $range) === 1
            ) {
                $faces[] = ['style' => $style[1], 'weight' => $weight[1], 'range' => trim($range[1]), 'src' => $src[1]];
            }
        }

        return $faces;
    }
}
