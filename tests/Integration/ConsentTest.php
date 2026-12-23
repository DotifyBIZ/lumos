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
final class ConsentTest extends DatabaseTestCase
{
    private const VISITOR = '0123456789abcdef0123456789abcdef';

    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->entries()->create('page', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
    }

    public function testNothingOutsideLoadsBeforeConsent(): void
    {
        $page = $this->app->handle(new Request('GET', '/kawa', ''));
        self::assertStringNotContainsString('consent.js', $page->body, 'No outside tool: no banner.');
        self::assertStringNotContainsString('googletagmanager', (string) $page->header('Content-Security-Policy'));

        $this->signIn();
        $saved = $this->post('/admin/cookies', [
            'ga4' => 'g-abc123xyz', 'gtm' => '', 'matomo_url' => 'https://stats.example.com', 'matomo_site' => '3',
            'pixel' => '123456789012345', 'title' => '', 'text' => '', 'page' => '0', 'button' => '1',
        ]);
        self::assertSame(302, $saved->status);
        self::assertSame('G-ABC123XYZ', $this->app->consent()->tools()['ga4']);
        self::assertSame(2, $this->app->consent()->version(), 'New tools: everyone is asked again.');
        $this->app->auth()->logout();

        $page = $this->app->handle(new Request('GET', '/kawa', ''));
        // Only the site's own script, which loads the tools after the visitor allows them.
        $script = '#<script src="/assets/consent\.js\?v=[^"]+" data-config="([^"]+)" defer></script>#';
        $config = preg_match($script, $page->body, $found) === 1 ? json_decode(html_entity_decode($found[1]), true) : self::fail();
        self::assertDoesNotMatchRegularExpression('#<script[^>]+src="https://#', $page->body);
        self::assertIsArray($config);
        self::assertSame(2, $config['v']);
        self::assertSame(['G-ABC123XYZ', 'https://stats.example.com/'], [$config['tools']['ga4'], $config['tools']['matomo_url']]);
        self::assertSame('Akceptuj wszystkie', $config['t']['accept']);
        $csp = (string) $page->header('Content-Security-Policy');
        self::assertStringContainsString('https://www.googletagmanager.com', $csp);
        self::assertStringContainsString('https://stats.example.com', $csp);
        self::assertStringContainsString('https://connect.facebook.net', $csp);
        self::assertNull($page->header('Set-Cookie'));
    }

    public function testAnAnswerIsKeptAsTheRecordOfConsent(): void
    {
        $this->app->consent()->save(['ga4' => 'G-ABC123XYZ', 'gtm' => '', 'matomo_url' => '', 'matomo_site' => '', 'pixel' => '']);
        $sent = $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '1', 'm' => '0']);
        self::assertSame([204, ''], [$sent->status, $sent->body]);
        $this->answer(['id' => 'not-a-visitor', 'v' => '2', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '9', 's' => '1', 'm' => '1']);
        self::assertSame(
            [['visitor' => self::VISITOR, 'version' => 2, 'statistics' => true, 'marketing' => false]],
            array_map(static fn (array $row): array => array_diff_key($row, ['created_at' => true]), $this->app->consent()->recent(5)),
            'Only a real answer to a question that was asked.',
        );
        self::assertSame(['all' => 0, 'some' => 1, 'none' => 0], $this->app->consent()->totals(time() - 60));

        $this->signIn();
        $page = $this->app->handle(new Request('GET', '/admin/cookies', ''));
        self::assertSame(200, $page->status);
        self::assertStringContainsString(self::VISITOR, $page->body);
        $this->post('/admin/cookies/again', []);
        self::assertSame(3, $this->app->consent()->version());

        self::$db->run("UPDATE consents SET created_at = '2020-01-01 00:00:00'");
        $this->app->privacy()->prune(time());
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM consents'), 'Kept as long as form submissions.');
    }

    public function testAVisitorHasOneAnswerPerVersion(): void
    {
        $this->app->consent()->askAgain();
        $this->answer(['id' => self::VISITOR, 'v' => '1', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '1', 'm' => '1']);
        $this->answer(['id' => self::VISITOR, 'v' => '2', 's' => '0', 'm' => '0']);
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM consents'), 'One for each version.');
        self::assertSame(['all' => 1, 'some' => 0, 'none' => 1], $this->app->consent()->totals(time() - 60), 'The later answer stands.');
    }

    public function testANetworkThatSendsTooManyAnswersIsIgnored(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->answer(['id' => sprintf('%032x', $i), 'v' => '1', 's' => '1', 'm' => '1']);
        }
        self::assertSame(20, (int) self::$db->value('SELECT COUNT(*) FROM consents'));
    }

    public function testWrongToolsAreRefused(): void
    {
        $this->signIn();
        $refused = $this->post('/admin/cookies', [
            'ga4' => 'UA-1234-5', 'gtm' => 'GTM-1', 'matomo_url' => 'http://stats.example.com', 'matomo_site' => '',
            'pixel' => 'abc', 'title' => '', 'text' => '', 'page' => '999', 'button' => '',
        ]);
        self::assertSame(422, $refused->status);
        foreach (['ga4', 'gtm', 'matomo_url', 'pixel', 'page'] as $field) {
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        self::assertFalse($this->app->consent()->used());
    }

    /** @param array<string, string> $body */
    private function answer(array $body): Response
    {
        return $this->app->handle(new Request('POST', '/consent', '', body: $body));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    private function signIn(): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf(Roles::ADMIN);
        $id = $this->app->users()->create('admin@example.com', 'Admin', $roleId, 'correct horse battery staple');
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }
}
