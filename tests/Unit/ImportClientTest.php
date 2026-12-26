<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Controllers\Admin\ImportController;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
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

    public function testOnlyPhpsOwnServerAskedFromThisComputerReadsLocalSites(): void
    {
        $from = static fn (string $peer, string $host = 'localhost'): Request
            => new Request('GET', '/', '', host: $host, remoteAddr: $peer);
        self::assertTrue(ImportController::local($from('127.0.0.1'), 'cli-server'));
        self::assertTrue(ImportController::local($from('::1', 'example.com'), 'cli-server'));
        self::assertFalse(ImportController::local($from('203.0.113.5'), 'cli-server'), 'a Host header of localhost is not enough');
        self::assertFalse(ImportController::local($from('127.0.0.1'), 'fpm-fcgi'), 'a real host is never this computer');
    }

    public function testAFileIsCheckedWithoutDownloadingIt(): void
    {
        $client = new class ('https://example.com/', 't') extends Client {
            public int $status = 200;

            protected function request(string $url, array $headers, \Closure $sink, ?\Closure $onHeader = null, int $timeout = 20): int
            {
                // The first bytes stop it.
                return $sink('first bytes') ? 0 : $this->status;
            }
        };
        $client->check('https://example.com/a.png');
        $client->status = 404;
        try {
            $client->check('https://example.com/gone.png');
            self::fail('A file the site does not give passed.');
        } catch (ValidationException $exception) {
            self::assertSame('The site did not give the file.', $exception->first());
        }
    }

    public function testADroppedDownloadIsTriedOnceMore(): void
    {
        $client = new class ('https://example.com/', 't') extends Client {
            public int $drops = 1;

            protected function request(string $url, array $headers, \Closure $sink, ?\Closure $onHeader = null, int $timeout = 20): int
            {
                $sink('half');
                if ($this->drops-- > 0) {
                    throw new ValidationException(['import' => 'The site could not be reached. Check the address and try again.']);
                }
                $sink(' and whole');

                return 200;
            }
        };
        $path = (string) tempnam(sys_get_temp_dir(), 'lumos-test-');
        try {
            $client->download('https://example.com/a.pdf', $path, 100);
            self::assertSame('half and whole', file_get_contents($path), 'The broken first try is not kept.');

            $client->drops = 2;
            try {
                $client->download('https://example.com/a.pdf', $path, 100);
                self::fail('A site that stays away passed.');
            } catch (ValidationException $exception) {
                self::assertSame('The site could not be reached. Check the address and try again.', $exception->first());
            }
            $client->drops = 0;
            try {
                $client->download('https://example.com/a.pdf', $path, 5);
                self::fail('A file over the limit passed.');
            } catch (ValidationException $exception) {
                self::assertSame('The file is larger than the largest file set in Settings.', $exception->first());
            }
        } finally {
            @unlink($path);
        }
    }

    public function testTheSiteIsNamedWithoutItsScheme(): void
    {
        self::assertSame('example.com/blog', (new Client('https://example.com/blog/', 't'))->site());
    }
}
