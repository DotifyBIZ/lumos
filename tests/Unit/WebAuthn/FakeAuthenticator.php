<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit\WebAuthn;

use Dotify\Lumos\Utils\Base64Url;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** A software authenticator with a real key, and a tiny CBOR encoder, so the tests exercise real signatures. */
final class FakeAuthenticator
{
    public const ORIGIN = 'https://example.com';
    public const RP_ID = 'example.com';

    private ?OpenSSLAsymmetricKey $pkey = null;
    private string $edSecret = '';
    private string $edPublic = '';
    public string $credentialId;

    public function __construct(public readonly string $kind)
    {
        $this->credentialId = random_bytes(32);
        if ($kind === 'eddsa') {
            $pair = sodium_crypto_sign_keypair();
            $this->edSecret = sodium_crypto_sign_secretkey($pair);
            $this->edPublic = sodium_crypto_sign_publickey($pair);

            return;
        }
        $config = $kind === 'es256'
            ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
            : ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        // Some hosts (Windows PHP builds) ship no openssl.cnf; an explicit minimal one makes key generation work everywhere.
        $cnf = sys_get_temp_dir() . '/lumos-test-openssl.cnf';
        file_put_contents($cnf, "[req]
default_bits = 2048
distinguished_name = dn
[dn]
");
        $key = openssl_pkey_new(['config' => $cnf] + $config);
        if ($key === false) {
            throw new RuntimeException('openssl cannot create a key');
        }
        $this->pkey = $key;
    }

    /** @return array{0: int, 1: string} the algorithm and COSE key bytes */
    public function coseKey(): array
    {
        if ($this->kind === 'eddsa') {
            return [-8, self::cose([1 => 1, 3 => -8, -1 => 6], [-2 => $this->edPublic])];
        }
        $details = openssl_pkey_get_details($this->pkey ?? throw new RuntimeException('no key')) ?: [];
        if ($this->kind === 'es256') {
            $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
            $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

            return [-7, self::cose([1 => 2, 3 => -7, -1 => 1], [-2 => $x, -3 => $y])];
        }

        return [-257, self::cose([1 => 3, 3 => -257], [-1 => $details['rsa']['n'], -2 => $details['rsa']['e']])];
    }

    /**
     * @param array<int, int> $ints integer-valued entries
     * @param array<int, string> $bytes byte-string entries
     */
    private static function cose(array $ints, array $bytes): string
    {
        $pairs = [];
        foreach ($ints as $key => $value) {
            $pairs[] = [self::i($key), self::i($value)];
        }
        foreach ($bytes as $key => $value) {
            $pairs[] = [self::i($key), self::b($value)];
        }

        return self::m($pairs);
    }

    public function sign(string $data): string
    {
        if ($this->kind === 'eddsa' && $this->edSecret !== '') {
            return sodium_crypto_sign_detached($data, $this->edSecret);
        }
        openssl_sign($data, $signature, $this->pkey ?? throw new RuntimeException('no key'), OPENSSL_ALGO_SHA256);

        return $signature;
    }

    /**
     * The JSON a browser would post after navigator.credentials.create().
     *
     * @param array<string, mixed> $o overrides: rpId, origin, clientType, flags, credId, rawId, cose, fmt, attStmt, authData
     * @return array<string, mixed>
     */
    public function registration(string $challenge, array $o = []): array
    {
        $credId = $o['credId'] ?? $this->credentialId;
        $cose = $o['cose'] ?? $this->coseKey()[1];
        $authData = $o['authData'] ?? self::authData(
            hash('sha256', $o['rpId'] ?? self::RP_ID, true),
            $o['flags'] ?? 0x45,
            0,
            $credId,
            $cose,
        );
        $attestation = self::m([
            [self::t('fmt'), self::t($o['fmt'] ?? 'none')],
            [self::t('attStmt'), $o['attStmt'] ?? self::m([])],
            [self::t('authData'), self::b($authData)],
        ]);

        return [
            'id' => Base64Url::encode($o['rawId'] ?? $credId),
            'rawId' => Base64Url::encode($o['rawId'] ?? $credId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode(self::clientData($o['clientType'] ?? 'webauthn.create', $challenge, $o)),
                'attestationObject' => Base64Url::encode($attestation),
                'transports' => ['internal', 'hybrid'],
            ],
        ];
    }

    /**
     * The JSON a browser would post after navigator.credentials.get().
     *
     * @param array<string, mixed> $o overrides: rpId, origin, crossOrigin, clientType, flags, signer
     * @return array<string, mixed>
     */
    public function assertion(string $challenge, int $signCount, array $o = []): array
    {
        $authData = self::authData(hash('sha256', $o['rpId'] ?? self::RP_ID, true), $o['flags'] ?? 0x05, $signCount);
        $clientData = self::clientData($o['clientType'] ?? 'webauthn.get', $challenge, $o);
        $signer = $o['signer'] ?? $this;

        return [
            'id' => Base64Url::encode($this->credentialId),
            'rawId' => Base64Url::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode($clientData),
                'authenticatorData' => Base64Url::encode($authData),
                'signature' => Base64Url::encode($signer->sign($authData . hash('sha256', $clientData, true))),
                'userHandle' => null,
            ],
        ];
    }

    /** @param array<string, mixed> $o */
    private static function clientData(string $type, string $challenge, array $o): string
    {
        return json_encode(
            [
                'type' => $type, 'challenge' => $challenge, 'origin' => $o['origin'] ?? self::ORIGIN,
                'crossOrigin' => $o['crossOrigin'] ?? false,
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    public static function authData(string $rpIdHash, int $flags, int $signCount, ?string $credId = null, ?string $cose = null): string
    {
        $data = $rpIdHash . chr($flags) . pack('N', $signCount);
        if ($credId !== null) {
            $data .= str_repeat("\0", 16) . pack('n', strlen($credId)) . $credId . ($cose ?? '');
        }

        return $data;
    }

    // --- CBOR encoding: each helper returns encoded bytes, so they nest freely. ---

    public static function i(int $value): string
    {
        return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
    }

    public static function b(string $bytes): string
    {
        return self::head(2, strlen($bytes)) . $bytes;
    }

    public static function t(string $text): string
    {
        return self::head(3, strlen($text)) . $text;
    }

    /** @param list<array{0: string, 1: string}> $pairs already-encoded key and value */
    public static function m(array $pairs): string
    {
        $out = self::head(5, count($pairs));
        foreach ($pairs as [$key, $value]) {
            $out .= $key . $value;
        }

        return $out;
    }

    private static function head(int $major, int $length): string
    {
        return match (true) {
            $length < 24 => chr(($major << 5) | $length),
            $length < 256 => chr(($major << 5) | 24) . chr($length),
            $length < 65536 => chr(($major << 5) | 25) . pack("n", $length),
            default => chr(($major << 5) | 26) . pack("N", $length),
        };
    }
}
