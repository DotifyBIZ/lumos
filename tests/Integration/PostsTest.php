<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Posts: the article editor, publishing and scheduling, and a post on the site. */
#[RunTestsInSeparateProcesses]
final class PostsTest extends DatabaseTestCase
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
        $this->app->settings()->set('site.timezone', 'Europe/Warsaw');
    }

    public function testAnEditorWritesAndPublishesAPost(): void
    {
        $this->signIn('editor');
        self::assertSame(200, $this->get('/admin/posts/new')->status);
        $image = $this->image();

        $created = $this->post('/admin/posts', [
            'title' => 'Nowa usługa',
            'body' => '<p>Mamy <b>nową</b> usługę.<script>alert(1)</script></p><h2>Szczegóły</h2>',
            'excerpt' => "Krótko\no usłudze",
            'image_id' => (string) $image,
            'published_at' => '',
            'status' => 'published',
        ]);
        self::assertSame(302, $created->status);
        $post = $this->app->entries()->findByPath('pl', '/nowa-usluga') ?? self::fail('Not created');
        self::assertStringEndsWith('/admin/posts/' . $post->id, (string) $created->header('Location'));
        self::assertSame(
            ['post', Entries::PUBLISHED, 'Krótko o usłudze', $image],
            [$post->type, $post->status, $post->excerpt, $post->imageId],
        );
        self::assertSame('post.published', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $page = $this->get('/nowa-usluga')->body;
        self::assertStringContainsString('<p>Mamy <strong>nową</strong> usługę.</p><h2>Szczegóły</h2>', $page, 'The text, cleaned.');
        self::assertStringNotContainsString('l-section', $page, 'Text alone needs no layout.');
        self::assertStringNotContainsString('alert(1)', $page);
        self::assertStringContainsString('class="entry__date"', $page, 'The theme\'s post template.');
        self::assertStringContainsString('src="/uploads/2026/12/kawa.jpg"', $page);

        $editor = $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringContainsString('Mamy <strong>nową</strong> usługę.', $editor);
        self::assertStringContainsString('Nowa usługa', $this->get('/admin/posts')->body);
    }

    public function testTheFirstSaveWinsAndALaterDateWaits(): void
    {
        $post = $this->app->entries()->create('post', 'pl', ['title' => 'Kariera'], null);
        $this->signIn('editor');
        $stale = $this->save($post, ['title' => 'Praca', 'body' => '<script>alert(2)</script>', 'updated_at' => '2000-01-01 00:00:00']);
        self::assertSame(409, $stale->status);
        self::assertStringContainsString('value="Praca"', $stale->body, 'What was sent is shown again.');
        self::assertStringNotContainsString('alert(2)', $stale->body, 'Shown again cleaned.');
        self::assertSame('Kariera', $this->reload($post)->title);

        self::assertSame(422, $this->save($post, ['published_at' => '2026-13-01T10:00'])->status);
        self::assertSame(422, $this->save($post, ['image_id' => '999'])->status, 'Only an image from the library.');
        self::assertSame(422, $this->save($post, ['excerpt' => str_repeat('a', 1001)])->status);
        try {
            $this->app->entries()->update($post, ['published_at' => '2026-02-30 10:00:00'], null, null);
            self::fail('A date that does not exist is stored.');
        } catch (ValidationException) {
        }

        self::assertSame(302, $this->save($post, ['published_at' => '2099-06-01T12:00', 'status' => 'published'])->status);
        $scheduled = $this->reload($post);
        self::assertSame('2099-06-01 10:00:00', $scheduled->publishedAt, 'Warsaw summer time is two hours ahead of UTC.');
        self::assertSame(404, $this->get('/kariera')->status, 'Not before its date.');
        self::assertStringContainsString('Zaplanowano', $this->get('/admin/posts')->body);
        $editor = $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringContainsString('value="2099-06-01T12:00"', $editor, 'Shown in the site\'s time.');

        self::assertSame(302, $this->save($scheduled, ['status' => 'draft'])->status);
        self::assertSame(Entries::DRAFT, $this->reload($post)->status);
        self::assertSame('post.unpublished', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
    }

    public function testAnAuthorWritesDraftsOnly(): void
    {
        $theirs = $this->app->entries()->create('post', 'pl', ['title' => 'Cudzy'], null);
        $this->signIn('author');
        self::assertSame(403, $this->post('/admin/posts', ['title' => 'Mój', 'status' => 'published'])->status);
        self::assertSame(302, $this->post('/admin/posts', ['title' => 'Mój'])->status);
        self::assertSame(Entries::DRAFT, ($this->app->entries()->findByPath('pl', '/moj') ?? self::fail())->status);
        self::assertSame(403, $this->get('/admin/posts/' . $theirs->id)->status);
        self::assertSame(403, $this->save($theirs, ['title' => 'Mój teraz'])->status);
        self::assertSame(403, $this->postJson('/admin/posts/' . $theirs->id . '/editing', [])->status);

        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Strona'], null);
        $this->signIn('editor');
        self::assertSame(404, $this->get('/admin/posts/' . $page->id)->status, 'A page is not a post.');
        self::assertSame(302, $this->post('/admin/posts/' . $theirs->id . '/delete', [])->status);
        self::assertNull($this->app->entries()->find($theirs->id));
    }

    public function testAPageListsTheNewestLivePostsInItsLanguage(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $entries = $this->app->entries();
        $live = static fn (string $when): array => ['status' => Entries::PUBLISHED, 'published_at' => $when];
        $entries->create('post', 'pl', ['title' => 'Najstarszy'] + $live('2026-01-01 10:00:00'), null);
        $entries->create('post', 'pl', ['title' => 'Starszy', 'excerpt' => 'Krótko'] + $live('2026-02-01 10:00:00'), null);
        $entries->create('post', 'pl', ['title' => 'Nowy', 'image_id' => $this->image()] + $live('2026-03-01 10:00:00'), null);
        $entries->create('post', 'pl', ['title' => 'Szkic'], null);
        $entries->create('post', 'pl', ['title' => 'Wycofany', 'status' => Entries::DRAFT, 'published_at' => '2026-05-01 10:00:00'], null);
        $entries->create('post', 'pl', ['title' => 'Jutrzejszy'] + $live('2099-01-01 10:00:00'), null);
        $news = $entries->create('post', 'en', ['title' => 'English'] + $live('2026-04-01 10:00:00'), null);
        $block = ['id' => 'p', 'type' => 'posts', 'content' => ['count' => 2]];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$block]],
        ]]]];
        $entries->create('page', 'pl', ['title' => 'Blog', 'body' => $body, 'status' => Entries::PUBLISHED], null);

        $page = $this->get('/blog')->body;
        self::assertMatchesRegularExpression('#href="/nowy">Nowy</a>.*href="/starszy">Starszy</a>#s', $page, 'Newest first.');
        self::assertStringContainsString('src="/uploads/2026/12/kawa.jpg"', $page);
        self::assertStringContainsString('>Krótko</p>', $page);
        foreach (['Najstarszy', 'Szkic', 'Wycofany', 'Jutrzejszy', 'English'] as $hidden) {
            self::assertStringNotContainsString($hidden, $page);
        }
        self::assertStringContainsString('.l-posts__grid{', $page, 'Its CSS comes with it.');

        // The page editor draws it in the page's language, with its address.
        $english = $entries->create('page', 'en', ['title' => 'News'], null);
        $this->signIn('editor');
        $drawn = $this->postJson('/admin/pages/' . $english->id . '/render', ['body' => $body]);
        $html = (string) (json_decode($drawn->body, true)['html'] ?? '');
        self::assertStringContainsString('href="/en/english">English</a>', $html);
        self::assertStringNotContainsString('Nowy', $html);
        $entries->delete($news);
        $drawn = $this->postJson('/admin/pages/' . $english->id . '/render', ['body' => $body]);
        self::assertStringContainsString('No posts yet', $drawn->body, 'In the page\'s language.');
    }

    public function testEachLanguageHasAFeedOfItsNewestPosts(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->app->settings()->set('site.url', 'https://example.com/');
        $entries = $this->app->entries();
        $entries->create('post', 'pl', ['title' => 'Kawa & herbata', 'excerpt' => 'O <napojach>', 'status' => Entries::PUBLISHED], null);
        $entries->create('post', 'pl', ['title' => 'Szkic'], null);
        $entries->create('post', 'en', ['title' => 'Coffee', 'status' => Entries::PUBLISHED], null);

        $feed = $this->get('/feed');
        self::assertSame('application/rss+xml; charset=utf-8', $feed->header('Content-Type'));
        $xml = simplexml_load_string($feed->body) ?: self::fail('Not XML: ' . $feed->body);
        $channel = $xml->channel;
        $fields = array_map(strval(...), [$channel->title, $channel->link, $channel->language]);
        self::assertSame(['Dotify', 'https://example.com/', 'pl'], $fields);
        self::assertCount(1, $xml->channel->item);
        self::assertSame('Kawa & herbata', (string) $xml->channel->item[0]->title);
        self::assertSame('https://example.com/kawa-herbata', (string) $xml->channel->item[0]->link);
        self::assertSame('O <napojach>', (string) $xml->channel->item[0]->description);

        $english = simplexml_load_string($this->get('/en/feed')->body) ?: self::fail();
        self::assertSame('https://example.com/en/coffee', (string) $english->channel->item[0]->link);
        $page = $this->get('/kawa-herbata')->body;
        self::assertStringContainsString('<link rel="alternate" type="application/rss+xml" href="/feed">', $page);
        self::assertSame(404, $this->get('/de/feed')->status);
    }

    private function image(): int
    {
        return self::$db->insert('media', [
            'path' => '2026/12/kawa.jpg', 'filename' => 'kawa.jpg', 'mime' => 'image/jpeg', 'size' => 100,
            'width' => 800, 'height' => 600, 'created_at' => Database::now(),
        ]);
    }

    /**
     * Sends the article editor's form with these fields changed.
     *
     * @param array<string, string> $changes
     */
    private function save(Entry $post, array $changes): Response
    {
        return $this->post('/admin/posts/' . $post->id, $changes + [
            'title' => $post->title,
            'slug' => $post->slug,
            'excerpt' => $post->excerpt,
            'body' => '',
            'image_id' => '',
            'published_at' => '',
            'updated_at' => $post->updatedAt,
        ]);
    }

    private function reload(Entry $entry): Entry
    {
        return $this->app->entries()->find($entry->id) ?? self::fail('Gone: ' . $entry->id);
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
}
