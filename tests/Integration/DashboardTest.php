<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The dashboard shows what needs attention, each part only to those who may open its screen. */
#[RunTestsInSeparateProcesses]
final class DashboardTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
    }

    public function testItCountsADraftACommentAndASubmission(): void
    {
        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Oferta zimowa', 'status' => 'draft'], null);
        $this->app->comments()->add($page->id, 'Ola', 'ola@example.com', 'Super.', null);
        $this->app->forms()->store($page->id, 'form-1', 'Kontakt', '/oferta', [['label' => 'Imię', 'value' => 'Jan', 'type' => 'text']]);
        $this->signIn('owner');

        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;

        self::assertStringContainsString('Oferta zimowa', $body);
        foreach (['/admin/pages', '/admin/comments', '/admin/submissions'] as $href) {
            self::assertMatchesRegularExpression(
                '#<a class="stat card--interactive" href="' . $href . '">'
                . '<span class="stat__label">[^<]+</span><span class="stat__value">1</span>#',
                $body,
            );
        }
        self::assertStringNotContainsString('All caught up.', $body);
    }

    public function testAPanelIsHiddenFromWhoMayNotOpenItsScreen(): void
    {
        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Oferta zimowa', 'status' => 'draft'], null);
        $this->app->comments()->add($page->id, 'Ola', 'ola@example.com', 'Super.', null);
        $this->signIn('viewer');

        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;

        self::assertStringNotContainsString('href="/admin/comments"', $body);
        self::assertStringNotContainsString('href="/admin/submissions"', $body);
        self::assertStringContainsString('Oferta zimowa', $body, 'A viewer may see the pages.');
    }

    public function testNothingToDoSaysSo(): void
    {
        $this->signIn('editor');

        self::assertStringContainsString('All caught up.', $this->app->handle(new Request('GET', '/admin', ''))->body);
    }

    private function signIn(string $role): void
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $user = $this->app->users()->find($id) ?? self::fail();
        $this->app->handle(new Request('GET', '/admin/login', ''));
        $this->app->auth()->login($user, 'password');
    }
}
