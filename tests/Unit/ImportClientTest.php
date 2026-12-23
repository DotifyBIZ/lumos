<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Import\Client;
use PHPUnit\Framework\TestCase;

final class ImportClientTest extends TestCase
{
    public function testAnAddressIsHttpsWithAHostAndASlash(): void
    {
        self::assertSame('https://example.com/', Client::address('example.com', false));
        self::assertSame('https://example.com/blog/', Client::address(' https://Example.com/blog ', false));
        self::assertSame('https://example.com:8443/', Client::address('https://example.com:8443', false));
        // On this computer, while Lumos runs on it.
        self::assertSame('http://127.0.0.1:8001/', Client::address('http://127.0.0.1:8001', true));

        $refused = [
            '', 'http://example.com', 'ftp://example.com', 'https://user:pass@example.com', 'https://example.com/?a=1', 'http://127.0.0.1',
        ];
        foreach ($refused as $bad) {
            try {
                Client::address($bad, false);
                self::fail('Accepted: ' . $bad);
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('address', $exception->errors);
            }
        }
    }

    public function testAPrivateAddressIsNeverRead(): void
    {
        $addresses = [
            'https://10.0.0.5/',
            'https://192.168.1.1/',
            'https://169.254.169.254/',
            'https://127.0.0.1/',
            'https://100.64.0.1/',
            'https://198.18.0.1/',
            'https://192.0.0.8/',
        ];
        foreach ($addresses as $address) {
            try {
                (new Client($address, 'token'))->get('manifest');
                self::fail('Read: ' . $address);
            } catch (ValidationException $exception) {
                self::assertSame('This address points into a private network, which is not read.', $exception->first(), $address);
            }
        }
    }

    public function testTheSiteIsNamedWithoutItsScheme(): void
    {
        self::assertSame('example.com/blog', (new Client('https://example.com/blog/', 't'))->site());
    }
}
