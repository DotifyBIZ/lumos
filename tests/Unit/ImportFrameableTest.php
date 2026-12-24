<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Import\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whether an old page may be shown in a frame here, read from the headers it answers with. */
final class ImportFrameableTest extends TestCase
{
    /** @return iterable<string, array{list<string>, bool}> */
    public static function answers(): iterable
    {
        yield 'no headers about it' => [['Content-Type: text/html'], true];
        yield 'x-frame-options' => [['X-Frame-Options: SAMEORIGIN'], false];
        yield 'frame-ancestors none' => [["Content-Security-Policy: default-src 'self'; frame-ancestors 'none'"], false];
        yield 'frame-ancestors self' => [["Content-Security-Policy: frame-ancestors 'self'"], false];
        yield 'frame-ancestors any' => [['Content-Security-Policy: frame-ancestors *'], true];
        yield 'frame-ancestors this site' => [['Content-Security-Policy: frame-ancestors https://new.example.com'], true];
        yield 'a policy without it' => [["Content-Security-Policy: default-src 'self'"], true];
    }

    /** @param list<string> $lines */
    #[DataProvider('answers')]
    public function testItReadsTheHeaders(array $lines, bool $expected): void
    {
        $client = new class ('https://old.example.com/', '', false, $lines) extends Client {
            /** @param list<string> $lines */
            public function __construct(string $address, string $token, bool $local, private readonly array $lines)
            {
                parent::__construct($address, $token, $local);
            }

            protected function request(string $url, array $headers, \Closure $sink, ?\Closure $onHeader = null, int $timeout = 20): int
            {
                foreach ($this->lines as $line) {
                    $onHeader !== null && $onHeader($line . "\r\n");
                }

                return 200;
            }
        };
        self::assertSame($expected, $client->frameable('https://old.example.com/', 'https://new.example.com'));
    }
}
