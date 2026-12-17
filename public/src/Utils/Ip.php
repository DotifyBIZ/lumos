<?php

declare(strict_types=1);

namespace Dotify\Lumos\Utils;

/** IPv4 and IPv6 address matching against single addresses and CIDR ranges. */
final class Ip
{
    /** @param list<string> $ranges */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::matches($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $ip, string $range): bool
    {
        $range = trim($range);
        if (!self::isValid($ip) || !self::isValidRange($range)) {
            return false;
        }
        $slash = strpos($range, '/');
        $address = inet_pton($ip);
        $network = inet_pton($slash === false ? $range : substr($range, 0, $slash));
        if ($address === false || $network === false || strlen($address) !== strlen($network)) {
            return false;
        }
        $bits = $slash === false ? strlen($address) * 8 : (int) substr($range, $slash + 1);

        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    public static function isValid(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    /** True for "203.0.113.7", "2001:db8::/32" and the like. */
    public static function isValidRange(string $value): bool
    {
        $value = trim($value);
        if (!str_contains($value, '/')) {
            return self::isValid($value);
        }
        [$subnet, $bits] = explode('/', $value, 2);
        if (!self::isValid($subnet) || !ctype_digit($bits)) {
            return false;
        }
        $max = str_contains($subnet, ':') ? 128 : 32;

        return (int) $bits <= $max;
    }
}
