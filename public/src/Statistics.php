<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;

/**
 * The site's own statistics, without cookies or personal data. A page view is counted from a beacon the page sends
 * (assets/stats.js), so pages kept in the cache count too. A visitor is told apart for one day only, by a hash of
 * their address and browser with a salt that is replaced each day and never kept: no one can tell who it was, or
 * follow them from one day to the next. Kept per day and page: views, visitors who started there, and the other
 * site they came from.
 */
final class Statistics
{
    /** Browsers that are programs: never counted. */
    private const ROBOTS = '/bot|crawl|spider|slurp|preview|headless|lighthouse|monitor|curl|wget|python|java\/|go-http|php/i';

    public function __construct(private readonly Database $db, private readonly Settings $settings)
    {
    }

    /** Counts one view, unless it is a program's or the address is not a path of this site. */
    public function count(string $path, string $referrer, string $ip, string $agent, string $host, int $now): bool
    {
        $path = (string) strtok($path, '?#');
        if (
            preg_match('#^/[\x21-\x7e]{0,299}$#D', $path) !== 1 || str_starts_with($path, '//')
            || $agent === '' || preg_match(self::ROBOTS, $agent) === 1
        ) {
            return false;
        }
        $from = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        // Moving between this site's own pages is not coming from somewhere.
        $from = $from === strtolower($host) || preg_match('/^[a-z0-9.-]{1,190}$/D', $from) !== 1 ? '' : $from;
        $day = $this->day($now);
        $seen = hash_hmac('sha256', $ip . '|' . $agent . '|' . strtolower($host), $this->salt($day));
        $new = $this->db->run('INSERT IGNORE INTO visitors_today (day, hash) VALUES (?, ?)', [$day, $seen])->rowCount() === 1;
        $this->db->run(
            'INSERT INTO visits (day, path, referrer, views, visitors) VALUES (?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE views = views + 1, visitors = visitors + VALUES(visitors)',
            [$day, $path, $from, $new ? 1 : 0],
        );

        return true;
    }

    /**
     * The last $days days to today: visitors and views each day, the pages and the sites visitors came from.
     *
     * @return array{days: list<array{day: string, visitors: int, views: int}>, visitors: int, views: int,
     *               pages: list<array{path: string, views: int, visitors: int}>, referrers: list<array{host: string, views: int}>}
     */
    public function summary(int $days, int $now): array
    {
        $since = $this->day($now, $days - 1);
        $byDay = [];
        $rows = $this->db->all(
            'SELECT day, SUM(visitors) AS visitors, SUM(views) AS views FROM visits WHERE day >= ? GROUP BY day',
            [$since],
        );
        foreach ($rows as $row) {
            $byDay[(string) $row['day']] = ['visitors' => (int) $row['visitors'], 'views' => (int) $row['views']];
        }
        $list = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $this->day($now, $i);
            $list[] = ['day' => $day] + ($byDay[$day] ?? ['visitors' => 0, 'views' => 0]);
        }
        $pages = $this->db->all(
            'SELECT path, SUM(views) AS views, SUM(visitors) AS visitors FROM visits WHERE day >= ?
             GROUP BY path ORDER BY views DESC, path LIMIT 20',
            [$since],
        );
        $referrers = $this->db->all(
            "SELECT referrer, SUM(views) AS views FROM visits WHERE day >= ? AND referrer <> ''
             GROUP BY referrer ORDER BY views DESC, referrer LIMIT 20",
            [$since],
        );

        return [
            'days' => $list,
            'visitors' => array_sum(array_column($list, 'visitors')),
            'views' => array_sum(array_column($list, 'views')),
            'pages' => array_map(static fn (array $row): array => [
                'path' => (string) $row['path'], 'views' => (int) $row['views'], 'visitors' => (int) $row['visitors'],
            ], $pages),
            'referrers' => array_map(static fn (array $row): array => [
                'host' => (string) $row['referrer'], 'views' => (int) $row['views'],
            ], $referrers),
        ];
    }

    /** The day $at falls on in the site's time zone, or $back days before it. */
    private function day(int $at, int $back = 0): string
    {
        try {
            $zone = new \DateTimeZone($this->settings->string('site.timezone', 'UTC'));
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->modify('-' . $back . ' days')->format('Y-m-d');
    }

    /** Today's salt. A new day gets a new one, and yesterday's visitors are forgotten with the old. */
    private function salt(string $day): string
    {
        $kept = $this->settings->get('stats.salt');
        if (is_array($kept) && ($kept['day'] ?? null) === $day && is_string($kept['salt'] ?? null)) {
            return $kept['salt'];
        }
        // ponytail: two first views at midnight may each make a salt; one visitor then counts twice that day.
        $salt = bin2hex(random_bytes(32));
        $this->settings->set('stats.salt', ['day' => $day, 'salt' => $salt]);
        $this->db->run('DELETE FROM visitors_today WHERE day < ?', [$day]);

        return $salt;
    }
}
