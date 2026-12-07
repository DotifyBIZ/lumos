<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Utils\Base64Url;

/**
 * Encryption of secrets kept in the database (TOTP seeds, SMTP and Entra
 * passwords) and signatures for stateless tokens, all keyed from the app key in
 * lumos-config.php. Each purpose derives its own subkey, so a key never serves
 * two jobs.
 */
final class Crypto
{
    private const PREFIX = 'v1:';

    public function __construct(private readonly string $appKey)
    {
        if (strlen($appKey) !== 32) {
            throw new LumosException('The app key must be 32 bytes.');
        }
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->subkey('encrypt'));

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public function decrypt(string $payload): string
    {
        $raw = str_starts_with($payload, self::PREFIX) ? base64_decode(substr($payload, strlen(self::PREFIX)), true) : false;
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new LumosException('A stored secret is damaged.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->subkey('encrypt'),
        );
        if ($plain === false) {
            throw new LumosException('A stored secret cannot be decrypted with this app key.');
        }

        return $plain;
    }

    /** A keyed hash for the given purpose, as raw bytes. */
    public function hmac(string $purpose, string $data): string
    {
        return hash_hmac('sha256', $data, $this->subkey('hmac:' . $purpose), true);
    }

    /**
     * A tamper-proof token carrying a small payload and an expiry, for links and
     * public forms that cannot keep a session.
     *
     * @param array<string, mixed> $payload
     */
    public function sign(string $purpose, array $payload, int $ttlSeconds): string
    {
        $payload['exp'] = time() + $ttlSeconds;
        $body = Base64Url::encode(json_encode($payload, JSON_THROW_ON_ERROR));

        return $body . '.' . Base64Url::encode($this->hmac('signed:' . $purpose, $body));
    }

    /**
     * The payload of a token made by sign() for the same purpose, or null when
     * it was altered, made for another purpose, or has expired.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $purpose, string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$body, $signature] = $parts;
        $expected = Base64Url::encode($this->hmac('signed:' . $purpose, $body));
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $payload = json_decode(Base64Url::decode($body) ?? '', true);
        if (!is_array($payload) || !is_int($payload['exp'] ?? null) || $payload['exp'] < time()) {
            return null;
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * A URL-safe random string carrying the given number of random bytes.
     *
     * @param int<1, max> $bytes
     */
    public static function randomToken(int $bytes = 32): string
    {
        return Base64Url::encode(random_bytes($bytes));
    }

    private function subkey(string $purpose): string
    {
        return hash_hkdf('sha256', $this->appKey, 32, 'lumos:' . $purpose);
    }
}
