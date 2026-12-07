<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Session;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAcceptsOnlyTheSessionToken(): void
    {
        $csrf = new Csrf(new Session(sys_get_temp_dir() . '/lumos-test-sessions', false, ''));
        $token = $csrf->token();

        self::assertSame($token, $csrf->token(), 'One token per session.');
        self::assertTrue($csrf->isValid($this->post([Csrf::FIELD => $token])));
        self::assertTrue($csrf->isValid($this->post([], ['x-csrf-token' => $token])));
        self::assertFalse($csrf->isValid($this->post([])));
        self::assertFalse($csrf->isValid($this->post([Csrf::FIELD => $token . 'x'])));
        self::assertFalse($csrf->isValid($this->post([Csrf::FIELD => [$token]])), 'An array is not a token.');
    }

    public function testFailsWithoutASession(): void
    {
        $csrf = new Csrf(new Session(sys_get_temp_dir() . '/lumos-test-sessions', false, ''));

        self::assertFalse($csrf->isValid($this->post([Csrf::FIELD => ''])));
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function post(array $body, array $headers = []): Request
    {
        return new Request('POST', '/admin', '', body: $body, headers: $headers);
    }
}
