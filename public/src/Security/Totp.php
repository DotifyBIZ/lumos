<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use InvalidArgumentException;

/** Time-based one-time passwords (RFC 6238): SHA-1, 6 digits, 30 second steps, as every authenticator app expects. */
final class Totp
{
    private const PERIOD = 30;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new secret: 20 random bytes as unpadded base32. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function code(string $secret, int $timestamp): string
    {
        if ($timestamp < 0) {
            throw new InvalidArgumentException('The timestamp cannot be negative.');
        }

        return self::hotp(self::base32Decode($secret), intdiv($timestamp, self::PERIOD));
    }

    /**
     * The latest time step the code matches (this one or a neighbour), or null. A step at or before $lastUsedStep is
     * refused, so a code works once: the latest, because a code that also matches an earlier step would otherwise
     * claim that one and work again on the later one.
     */
    public static function verify(string $secret, string $code, int $timestamp, ?int $lastUsedStep = null): ?int
    {
        $key = self::base32Decode($secret);
        $code = str_replace(' ', '', $code);
        if (preg_match('/^[0-9]{6}$/', $code) !== 1) {
            return null;
        }
        $current = intdiv($timestamp, self::PERIOD);
        $matched = null;
        for ($step = $current - 1; $step <= $current + 1; $step++) {
            if ($step < 0 || ($lastUsedStep !== null && $step <= $lastUsedStep)) {
                continue;
            }
            if (hash_equals(self::hotp($key, $step), $code)) {
                $matched = $step;
            }
        }

        return $matched;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . rawurlencode($secret) . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=' . self::PERIOD;
    }

    /** RFC 4226 HOTP with dynamic truncation. */
    private static function hotp(string $key, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function base32Decode(string $secret): string
    {
        $secret = rtrim(strtoupper(str_replace(' ', '', $secret)), '=');
        if ($secret === '' || preg_match('/^[A-Z2-7]+$/', $secret) !== 1) {
            throw new InvalidArgumentException('The secret is not valid base32.');
        }
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }
}
