<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

use Dotify\Lumos\Utils\Base64Url;
use JsonException;

/**
 * Passkey registration and sign-in for one relying party. Challenges and credential ids travel as base64url strings.
 * Callers keep the challenge server-side (single use, short lived) and the RegisteredCredential in the database.
 *
 * What the checks here cannot do, so the caller must:
 * - As a second factor, look the credential up among the passkeys of the user who gave the password, never all of
 *   them: otherwise someone with the password passes with a passkey of their own.
 * - Keep credential ids unique across all users (a unique index). With attestation "none" anyone can register any id,
 *   a victim's included, and ids are public through allowCredentials.
 * - Without a username, take the user from the credential's row, and refuse a userHandle that names someone else.
 * - Treat the aaguid as unverified: it says which authenticator model claims to be, nothing more.
 */
final class WebAuthn
{
    public function __construct(
        private readonly string $rpId,
        private readonly string $rpName,
        private readonly string $origin,
    ) {
    }

    /**
     * @param list<string> $excludeCredentialIds base64url ids
     * @return array<string, mixed>
     */
    public function registrationOptions(
        string $userHandle,
        string $userName,
        string $displayName,
        string $challenge,
        array $excludeCredentialIds,
    ): array {
        $exclude = [];
        foreach ($excludeCredentialIds as $id) {
            $exclude[] = ['type' => 'public-key', 'id' => $id];
        }

        return [
            'rp' => ['id' => $this->rpId, 'name' => $this->rpName],
            'user' => ['id' => Base64Url::encode($userHandle), 'name' => $userName, 'displayName' => $displayName],
            'challenge' => $challenge,
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => CoseKey::EDDSA],
                ['type' => 'public-key', 'alg' => CoseKey::ES256],
                ['type' => 'public-key', 'alg' => CoseKey::RS256],
            ],
            'excludeCredentials' => $exclude,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
            'timeout' => 120000,
        ];
    }

    /**
     * @param list<string> $allowCredentialIds base64url ids
     * @param 'required'|'preferred' $userVerification "required" where the server will require it, so the browser asks
     *     for the PIN or the fingerprint instead of failing afterwards
     * @return array<string, mixed>
     */
    public function authenticationOptions(string $challenge, array $allowCredentialIds, string $userVerification = 'preferred'): array
    {
        $allow = [];
        foreach ($allowCredentialIds as $id) {
            $allow[] = ['type' => 'public-key', 'id' => $id];
        }

        return [
            'rpId' => $this->rpId,
            'challenge' => $challenge,
            'allowCredentials' => $allow,
            'userVerification' => $userVerification,
            'timeout' => 120000,
        ];
    }

    /** @param array<array-key, mixed> $credential the JSON the browser posted */
    public function verifyRegistration(array $credential, string $expectedChallenge, bool $requireUserVerification): RegisteredCredential
    {
        $response = $this->envelope($credential);
        $this->checkClientData($this->bytes($response, 'clientDataJSON'), 'webauthn.create', $expectedChallenge);

        $attestation = Cbor::decode($this->bytes($response, 'attestationObject'));
        if (
            !is_array($attestation) || !is_string($attestation['fmt'] ?? null) || !is_string($attestation['authData'] ?? null)
            || !is_array($attestation['attStmt'] ?? null)
        ) {
            throw new WebAuthnException('Malformed attestation object');
        }
        if ($attestation['fmt'] === 'none' && $attestation['attStmt'] !== []) {
            throw new WebAuthnException('Attestation statement must be empty for fmt none');
        }
        // We ask for attestation "none", so a statement from packed, fido-u2f and the rest is deliberately not verified:
        // passkeys are trusted on possession of the key, not on the authenticator model.
        $data = AuthenticatorData::parse($attestation['authData']);
        $this->checkAuthData($data, $requireUserVerification);

        $rawId = Base64Url::decode((string) $credential['rawId']);
        if (
            $data->credentialId === null || $data->credentialPublicKey === null || $data->credentialKey === null
            || $data->aaguid === null || $rawId === null || !hash_equals($data->credentialId, $rawId)
        ) {
            throw new WebAuthnException('Credential id does not match the attested one');
        }
        $key = CoseKey::fromCbor($data->credentialKey);

        $transports = [];
        $given = $response['transports'] ?? [];
        if (is_array($given)) {
            foreach (array_slice($given, 0, 16) as $transport) {
                if (is_string($transport) && preg_match('/^[a-z-]{1,16}$/', $transport) === 1) {
                    $transports[] = $transport;
                }
            }
        }

        return new RegisteredCredential(
            Base64Url::encode($data->credentialId),
            $data->credentialPublicKey,
            $data->signCount,
            $data->aaguid,
            $data->backupEligible(),
            $data->backedUp(),
            $transports,
            $key->alg(),
        );
    }

    /**
     * @param array<array-key, mixed> $assertion the JSON the browser posted
     * @param string $publicKey RegisteredCredential::$publicKey
     * @return int the new sign count to store
     */
    public function verifyAuthentication(
        array $assertion,
        string $expectedChallenge,
        string $publicKey,
        int $storedSignCount,
        bool $requireUserVerification,
    ): int {
        $response = $this->envelope($assertion);
        $clientData = $this->bytes($response, 'clientDataJSON');
        $this->checkClientData($clientData, 'webauthn.get', $expectedChallenge);

        $authData = $this->bytes($response, 'authenticatorData');
        $data = AuthenticatorData::parse($authData);
        $this->checkAuthData($data, $requireUserVerification);

        $cose = Cbor::decode($publicKey);
        if (!is_array($cose)) {
            throw new WebAuthnException('Stored public key is damaged');
        }
        $key = CoseKey::fromCbor($cose);
        if (!$key->verify($authData . hash('sha256', $clientData, true), $this->bytes($response, 'signature'))) {
            throw new WebAuthnException('Signature does not verify');
        }
        // Spec 7.2: once either count is non-zero the new one must be higher, so a clone that reports 0 is caught too.
        if (($data->signCount !== 0 || $storedSignCount !== 0) && $data->signCount <= $storedSignCount) {
            throw new WebAuthnException('Sign count did not increase: possible cloned authenticator');
        }

        return $data->signCount;
    }

    /**
     * @param array<array-key, mixed> $credential
     * @return array<array-key, mixed> the response member
     */
    private function envelope(array $credential): array
    {
        $response = $credential['response'] ?? null;
        if (
            ($credential['type'] ?? null) !== 'public-key' || !is_array($response)
            || !is_string($credential['id'] ?? null) || !is_string($credential['rawId'] ?? null)
            || !hash_equals($credential['rawId'], $credential['id'])
        ) {
            throw new WebAuthnException('Malformed credential');
        }

        return $response;
    }

    /** @param array<array-key, mixed> $response */
    private function bytes(array $response, string $field): string
    {
        $value = $response[$field] ?? null;
        $bytes = is_string($value) ? Base64Url::decode($value) : null;
        if ($bytes === null || $bytes === '') {
            throw new WebAuthnException("Field $field is missing or not base64url");
        }

        return $bytes;
    }

    private function checkClientData(string $json, string $type, string $expectedChallenge): void
    {
        try {
            $clientData = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new WebAuthnException('clientDataJSON is not JSON');
        }
        if (!is_array($clientData) || ($clientData['type'] ?? null) !== $type) {
            throw new WebAuthnException('Wrong clientData type');
        }
        $challenge = $clientData['challenge'] ?? null;
        if ($expectedChallenge === '' || !is_string($challenge) || !hash_equals($expectedChallenge, $challenge)) {
            throw new WebAuthnException('Challenge mismatch');
        }
        if (($clientData['origin'] ?? null) !== $this->origin) {
            throw new WebAuthnException('Origin mismatch');
        }
        if (($clientData['crossOrigin'] ?? false) !== false) {
            throw new WebAuthnException('Cross-origin ceremony refused');
        }
    }

    private function checkAuthData(AuthenticatorData $data, bool $requireUserVerification): void
    {
        if (!hash_equals(hash('sha256', $this->rpId, true), $data->rpIdHash)) {
            throw new WebAuthnException('RP id hash mismatch');
        }
        if (!$data->userPresent()) {
            throw new WebAuthnException('User presence missing');
        }
        if ($requireUserVerification && !$data->userVerified()) {
            throw new WebAuthnException('User verification missing');
        }
        if ($data->backedUp() && !$data->backupEligible()) {
            throw new WebAuthnException('Backed up but not backup eligible');
        }
    }
}
