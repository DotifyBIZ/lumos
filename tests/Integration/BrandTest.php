<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The site's brand: its icon and colours, set in the admin and shown on every page. */
#[RunTestsInSeparateProcesses]
final class BrandTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testAColourChangedOnceChangesWhereverItIsUsed(): void
    {
        $this->app->entries()->create('page', 'pl', ['title' => 'O nas', 'status' => Entries::PUBLISHED], null);
        $icon = self::$db->insert('media', [
            'path' => '2026/12/icon.png', 'filename' => 'icon.png', 'mime' => 'image/png', 'size' => 1, 'width' => 64, 'height' => 64,
            'created_at' => '2026-12-16 10:00:00',
        ]);
        $this->signIn();

        $sent = [
            'favicon' => (string) $icon, 'color_key' => ['', ''], 'color_name' => ['Główny', ''], 'color_value' => ['#b4610e', '#000000'],
        ];
        self::assertSame(302, $this->post('/admin/brand', $sent)->status);
        self::assertSame([['key' => 'glowny', 'name' => 'Główny', 'value' => '#b4610e']], $this->app->palette()->all());
        $html = $this->get('/o-nas')->body;
        self::assertStringContainsString(':root{--l-c-glowny:#b4610e;}', $html);
        self::assertStringContainsString('<link rel="icon" href="/uploads/2026/12/icon.png">', $html);

        // Renamed and recoloured, it keeps its key, so what uses it follows.
        $sent = ['favicon' => '', 'color_key' => ['glowny'], 'color_name' => ['Akcent'], 'color_value' => ['rgba(0, 0, 0, 0.5)']];
        self::assertSame(302, $this->post('/admin/brand', $sent)->status);
        self::assertStringContainsString(':root{--l-c-glowny:rgba(0, 0, 0, 0.5);}', $this->get('/o-nas')->body);
        self::assertStringNotContainsString('rel="icon"', $this->get('/o-nas')->body);

        $bad = ['color_key' => [''], 'color_name' => ['Zły'], 'color_value' => ['red; } body {']];
        self::assertSame(422, $this->post('/admin/brand', $bad)->status);
        self::assertSame('Akcent', $this->app->palette()->all()[0]['name'] ?? null, 'Nothing changed.');
    }

    private function signIn(): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf('admin');
        $id = $this->app->users()->create('admin@example.com', 'Admin', $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $this->cookies()));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        $body = [Csrf::FIELD => $this->app->csrf()->token()] + $body;

        return $this->app->handle(new Request('POST', $path, '', body: $body, cookies: $this->cookies()));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
