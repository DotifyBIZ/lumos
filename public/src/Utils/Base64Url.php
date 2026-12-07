<?php

declare(strict_types=1);

namespace Dotify\Lumos\Utils;

/** Base64 with the URL-safe alphabet and no padding (RFC 4648 §5), as WebAuthn and JWT use it. */
final class Base64Url
{
    public static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** The decoded bytes, or null when the input is not base64url. */
    public static function decode(string $data): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $data) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
