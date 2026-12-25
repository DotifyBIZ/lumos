<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

/**
 * A password hash a WordPress site kept, which an imported account signs in with once: then Lumos stores its own and
 * forgets this one (Users, Members). WordPress 6.8's bcrypt of an HMAC, plain bcrypt, phpass's portable hashes
 * ($P$, $H$) and the md5 of very old sites; any other hash is not usable, and its account sets a password by mail.
 */
final class LegacyHash
{
    private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function usable(string $hash): bool
    {
        return self::kind($hash) !== null;
    }

    public static function verify(string $password, string $hash): bool
    {
        return match (self::kind($hash)) {
            'wp' => password_verify(base64_encode(hash_hmac('sha384', $password, 'wp-sha384', true)), substr($hash, 3)),
            'bcrypt' => password_verify($password, $hash),
            'phpass' => hash_equals($hash, self::phpass($password, $hash)),
            'md5' => hash_equals($hash, md5($password)),
            default => false,
        };
    }

    private static function kind(string $hash): ?string
    {
        return match (true) {
            preg_match('#^\$wp\$2[aby]\$\d\d\$[./A-Za-z0-9]{53}$#', $hash) === 1 => 'wp',
            preg_match('#^\$2[aby]\$\d\d\$[./A-Za-z0-9]{53}$#', $hash) === 1 => 'bcrypt',
            // As phpass, 2^7 to 2^30 rounds.
            preg_match('#^\$[PH]\$[5-9A-S][./A-Za-z0-9]{30}$#', $hash) === 1 => 'phpass',
            preg_match('/^[a-f0-9]{32}$/', $hash) === 1 => 'md5',
            default => null,
        };
    }

    /** phpass's portable hash (WordPress's class-phpass.php, crypt_private) of the password with this hash's salt. */
    private static function phpass(string $password, string $setting): string
    {
        $count = 1 << strpos(self::ITOA64, $setting[3]);
        $salt = substr($setting, 4, 8);
        $hash = md5($salt . $password, true);
        do {
            $hash = md5($hash . $password, true);
        } while (--$count);

        return substr($setting, 0, 12) . self::encode64($hash, 16);
    }

    private static function encode64(string $input, int $count): string
    {
        $output = '';
        $i = 0;
        do {
            $value = ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3f];
            if ($i < $count) {
                $value |= ord($input[$i]) << 8;
            }
            $output .= self::ITOA64[($value >> 6) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            if ($i < $count) {
                $value |= ord($input[$i]) << 16;
            }
            $output .= self::ITOA64[($value >> 12) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            $output .= self::ITOA64[($value >> 18) & 0x3f];
        } while ($i < $count);

        return $output;
    }
}
