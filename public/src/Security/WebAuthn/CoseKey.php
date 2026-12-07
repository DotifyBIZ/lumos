<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

/** A credential public key in COSE form: ES256 (P-256), RS256 or EdDSA (Ed25519), nothing else. */
final class CoseKey
{
    public const ES256 = -7;
    public const RS256 = -257;
    public const EDDSA = -8;

    private function __construct(private readonly int $alg, private readonly string $material)
    {
    }

    /** @param array<array-key, mixed> $cose */
    public static function fromCbor(array $cose): self
    {
        $alg = $cose[3] ?? null;
        $kty = $cose[1] ?? null;
        if ($alg === self::ES256 && $kty === 2 && ($cose[-1] ?? null) === 1) {
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new WebAuthnException('Bad EC2 key coordinates');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
            $key = new self($alg, self::pem($der));
        } elseif ($alg === self::RS256 && $kty === 3) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (!is_string($n) || !is_string($e)) {
                throw new WebAuthnException('Bad RSA key');
            }
            $n = ltrim($n, "\0");
            $e = ltrim($e, "\0");
            // Only exponent 65537: with e = 1 a "signature" is just the padded digest, which anyone can make.
            if (strlen($n) < 256 || strlen($n) > 1024 || $e !== "\x01\x00\x01") {
                throw new WebAuthnException('RSA key not accepted');
            }
            $rsaKey = self::der(0x30, self::integer($n) . self::integer($e));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $rsaKey));
            $key = new self($alg, self::pem($der));
        } elseif ($alg === self::EDDSA && $kty === 1 && ($cose[-1] ?? null) === 6) {
            $x = $cose[-2] ?? null;
            if (!is_string($x) || strlen($x) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new WebAuthnException('Bad OKP key');
            }

            return new self($alg, $x);
        } else {
            throw new WebAuthnException('Unsupported COSE key');
        }
        if (openssl_pkey_get_public($key->material) === false) {
            throw new WebAuthnException('The public key is not valid');
        }

        return $key;
    }

    public function alg(): int
    {
        return $this->alg;
    }

    public function verify(string $data, string $signature): bool
    {
        if ($this->alg === self::EDDSA && $this->material !== '') {
            return strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($signature, $data, $this->material);
        }
        $key = openssl_pkey_get_public($this->material);

        return $key !== false && openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function integer(string $bytes): string
    {
        return self::der(0x02, (ord($bytes[0]) & 0x80) !== 0 ? "\0" . $bytes : $bytes);
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        $encoded = match (true) {
            $length < 128 => chr($length),
            $length < 256 => "\x81" . chr($length),
            default => "\x82" . pack('n', $length),
        };

        return chr($tag) . $encoded . $content;
    }
}
