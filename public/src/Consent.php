<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;

/**
 * Outside analytics and marketing tools, loaded only after the visitor allows them in the cookie banner
 * (assets/consent.js), and the record of what each visitor allowed. Statistics covers Google Analytics 4, Google Tag
 * Manager and Matomo; marketing covers the Meta Pixel and Google's ad signals. The choice stays in the visitor's
 * browser; the site keeps a random number for the browser, the choice, the time and the version of the question.
 */
final class Consent
{
    private const GOOGLE = [
        'script-src' => ['https://www.googletagmanager.com'],
        'connect-src' => [
            'https://www.googletagmanager.com', 'https://www.google-analytics.com', 'https://region1.google-analytics.com',
            'https://analytics.google.com', 'https://region1.analytics.google.com', 'https://stats.g.doubleclick.net',
        ],
    ];

    public function __construct(private readonly Database $db, private readonly Settings $settings)
    {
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
