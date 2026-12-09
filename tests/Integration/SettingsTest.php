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

/** The site settings screen, and the languages it will not let go of. */
#[RunTestsInSeparateProcesses]
final class SettingsTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('site.name', 'Dotify');
        $this->app->settings()->set('site.locale', 'pl');
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testOnlyThoseWhoManageSettingsSeeThem(): void
    {
        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/settings')->status);
        self::assertSame(403, $this->post(['site_name' => 'Nope'] + $this->valid())->status);
        self::assertSame('Dotify', $this->app->settings()->string('site.name'));

        $this->signIn('admin');
        $page = $this->get('/admin/settings');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('value="Dotify"', $page->body);
    }

    public function testSavesTheSettings(): void
    {
        $home = $this->app->entries()->create('page', 'pl', ['title' => 'Start', 'status' => Entries::PUBLISHED], null);
        $this->signIn('admin');

        $saved = $this->post([
            'site_name' => ' Dotify Sp. z o.o. ',
            'languages' => 'pl, en en',
            'front_page' => (string) $home->id,
            'theme' => 'default',
            'timezone' => 'Europe/Warsaw',
        ]);
        self::assertSame(302, $saved->status);
        $settings = $this->app->settings();
        self::assertSame('Dotify Sp. z o.o.', $settings->string('site.name'));
        self::assertSame(['pl', 'en'], $settings->list('content.locales'));
        self::assertSame($home->id, $settings->int('site.front_page'));
        self::assertSame('Europe/Warsaw', $settings->string('site.timezone'));
        self::assertSame('settings.updated', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
        self::assertStringContainsString('Start', $this->get('/')->body);
    }

    public function testRefusesWhatItCannotUse(): void
    {
        $this->signIn('admin');
        foreach (
            [
                'site_name' => '',
                'timezone' => 'Mars/Olympus',
                'theme' => '../default',
                'front_page' => '999',
                'languages' => ' , ',
            ] as $field => $bad
        ) {
            $refused = $this->post([$field => $bad] + $this->valid());
            self::assertSame(422, $refused->status, $field);
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        foreach (['pl, api', 'pl, EN!', 'pl, ' . str_repeat('x', 4)] as $languages) {
            self::assertSame(422, $this->post(['languages' => $languages] + $this->valid())->status, $languages);
        }
        self::assertSame('Dotify', $this->app->settings()->string('site.name'), 'Nothing was saved.');
        self::assertSame(['pl'], $this->app->settings()->list('content.locales'));
    }

    public function testALanguageKeepsItsContentAndAddresses(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->app->entries()->create('page', 'en', ['title' => 'About'], null);
        $this->app->entries()->create('page', 'pl', ['title' => 'De', 'slug' => 'de'], null);
        $this->signIn('admin');

        $removed = $this->post(['languages' => 'pl'] + $this->valid());
        self::assertSame(422, $removed->status);
        self::assertStringContainsString('EN', $removed->body);

        $hidden = $this->post(['languages' => 'pl, en, de'] + $this->valid());
        self::assertSame(422, $hidden->status, '/de would stop reaching its page.');
        self::assertSame(['pl', 'en'], $this->app->settings()->list('content.locales'));

        self::assertSame(302, $this->post(['languages' => 'pl, en, pt-BR'] + $this->valid())->status);
        self::assertSame(['pl', 'en', 'pt-BR'], $this->app->settings()->list('content.locales'));
    }

    /** @return array<string, string> a form that saves */
    private function valid(): array
    {
        return ['site_name' => 'Dotify', 'languages' => 'pl', 'front_page' => '', 'theme' => 'default', 'timezone' => 'UTC'];
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function get(string $path): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', cookies: $cookies));
    }

    /** @param array<string, string> $body */
    private function post(array $body): Response
    {
        return $this->app->handle(new Request('POST', '/admin/settings', '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }
}
