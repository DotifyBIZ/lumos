<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Http\Request;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testNormalisesPaths(): void
    {
        self::assertSame('/', Request::normalisePath(''));
        self::assertSame('/admin/pages', Request::normalisePath('//admin///pages'));
        self::assertSame('/a', Request::normalisePath("/a\0"));
    }

    public function testIgnoresForwardedHeadersFromUntrustedPeers(): void
    {
        $request = $this->request('198.51.100.7', ['x-forwarded-for' => '203.0.113.9', 'x-forwarded-proto' => 'https']);
        $request->trustProxies(['10.0.0.0/8']);

        self::assertSame('198.51.100.7', $request->ip());
        self::assertFalse($request->isSecure());
    }

    public function testReadsTheClientBehindATrustedProxy(): void
    {
        $request = $this->request('10.0.0.5', ['x-forwarded-for' => '203.0.113.9, 10.0.0.9', 'x-forwarded-proto' => 'https']);
        $request->trustProxies(['10.0.0.0/8']);

        self::assertSame('203.0.113.9', $request->ip());
        self::assertTrue($request->isSecure());
    }

    public function testAFakedForwardedChainCannotSkipPastTheClient(): void
    {
        // The client prepends a fake address; only hops added by trusted proxies count.
        $request = $this->request('10.0.0.5', ['x-forwarded-for' => '1.1.1.1, 203.0.113.9']);
        $request->trustProxies(['10.0.0.0/8']);

        self::assertSame('203.0.113.9', $request->ip());
    }

    public function testInputReadsOnlyScalars(): void
    {
        $request = new Request('POST', '/', '', body: ['name' => 'Ala', 'list' => ['a']]);

        self::assertSame('Ala', $request->input('name'));
        self::assertSame('', $request->input('list'));
        self::assertSame(['a'], $request->inputArray('list'));
        self::assertTrue($request->changesState());
    }

    #[BackupGlobals(true)]
    public function testFindsTheBasePathOfTheFrontController(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '/about?x=1'];
        $root = Request::fromGlobals();
        self::assertSame('', $root->basePath);
        self::assertSame('/about', $root->path);

        $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/site/index.php', 'REQUEST_URI' => '/site/about'];
        $nested = Request::fromGlobals();
        self::assertSame('/site', $nested->basePath);
        self::assertSame('/about', $nested->path);
    }

    #[BackupGlobals(true)]
    public function testTheWholeRequestTargetIsThePath(): void
    {
        // parse_url() would read "//x" as a host and "/a:1" as a port.
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '//x/admin/pages?y=1'];
        self::assertSame('/x/admin/pages', Request::fromGlobals()->path);

        $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '/a:1'];
        self::assertSame('/a:1', Request::fromGlobals()->path);
    }

    public function testThePageNumberIsAPositiveIntegerOfSensibleSize(): void
    {
        $page = static fn (string $value): int => (new Request('GET', '/', '', query: ['page' => $value]))->page();
        self::assertSame(1, (new Request('GET', '/', ''))->page());
        self::assertSame(3, $page('3'));
        self::assertSame(1, $page('-4'));
        self::assertSame(1, $page('abc'));
        self::assertSame(1_000_000, $page((string) PHP_INT_MAX));
        self::assertSame(1_000_000, $page('99999999999999999999999'));
    }

    /** @param array<string, string> $headers */
    private function request(string $peer, array $headers): Request
    {
        return new Request('GET', '/', '', headers: $headers, remoteAddr: $peer);
    }
}
