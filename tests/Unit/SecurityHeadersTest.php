<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    public function testAdminAllowsOnlyItsOwnFiles(): void
    {
        $response = SecurityHeaders::apply(new Response(), 'admin', true);
        $csp = (string) $response->header('Content-Security-Policy');

        self::assertStringContainsString("script-src 'self';", $csp);
        self::assertStringContainsString("style-src 'self';", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringNotContainsString('unsafe', $csp);
        self::assertSame('DENY', $response->header('X-Frame-Options'));
        self::assertSame('no-store', $response->header('Cache-Control'));
        self::assertSame('max-age=31536000', $response->header('Strict-Transport-Security'));
    }

    public function testSiteAddsOnlySafeExtraSources(): void
    {
        $response = SecurityHeaders::apply(new Response(), 'site', false, [
            'style-src' => ['https://repo.example.com', "'unsafe-inline'", '*'],
            'script-src' => ['https://repo.example.com/js/', 'data:', 'https://*', 'http://*.example.com'],
            'connect-src' => ['https://*.example.com', 'wss://*.example.com', 'wss://*'],
            'frame-ancestors' => ['https://evil.example'],
        ]);
        $csp = (string) $response->header('Content-Security-Policy');

        self::assertStringContainsString("style-src 'self' https://repo.example.com;", $csp);
        self::assertStringContainsString("script-src 'self' https://repo.example.com/js/;", $csp);
        self::assertStringContainsString("connect-src 'self' https://*.example.com wss://*.example.com;", $csp, 'Names below a domain.');
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('evil', $csp);
        self::assertNull($response->header('Strict-Transport-Security'));
    }

    public function testAPageMayAllowItsOwnInlineStyleByHash(): void
    {
        $hash = "'sha256-" . base64_encode(hash('sha256', '.a{color:red}', true)) . "'";
        $response = SecurityHeaders::apply(new Response(), 'site', false, [
            'style-src' => [$hash, "'sha256-x' 'unsafe-inline'", "'sha1-abc='", "'nonce-abc'", "'sha256-abc='
"],
        ]);

        self::assertStringContainsString("style-src 'self' $hash;", (string) $response->header('Content-Security-Policy'));
    }

    public function testApiDeniesEverything(): void
    {
        $response = SecurityHeaders::apply(new Response(), 'api', true);

        self::assertSame("default-src 'none'; frame-ancestors 'none'", $response->header('Content-Security-Policy'));
    }
}
