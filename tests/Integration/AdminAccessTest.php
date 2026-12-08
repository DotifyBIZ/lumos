<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Who may open what in the admin. Each test has its own process, as each has its own PHP session. */
#[RunTestsInSeparateProcesses]
final class AdminAccessTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
    }

    public function testVisitorsAreSentToSignIn(): void
    {
        $page = $this->app->handle(new Request('GET', '/admin/users', ''));
        self::assertSame(302, $page->status);
        self::assertSame('/admin/login', $page->header('Location'));

        $api = $this->app->handle(new Request('GET', '/admin/users', '', headers: ['accept' => 'application/json']));
        self::assertSame(401, $api->status);
    }

    public function testTheRoleDecidesWhatOpens(): void
    {
        $this->signIn('viewer');

        self::assertSame(200, $this->get('/admin')->status);
        self::assertSame(200, $this->get('/admin/account')->status);
        self::assertSame(403, $this->get('/admin/users')->status);
        self::assertSame(403, $this->get('/admin/roles')->status);
    }

    public function testEveryAdminPageOpensForTheOwner(): void
    {
        $this->signIn('owner');
        $pages = [
            '/admin', '/admin/account', '/admin/account/two-factor', '/admin/users', '/admin/users/new', '/admin/users/1',
            '/admin/roles', '/admin/activity',
        ];

        foreach ($pages as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->status, $path);
            self::assertStringContainsString('</html>', $response->body, $path);
        }
    }

    public function testAdministratorsCannotOpenOwners(): void
    {
        $owner = $this->createUser('owner');
        $this->signIn('admin');

        self::assertSame(200, $this->get('/admin/users')->status);
        self::assertSame(403, $this->get('/admin/users/' . $owner)->status);
    }

    public function testSensitiveChangesAskToConfirmFirst(): void
    {
        $this->signIn('admin');
        $this->app->session()->set('auth.confirmed_at', time() - 3600);

        $response = $this->app->handle(new Request('POST', '/admin/users', '', body: [
            Csrf::FIELD => $this->app->csrf()->token(),
            'name' => 'New Person',
            'email' => 'new@example.com',
        ]));

        self::assertSame(302, $response->status);
        self::assertSame('/admin/confirm', $response->header('Location'));
        self::assertNull(self::$db->value("SELECT id FROM users WHERE email = 'new@example.com'"));
    }

    public function testChangesNeedTheFormToken(): void
    {
        $this->signIn('admin');

        self::assertSame(419, $this->app->handle(new Request('POST', '/admin/logout', ''))->status);
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, ''));
    }

    private function createUser(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);

        return $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
    }

    private function signIn(string $role): void
    {
        $user = $this->app->users()->find($this->createUser($role)) ?? self::fail();
        // The session belongs to a request, so open the sign-in page first, as a browser would.
        $this->get('/admin/login');
        $this->app->auth()->login($user, 'password');
    }
}
