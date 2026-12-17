<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Security\WebAuthn\AuthenticatorData;
use Dotify\Lumos\Security\WebAuthn\Cbor;
use Dotify\Lumos\Security\WebAuthn\CoseKey;
use Dotify\Lumos\Security\WebAuthn\WebAuthn;
use Dotify\Lumos\Security\WebAuthn\WebAuthnException;
use Dotify\Lumos\Tests\Unit\WebAuthn\FakeAuthenticator as Fake;
use Dotify\Lumos\Utils\Base64Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebAuthnTest extends TestCase
{
    private const CHALLENGE = 'Y2hhbGxlbmdlLWNoYWxsZW5nZQ';

    private WebAuthn $webAuthn;

    protected function setUp(): void
    {
        $this->webAuthn = new WebAuthn(Fake::RP_ID, 'Example', Fake::ORIGIN);
    }

    /** @return array<string, array{string, int}> */
    public static function algorithms(): array
    {
        return ['ES256' => ['es256', -7], 'RS256' => ['rs256', -257], 'EdDSA' => ['eddsa', -8]];
    }

    #[DataProvider('algorithms')]
    public function testRegistersAndAuthenticates(string $kind, int $alg): void
    {
        $fake = new Fake($kind);
        $registered = $this->webAuthn->verifyRegistration($fake->registration(self::CHALLENGE), self::CHALLENGE, true);

        self::assertSame(Base64Url::encode($fake->credentialId), $registered->id);
        self::assertSame($alg, $registered->algorithm);
        self::assertSame($fake->coseKey()[1], $registered->publicKey);
        self::assertSame(0, $registered->signCount);
        self::assertSame(str_repeat('0', 32), $registered->aaguid);
        self::assertFalse($registered->backupEligible);
        self::assertSame(['internal', 'hybrid'], $registered->transports);

        $key = $registered->publicKey;
        $count = $this->webAuthn->verifyAuthentication($fake->assertion(self::CHALLENGE, 5), self::CHALLENGE, $key, 0, true);
        self::assertSame(5, $count);
        $count = $this->webAuthn->verifyAuthentication($fake->assertion(self::CHALLENGE, 6), self::CHALLENGE, $key, 5, true);
        self::assertSame(6, $count);
    }

    public function testReportsBackupFlags(): void
    {
        $fake = new Fake('es256');
        $registered = $this->webAuthn->verifyRegistration($fake->registration(self::CHALLENGE, ['flags' => 0x5d]), self::CHALLENGE, true);

        self::assertTrue($registered->backupEligible);
        self::assertTrue($registered->backedUp);
    }

    public function testAcceptsPackedAttestationWithoutCheckingIt(): void
    {
        $fake = new Fake('es256');
        $stmt = Fake::m([[Fake::t('alg'), Fake::i(-7)], [Fake::t('sig'), Fake::b('whatever')]]);
        $registered = $this->webAuthn->verifyRegistration(
            $fake->registration(self::CHALLENGE, ['fmt' => 'packed', 'attStmt' => $stmt]),
            self::CHALLENGE,
            false,
        );

        self::assertSame(-7, $registered->algorithm);
    }

    public function testRejectsStatementOnFmtNone(): void
    {
        $fake = new Fake('es256');
        $stmt = Fake::m([[Fake::t('x'), Fake::i(1)]]);

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['attStmt' => $stmt]));
    }

    public function testBuildsOptions(): void
    {
        $options = $this->webAuthn->registrationOptions("\x01\x02", 'ann', 'Ann', self::CHALLENGE, ['AAAA']);

        self::assertSame(['id' => 'example.com', 'name' => 'Example'], $options['rp']);
        self::assertSame(['id' => 'AQI', 'name' => 'ann', 'displayName' => 'Ann'], $options['user']);
        self::assertSame(self::CHALLENGE, $options['challenge']);
        self::assertSame([['type' => 'public-key', 'id' => 'AAAA']], $options['excludeCredentials']);
        self::assertSame('none', $options['attestation']);
        self::assertSame(120000, $options['timeout']);
        self::assertSame([-8, -7, -257], array_column((array) $options['pubKeyCredParams'], 'alg'));

        $auth = $this->webAuthn->authenticationOptions(self::CHALLENGE, ['AAAA']);
        self::assertSame('example.com', $auth['rpId']);
        self::assertSame([['type' => 'public-key', 'id' => 'AAAA']], $auth['allowCredentials']);
        self::assertSame('preferred', $auth['userVerification']);
        self::assertSame('required', $this->webAuthn->authenticationOptions(self::CHALLENGE, [], 'required')['userVerification']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badCeremonies(): array
    {
        return [
            'wrong origin' => [['origin' => 'https://evil.example']],
            'origin with port' => [['origin' => 'https://example.com:8443']],
            'wrong rp id hash' => [['rpId' => 'evil.example']],
            'user presence missing' => [['flags' => 0x40 | 0x04]],
            'backed up but not eligible' => [['flags' => 0x40 | 0x10 | 0x05]],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('badCeremonies')]
    public function testRegistrationRefusesBadCeremony(array $override): void
    {
        $this->assertRegistrationFails((new Fake('es256'))->registration(self::CHALLENGE, $override));
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('badCeremonies')]
    public function testAuthenticationRefusesBadCeremony(array $override): void
    {
        $fake = new Fake('es256');
        // The same flags without AT: an assertion carries no attested credential, and with AT it would fail on that.
        $override['flags'] = (int) ($override['flags'] ?? 0x05) & ~0x40;

        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 1, $override));
    }

    public function testRefusesWrongChallenge(): void
    {
        $fake = new Fake('es256');

        $this->assertRegistrationFails($fake->registration('b3RoZXI'));
        $this->assertAuthenticationFails($fake, $fake->assertion('b3RoZXI', 1));
        // A lost session leaves an empty challenge, which must not match an empty one.
        $this->assertRegistrationFails($fake->registration(''), true, '');
        $this->assertAuthenticationFails($fake, $fake->assertion('', 1), '');
    }

    public function testRefusesWrongClientDataType(): void
    {
        $fake = new Fake('es256');

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['clientType' => 'webauthn.get']));
        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 1, ['clientType' => 'webauthn.create']));
    }

    public function testRefusesCrossOrigin(): void
    {
        $fake = new Fake('es256');

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['crossOrigin' => true]));
        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 1, ['crossOrigin' => true]));
    }

    public function testUserVerificationRequiredButMissing(): void
    {
        $fake = new Fake('es256');

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['flags' => 0x41]), true);
        $uvOptional = $this->webAuthn->verifyRegistration($fake->registration(self::CHALLENGE, ['flags' => 0x41]), self::CHALLENGE, false);
        self::assertSame(-7, $uvOptional->algorithm);
        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 1, ['flags' => 0x01]), self::CHALLENGE, true);
        self::assertSame(1, $this->verify($fake, $fake->assertion(self::CHALLENGE, 1, ['flags' => 0x01]), 0, false));
    }

    public function testRefusesTamperedAuthenticatorData(): void
    {
        $fake = new Fake('es256');
        $assertion = $fake->assertion(self::CHALLENGE, 1);
        $authData = (string) Base64Url::decode($assertion['response']['authenticatorData']);
        $authData[36] = chr(ord($authData[36]) ^ 0x01);
        $assertion['response']['authenticatorData'] = Base64Url::encode($authData);

        $this->assertAuthenticationFails($fake, $assertion);
    }

    public function testRefusesTamperedClientDataJson(): void
    {
        $fake = new Fake('es256');
        $assertion = $fake->assertion(self::CHALLENGE, 1);
        $assertion['response']['clientDataJSON'] = Base64Url::encode(Base64Url::decode($assertion['response']['clientDataJSON']) . ' ');

        $this->assertAuthenticationFails($fake, $assertion);
    }

    #[DataProvider('algorithms')]
    public function testRefusesSignatureFromAnotherKey(string $kind): void
    {
        $fake = new Fake($kind);
        $attacker = new Fake($kind);
        $attacker->credentialId = $fake->credentialId;

        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 1, ['signer' => $attacker]));
    }

    public function testRefusesSignCountRegression(): void
    {
        $fake = new Fake('es256');

        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 5), self::CHALLENGE, true, 5);
        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 4), self::CHALLENGE, true, 5);
        // A count that drops back to zero is a clone too: storing 0 would switch the check off for good.
        $this->assertAuthenticationFails($fake, $fake->assertion(self::CHALLENGE, 0), self::CHALLENGE, true, 9);
        // Authenticators that never count stay at zero and are accepted.
        self::assertSame(0, $this->verify($fake, $fake->assertion(self::CHALLENGE, 0), 0, true));
        self::assertSame(3, $this->verify($fake, $fake->assertion(self::CHALLENGE, 3), 0, true));
    }

    public function testRefusesUnsupportedAlgorithm(): void
    {
        $fake = new Fake('es256');
        $cose = Fake::m([
            [Fake::i(1), Fake::i(2)], [Fake::i(3), Fake::i(-35)], [Fake::i(-1), Fake::i(2)],
            [Fake::i(-2), Fake::b(str_repeat('a', 32))], [Fake::i(-3), Fake::b(str_repeat('b', 32))],
        ]);

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['cose' => $cose]));
    }

    public function testRefusesEcPointNotOnCurve(): void
    {
        $cose = Fake::m([
            [Fake::i(1), Fake::i(2)], [Fake::i(3), Fake::i(-7)], [Fake::i(-1), Fake::i(1)],
            [Fake::i(-2), Fake::b(str_repeat("\x01", 32))], [Fake::i(-3), Fake::b(str_repeat("\x02", 32))],
        ]);

        $this->assertRegistrationFails((new Fake('es256'))->registration(self::CHALLENGE, ['cose' => $cose]));
    }

    public function testRefusesRawIdThatDiffersFromAttestedId(): void
    {
        $fake = new Fake('es256');
        $other = random_bytes(32);

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['rawId' => $other, 'credId' => $fake->credentialId]));
        $credential = $fake->registration(self::CHALLENGE);
        $credential['id'] = Base64Url::encode($other);
        $this->assertRegistrationFails($credential);
    }

    public function testRefusesWrongType(): void
    {
        $fake = new Fake('es256');
        $credential = $fake->registration(self::CHALLENGE);
        $credential['type'] = 'password';

        $this->assertRegistrationFails($credential);
    }

    public function testRefusesCredentialIdOf1024Bytes(): void
    {
        $fake = new Fake('es256');
        $id = str_repeat('a', 1024);

        $this->assertRegistrationFails($fake->registration(self::CHALLENGE, ['credId' => $id]));
        $registered = $this->webAuthn->verifyRegistration(
            $fake->registration(self::CHALLENGE, ['credId' => str_repeat('a', 1023)]),
            self::CHALLENGE,
            true,
        );
        self::assertSame(Base64Url::encode(str_repeat('a', 1023)), $registered->id);
    }

    public function testRefusesAuthenticatorDataWithTrailingBytes(): void
    {
        $hash = hash('sha256', Fake::RP_ID, true);

        $this->expectException(WebAuthnException::class);
        AuthenticatorData::parse(Fake::authData($hash, 0x05, 1) . 'x');
    }

    public function testParsesExtensionsAndRefusesTruncation(): void
    {
        $hash = hash('sha256', Fake::RP_ID, true);
        $parsed = AuthenticatorData::parse(Fake::authData($hash, 0x85, 9) . Fake::m([[Fake::t('hmac-secret'), "\xf5"]]));
        self::assertSame(9, $parsed->signCount);
        self::assertTrue($parsed->userPresent());

        $this->expectException(WebAuthnException::class);
        AuthenticatorData::parse(substr(Fake::authData($hash, 0x05, 1), 0, 36));
    }

    public function testRefusesAttestedDataWithTruncatedKey(): void
    {
        $fake = new Fake('es256');
        $authData = Fake::authData(hash('sha256', Fake::RP_ID, true), 0x45, 0, $fake->credentialId, substr($fake->coseKey()[1], 0, 20));

        $this->expectException(WebAuthnException::class);
        AuthenticatorData::parse($authData);
    }

    public function testCoseKeyRefusesMalformedKeys(): void
    {
        foreach (
            [[], [1 => 2, 3 => -7, -1 => 1, -2 => 'short', -3 => 'short'], [1 => 1, 3 => -8, -1 => 6, -2 => 'short'],
            [1 => 3, 3 => -257, -1 => 'tiny', -2 => "\x01\x00\x01"],
            // Exponents other than 65537: e = 1 would make any padded digest a valid signature.
            [1 => 3, 3 => -257, -1 => str_repeat("\xC5", 256), -2 => "\x01"],
            [1 => 3, 3 => -257, -1 => str_repeat("\xC5", 256), -2 => "\x01\x00\x00"]] as $cose
        ) {
            try {
                CoseKey::fromCbor($cose);
                self::fail('Expected an exception');
            } catch (WebAuthnException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsGarbageSignatures(): void
    {
        foreach (['es256', 'rs256', 'eddsa'] as $kind) {
            $fake = new Fake($kind);
            $key = CoseKey::fromCbor((array) Cbor::decode($fake->coseKey()[1]));

            self::assertTrue($key->verify('data', $fake->sign('data')));
            self::assertFalse($key->verify('data', ''));
            self::assertFalse($key->verify('data', 'garbage'));
            self::assertFalse($key->verify('other', $fake->sign('data')));
        }
    }

    /** @param array<array-key, mixed> $credential */
    private function assertRegistrationFails(array $credential, bool $requireUv = true, string $challenge = self::CHALLENGE): void
    {
        try {
            $this->webAuthn->verifyRegistration($credential, $challenge, $requireUv);
            self::fail('Registration should have failed');
        } catch (WebAuthnException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<array-key, mixed> $assertion */
    private function assertAuthenticationFails(
        Fake $fake,
        array $assertion,
        string $challenge = self::CHALLENGE,
        bool $requireUv = true,
        int $storedCount = 0,
    ): void {
        try {
            $this->webAuthn->verifyAuthentication($assertion, $challenge, $fake->coseKey()[1], $storedCount, $requireUv);
            self::fail('Authentication should have failed');
        } catch (WebAuthnException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<array-key, mixed> $assertion */
    private function verify(Fake $fake, array $assertion, int $storedCount, bool $requireUv): int
    {
        return $this->webAuthn->verifyAuthentication($assertion, self::CHALLENGE, $fake->coseKey()[1], $storedCount, $requireUv);
    }
}
