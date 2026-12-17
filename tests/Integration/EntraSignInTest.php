<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Tests\Unit\FakeEntra;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Sign-in with Microsoft through the entra module, against a fake Entra. Each test has its own PHP session. */
#[RunTestsInSeparateProcesses]
final class EntraSignInTest extends DatabaseTestCase
{
    private App $app;
    private FakeEntra $entra;

    protected function setUp(): void
    {
        self::dropAllTables();
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($app->events));
        $app->modules()->enable('entra');
        $app->settings()->set('entra.settings', [
            'tenant' => FakeEntra::TENANT,
            'client' => FakeEntra::CLIENT,
            'map' => FakeEntra::EDITORS . ' = editor',
        ]);
        $app->settings()->setSecret('entra.client_secret', 'shh');

        $this->entra = new FakeEntra();
        $this->app = new App(LUMOS_ROOT, self::config());
        $this->app->events->addFilter('entra.http', fn (): \Closure => $this->entra->http());
    }

    public function testAnEntraUserSignsInWithTheMappedRole(): void
    {
        self::assertStringContainsString('Sign in with Microsoft', $this->get('/admin/login')->body);

        $back = $this->signIn();
        self::assertSame('/admin', $back->header('Location'));
        $user = $this->app->users()->findByEmail('ada@example.com') ?? self::fail('The account is made.');
        self::assertSame('editor', $user->roleSlug);
        self::assertNull($user->passwordHash);
        self::assertSame(200, $this->get('/admin')->status);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM user_sessions WHERE method = 'entra'"));
    }

    public function testAnOwnerKeepsTheirRoleAndOthersFollowTheirGroup(): void
    {
        $roles = new Roles(self::$db);
        $owner = $this->app->users()->create('ada@example.com', 'Ada', (int) $roles->idOf(Roles::OWNER), 'correct horse battery staple');
        $admin = $this->app->users()->create('bob@example.com', 'Bob', (int) $roles->idOf('admin'), 'correct horse battery staple');

        self::assertSame('/admin', $this->signIn()->header('Location'));
        self::assertSame(Roles::OWNER, $this->app->users()->find($owner)?->roleSlug);

        $this->get('/admin');
        $this->app->handle(new Request('POST', '/admin/logout', '', body: ['_csrf' => $this->app->csrf()->token()]));
        self::assertSame('/admin', $this->signIn(['preferred_username' => 'bob@example.com'])->header('Location'));
        self::assertSame('editor', $this->app->users()->find($admin)?->roleSlug, 'The group decides, here downwards.');
    }

    public function testAForgedReturnIsRefused(): void
    {
        $this->get('/admin/login/entra');
        $refused = $this->get('/admin/login/entra/callback?code=the-code&state=guessed');

        self::assertSame(403, $refused->status);
        self::assertStringContainsString('The sign-in with Microsoft expired. Try again.', $refused->body);
        self::assertNull($this->app->users()->findByEmail('ada@example.com'));
    }

    /** @param array<string, mixed> $claims changed from an editor's */
    private function signIn(array $claims = []): Response
    {
        $start = $this->get('/admin/login/entra');
        parse_str((string) parse_url((string) $start->header('Location'), PHP_URL_QUERY), $query);
        self::assertStringStartsWith('https://login.microsoftonline.com/' . FakeEntra::TENANT . '/', (string) $start->header('Location'));
        $nonce = is_string($query['nonce'] ?? null) ? $query['nonce'] : '';
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $this->entra->next = $claims + FakeEntra::claims($nonce);

        return $this->get('/admin/login/entra/callback?code=the-code&state=' . rawurlencode($state));
    }

    private function get(string $target): Response
    {
        [$path, $query] = explode('?', $target, 2) + [1 => ''];
        parse_str($query, $params);
        /** @var array<string, mixed> $params */

        return $this->app->handle(new Request('GET', $path, '', query: $params));
    }
}
