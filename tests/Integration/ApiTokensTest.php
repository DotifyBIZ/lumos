<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\Auth\ApiTokens;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;

final class ApiTokensTest extends DatabaseTestCase
{
    private ApiTokens $tokens;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        self::$db->run('DELETE FROM api_tokens');
        $this->tokens = new ApiTokens(self::$db);
    }

    public function testATokenWorksUntilTheEndOfItsLastDay(): void
    {
        $made = $this->tokens->create('Zabbix', ['metrics', 'unknown'], gmdate('Y-m-d'), null);

        self::assertSame($made['id'], $this->tokens->authorize($this->carrying($made['token']), 'metrics'));
        $listed = $this->tokens->all()[0];
        self::assertSame(['metrics'], $listed['scopes'], 'Unknown scopes are dropped.');
        self::assertSame(gmdate('Y-m-d') . ' 23:59:59', $listed['expires_at']);
        self::assertNotNull($listed['last_used_at']);

        self::$db->run('UPDATE api_tokens SET expires_at = ?', [gmdate('Y-m-d H:i:s', time() - 1)]);
        $this->assertRefused(401, $made['token'], 'metrics');
    }

    public function testATokenIsLimitedToItsScopes(): void
    {
        $made = $this->tokens->create('Zabbix', ['metrics'], '', null);

        $this->assertRefused(403, $made['token'], 'content');
        $this->assertRefused(401, 'lumos_' . str_repeat('0', 16) . '_' . str_repeat('0', 64), 'metrics');
    }

    public function testOnlyTheHashOfTheSecretIsKept(): void
    {
        $made = $this->tokens->create('Zabbix', ['metrics'], '', null);
        [, $selector, $secret] = explode('_', $made['token']);

        $row = self::$db->one('SELECT selector, secret_hash FROM api_tokens') ?? self::fail();
        self::assertSame($selector, $row['selector']);
        self::assertSame(hash('sha256', $secret), $row['secret_hash']);
    }

    public function testABadTokenIsNotMade(): void
    {
        try {
            $this->tokens->create(' ', [], '2000-01-01', null);
            self::fail('It is refused.');
        } catch (ValidationException $exception) {
            self::assertSame(['name', 'scopes', 'expires'], array_keys($exception->errors));
        }
        self::assertSame([], $this->tokens->all());
    }

    private function carrying(string $token): Request
    {
        return new Request('GET', '/api/v1/metrics', '', headers: ['authorization' => 'Bearer ' . $token]);
    }

    private function assertRefused(int $status, string $token, string $scope): void
    {
        try {
            $this->tokens->authorize($this->carrying($token), $scope);
            self::fail('The token is refused.');
        } catch (HttpException $exception) {
            self::assertSame($status, $exception->status);
        }
    }
}
