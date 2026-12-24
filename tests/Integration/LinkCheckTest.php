<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\LinkCheck;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The check after an import: what it finds in published entries, what it suggests, and what the admin does with it. */
#[RunTestsInSeparateProcesses]
final class LinkCheckTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->settings()->set('site.locale', 'pl');
    }

    public function testEachKindOfFindingWithItsSuggestion(): void
    {
        $about = $this->entry('O nas', '<p>x</p>');
        $this->entry('Draft', '<a href="/missing-draft">x</a>', 'draft');
        self::$db->insert('media', [
            'path' => '2026/12/photo.jpg', 'filename' => 'photo.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'created_at' => Database::now(),
        ]);
        $this->mapped('page', 7, $about->id, 'https://stary.example.com/blog/o-nas/');
        $html = '<p><a href="/o-nas">fine</a> <a href="/nigdzie">broken</a> <a href="/uploads/2026/12/photo.jpg">file</a>'
            . '<a href="https://stary.example.com/blog/o-nas/">old</a> <a href="/?p=7">short</a>'
            . '<a href="https://www.example.org/x">other</a>'
            . '<img src="/uploads/2026/12/gone.jpg"><img src="https://stary.example.com/wp-content/uploads/2020/01/photo-300x200.jpg">'
            . '<a href="#top">a</a> <a href="mailto:a@b.pl">m</a></p>';
        $page = $this->entry('Strona', $html, 'published', ['url' => '/o-nas/', 'type' => 'button', 'extra' => ['url' => '/wp-admin/x']]);

        (new LinkCheck($this->app))->check($page->id);

        $found = [];
        foreach ($this->check()->findings() as $finding) {
            $found[$finding['kind'] . ' ' . $finding['address']] = $finding['suggestion'];
        }
        self::assertSame([
            'broken_link /nigdzie' => null,
            'old_address https://stary.example.com/blog/o-nas/' => '/o-nas',
            'old_address /?p=7' => '/o-nas',
            'broken_image /uploads/2026/12/gone.jpg' => null,
            'old_address https://stary.example.com/wp-content/uploads/2020/01/photo-300x200.jpg' => '/uploads/2026/12/photo.jpg',
            'old_address /wp-admin/x' => null,
        ], $found);
        self::assertSame(0, (int) self::$db->value(
            'SELECT COUNT(*) FROM link_findings f JOIN content c ON c.id = f.content_id WHERE c.status = ?',
            ['draft'],
        ));
    }

    public function testAScanGoesInBatchesAndStartsOverAndADismissedFindingStaysDismissed(): void
    {
        $first = $this->entry('Jeden', '<a href="/zly">x</a>');
        $second = $this->entry('Dwa', '<a href="/zly-dwa">x</a>');
        $check = $this->check();

        self::assertFalse($check->scan(1));
        self::assertSame(['Jeden'], array_column($check->findings(), 'title'));
        self::assertFalse($check->scan(1));
        self::assertSame(['Dwa', 'Jeden'], array_column($check->findings(), 'title'));
        self::assertTrue($check->scan(1), 'Nothing left: that was the last.');
        self::assertSame(0, $this->app->settings()->int(LinkCheck::CURSOR));

        $check->dismiss($this->idOf($check, 'Jeden'));
        $check->check($first->id);
        self::assertSame(['Dwa'], array_column($check->findings(), 'title'), 'It stays dismissed.');
        $this->setBody($second, '<a href="/' . $first->slug . '">x</a>');
        $check->check($second->id);
        self::assertSame([], $check->findings(), 'Fixed, so gone.');
    }

    public function testAnAddressWithAnEntryARedirectOrAFileIsNotBroken(): void
    {
        $this->entry('Cel', '<p>x</p>');
        $this->app->redirects()->add(['pl'], '/old', '/cel');
        $page = $this->entry(
            'Strona',
            '<a href="/cel/">a</a><a href="/old">b</a><a href="/assets/icons.svg">c</a><a href="/admin/pages">d</a>',
        );
        $this->app->entries()->create('page', 'pl', ['title' => 'Szkic', 'slug' => 'szkic'], null);
        $page2 = $this->entry('Dwa', '<a href="/szkic">x</a>');

        $this->check()->check($page->id);
        $this->check()->check($page2->id);

        self::assertSame(['/szkic'], array_column($this->check()->findings(), 'address'), 'A draft is not there for visitors.');
    }

    public function testTheRedirectFromARowIsMadeAndNeedsAnAddressAndASuggestion(): void
    {
        $this->signIn('editor');
        $about = $this->entry('O nas', '<p>x</p>');
        $this->mapped('page', 1, $about->id, 'https://stary.example.com/o-nas-stare');
        $page = $this->entry(
            'Strona',
            '<a href="https://stary.example.com/o-nas-stare">a</a><a href="/?p=1">b</a><a href="/nigdzie">c</a>',
        );
        $this->check()->check($page->id);
        $rows = [];
        foreach ($this->check()->findings() as $finding) {
            $rows[$finding['address']] = $finding['id'];
        }

        self::assertStringContainsString('/o-nas-stare', $this->get('/admin/import/links')->body);
        self::assertSame(302, $this->post('/admin/import/links/' . $rows['/?p=1'] . '/redirect')->status);
        self::assertNull($this->app->redirects()->find('pl', '/'), 'A query cannot be told apart, so nothing is made.');
        self::assertSame(302, $this->post('/admin/import/links/' . $rows['/nigdzie'] . '/redirect')->status);
        self::assertNull($this->app->redirects()->find('pl', '/nigdzie'));
        self::assertSame(302, $this->post('/admin/import/links/' . $rows['https://stary.example.com/o-nas-stare'] . '/redirect')->status);
        self::assertSame('/o-nas', $this->app->redirects()->find('pl', '/o-nas-stare')['target'] ?? null);
        self::assertCount(2, $this->check()->findings());

        $this->post('/admin/import/links/' . $rows['/nigdzie'] . '/dismiss');
        self::assertSame(['/?p=1'], array_column($this->check()->findings(), 'address'));
        self::assertSame(302, $this->post('/admin/import/links/check')->status);
    }

    public function testTheTaskIsRegisteredAndTheScreenNeedsPublishRights(): void
    {
        self::assertArrayHasKey('links', $this->app->tasks()->all());
        $this->signIn('viewer');
        self::assertSame(403, $this->get('/admin/import/links')->status);
        self::assertSame(403, $this->post('/admin/import/links/check')->status);
        self::assertSame(403, $this->post('/admin/import/links/1/redirect')->status);
        self::assertSame(403, $this->post('/admin/import/links/1/dismiss')->status);
    }

    public function testVisitorsAreSentToSignIn(): void
    {
        self::assertSame(302, $this->app->handle(new Request('GET', '/admin/import/links', ''))->status);
    }

    private function idOf(LinkCheck $check, string $title): int
    {
        foreach ($check->findings() as $finding) {
            if ($finding['title'] === $title) {
                return $finding['id'];
            }
        }
        self::fail($title);
    }

    private function check(): LinkCheck
    {
        return new LinkCheck($this->app);
    }

    /**
     * @param array<string, mixed>|null $block a button block's content as well
     */
    private function entry(string $title, string $html, string $status = 'published', ?array $block = null): Entry
    {
        $entry = $this->app->entries()->create('page', 'pl', ['title' => $title, 'status' => $status], null);
        $this->setBody($entry, $html, $block);

        return $this->app->entries()->find($entry->id) ?? self::fail();
    }

    /** @param array<string, mixed>|null $block */
    private function setBody(Entry $entry, string $html, ?array $block = null): void
    {
        $children = [['id' => 'b1', 'type' => 'text', 'content' => ['html' => $html]]];
        if ($block !== null) {
            $content = ['label' => 'Go', 'url' => $block['url']];
            $children[] = ['id' => 'b2', 'type' => 'button', 'content' => $content, 'extra' => $block['extra']];
        }
        $column = ['id' => 'c1', 'type' => 'column', 'children' => $children];
        $body = ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [$column]]]];
        self::$db->run('UPDATE content SET body = ? WHERE id = ?', [json_encode($body, JSON_UNESCAPED_SLASHES), $entry->id]);
    }

    private function mapped(string $kind, int $source, int $target, string $address): void
    {
        self::$db->insert('import_map', [
            'site' => 'stary.example.com', 'kind' => $kind, 'source_id' => $source, 'target_id' => $target,
            'data' => json_encode(['id' => $source, 'address' => $address], JSON_UNESCAPED_SLASHES), 'imported_at' => Database::now(),
        ]);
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
        return $this->app->handle(new Request('GET', $path, '', cookies: $this->cookies()));
    }

    private function post(string $path): Response
    {
        $body = [Csrf::FIELD => $this->app->csrf()->token()];

        return $this->app->handle(new Request('POST', $path, '', body: $body, cookies: $this->cookies()));
    }

    /** @return array<string, string> */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
