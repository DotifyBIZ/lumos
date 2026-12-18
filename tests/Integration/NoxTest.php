<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Nox;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class NoxTest extends DatabaseTestCase
{
    private const SITE = '/api/nox/v1/site';

    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->settings()->set('site.url', 'https://example.com');
    }

    public function testNoxListsTheSiteWithItsVersions(): void
    {
        self::assertSame(404, $this->signed('anything', 'n0nce-0000000001')->status, 'Not connected: not there.');

        $this->signIn();
        $made = $this->app->handle(new Request('POST', '/admin/nox', '', body: [Csrf::FIELD => $this->app->csrf()->token()]));
        self::assertSame(200, $made->status);
        self::assertSame(1, preg_match('/id="nox-key" value="([A-Za-z0-9_-]{43})"/', $made->body, $found), 'No key shown.');
        $key = $found[1] ?? '';
        self::assertStringContainsString('value="https://example.com/api/nox/v1"', $made->body);
        self::assertSame($key, $this->app->settings()->secret(Nox::SECRET));
        self::assertStringNotContainsString($key, (string) self::$db->value("SELECT value FROM settings WHERE name = 'nox.secret'"));
        self::assertStringNotContainsString($key, $this->app->handle(new Request('GET', '/admin/nox', ''))->body, 'Shown once.');

        $site = $this->signed($key, 'n0nce-0000000002');
        self::assertSame(200, $site->status, $site->body);
        $data = json_decode($site->body, true);
        self::assertIsArray($data);
        self::assertSame([App::VERSION, PHP_VERSION], [$data['versions']['lumos'], $data['versions']['php']]);
        self::assertSame('https://example.com', $data['site']['url']);
        self::assertSame('default', $data['theme']['key']);
        self::assertIsArray($data['modules']);
        self::assertArrayHasKey('database_updates_pending', $data['health']);
    }

    public function testOnlyAFreshSignedRequestIsAnswered(): void
    {
        $key = $this->app->nox()->connect(time());
        self::assertSame(200, $this->signed($key, 'n0nce-0000000001')->status);
        self::assertSame(401, $this->signed($key, 'n0nce-0000000001')->status, 'Sent twice.');
        self::assertSame(401, $this->signed('a-wrong-key', 'n0nce-0000000003')->status);
        self::assertSame(401, $this->signed($key, 'n0nce-0000000004', time() - Nox::WINDOW - 1)->status, 'Too old.');
        self::assertSame(401, $this->signed($key, 'n0nce-0000000005', time() + Nox::WINDOW + 1)->status, 'From the future.');
        self::assertSame(401, $this->signed($key, 'short')->status);
        self::assertSame(401, $this->app->handle(new Request('GET', self::SITE, ''))->status, 'Not signed.');

        $this->app->nox()->disconnect();
        self::assertSame(404, $this->signed($key, 'n0nce-0000000006')->status);
    }

    public function testOnlyOwnersHoldTheKey(): void
    {
        $this->signIn(Roles::ADMIN);
        self::assertSame(403, $this->app->handle(new Request('GET', '/admin/nox', ''))->status);
    }

    private function signed(string $key, string $nonce, ?int $time = null): Response
    {
        $time ??= time();

        return $this->app->handle(new Request('GET', self::SITE, '', headers: [
            'x-nox-time' => (string) $time,
            'x-nox-nonce' => $nonce,
            'x-nox-signature' => Nox::sign($key, $time, $nonce, 'GET', self::SITE, ''),
        ]));
    }

    private function signIn(string $role = 'owner'): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
