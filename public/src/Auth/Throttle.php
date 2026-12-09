<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Logger;
use Dotify\Lumos\Security\Crypto;

/**
 * Slows down password guessing: too many failures for one email address, or
 * from one IP address, within the window block further attempts for a while.
 * A database error here never locks people out: the check fails open and logs.
 */
final class Throttle
{
    public const WINDOW_MINUTES = 15;
    private const MAX_PER_EMAIL = 5;
    private const MAX_PER_IP = 30;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Logger $log,
    ) {
    }

    public function isBlocked(string $email, string $ip): bool
    {
        $ip = self::network($ip);
        try {
            $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_MINUTES * 60);
            $byEmail = (int) $this->db->value(
                'SELECT COUNT(*) FROM login_attempts WHERE email_hash = ? AND succeeded = 0 AND created_at >= ?',
                [$this->emailHash($email), $since],
            );
            $byIp = (int) $this->db->value(
                'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND succeeded = 0 AND created_at >= ?',
                [$ip, $since],
            );

            return $byEmail >= self::MAX_PER_EMAIL || $byIp >= self::MAX_PER_IP;
        } catch (\PDOException $exception) {
            $this->log->warning('Sign-in throttle unavailable', ['message' => $exception->getMessage()]);

            return false;
        }
    }

    public function record(string $email, string $ip, bool $succeeded): void
    {
        $ip = self::network($ip);
        try {
            $this->db->insert('login_attempts', [
                'email_hash' => $this->emailHash($email),
                'ip' => $ip,
                'succeeded' => $succeeded ? 1 : 0,
                'created_at' => Database::now(),
            ]);
            if ($succeeded) {
                // A success clears the failures for this address, not for the IP.
                $this->db->run(
                    'DELETE FROM login_attempts WHERE email_hash = ? AND succeeded = 0',
                    [$this->emailHash($email)],
                );
            }
            if (random_int(1, 100) === 1) {
                $this->db->run('DELETE FROM login_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
            }
        } catch (\PDOException $exception) {
            $this->log->warning('Sign-in attempt not recorded', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * What an address counts as: an IPv6 address by its /64, which one
     * customer usually holds whole, and an IPv4-mapped one as plain IPv4.
     */
    private static function network(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    private function emailHash(string $email): string
    {
        return bin2hex($this->crypto->hmac('login-email', Users::normaliseEmail($email)));
    }
}
