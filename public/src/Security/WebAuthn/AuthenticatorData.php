<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

/** The authenticator data structure of WebAuthn §6.1, parsed strictly. */
final class AuthenticatorData
{
    private const UP = 0x01;
    private const UV = 0x04;
    private const BE = 0x08;
    private const BS = 0x10;
    private const AT = 0x40;
    private const ED = 0x80;

    /**
     * @param array<array-key, mixed>|null $credentialKey the decoded COSE key
     */
    private function __construct(
        public readonly string $rpIdHash,
        public readonly int $flags,
        public readonly int $signCount,
        public readonly ?string $aaguid,
        public readonly ?string $credentialId,
        public readonly ?string $credentialPublicKey,
        public readonly ?array $credentialKey,
    ) {
    }

    public static function parse(string $raw): self
    {
        if (strlen($raw) < 37) {
            throw new WebAuthnException('Authenticator data too short');
        }
        $flags = ord($raw[32]);
        $signCount = (int) (unpack('N', substr($raw, 33, 4))[1] ?? 0);
        $offset = 37;
        $aaguid = $credentialId = $keyBytes = $key = null;

        if (($flags & self::AT) !== 0) {
            if (strlen($raw) < $offset + 18) {
                throw new WebAuthnException('Attested credential data truncated');
            }
            $aaguid = bin2hex(substr($raw, $offset, 16));
            $idLength = (int) (unpack('n', substr($raw, $offset + 16, 2))[1] ?? 0);
            $offset += 18;
            if ($idLength < 1 || $idLength > 1023 || strlen($raw) < $offset + $idLength) {
                throw new WebAuthnException('Credential id length not accepted');
            }
            $credentialId = substr($raw, $offset, $idLength);
            $offset += $idLength;
            $start = $offset;
            $key = Cbor::decodeFirst($raw, $offset);
            if (!is_array($key)) {
                throw new WebAuthnException('Credential public key is not a map');
            }
            $keyBytes = substr($raw, $start, $offset - $start);
        }
        if (($flags & self::ED) !== 0) {
            Cbor::decodeFirst($raw, $offset);
        }
        if ($offset !== strlen($raw)) {
            throw new WebAuthnException('Authenticator data has trailing bytes');
        }

        return new self(substr($raw, 0, 32), $flags, $signCount, $aaguid, $credentialId, $keyBytes, $key);
    }

    public function userPresent(): bool
    {
        return ($this->flags & self::UP) !== 0;
    }

    public function userVerified(): bool
    {
        return ($this->flags & self::UV) !== 0;
    }

    public function backupEligible(): bool
    {
        return ($this->flags & self::BE) !== 0;
    }

    public function backedUp(): bool
    {
        return ($this->flags & self::BS) !== 0;
    }

    public function hasAttestedCredential(): bool
    {
        return ($this->flags & self::AT) !== 0;
    }
}
