<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Content\Palette;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Media\Fonts;

/**
 * Outside analytics and marketing tools, loaded only after the visitor allows them in the cookie banner
 * (assets/consent.js), and the record of what each visitor allowed. Statistics covers Google Analytics 4, Google Tag
 * Manager and Matomo; marketing covers the Meta Pixel and Google's ad signals. The choice stays in the visitor's
 * browser; the site keeps a random number for the browser, the choice, the time and the version of the question.
 * The banner's look (design()) is the owner's: where it sits, its colours, font, button style and words in each
 * language. Its categories are fixed: necessary, statistics and marketing.
 *
 * @phpstan-type Design array{layout: string, background: string, color: string, button_background: string, button_color: string,
 *     font: string, buttons: string, texts: array<string, array{title: string, text: string}>}
 */
final class Consent
{
    public const LAYOUTS = ['bar', 'box', 'corner', 'center'];

    public const BUTTONS = ['rounded', 'pill', 'square', 'outline'];

    /** Fonts every device has, beside the site's own; '' is the theme's. */
    public const FONTS = [
        'system-ui' => 'system-ui,-apple-system,"Segoe UI",Roboto,sans-serif',
        'Georgia' => 'Georgia,"Times New Roman",serif',
    ];

    private const HEX = '/^#[0-9a-f]{6}$/D';

    private const DARK = '#1f2328';

    private const GOOGLE = [
        'script-src' => ['https://www.googletagmanager.com'],
        'connect-src' => [
            'https://www.googletagmanager.com', 'https://www.google-analytics.com', 'https://region1.google-analytics.com',
            'https://analytics.google.com', 'https://region1.analytics.google.com', 'https://stats.g.doubleclick.net',
        ],
    ];

    /** @param list<string> $locales the site's languages, the main one first */
    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly Fonts $fonts,
        private readonly array $locales,
    ) {
    }

    /**
     * The banner as the owner made it, each value checked again: one that no longer holds, such as a font the site
     * has since removed, is the default.
     *
     * @return Design
     */
    public function design(): array
    {
        $saved = $this->settings->get('consent.design');

        return $this->checkDesign(is_array($saved) ? $saved : [])[0];
    }

    /**
     * Checks a banner an owner sent, its words as title[locale] and text[locale]. A missing value is the default; a
     * wrong one is the default and an error, its message untranslated.
     *
     * @param array<array-key, mixed> $input
     *
     * @return array{0: Design, 1: array<string, string>}
     */
    public function checkDesign(array $input): array
    {
        $defaults = $this->defaults();
        $errors = [];
        // A value sent and allowed, in lower case; null for one not sent, or one that is wrong.
        $pick = static function (string $key, \Closure $valid, string $message) use ($input, &$errors): ?string {
            $value = is_string($input[$key] ?? null) ? strtolower(trim($input[$key])) : '';
            if ($value !== '' && $valid($value) !== true) {
                $errors[$key] = $message;
            }

            return $value === '' || isset($errors[$key]) ? null : $value;
        };
        $hex = static fn (string $value): bool => preg_match(self::HEX, $value) === 1;
        /** @param list<string> $allowed */
        $in = static fn (array $allowed): \Closure => static fn (string $value): bool => in_array($value, $allowed, true);
        $design = [
            'layout' => $pick('layout', $in(self::LAYOUTS), 'Choose a layout.') ?? $defaults['layout'],
            'background' => $pick('background', $hex, 'Choose a colour.') ?? $defaults['background'],
            'color' => $pick('color', $hex, 'Choose a colour.') ?? $defaults['color'],
            'button_background' => $pick('button_background', $hex, 'Choose a colour.') ?? $defaults['button_background'],
            'button_color' => $pick('button_color', $hex, 'Choose a colour.') ?? $defaults['button_color'],
            'font' => '',
            'buttons' => $pick('buttons', $in(self::BUTTONS), 'Choose a button style.') ?? $defaults['buttons'],
            'texts' => [],
        ];
        // A font of FONTS or of the site's, as it is written; one the site no longer has is the theme's.
        $font = is_string($input['font'] ?? null) ? trim($input['font']) : '';
        if ($font !== '') {
            $own = array_filter(
                array_column($this->fonts->all(), 'family'),
                static fn (string $family): bool => Fonts::name($family) === $family,
            );
            $known = array_filter(
                [...array_keys(self::FONTS), ...$own],
                static fn (string $family): bool => strcasecmp($family, $font) === 0,
            );
            $design['font'] = (string) reset($known);
            if ($known === []) {
                $errors['font'] = 'Choose a font.';
            }
        }
        foreach ($this->locales as $locale) {
            $words = [];
            foreach (['title' => 120, 'text' => 600] as $key => $max) {
                $sent = $input[$key][$locale] ?? $input['texts'][$locale][$key] ?? $defaults['texts'][$locale][$key] ?? '';
                $words[$key] = is_string($sent) ? trim($sent) : '';
                if (mb_strlen($words[$key]) > $max) {
                    $errors[$key . '-' . $locale] = $max === 120 ? 'Use at most 120 characters.' : 'Use at most 600 characters.';
                    $words[$key] = mb_substr($words[$key], 0, $max);
                }
            }
            $design['texts'][$locale] = $words;
        }

        return [$design, $errors];
    }

    /**
     * A banner that suits the brand: white, in the brand's text colour, its buttons in the first brand colour dark
     * enough for white words; in the main language, the words the banner had before it had a look of its own.
     *
     * @return Design
     */
    public function defaults(): array
    {
        $colors = [];
        foreach ((new Palette($this->settings))->all() as $color) {
            $value = strtolower($color['value']);
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/D', $value, $short) === 1) {
                $value = '#' . $short[1] . $short[1] . $short[2] . $short[2] . $short[3] . $short[3];
            }
            if (preg_match(self::HEX, $value) === 1) {
                $colors[$color['key']] = $value;
            }
        }
        $readable = static fn (string $color): bool => self::contrast($color, '#ffffff') >= 4.5;
        $first = array_intersect_key($colors, array_flip(['primary', 'accent', 'secondary']));
        $buttons = array_diff_key(array_merge($first, $colors), ['text' => 1]);

        return [
            'layout' => 'box',
            'background' => '#ffffff',
            'color' => isset($colors['text']) && $readable($colors['text']) ? $colors['text'] : self::DARK,
            'button_background' => array_values(array_filter($buttons, $readable))[0] ?? self::DARK,
            'button_color' => '#ffffff',
            'font' => '',
            'buttons' => 'rounded',
            'texts' => [
                $this->locales[0] ?? 'en' => [
                    'title' => $this->settings->string('consent.title'),
                    'text' => $this->settings->string('consent.text'),
                ],
            ],
        ];
    }

    /**
     * The colour pairs harder to read than the 4.5:1 contrast WCAG asks of text: "text" on the background, and
     * "buttons", whose words are an outline button's colour on the background.
     *
     * @param Design $design
     *
     * @return list<string>
     */
    public static function lowContrast(array $design): array
    {
        $pairs = [
            'text' => [$design['color'], $design['background']],
            'buttons' => $design['buttons'] === 'outline'
                ? [$design['button_background'], $design['background']]
                : [$design['button_color'], $design['button_background']],
        ];

        return array_keys(array_filter($pairs, static fn (array $pair): bool => self::contrast($pair[0], $pair[1]) < 4.5));
    }

    /** The contrast of two #rrggbb colours, from 1 to 21, as WCAG 2 measures it. */
    public static function contrast(string $a, string $b): float
    {
        $luminance = static function (string $hex): float {
            $sum = 0.0;
            foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
                $c = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
                $sum += $weight * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
            }

            return $sum;
        };
        [$x, $y] = [$luminance($a), $luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /**
     * The banner's colours and font as the CSS variables assets/consent.css uses. Every value is one checkDesign()
     * let through: a #rrggbb colour, a font of FONTS or a family name of letters, digits and spaces.
     *
     * @param Design $design
     */
    public static function css(array $design): string
    {
        $font = $design['font'] === '' ? '' : ';--lc-font:' . (self::FONTS[$design['font']] ?? '"' . $design['font'] . '",sans-serif');

        return '.l-consent,.l-consent__open{--lc-bg:' . $design['background'] . ';--lc-fg:' . $design['color']
            . ';--lc-btn:' . $design['button_background'] . ';--lc-btn-fg:' . $design['button_color'] . $font . '}';
    }

    /**
     * The tools the site uses; an empty string is a tool it does not.
     *
     * @return array{ga4: string, gtm: string, matomo_url: string, matomo_site: string, pixel: string}
     */
    public function tools(): array
    {
        $tools = $this->settings->get('consent.tools');
        $tools = is_array($tools) ? $tools : [];
        $read = static fn (string $key): string => is_string($tools[$key] ?? null) ? $tools[$key] : '';

        return [
            'ga4' => $read('ga4'),
            'gtm' => $read('gtm'),
            'matomo_url' => $read('matomo_url'),
            'matomo_site' => $read('matomo_site'),
            'pixel' => $read('pixel'),
        ];
    }

    /**
     * Checks the tools an admin entered. Returns the tools and an error for each field that is not right.
     *
     * @param array<string, mixed> $input
     *
     * @return array{0: array{ga4: string, gtm: string, matomo_url: string, matomo_site: string, pixel: string}, 1: array<string, string>}
     */
    public static function check(array $input, Translator $t): array
    {
        $value = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $tools = [
            'ga4' => strtoupper($value('ga4')),
            'gtm' => strtoupper($value('gtm')),
            'matomo_url' => rtrim($value('matomo_url'), '/') . ($value('matomo_url') === '' ? '' : '/'),
            'matomo_site' => $value('matomo_site'),
            'pixel' => $value('pixel'),
        ];
        $rules = [
            'ga4' => ['/^G-[A-Z0-9]{4,15}$/D', 'Enter an ID such as G-ABC123XYZ.'],
            'gtm' => ['/^GTM-[A-Z0-9]{4,12}$/D', 'Enter an ID such as GTM-ABC1234.'],
            'matomo_url' => ['#^https://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~-]+)*/$#iD', 'Enter the https address of your Matomo.'],
            'matomo_site' => ['/^[1-9][0-9]{0,8}$/D', 'Enter the number of the site in Matomo.'],
            'pixel' => ['/^[0-9]{5,20}$/D', 'Enter the number of your pixel.'],
        ];
        $errors = [];
        foreach ($rules as $key => [$pattern, $message]) {
            if ($tools[$key] !== '' && preg_match($pattern, $tools[$key]) !== 1) {
                $errors[$key] = $t->t($message);
            }
        }
        if (($tools['matomo_url'] === '') !== ($tools['matomo_site'] === '')) {
            $missing = $tools['matomo_url'] === '' ? 'matomo_url' : 'matomo_site';
            $errors[$missing] = $t->t('Matomo needs both its address and the site number.');
        }

        return [$tools, $errors];
    }

    /**
     * Saves the tools. A tool the visitor was not asked about asks everyone again.
     *
     * @param array{ga4: string, gtm: string, matomo_url: string, matomo_site: string, pixel: string} $tools
     */
    public function save(array $tools): void
    {
        $was = $this->tools();
        $this->settings->set('consent.tools', $tools);
        foreach ($tools as $key => $value) {
            if ($value !== '' && $was[$key] === '') {
                $this->askAgain();

                return;
            }
        }
    }

    /** The version of the question: a visitor who answered an older one is asked again. */
    public function version(): int
    {
        return max(1, $this->settings->int('consent.version', 1));
    }

    public function askAgain(): void
    {
        $this->settings->set('consent.version', $this->version() + 1);
    }

    /** Whether the site uses any outside tool, and so shows the banner. */
    public function used(): bool
    {
        return array_filter($this->tools()) !== [];
    }

    /**
     * What the policy must allow for the tools the site uses.
     *
     * @return array<string, list<string>>
     */
    public function csp(): array
    {
        $tools = $this->tools();
        $csp = [];
        if ($tools['ga4'] !== '' || $tools['gtm'] !== '') {
            $csp = self::GOOGLE;
        }
        if ($tools['matomo_url'] !== '') {
            $origin = (string) preg_replace('#^(https://[^/]+).*$#', '$1', $tools['matomo_url']);
            $csp['script-src'][] = $origin;
            $csp['connect-src'][] = $origin;
        }
        if ($tools['pixel'] !== '') {
            $csp['script-src'][] = 'https://connect.facebook.net';
            $csp['connect-src'][] = 'https://www.facebook.com';
        }

        return $csp;
    }

    /** Keeps one visitor's answer; a later answer to the same version replaces it. The visitor is the random number their browser made. */
    public function record(string $visitor, int $version, bool $statistics, bool $marketing, int $now): bool
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $visitor) !== 1 || $version < 1 || $version > $this->version()) {
            return false;
        }
        $at = gmdate('Y-m-d H:i:s', $now);
        $this->db->run(
            'INSERT INTO consents (visitor, version, statistics, marketing, created_at) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE statistics = ?, marketing = ?, created_at = ?',
            [$visitor, $version, $statistics ? 1 : 0, $marketing ? 1 : 0, $at, $statistics ? 1 : 0, $marketing ? 1 : 0, $at],
        );

        return true;
    }

    /**
     * The latest answers.
     *
     * @return list<array{visitor: string, version: int, statistics: bool, marketing: bool, created_at: string}>
     */
    public function recent(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'visitor' => (string) $row['visitor'],
            'version' => (int) $row['version'],
            'statistics' => (bool) $row['statistics'],
            'marketing' => (bool) $row['marketing'],
            'created_at' => (string) $row['created_at'],
        ], $this->db->all(
            'SELECT visitor, version, statistics, marketing, created_at FROM consents ORDER BY id DESC LIMIT ' . max(1, $limit),
        ));
    }

    /**
     * How many answers since a time: everything allowed, only some, or nothing.
     *
     * @return array{all: int, some: int, none: int}
     */
    public function totals(int $since): array
    {
        $row = $this->db->one(
            'SELECT SUM(statistics = 1 AND marketing = 1) AS a, SUM(statistics + marketing = 1) AS s,
                    SUM(statistics = 0 AND marketing = 0) AS n FROM consents WHERE created_at >= ?',
            [gmdate('Y-m-d H:i:s', $since)],
        ) ?? [];

        return ['all' => (int) ($row['a'] ?? 0), 'some' => (int) ($row['s'] ?? 0), 'none' => (int) ($row['n'] ?? 0)];
    }
}
