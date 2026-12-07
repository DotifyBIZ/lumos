<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

/** What to store after a successful registration. */
final class RegisteredCredential
{
    /**
     * @param string $id base64url credential id
     * @param string $publicKey the raw COSE key bytes, passed back to verifyAuthentication()
     * @param string $aaguid hex
     * @param list<string> $transports
     */
    public function __construct(
        public readonly string $id,
        public readonly string $publicKey,
        public readonly int $signCount,
        public readonly string $aaguid,
        public readonly bool $backupEligible,
        public readonly bool $backedUp,
        public readonly array $transports,
        public readonly int $algorithm,
    ) {
    }
}
