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

#[RunTestsInSeparateProcesses]
final class MembersTest extends DatabaseTestCase
{
    private const PASSWORD = 'correct horse battery staple';

    private App $app;

    /** @var list<array<string, mixed>> the messages Microsoft was asked to send */
    private array $sent = [];

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $settings = $this->app->settings();
        $settings->set('site.name', 'Kawiarnia');
        $settings->set('site.url', 'https://example.com');
        $settings->set('content.locales', ['pl']);
        $settings->set('members.registration', true);
        $settings->set('mail.transport', 'graph');
        $settings->set('mail.from', 'strona@example.com');
        $settings->set('mail.graph_tenant', 'example.onmicrosoft.com');
        $settings->set('mail.graph_client', '0b6f1e2a-3c4d-4e5f-8a9b-0c1d2e3f4a5b');
        $settings->setSecret('mail.graph_secret', 'sekret');
        $this->app->mailer()->post = function (string $url, array $headers, string $body): array {
            if (str_contains($url, '/token')) {
                return [200, '{"access_token":"t"}'];
            }
            $this->sent[] = (array) json_decode($body, true)['message'];

            return [202, ''];
        };
        // The session belongs to a request: open a page first, as a browser would.
        $this->get('/account/sign-in');
    }

    public function testAVisitorRegistersConfirmsTheirAddressAndSignsIn(): void
    {
        self::assertStringContainsString('Załóż konto', $this->get('/account/register')->body);
        $short = $this->post('/account/register', ['name' => 'Anna', 'email' => 'anna@example.com', 'password' => 'krótkie']);
        self::assertSame(422, $short->status);
        self::assertStringContainsString('value="anna@example.com"', $short->body);
        self::assertStringNotContainsString('krótkie', $short->body, 'A password is never shown again.');

        $registered = $this->post('/account/register', ['name' => 'Anna', 'email' => 'Anna@Example.com', 'password' => self::PASSWORD]);
        self::assertStringContainsString('Sprawdź skrzynkę', $registered->body);
        self::assertSame('Potwierdź adres w serwisie Kawiarnia', $this->sent[0]['subject'] ?? null);
        self::assertSame('anna@example.com', $this->sent[0]['toRecipients'][0]['emailAddress']['address'] ?? null);

        $early = $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        self::assertStringContainsString('Najpierw potwierdź adres', $early->body);
        self::assertCount(2, $this->sent, 'The link is sent again.');
        self::assertNull($this->app->member());

        $confirmed = $this->get('/account/confirm', ['t' => $this->token(0, 'confirm')]);
        self::assertSame([303, '/account/sign-in'], [$confirmed->status, $confirmed->header('Location')]);
        self::assertSame(400, $this->get('/account/confirm', ['t' => 'zmyślony'])->status);
        $wrong = $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => 'niepoprawne hasło']);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('E-mail lub hasło jest nieprawidłowe.', $wrong->body);

        $in = $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD, 'back' => '/kawa']);
        self::assertSame([303, '/kawa'], [$in->status, $in->header('Location')]);
        $account = $this->get('/account');
        self::assertSame(200, $account->status);
        self::assertStringContainsString('anna@example.com', $account->body);
        self::assertSame('no-store', $account->header('Cache-Control'));
        $offSite = $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD, 'back' => '//x.example']);
        self::assertSame('/account', $offSite->header('Location'), 'Never off the site.');

        self::assertSame(303, $this->post('/account', ['name' => 'Anna Nowak'])->status);
        self::assertStringContainsString('Konto zapisane.', $this->get('/account')->body);
        self::assertSame('Anna Nowak', $this->app->member()['name'] ?? null);

        $this->post('/account/sign-out', []);
        self::assertNull($this->app->member());
        self::assertSame('/account/sign-in?back=%2Faccount', $this->get('/account')->header('Location'));
    }

    public function testRegisteringAnAddressAgainSendsItsOwnerAPasswordLinkInstead(): void
    {
        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);

        $again = $this->post('/account/register', ['name' => 'Ktoś', 'email' => 'anna@example.com', 'password' => 'inne długie hasło']);
        self::assertStringContainsString('Sprawdź skrzynkę', $again->body, 'Nothing tells that the address has an account.');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM members'));
        self::assertSame('Ustaw nowe hasło w serwisie Kawiarnia', $this->sent[0]['subject'] ?? null);

        $token = $this->token(0, 'reset');
        self::assertSame(200, $this->get('/account/reset', ['t' => $token])->status);
        self::assertSame(422, $this->post('/account/reset', ['t' => $token, 'password' => 'krótkie'])->status);
        $reset = $this->post('/account/reset', ['t' => $token, 'password' => 'nowe długie hasło Anny']);
        self::assertSame([303, '/account'], [$reset->status, $reset->header('Location')]);
        self::assertSame($id, $this->app->member()['id'] ?? null, 'Signed in with the new password.');
        self::assertSame(400, $this->get('/account/reset', ['t' => $token])->status, 'The link works once.');
        self::assertNull($this->app->members()->check('anna@example.com', self::PASSWORD));

        $unknown = $this->post('/account/forgot', ['email' => 'nikt@example.com']);
        self::assertStringContainsString('Jeśli ten adres ma konto', $unknown->body);
        self::assertCount(1, $this->sent, 'Nothing is sent to an address without an account.');
    }

    public function testANewPasswordSignsOutEveryOtherBrowser(): void
    {
        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);
        $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        self::assertNotNull($this->app->member());

        $this->app->members()->setPassword($id, 'hasło zmienione gdzie indziej', 'anna@example.com');
        self::assertNull($this->app->member());
    }

    public function testAnAccountIsDeletedOnlyWithItsPassword(): void
    {
        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);
        $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);

        self::assertSame(422, $this->post('/account/delete', ['delete' => 'niepoprawne hasło'])->status);
        $deleted = $this->post('/account/delete', ['delete' => self::PASSWORD]);
        self::assertStringContainsString('Twoje konto zostało usunięte.', $deleted->body);
        self::assertNull($this->app->members()->find($id));
        self::assertNull($this->app->member());
    }

    public function testRegistrationOpensOnlyWhenTheAdminAllowsIt(): void
    {
        $this->app->settings()->set('members.registration', false);
        self::assertSame(404, $this->get('/account/register')->status);
        self::assertSame(404, $this->post('/account/register', ['email' => 'anna@example.com'])->status);
        self::assertStringNotContainsString('/account/register', $this->get('/account/sign-in')->body);

        $owner = $this->app->users()->create('owner@example.com', 'Owner', (int) (new Roles(self::$db))->idOf('owner'), self::PASSWORD);
        $this->app->auth()->login($this->app->users()->find($owner) ?? self::fail(), 'password');
        self::assertSame(302, $this->post('/admin/members', ['open' => '1'])->status);
        self::assertSame(200, $this->get('/account/register')->status);
        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        self::assertStringContainsString('anna@example.com', $this->get('/admin/members')->body);
        $this->post('/admin/members/' . $id . '/delete', []);
        self::assertNull($this->app->members()->find($id));
    }

    public function testAnEntryForMembersAsksEveryoneElseToSignIn(): void
    {
        $this->app->entries()->create('page', 'pl', ['title' => 'Strefa', 'status' => Entries::PUBLISHED, 'members_only' => true], null);
        $this->app->entries()->create('page', 'pl', ['title' => 'O nas', 'status' => Entries::PUBLISHED], null);

        $stranger = $this->app->handle(new Request('GET', '/strefa', ''));
        self::assertSame([303, '/account/sign-in?back=%2Fstrefa'], [$stranger->status, $stranger->header('Location')]);
        self::assertSame(['/o-nas'], array_column($this->app->entries()->indexable(['page']), 'path'), 'Never searched or in the sitemap.');

        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);
        $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        $member = $this->get('/strefa');
        self::assertSame(200, $member->status);
        self::assertStringContainsString('Strefa', $member->body);
        self::assertSame(['private, no-store', 'noindex'], [$member->header('Cache-Control'), $member->header('X-Robots-Tag')]);

        $owner = $this->app->users()->create('owner@example.com', 'Owner', (int) (new Roles(self::$db))->idOf('owner'), self::PASSWORD);
        $this->post('/account/sign-out', []);
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($owner) ?? self::fail(), 'password');
        self::assertSame(200, $this->get('/strefa')->status, 'The site\'s own people see it too.');
        $this->post('/admin/posts', ['title' => 'Dla członków', 'body' => '<p>Tekst.</p>', 'status' => 'published', 'members_only' => '1']);
        self::assertTrue($this->app->entries()->findByPath('pl', '/dla-czlonkow')?->membersOnly);
    }

    public function testOnlyMembersCommentOnAnEntryForMembers(): void
    {
        $this->app->settings()->set('comments.enabled', true);
        $post = $this->app->entries()->create('post', 'pl', [
            'title' => 'Dla członków', 'status' => Entries::PUBLISHED, 'members_only' => true,
        ], null);
        $comment = fn (): Response => $this->post('/comments', [
            'entry' => (string) $post->id, 'website' => '', 'name' => 'Anna', 'email' => 'anna@example.com', 'body' => 'Dzięki!',
            'token' => $this->app->crypto()->sign('comment', ['entry' => $post->id, 'at' => time() - 10], 86400),
        ]);
        self::assertSame(404, $comment()->status, 'Not for someone who cannot read it.');

        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);
        $this->post('/account/sign-in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        self::assertSame(303, $comment()->status);
    }

    public function testSpacesAroundTheAddressDoNotEscapeTheSignInLimit(): void
    {
        $id = $this->app->members()->register('anna@example.com', 'Anna', self::PASSWORD) ?? self::fail();
        $this->app->members()->confirm($id);
        foreach (['anna@example.com', ' anna@example.com', "\tanna@example.com", 'ANNA@example.com ', '  anna@example.com'] as $email) {
            $this->post('/account/sign-in', ['email' => $email, 'password' => 'niepoprawne hasło']);
        }
        $blocked = $this->post('/account/sign-in', ['email' => '   anna@example.com', 'password' => self::PASSWORD]);
        self::assertSame(429, $blocked->status);
    }

    public function testAccountFormsCarryTheCsrfToken(): void
    {
        $forged = $this->app->handle(new Request('POST', '/account/sign-in', '', body: ['email' => 'anna@example.com', 'password' => 'x']));
        self::assertSame(419, $forged->status);
    }

    /** The token in the link of the n-th message sent. */
    private function token(int $message, string $kind): string
    {
        $text = (string) ($this->sent[$message]['body']['content'] ?? '');
        self::assertSame(1, preg_match('#https://example\.com/account/' . $kind . '\?t=(\S+)#', $text, $found), $text);

        return rawurldecode($found[1]);
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $this->cookies()));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(
            new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body, cookies: $this->cookies()),
        );
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        return session_status() === PHP_SESSION_ACTIVE ? [$this->app->session()->cookieName() => $this->app->session()->id()] : [];
    }
}
