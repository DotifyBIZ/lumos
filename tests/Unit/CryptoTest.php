<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Utils\Base64Url;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    public function testEncryptsAndDecrypts(): void
    {
        $crypto = new Crypto(random_bytes(32));
        $payload = $crypto->encrypt('JBSWY3DPEHPK3PXP');

        self::assertStringStartsWith('v1:', $payload);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $payload);
        self::assertSame('JBSWY3DPEHPK3PXP', $crypto->decrypt($payload));
    }

    public function testRefusesAnotherKeysCiphertext(): void
    {
        $payload = (new Crypto(random_bytes(32)))->encrypt('secret');

        $this->expectException(LumosException::class);
        (new Crypto(random_bytes(32)))->decrypt($payload);
    }

    public function testRefusesTamperedCiphertext(): void
    {
        $crypto = new Crypto(random_bytes(32));
        $raw = (string) base64_decode(substr($crypto->encrypt('secret'), 3), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);

        $this->expectException(LumosException::class);
        $crypto->decrypt('v1:' . base64_encode($raw));
    }

    public function testSignedTokensAreBoundToTheirPurposeAndExpire(): void
    {
        $crypto = new Crypto(random_bytes(32));
        $token = $crypto->sign('form', ['form' => 'contact'], 60);

        self::assertSame('contact', $crypto->verify('form', $token)['form'] ?? null);
        self::assertNull($crypto->verify('login-link', $token));
        self::assertNull($crypto->verify('form', $token . 'x'));
        self::assertNull($crypto->verify('form', $crypto->sign('form', [], -1)));
    }

    public function testBase64UrlRoundTripsAndRejectsOtherAlphabets(): void
    {
        $bytes = random_bytes(33);
        self::assertSame($bytes, Base64Url::decode(Base64Url::encode($bytes)));
        self::assertNull(Base64Url::decode('ab+/'));
        self::assertSame(43, strlen(Crypto::randomToken(32)));
    }
}
