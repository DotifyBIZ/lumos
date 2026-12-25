<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Controllers\Admin\PackagesController;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;

/** The dashboard shows what needs attention, each part only to those who may open its screen. */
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
        self::assertStringNotContainsString('stat-grid', $body, 'No numbers that repeat the to-dos; page views come when there are some.');
        self::assertStringContainsString('<a class="todo" href="/admin/comments?status=pending">', $body);
        self::assertStringContainsString('1 comment to approve', $body);
        self::assertStringContainsString('<a class="todo" href="/admin/submissions">', $body);
        self::assertStringContainsString('1 new form message', $body);
        self::assertStringNotContainsString('Nothing waiting.', $body);
    }

    public function testAPanelIsHiddenFromWhoMayNotOpenItsScreen(): void
    {
        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Oferta zimowa', 'status' => 'draft'], null);
        $this->app->comments()->add($page->id, 'Ola', 'ola@example.com', 'Super.', null);
        $this->signIn('viewer');

        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;

        self::assertStringNotContainsString('href="/admin/comments"', $body);
        self::assertStringNotContainsString('href="/admin/submissions"', $body);
        self::assertStringNotContainsString('class="todo"', $body);
        self::assertStringContainsString('Oferta zimowa', $body, 'A viewer may see the pages.');
    }

    public function testNothingToDoSaysSo(): void
    {
        $this->signIn('editor');

        self::assertStringContainsString('Nothing waiting.', $this->app->handle(new Request('GET', '/admin', ''))->body);
    }

    public function testReviewsAndBrokenLinksJoinTheToDos(): void
    {
        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Oferta', 'status' => 'published'], null);
        $this->app->entries()->update($page, ['title' => 'Oferta 2'], null, null, static fn (): bool => true);
        self::$db->insert('link_findings', [
            'content_id' => $page->id, 'kind' => 'broken_link', 'address' => '/x', 'dismissed' => 0, 'found_at' => '2026-01-01 00:00:00',
        ]);
        $this->signIn('owner');

        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;

        self::assertStringContainsString('<a class="todo" href="/admin/pages">', $body);
        self::assertStringContainsString('1 page to review', $body);
        self::assertStringContainsString('<a class="todo" href="/admin/import/links">', $body);
        self::assertStringContainsString('1 broken link to fix', $body);
    }

    public function testTheToDosComeFirst(): void
    {
        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Oferta', 'status' => 'draft'], null);
        $this->app->comments()->add($page->id, 'Ola', 'ola@example.com', 'Super.', null);
        $this->signIn('owner');

        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;

        self::assertLessThan((int) strpos($body, 'Oferta'), (int) strpos($body, 'class="todos"'));
    }

    public function testANewerReleaseIsAToDoUnlessNoxManagesTheSite(): void
    {
        $this->app->settings()->set(PackagesController::LATEST, ['version' => '99.0.0', 'zip' => 'x']);
        $this->signIn('owner');
        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;
        self::assertStringContainsString('<a class="todo" href="/admin/update">', $body);
        self::assertStringContainsString('Lumos 99.0.0 is out.', $body);

        $this->app->nox()->connect(time());
        $body = $this->app->handle(new Request('GET', '/admin', ''))->body;
        self::assertStringNotContainsString('href="/admin/update"', $body, 'Nox updates it, after an approved change.');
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
