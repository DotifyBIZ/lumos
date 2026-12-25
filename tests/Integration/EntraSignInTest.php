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

/** Sign-in with Microsoft through the entra module, against a fake Entra. */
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

    public function testAnAccountWithTheSameEmailIsNeverTakenOver(): void
    {
        // Anyone may give their own account someone else's email: that must not hand it their Microsoft sign-in.
        $roles = new Roles(self::$db);
        $author = $this->app->users()->create('ada@example.com', 'Mallory', (int) $roles->idOf('author'), 'correct horse battery staple');

        $refused = $this->signIn();
        self::assertSame(403, $refused->status);
        self::assertStringContainsString('An account with your email address already exists.', $refused->body);
        self::assertSame('author', $this->app->users()->find($author)?->roleSlug);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM entra_accounts'));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM user_sessions WHERE method = 'entra'"));
    }

    public function testTheMicrosoftAccountFindsTheUserAndARoleChangeIsLogged(): void
    {
        $this->signIn();
        $user = $this->app->users()->findByEmail('ada@example.com') ?? self::fail('The account is made.');
        self::assertSame($user->id, (int) self::$db->value(
            'SELECT user_id FROM entra_accounts WHERE tenant_id = ? AND object_id = ?',
            [FakeEntra::TENANT, FakeEntra::ADA],
        ));
        $this->signOut();
        $this->app->users()->updateProfile($user->id, 'Ada', 'ada@elsewhere.example', null);
        $this->app->users()->setRoleAndStatus($user->id, (int) (new Roles(self::$db))->idOf('author'), true);

        self::assertSame('/admin', $this->signIn(['preferred_username' => 'someone@example.com'])->header('Location'));
        self::assertSame('editor', $this->app->users()->find($user->id)?->roleSlug, 'The group decides.');
        self::assertNull($this->app->users()->findByEmail('someone@example.com'), 'The email does not decide.');
        $logged = self::$db->one("SELECT user_id, details FROM audit_log WHERE action = 'entra.role_changed'") ?? self::fail('Logged.');
        self::assertSame($user->id, (int) $logged['user_id']);
        self::assertSame(['from' => 'author', 'to' => 'editor'], json_decode((string) $logged['details'], true));

        $other = ['oid' => '0badbad0-0000-4000-8000-000000000000', 'preferred_username' => 'ada@elsewhere.example'];
        self::assertSame(403, $this->signIn($other)->status, 'Another Microsoft account with her email is refused.');
    }

    public function testASignedInUserConnectsTheirMicrosoftAccount(): void
    {
        $roles = new Roles(self::$db);
        $bob = $this->app->users()->find($this->app->users()->create(
            'bob@example.com',
            'Bob',
            (int) $roles->idOf('author'),
            'correct horse battery staple',
        )) ?? self::fail();
        $this->get('/admin/login');
        $this->app->auth()->login($bob, 'password');
        self::assertStringContainsString('Microsoft account', $this->get('/admin/account')->body);

        self::assertSame('/admin/account', $this->signIn([], '/admin/account/entra')->header('Location'));
        self::assertSame($bob->id, (int) self::$db->value('SELECT user_id FROM entra_accounts WHERE object_id = ?', [FakeEntra::ADA]));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'entra.connected'"));
        self::assertSame('author', $this->app->users()->find($bob->id)?->roleSlug, 'Connecting changes nothing else.');

        $this->signOut();
        self::assertSame('/admin', $this->signIn()->header('Location'));
        self::assertSame($bob->id, $this->app->auth()->user()?->id);
        self::assertNull($this->app->users()->findByEmail('ada@example.com'));
    }

    public function testAnOwnerNeitherConnectsNorSignsInWithMicrosoft(): void
    {
        $roles = new Roles(self::$db);
        $owner = $this->app->users()->find($this->app->users()->create(
            'owner@example.com',
            'Olga',
            (int) $roles->idOf(Roles::OWNER),
            'correct horse battery staple',
        )) ?? self::fail();
        $this->get('/admin/login');
        $this->app->auth()->login($owner, 'password');
        self::assertStringNotContainsString('Microsoft account', $this->get('/admin/account')->body);
        self::assertSame('/admin/account', $this->get('/admin/account/entra')->header('Location'));

        // Connected before they were made owner: their second step still stands.
        self::$db->insert('entra_accounts', [
            'tenant_id' => FakeEntra::TENANT, 'object_id' => FakeEntra::ADA, 'user_id' => $owner->id, 'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->signOut();
        $refused = $this->signIn();
        self::assertSame(403, $refused->status);
        self::assertStringContainsString('An owner signs in with their password.', $refused->body);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM user_sessions WHERE method = 'entra'"));
    }

    public function testAnImportedUserIsTakenOverByTheirFirstMicrosoftSignInOnly(): void
    {
        $id = $this->imported(true);

        self::assertSame('/admin', $this->signIn()->header('Location'));
        self::assertSame($id, $this->app->auth()->user()?->id);
        self::assertSame($id, (int) self::$db->value('SELECT user_id FROM entra_accounts WHERE object_id = ?', [FakeEntra::ADA]));
        self::assertFalse($this->app->users()->find($id)?->entraClaim, 'The claim is used up.');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.entra_claimed'"));
        self::assertStringContainsString('Your account moved here from the old site.', $this->get('/admin')->body);
        self::assertSame('editor', $this->app->users()->find($id)?->roleSlug, 'Its group decides, as for every connected account.');

        $this->signOut();
        $other = ['oid' => '0badbad0-0000-4000-8000-000000000000'];
        self::assertSame(403, $this->signIn($other)->status, 'Another Microsoft account with her email is refused.');
        self::assertSame('/admin', $this->signIn()->header('Location'), 'Hers goes on signing in.');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM entra_accounts'));
    }

    public function testAnImportedUserWithoutTheClaimOrWhoSignedInBeforeIsRefused(): void
    {
        $id = $this->imported(false);
        self::assertSame(403, $this->signIn()->status);

        $this->app->users()->setEntraClaim($id, true);
        $this->app->users()->recordLogin($id);
        self::assertSame(403, $this->signIn()->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM entra_accounts'));
        self::assertTrue($this->app->users()->find($id)?->entraClaim);
    }

    public function testASignInFromAnotherTenantClaimsNothing(): void
    {
        $id = $this->imported(true);
        $other = '99999999-2222-3333-4444-555555555555';

        $refused = $this->signIn(['tid' => $other, 'iss' => 'https://login.microsoftonline.com/' . $other . '/v2.0']);
        self::assertSame(403, $refused->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM entra_accounts'));
        self::assertTrue($this->app->users()->find($id)?->entraClaim);
    }

    /** Ada, brought in by an import as an author, who has never signed in. */
    private function imported(bool $claim): int
    {
        $users = $this->app->users();
        $id = $users->create('Ada@Example.com', 'Ada', (int) (new Roles(self::$db))->idOf('author'));
        $users->markImported($id, null, $claim);

        return $id;
    }

    public function testAForgedReturnIsRefused(): void
    {
        $this->get('/admin/login/entra');
        $refused = $this->get('/admin/login/entra/callback?code=the-code&state=guessed');

        self::assertSame(403, $refused->status);
        self::assertStringContainsString('The sign-in with Microsoft expired. Try again.', $refused->body);
        self::assertNull($this->app->users()->findByEmail('ada@example.com'));
    }

    private function signOut(): void
    {
        $this->get('/admin');
        $this->app->handle(new Request('POST', '/admin/logout', '', body: ['_csrf' => $this->app->csrf()->token()]));
    }

    /** @param array<string, mixed> $claims changed from an editor's */
    private function signIn(array $claims = [], string $from = '/admin/login/entra'): Response
    {
        $start = $this->get($from);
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
