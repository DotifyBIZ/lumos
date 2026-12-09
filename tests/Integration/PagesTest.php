<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The page list and the editor: who may change what, saving, and the preview it draws. */
#[RunTestsInSeparateProcesses]
final class PagesTest extends DatabaseTestCase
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

    public function testAnAuthorChangesOnlyTheirOwnDrafts(): void
    {
        $author = $this->signIn('author');
        $created = $this->post('/admin/pages', ['title' => 'Kariera']);
        self::assertSame(302, $created->status);
        $own = $this->entries()->findByPath('pl', '/kariera') ?? self::fail('Not created');
        self::assertSame($author, $own->authorId);
        self::assertStringEndsWith('/admin/pages/' . $own->id, (string) $created->header('Location'));
        self::assertSame(200, $this->get('/admin/pages/' . $own->id)->status);

        $theirs = $this->page('Oferta');
        self::assertSame(403, $this->get('/admin/pages/' . $theirs->id)->status);
        self::assertSame(403, $this->save($theirs, ['title' => 'Moja'])->status);
        self::assertSame('Oferta', $this->reload($theirs)->title);

        self::assertSame(403, $this->save($own, ['status' => Entries::PUBLISHED])->status, 'An author cannot publish.');
        self::assertSame(Entries::DRAFT, $this->reload($own)->status);

        $this->entries()->update($own, ['status' => Entries::PUBLISHED]);
        self::assertSame(403, $this->get('/admin/pages/' . $own->id)->status, 'A published page changes in public, so it needs publish.');
    }

    public function testAnEditorSavesAndPublishes(): void
    {
        $page = $this->page('Kariera');
        $this->signIn('editor');

        $saved = $this->save($page, ['title' => 'Praca', 'slug' => 'praca', 'status' => Entries::PUBLISHED]);
        self::assertSame(200, $saved->status);
        $data = $this->json($saved);
        $page = $this->reload($page);
        self::assertSame(['Praca', '/praca', Entries::PUBLISHED], [$page->title, $page->path, $page->status]);
        self::assertSame($page->updatedAt, $data['updatedAt']);
        self::assertSame('/praca?editor=1', $data['preview']);
        self::assertSame('page.published', $this->lastAction());
    }

    public function testOnlyDesignersChangeStyles(): void
    {
        $page = $this->page('Kariera', ['body' => self::body([])]);
        $styled = self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Kariera'], 'style' => ['desktop' => ['title.color' => '#b4610e']]],
        ]);
        $plain = self::body([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Kariera']]]);

        $this->signIn('editor');
        $refused = $this->save($page, ['body' => $styled]);
        self::assertSame(422, $refused->status);
        self::assertArrayHasKey('body', $this->json($refused)['error']['details']['errors']);
        self::assertSame(200, $this->save($page, ['body' => $plain])->status, 'Adding content needs no design.');

        $this->signIn('admin');
        self::assertSame(200, $this->save($this->reload($page), ['body' => $styled])->status);

        $this->signIn('editor', 'editor2');
        $page = $this->reload($page);
        $text = $page->body;
        $text['sections'][0]['children'][0]['children'][0]['content']['html'] = 'Praca';
        self::assertSame(200, $this->save($page, ['body' => $text])->status, 'A style someone else set stays as it was.');
        $heading = $this->reload($page)->body['sections'][0]['children'][0]['children'][0];
        self::assertSame('Praca', $heading['content']['html']);
        self::assertSame('#b4610e', $heading['style']['desktop']['title.color']);
    }

    public function testASaveOverSomeoneElsesIsRefused(): void
    {
        $page = $this->page('Kariera');
        $this->signIn('editor');

        $stale = $this->save($page, ['title' => 'Praca', 'updated_at' => '2000-01-01 00:00:00']);
        self::assertSame(409, $stale->status);
        self::assertSame('conflict', $this->json($stale)['error']['code']);
        self::assertSame('Kariera', $this->reload($page)->title);
    }

    public function testAnUnreadableSaveIsRefused(): void
    {
        $page = $this->page('Kariera');
        $this->signIn('editor');

        $input = $this->input($page);
        unset($input['parent_id']);
        $missing = $this->postJson('/admin/pages/' . $page->id, $input);
        self::assertSame(422, $missing->status);
        self::assertSame('invalid', $this->json($missing)['error']['code']);

        $empty = $this->save($page, ['title' => '']);
        self::assertSame(422, $empty->status);
        self::assertArrayHasKey('title', $this->json($empty)['error']['details']['errors']);
    }

    public function testEveryPostNeedsTheToken(): void
    {
        $page = $this->page('Kariera');
        $this->signIn('editor');

        $request = new Request('POST', '/admin/pages/' . $page->id . '/render', '', body: ['body' => self::body([])], headers: [
            'accept' => 'application/json',
            'content-type' => 'application/json',
        ]);
        self::assertSame(419, $this->app->handle($request)->status);
    }

    public function testThePreviewMarksEveryPart(): void
    {
        $page = $this->page('Kariera');
        $this->signIn('author', 'writer');
        self::assertSame(403, $this->postJson('/admin/pages/' . $page->id . '/render', ['body' => self::body([])])->status);

        $this->signIn('editor');
        $drawn = $this->postJson('/admin/pages/' . $page->id . '/render', ['body' => self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Kariera']],
        ])]);
        self::assertSame(200, $drawn->status);
        $data = $this->json($drawn);
        foreach (['s1', 'c1', 'h1'] as $id) {
            self::assertStringContainsString('data-l-id="' . $id . '"', $data['html']);
        }
        self::assertIsString($data['css']);
    }

    public function testOnlySignedInEditorsGetTheMarkedPage(): void
    {
        $this->page('Kariera', ['status' => Entries::PUBLISHED, 'body' => self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Kariera'], 'style' => ['desktop' => ['title.color' => '#b4610e']]],
        ])]);

        $visitor = $this->get('/kariera', ['editor' => '1']);
        self::assertSame(200, $visitor->status);
        self::assertStringNotContainsString('data-l-', $visitor->body);

        $this->signIn('viewer');
        $editor = $this->get('/kariera', ['editor' => '1']);
        self::assertStringContainsString('<div data-l-body>', $editor->body);
        self::assertStringContainsString('<style data-l-css>', $editor->body);
        self::assertStringContainsString('data-l-id="h1"', $editor->body);
        self::assertSame('no-store', $editor->header('Cache-Control'));
        self::assertStringNotContainsString('data-l-', $this->get('/kariera')->body);
    }

    public function testAPageWithPagesBelowItStays(): void
    {
        $parent = $this->page('Oferta');
        $child = $this->page('Strony', ['parent_id' => $parent->id]);
        $this->signIn('editor');

        $list = $this->get('/admin/pages');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('Oferta', $list->body);
        self::assertStringContainsString('/oferta/strony', $list->body);

        self::assertSame(302, $this->post('/admin/pages/' . $parent->id . '/delete', [])->status);
        self::assertNotNull($this->entries()->find($parent->id), 'Its children would lose their address.');

        $this->post('/admin/pages/' . $child->id . '/delete', []);
        $this->post('/admin/pages/' . $parent->id . '/delete', []);
        self::assertNull($this->entries()->find($child->id));
        self::assertNull($this->entries()->find($parent->id));
        self::assertSame('page.deleted', $this->lastAction());
    }

    /** @param array{slug?: string, parent_id?: int|null, body?: array<string, mixed>, status?: string} $input */
    private function page(string $title, array $input = []): Entry
    {
        return $this->entries()->create('page', 'pl', ['title' => $title] + $input, null);
    }

    /**
     * Sends the editor's save with these fields changed.
     *
     * @param array<string, mixed> $changes
     */
    private function save(Entry $entry, array $changes): Response
    {
        return $this->postJson('/admin/pages/' . $entry->id, $changes + $this->input($entry));
    }

    /** @return array<string, mixed> what the editor sends for this page unchanged */
    private function input(Entry $entry): array
    {
        return [
            'title' => $entry->title,
            'slug' => $entry->slug,
            'parent_id' => $entry->parentId,
            'status' => $entry->status,
            'body' => $entry->body,
            'updated_at' => $entry->updatedAt,
        ];
    }

    /**
     * A body of one section with one column holding these blocks.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private static function body(array $blocks): array
    {
        $column = ['id' => 'c1', 'type' => 'column', 'children' => $blocks];

        return Layout::clean(
            ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [$column]]]],
            null,
            true,
            true,
            static fn (int $id): ?array => null,
        );
    }

    private function signIn(string $role, ?string $name = null): int
    {
        $name ??= $role;
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($name . '@example.com', ucfirst($name), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        return $id;
    }

    private function reload(Entry $entry): Entry
    {
        return $this->entries()->find($entry->id) ?? self::fail('Gone: ' . $entry->id);
    }

    private function entries(): Entries
    {
        return $this->app->entries();
    }

    private function lastAction(): string
    {
        return (string) self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1');
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, '', query: $query, cookies: $this->cookies()));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    /** @param array<string, mixed> $body */
    private function postJson(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: $body, headers: [
            'accept' => 'application/json',
            'content-type' => 'application/json',
            'x-csrf-token' => $this->app->csrf()->token(),
        ]));
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, string> the session cookie once there is a session, as a browser would send it */
    private function cookies(): array
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;

        return $session === null ? [] : [$session->cookieName() => $session->id()];
    }
}
