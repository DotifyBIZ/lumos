<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

/** One-time recovery codes such as "k7m2x-9qw4e". Callers store them hashed with Crypto::hmac. */
final class RecoveryCodes
{
    private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    /**
     * @param int<1, max> $count
     * @return list<string>
     */
    public static function generate(int $count = 10): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $chars = '';
            for ($j = 0; $j < 10; $j++) {
                $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[] = substr($chars, 0, 5) . '-' . substr($chars, 5);
        }

        return $codes;
    }

    /** The code as it is stored and compared (lowercase, no spaces or dashes), or '' when it holds anything else. */
    public static function normalise(string $code): string
    {
        $code = strtolower((string) preg_replace('/[\s-]/', '', $code));

        return preg_match('/^[' . self::ALPHABET . ']*$/', $code) === 1 ? $code : '';
    }
}
