<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Logger;

/**
 * Keeps scripts from filling the site with comments and form messages, with no captcha: besides the field people
 * never see and the time a form takes to fill in, one address sends at most a few in a while, and text with link
 * markup, which people do not type, is taken for spam. Addresses are kept only as keyed hashes, for a day.
 * A database error here never stops people: the check fails open and logs.
 */
final class Spam
{
    public const WINDOW_MINUTES = 10;
    public const MAX_SENT = 5;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Logger $log,
    ) {
    }

    /** Whether this address has sent as much of this kind (comment, form) as it may for now. */
    public function busy(string $kind, string $ip, int $max = self::MAX_SENT): bool
    {
        try {
            $sent = (int) $this->db->value(
                'SELECT COUNT(*) FROM sends WHERE kind = ? AND source = ? AND created_at >= ?',
                [$kind, $this->source($ip), gmdate('Y-m-d H:i:s', time() - self::WINDOW_MINUTES * 60)],
            );

            return $sent >= $max;
        } catch (\PDOException $exception) {
            $this->log->warning('Spam check unavailable', ['message' => $exception->getMessage()]);

            return false;
        }
    }

    public function sent(string $kind, string $ip): void
    {
        try {
            $this->db->insert('sends', ['kind' => $kind, 'source' => $this->source($ip), 'created_at' => Database::now()]);
            if (random_int(1, 50) === 1) {
                $this->db->run('DELETE FROM sends WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
            }
        } catch (\PDOException $exception) {
            $this->log->warning('Send not recorded', ['message' => $exception->getMessage()]);
        }
    }

    /** Whether any of the texts holds link markup: HTML or forum code, which only scripts send to a plain form. */
    public static function linked(string ...$texts): bool
    {
        return preg_match('~<a\s[^>]*href|\[url[=\]]|\[link[=\]]~i', implode("\n", $texts)) === 1;
    }

    private function source(string $ip): string
    {
        return bin2hex($this->crypto->hmac('send-source', Throttle::network($ip)));
    }
}
