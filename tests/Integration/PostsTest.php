<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Members;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Spam;
use Dotify\Lumos\Security\Csrf;

/** Posts: the article editor, publishing and scheduling, and a post on the site. */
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

    public function testThePostEditorKeepsItsActionsInOneBarForPhones(): void
    {
        $this->signIn('editor');

        $body = $this->get('/admin/posts/new')->body;

        self::assertMatchesRegularExpression('~post-editor__actions">\s*<button[^>]*>Zapisz</button>\s*<button[^>]*>\s*Opublikuj~', $body);
        self::assertStringContainsString('post-editor__image', $body, 'The main image can come first on a phone.');
    }

    public function testAnEditorWritesAndPublishesAPost(): void
    {
        $this->signIn('editor');
        $new = $this->get('/admin/posts/new');
        self::assertSame(200, $new->status);
        self::assertMatchesRegularExpression('~value="published">\s*Opublikuj\s*<~', $new->body, 'Publish, not "publish on".');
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

        $this->save($post, ['body' => '<p>Mamy kawę: <img data-media="' . $image . '" alt="Filiżanka kawy"></p>']);
        $expected = '<img src="/uploads/2026/12/kawa.jpg" alt="Filiżanka kawy" width="800" height="600" loading="lazy"';
        self::assertStringContainsString($expected, $this->get('/nowa-usluga')->body, 'An image in the text, with its size and alt text.');
        self::assertStringContainsString($expected, $this->get('/admin/posts/' . $post->id)->body, 'Back in the editor.');
        self::assertStringContainsString('Nowa usługa', $this->get('/admin/posts')->body);
    }

    public function testAPostEditorShowsAndSavesTheFieldsOfPosts(): void
    {
        $this->signIn('editor');
        Types::saveFields($this->app->settings(), 'post', [['label' => 'Ocena', 'kind' => 'number']]);
        $post = $this->app->entries()->create('post', 'pl', [
            'title' => 'Cygaro', 'body' => self::text('<p>Tekst</p>'), 'fields' => ['ocena' => '90'],
        ], null);

        self::assertStringContainsString('name="fields[ocena]"', $this->get('/admin/posts/' . $post->id)->body);
        self::assertStringContainsString('value="90"', $this->get('/admin/posts/' . $post->id)->body);
        $this->save($post, ['fields' => ['ocena' => '94']]);
        self::assertSame(['ocena' => '94'], $this->reload($post)->fields);
    }

    public function testASaveMadeMeanwhileMerges(): void
    {
        [$post, $opened] = $this->opened();
        $theirs = $this->save($post, ['excerpt' => 'Krótko', 'tags' => 'kawa'] + $opened);
        self::assertSame(302, $theirs->status);

        $mine = $this->save($post, ['title' => 'Praca', 'body' => '<p>Mój tekst</p>'] + $opened);
        self::assertSame(302, $mine->status);
        $post = $this->reload($post);
        self::assertSame(['Praca', 'Krótko'], [$post->title, $post->excerpt]);
        self::assertStringContainsString('Mój tekst', $this->get('/admin/posts/' . $post->id)->body);
        self::assertSame(['kawa'], array_column($this->app->terms()->of($post->id), 'name'), 'Their tags stay.');
    }

    public function testAClashKeepsTheirsAndShowsYours(): void
    {
        [$post, $opened] = $this->opened();
        self::assertSame(302, $this->save($post, ['title' => 'Ich tytuł'] + $opened)->status);

        $held = $this->save($post, ['title' => 'Mój tytuł', 'excerpt' => 'Mój opis'] + $opened);
        self::assertSame(409, $held->status);
        self::assertStringContainsString('value="Ich tytuł"', $held->body);
        self::assertStringContainsString('Mój opis</textarea>', $held->body, 'What did not clash is kept.');
        self::assertMatchesRegularExpression('/post-editor__yours.*Mój tytuł/s', $held->body);
        $post = $this->reload($post);
        self::assertSame(['Ich tytuł', ''], [$post->title, $post->excerpt], 'Nothing is saved.');
        self::assertStringContainsString('value="' . $post->updatedAt . '"', $held->body, 'Built on their save now.');
    }

    public function testASaveWithoutItsBaseIsRefusedAndALaterDateWaits(): void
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

    public function testTwoEditorsSeeEachOthersChangesWithoutSaving(): void
    {
        $body = self::text('<p>Praca</p><p>Zespół</p>');
        $post = $this->app->entries()->create('post', 'pl', ['title' => 'Kariera', 'body' => $body], null);
        $live = '/admin/posts/' . $post->id . '/live';
        $anna = $this->signIn('editor');
        $start = $this->json($this->postJson($live, ['epoch' => null, 'seq' => -1]));
        $saved = $start['state'];
        self::assertSame(['Kariera', '<p>Praca</p><p>Zespół</p>', ''], [$saved['title'], $saved['body'], $saved['seo_title']]);

        $this->signIn(Roles::ADMIN);
        $sent = $this->json($this->postJson($live, ['epoch' => 1, 'seq' => 0, 'base' => $saved, 'mine' => [
            'title' => 'Kariera u nas', 'body' => '<p>Praca</p><p>Nasz zespół</p>',
        ] + $saved]));
        self::assertSame([], $sent['changed'], 'Nothing to take in: it is all theirs.');

        // Anna typed in the other paragraph, from the same start.
        $this->loginAs($anna);
        $both = $this->json($this->postJson($live, ['epoch' => 1, 'seq' => 0, 'base' => $saved, 'mine' => [
            'body' => '<p>Praca dla Ciebie</p><p>Zespół</p>', 'seo_noindex' => '1',
        ] + $saved]));
        self::assertSame(2, $both['seq']);
        self::assertSame(['Kariera u nas', '<p>Praca dla Ciebie</p><p>Nasz zespół</p>', '1'], [
            $both['state']['title'], $both['state']['body'], $both['state']['seo_noindex'],
        ]);
        self::assertSame(['title', 'body'], $both['changed'], 'What she takes in.');
        self::assertSame('Kariera', $this->reload($post)->title, 'Nothing is saved.');

        $bad = ['epoch' => 1, 'seq' => 2, 'base' => $saved, 'mine' => ['categories' => ['x']] + $saved];
        self::assertSame(422, $this->postJson($live, $bad)->status);
        $xss = $this->json($this->postJson($live, ['epoch' => 1, 'seq' => 2, 'base' => $both['state'], 'mine' => [
            'body' => '<p onclick="x()">Praca</p><script>x()</script>',
        ] + $both['state']]));
        self::assertStringNotContainsString('script', $xss['state']['body'], 'Cleaned as saving cleans it.');
        self::assertStringNotContainsString('onclick', $xss['state']['body']);
    }

    public function testUnsavedChangesToAPostAreKeptAsAPrivateCopyAndOfferedBack(): void
    {
        [$post, $form] = $this->opened();
        $draft = '/admin/posts/' . $post->id . '/draft';
        $live = $this->json($this->postJson('/admin/posts/' . $post->id . '/live', ['epoch' => null, 'seq' => -1]))['state'];
        $copy = fn (array $changes): array => ['live' => $live, 'form' => http_build_query($changes + [
            'title' => 'Kariera', 'slug' => 'kariera', 'excerpt' => '', 'published_at' => '', 'image_id' => '', 'tags' => '',
            Csrf::FIELD => 'not kept', 'unknown' => 'not kept',
        ] + $form)];
        self::assertSame(422, $this->postJson($draft, ['live' => null] + $copy([]))->status);
        self::assertSame(422, $this->postJson($draft, ['form' => ['title' => 'x']] + $copy([]))->status);
        self::assertSame(200, $this->postJson($draft, $copy([]))->status);
        $edit = fn (): string => $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringNotContainsString('?restore=1', $edit(), 'Nothing differs: nothing offered.');

        $revisions = self::$db->value('SELECT COUNT(*) FROM content_revisions');
        $changed = $copy(['title' => 'Kariera u nas', 'body' => '<p>Tekst<script>x()</script></p>']);
        self::assertSame(200, $this->postJson($draft, $changed)->status);
        $now = $this->reload($post);
        self::assertSame(['Kariera', '2026-01-01 10:00:00'], [$now->title, $now->updatedAt], 'The post does not change.');
        self::assertSame($revisions, self::$db->value('SELECT COUNT(*) FROM content_revisions'));
        $kept = json_decode((string) self::$db->value('SELECT state FROM content_drafts'), true);
        self::assertArrayNotHasKey(Csrf::FIELD, $kept['form']);
        self::assertArrayNotHasKey('unknown', $kept['form']);
        self::assertStringNotContainsString('script', $kept['form']['body'], 'Cleaned as saving cleans it.');

        $offer = $edit();
        self::assertStringContainsString('href="/admin/posts/' . $post->id . '?restore=1"', $offer);
        self::assertStringContainsString('value="Kariera"', $offer, 'Offered, not filled in.');
        $restored = $this->get('/admin/posts/' . $post->id, ['restore' => '1'])->body;
        self::assertStringContainsString('value="Kariera u nas"', $restored);
        self::assertStringContainsString('name="updated_at" value="2026-01-01 10:00:00"', $restored, 'From the post it was made on.');
        self::assertStringContainsString('"restored":{"title":"Kariera"', $restored);

        $this->signIn(Roles::ADMIN);
        self::assertStringNotContainsString('?restore=1', $edit(), 'Only the person who made it sees it.');
        self::assertSame(302, $this->save($this->reload($post), ['title' => 'Oferty pracy'])->status);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM content_drafts'), 'Someone else\'s save leaves the copy.');

        $this->loginAs((int) self::$db->value("SELECT id FROM users WHERE email = 'editor@example.com'"));
        self::assertSame(302, $this->post($draft, ['discard' => '1'])->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM content_drafts'), 'Discarded.');
        $this->postJson($draft, $copy(['title' => 'Kariera u nas']));
        self::assertSame(302, $this->save($this->reload($post), ['title' => 'Kariera u nas'])->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM content_drafts'), 'Saving removes it.');

        $this->signIn('author');
        self::assertSame(403, $this->postJson($draft, $copy([]))->status, 'Only someone who may change the post.');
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

    public function testPostsCanBeListedOldestFirstByTitleOrAtRandom(): void
    {
        $entries = $this->app->entries();
        foreach (['Beta' => '2026-02-01 10:00:00', 'Gamma' => '2026-01-01 10:00:00', 'Alfa' => '2026-03-01 10:00:00'] as $title => $when) {
            $entries->create('post', 'pl', ['title' => $title, 'status' => Entries::PUBLISHED, 'published_at' => $when], null);
        }
        $titles = fn (string $order): array => array_column($entries->latest('post', 'pl', 10, null, 0, $order), 'title');

        self::assertSame(['Alfa', 'Beta', 'Gamma'], $titles('newest'));
        self::assertSame(['Gamma', 'Beta', 'Alfa'], $titles('oldest'));
        self::assertSame(['Alfa', 'Beta', 'Gamma'], $titles('title'));
        self::assertEqualsCanonicalizing(['Alfa', 'Beta', 'Gamma'], $titles('random'));
        self::assertSame(['Alfa', 'Beta', 'Gamma'], $titles('whatever'), 'An unknown order is newest first.');
    }

    public function testACategoryListHasThePostsOfItsSubcategories(): void
    {
        $entries = $this->app->entries();
        $db = $this->app->db();
        $live = ['status' => Entries::PUBLISHED, 'published_at' => '2026-02-01 10:00:00'];
        $old = $entries->create('post', 'pl', ['title' => 'Stary'] + $live, null);
        $new = $entries->create('post', 'pl', ['title' => 'Nowy'] + $live, null);
        $deep = $entries->create('post', 'pl', ['title' => 'Głęboki'] + $live, null);
        $other = $entries->create('post', 'pl', ['title' => 'Inny'] + $live, null);
        $terms = $this->app->terms();
        foreach ([[$old, 'Recenzje'], [$new, 'Kuba'], [$deep, 'Hawana'], [$other, 'Porady']] as [$entry, $name]) {
            $terms->file($entry->id, 'pl', 'category', ['ids' => [], 'names' => [$name]]);
        }
        $id = static fn (string $slug): int => $terms->find('category', 'pl', $slug)['id'] ?? 0;
        $db->run('UPDATE terms SET parent_id = ? WHERE id = ?', [$id('recenzje'), $id('kuba')]);
        $db->run('UPDATE terms SET parent_id = ? WHERE id = ?', [$id('kuba'), $id('hawana')]);
        $titles = fn (string $slug): array => array_column($entries->latest('post', 'pl', 10, $id($slug)), 'title');

        self::assertEqualsCanonicalizing(['Stary', 'Nowy', 'Głęboki'], $titles('recenzje'));
        self::assertEqualsCanonicalizing(['Nowy', 'Głęboki'], $titles('kuba'));
        self::assertSame(['Głęboki'], $titles('hawana'));
        self::assertSame(['Inny'], $titles('porady'));
        $leaving = fn (?int $in, int ...$out): array
            => array_column($entries->latest('post', 'pl', 10, $in, 0, 'newest', array_values($out)), 'title');
        self::assertSame(['Stary'], $leaving($id('recenzje'), $id('kuba')), 'A category left out takes the ones below it along.');
        self::assertEqualsCanonicalizing(['Stary', 'Nowy', 'Inny'], $leaving(null, $id('hawana')));
    }

    public function testPostCardsCanListOneCategoryAndLeaveOutTheirDateAndSummary(): void
    {
        $entries = $this->app->entries();
        $live = ['status' => Entries::PUBLISHED, 'published_at' => '2026-02-01 10:00:00', 'excerpt' => 'Krótko'];
        $news = $entries->create('post', 'pl', ['title' => 'Relacja'] + $live, null);
        $entries->create('post', 'pl', ['title' => 'Poradnik'] + $live, null);
        $this->app->terms()->file($news->id, 'pl', 'category', ['ids' => [], 'names' => ['Aktualności']]);
        $category = $this->app->terms()->find('category', 'pl', 'aktualnosci')['id'] ?? 0;
        $block = ['id' => 'p', 'type' => 'posts', 'content' => [
            'count' => 4, 'category' => $category, 'look' => 'card', 'date' => false, 'excerpt' => false, 'more' => 'Sprawdź »',
        ]];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$block]],
        ]]]];
        $entries->create('page', 'pl', ['title' => 'Blog', 'body' => $body, 'status' => Entries::PUBLISHED], null);

        $page = $this->get('/blog')->body;
        self::assertStringContainsString('<div class="l-posts__grid l-posts__grid--card">', $page);
        self::assertStringContainsString('href="/relacja">Relacja</a>', $page);
        self::assertStringNotContainsString('Poradnik', $page, 'Only the category.');
        self::assertStringNotContainsString('class="l-posts__date"', $page);
        self::assertStringNotContainsString('Krótko', $page);
        self::assertStringContainsString('<span class="l-posts__more" aria-hidden="true">Sprawdź »</span>', $page);
    }

    public function testPostCardsCanShowTheNewestLargeBesideTheOthers(): void
    {
        $entries = $this->app->entries();
        foreach (['Pierwszy' => '03', 'Drugi' => '02', 'Trzeci' => '01'] as $title => $day) {
            $entries->create('post', 'pl', [
                'title' => $title, 'status' => Entries::PUBLISHED, 'published_at' => "2026-02-$day 10:00:00",
            ], null);
        }
        $page = static fn (string $layout): array => ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [
                ['id' => 'p', 'type' => 'posts', 'content' => ['count' => 3, 'layout' => $layout]],
            ]],
        ]]]];
        $entries->create('page', 'pl', ['title' => 'Blog', 'body' => $page('featured'), 'status' => Entries::PUBLISHED], null);
        $entries->create('page', 'pl', ['title' => 'Siatka', 'body' => $page('grid'), 'status' => Entries::PUBLISHED], null);

        $featured = $this->get('/blog')->body;
        self::assertStringContainsString('<div class="l-posts__grid l-posts__grid--featured">', $featured);
        self::assertMatchesRegularExpression('#Pierwszy.*<div class="l-posts__side">.*Drugi.*Trzeci.*</div>\s*</div>#s', $featured);
        self::assertStringContainsString('.l-posts__grid--featured{', $featured, 'Its CSS comes with it.');

        $grid = $this->get('/siatka')->body;
        self::assertStringContainsString('<div class="l-posts__grid">', $grid);
        self::assertStringNotContainsString('l-posts__side"', $grid);
    }

    public function testPostCardsCanShowTheirCategoryOnTheImageAndTheirAuthorBeforeALongDate(): void
    {
        $entries = $this->app->entries();
        $live = ['status' => Entries::PUBLISHED, 'published_at' => '2025-10-06 10:00:00', 'author_name' => 'Anna Kowalska'];
        $post = $entries->create('post', 'pl', ['title' => '5 lat później'] + $live, null);
        $this->app->terms()->file($post->id, 'pl', 'category', ['ids' => [], 'names' => ['News', 'Aktualności']]);
        $block = ['id' => 'p', 'type' => 'posts', 'content' => [
            'count' => 3, 'look' => 'card', 'badge' => true, 'author' => true, 'format' => 'long',
        ]];
        $body = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$block]],
        ]]]];
        $entries->create('page', 'pl', ['title' => 'Start', 'body' => $body, 'status' => Entries::PUBLISHED], null);

        $page = $this->get('/start')->body;
        self::assertStringContainsString('<span class="l-posts__badge">Aktualności</span>', $page, 'The first category by name.');
        $meta = '#<p class="l-posts__date">Anna Kowalska • <time [^>]+>6 października 2025</time></p>#';
        self::assertMatchesRegularExpression($meta, $page);
        $foot = '#<div class="l-posts__text">(?:(?!</div>).)*</div>\s*<p class="l-posts__date">#s';
        self::assertMatchesRegularExpression($foot, $page, 'On a card, as in Elementor\'s, the author and date sit at its foot.');

        $block['content']['format'] = 'iso';
        $body['sections'][0]['children'][0]['children'] = [$block];
        $entries->create('page', 'pl', ['title' => 'Iso', 'body' => $body, 'status' => Entries::PUBLISHED], null);
        $iso = 'Anna Kowalska • <time datetime="2025-10-06T10:00:00Z">2025-10-06</time>';
        self::assertStringContainsString($iso, $this->get('/iso')->body);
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

    public function testWithReviewsOnANewPostByAnAuthorWaitsForReviewAndWithReviewsOffItIsForbidden(): void
    {
        $this->app->settings()->set('content.review', true);
        $author = $this->signIn('author');
        $this->post('/admin/posts', ['title' => 'Kawa', 'body' => '<p>Parzymy.</p>', 'status' => 'published']);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        self::assertSame(Entries::DRAFT, $post->status);
        self::assertSame($author, $post->pendingBy);
        self::assertSame(404, $this->get('/kawa')->status);

        $this->app->settings()->set('content.review', false);
        self::assertSame(403, $this->post('/admin/posts', ['title' => 'Herbata', 'status' => 'published'])->status);
    }

    public function testWithReviewsOnAChangeToALivePostGoesPublicOnlyOnceApproved(): void
    {
        $this->app->settings()->set('content.review', true);
        $author = $this->signIn('author');
        $this->post('/admin/posts', ['title' => 'Kawa', 'body' => '<p>Parzymy kawę.</p>', 'category' => 'Porady']);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $form = $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringContainsString('name="status" value="published"', $form, 'Send for review.');

        self::assertSame(302, $this->save($post, ['status' => 'published', 'categories' => [], 'category' => 'Porady'])->status);
        $sent = $this->reload($post);
        self::assertSame(Entries::DRAFT, $sent->status, 'Sent for review, not published.');
        self::assertSame($author, $sent->pendingBy);
        self::assertSame(403, $this->review($sent, 'approve')->status, 'An author cannot approve.');

        $editor = $this->signIn('editor');
        self::assertStringContainsString('value="approve"', $this->get('/admin/posts/' . $post->id)->body);
        self::assertSame(302, $this->review($sent, 'approve')->status);
        $live = $this->reload($post);
        self::assertSame(Entries::PUBLISHED, $live->status);
        self::assertNull($live->pending);
        self::assertSame(['Porady'], array_column($this->app->terms()->of($post->id), 'name'));

        $this->loginAs($author);
        self::assertSame(200, $this->get('/admin/posts/' . $post->id)->status, 'With reviews on, an author may change their live post.');
        self::assertSame(403, $this->post('/admin/posts/' . $post->id . '/delete', [])->status, 'Deletes are not held for review.');
        self::assertNotNull($this->app->entries()->find($post->id));
        $changed = ['title' => 'Kawa po turecku', 'body' => '<p>Parzymy kawę w tygielku.</p>', 'categories' => [], 'tags' => 'tygielek'];
        $this->save($live, $changed);
        self::assertSame('Kawa', $this->reload($post)->title, 'Not public yet.');
        self::assertStringNotContainsString('tygielku', $this->get('/kawa')->body);
        $form = $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringContainsString('Kawa po turecku', $form, 'The form shows the change.');
        self::assertStringContainsString('value="tygielek"', $form);

        $this->loginAs($editor);
        self::assertSame(302, $this->review($this->reload($post), 'reject')->status);
        self::assertNull($this->reload($post)->pending);
        self::assertSame('Kawa', $this->reload($post)->title);

        $this->loginAs($author);
        $this->save($this->reload($post), ['title' => 'Kawa po turecku', 'categories' => [], 'tags' => 'tygielek']);
        $this->loginAs($editor);
        $waiting = $this->reload($post);
        $this->post('/admin/posts/' . $post->id . '/review', ['decision' => 'approve', 'updated_at' => '2000-01-01 00:00:00']);
        self::assertNotNull($this->reload($post)->pending, 'Not a change the reviewer did not see.');
        $this->review($waiting, 'approve');
        self::assertSame('Kawa po turecku', $this->reload($post)->title);
        self::assertSame(['tygielek'], array_column($this->app->terms()->of($post->id), 'name'), 'Filed as the author sent it.');
        self::assertStringContainsString('Kawa po turecku', $this->get('/kawa')->body);
    }

    public function testPublishAndUnpublishDatesAreSavedInTheSiteTimeZoneAndAHeldScheduledChangeIsApproved(): void
    {
        $this->signIn('editor');
        $this->post('/admin/posts', ['title' => 'Kawa', 'body' => '<p>Parzymy.</p>']);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $dates = ['publish_at' => '2026-12-24T10:00', 'unpublish_at' => '2026-12-24T09:00'];
        $refused = $this->save($post, $dates);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('name="unpublish_at"', $refused->body);

        $dates['unpublish_at'] = '2026-12-31T23:30';
        self::assertSame(302, $this->save($post, $dates)->status);
        $saved = $this->reload($post);
        self::assertSame(['2026-12-24 09:00:00', '2026-12-31 22:30:00'], [$saved->publishAt, $saved->unpublishAt]);
        self::assertStringContainsString('value="2026-12-31T23:30"', $this->get('/admin/posts/' . $post->id)->body);

        // The task holds it for review when its author may not publish; the reviewer approves it as it is.
        $this->app->settings()->set('content.review', true);
        $author = $this->signIn('author');
        self::$db->update('content', ['author_id' => $author], ['id' => $post->id]);
        (new \Dotify\Lumos\Content\Schedule($this->app))->apply('2026-12-24 12:00:00');
        $held = $this->reload($post);
        self::assertSame([Entries::DRAFT, null], [$held->status, $held->publishAt]);
        $this->signIn('owner');
        self::assertSame(302, $this->review($held, 'approve')->status);
        $live = $this->reload($post);
        self::assertSame([Entries::PUBLISHED, 'Kawa', null], [$live->status, $live->title, $live->pending]);
        self::assertSame('2026-12-31 22:30:00', $live->unpublishAt);
    }

    public function testACategoryIsRenamedMergedAndDeletedKeepingItsPostsAndAddresses(): void
    {
        $this->signIn('editor');
        $this->post('/admin/posts', ['title' => 'Kawa', 'category' => 'Porady', 'tags' => 'kawa', 'status' => 'published']);
        $this->post('/admin/posts', ['title' => 'Herbata', 'category' => 'Rady', 'status' => 'published']);
        $kawa = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $filed = fn (Entry $entry): array => array_column($this->app->terms()->of($entry->id), 'name');
        $porady = $this->app->terms()->find('category', 'pl', 'porady') ?? self::fail('Not filed');
        $rady = $this->app->terms()->find('category', 'pl', 'rady') ?? self::fail('Not filed');
        self::assertStringContainsString('Porady', $this->get('/admin/terms')->body);

        self::assertSame(302, $this->post('/admin/terms/' . $porady['id'], ['name' => 'Wskazówki', 'slug' => ''])->status);
        self::assertSame(['Wskazówki', 'kawa'], $filed($kawa), 'Its posts stay.');
        $moved = $this->get('/category/porady');
        self::assertSame(301, $moved->status, 'The old address leads to the new one.');
        self::assertStringEndsWith('/category/wskazowki', (string) $moved->header('Location'));
        self::assertStringContainsString('Kawa', $this->get('/category/wskazowki')->body);
        $taken = $this->post('/admin/terms/' . $rady['id'], ['name' => 'Rady', 'slug' => 'wskazowki']);
        self::assertSame(422, $taken->status, 'Taken: merge instead.');

        self::assertSame(302, $this->post('/admin/terms/' . $rady['id'], ['into' => (string) $porady['id']])->status);
        self::assertNull($this->app->terms()->get($rady['id']));
        $herbata = $this->app->entries()->findByPath('pl', '/herbata') ?? self::fail();
        self::assertSame(['Wskazówki'], $filed($herbata));
        self::assertStringEndsWith('/category/wskazowki', (string) $this->get('/category/rady')->header('Location'));

        $this->post('/admin/terms/' . $porady['id'], ['name' => 'Porady', 'slug' => 'porady']);
        self::assertSame(200, $this->get('/category/porady')->status, 'An address it had before is its own again.');
        self::assertStringEndsWith('/category/porady', (string) $this->get('/category/wskazowki')->header('Location'));
        self::assertStringEndsWith('/category/porady', (string) $this->get('/category/rady')->header('Location'));

        self::assertSame(302, $this->post('/admin/terms/' . $porady['id'] . '/delete', [])->status);
        self::assertSame(['kawa'], $filed($kawa), 'The post stays, filed under it no longer.');
        self::assertSame(404, $this->get('/category/porady')->status);
        self::assertSame(404, $this->get('/category/rady')->status);
        self::assertSame('term.deleted', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/terms')->status);
    }

    public function testACommentShowsOnlyOnceApprovedAndSwitchingCommentsOffHidesTheForm(): void
    {
        $this->signIn('editor');
        $this->post('/admin/posts', ['title' => 'Kawa', 'body' => '<p>Parzymy kawę.</p>', 'status' => 'published']);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $visitor = fn (): string => $this->app->handle(new Request('GET', '/kawa', ''))->body;
        self::assertStringNotContainsString('id="comments"', $visitor(), 'Off until the site takes comments.');

        $this->app->settings()->set('comments.enabled', true);
        self::assertStringContainsString('name="email"', $visitor());
        // Drawn ten seconds ago: a form sent at once is a script's.
        $token = $this->app->crypto()->sign('comment', ['entry' => $post->id, 'at' => time() - 10], 86400);
        $comment = ['entry' => (string) $post->id, 'token' => $token, 'website' => '', 'name' => 'Anna', 'email' => 'anna@example.com'];
        $sent = $this->post('/comments', $comment + ['body' => "Pyszna!\n<b>Polecam</b>"]);
        self::assertSame(303, $sent->status);
        self::assertStringEndsWith('/kawa?comment=sent#comments', (string) $sent->header('Location'));
        self::assertStringNotContainsString('Pyszna!', $visitor(), 'Not before it is approved.');
        $thanked = $this->app->handle(new Request('GET', '/kawa', '', ['comment' => 'sent']))->body;
        self::assertStringContainsString('Komentarz pojawi się po zatwierdzeniu', $thanked);

        $this->post('/comments', ['website' => 'https://spam.example'] + $comment + ['body' => 'Spam']);
        $quick = $this->app->crypto()->sign('comment', ['entry' => $post->id, 'at' => time()], 86400);
        $this->post('/comments', ['token' => $quick, 'body' => 'Za szybko'] + $comment);
        $invalid = $this->post('/comments', ['email' => 'nie'] + $comment + ['body' => 'x']);
        self::assertStringEndsWith('comment=invalid#comments', (string) $invalid->header('Location'));
        $linked = $this->post('/comments', $comment + ['body' => 'Tanio [url=https://spam.example]tutaj[/url]']);
        self::assertStringEndsWith('comment=sent#comments', (string) $linked->header('Location'), 'A script learns nothing.');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM comments'), 'Not the trap, the hurried, invalid or linking one.');

        $waiting = $this->app->comments()->listing('pending', 1)['items'];
        self::assertSame(['Anna', 'anna@example.com'], [$waiting[0]['name'], $waiting[0]['email']]);
        self::assertStringContainsString('Pyszna!', $this->get('/admin/comments')->body);
        self::assertSame(302, $this->post('/admin/comments/' . $waiting[0]['id'] . '/approve', [])->status);
        $page = $visitor();
        self::assertStringContainsString("Pyszna!<br>\n&lt;b&gt;Polecam&lt;/b&gt;", $page, 'Approved, and shown as text.');
        self::assertStringNotContainsString('anna@example.com', $page, 'The email address is never shown.');
        for ($i = 2; $i <= Spam::MAX_SENT; $i++) {
            $this->post('/comments', $comment + ['body' => 'Komentarz ' . $i]);
        }
        $busy = $this->post('/comments', $comment + ['body' => 'O jeden za dużo']);
        self::assertStringEndsWith('comment=busy#comments', (string) $busy->header('Location'));
        self::assertSame(Spam::MAX_SENT, (int) self::$db->value('SELECT COUNT(*) FROM comments'), 'One address sends only a few.');

        self::assertSame(302, $this->save($post, ['comments' => '', 'status' => 'published'])->status);
        self::assertFalse($this->reload($post)->comments);
        self::assertStringNotContainsString('id="comments"', $visitor(), 'Switched off for the post.');
        self::assertSame(404, $this->post('/comments', $comment + ['body' => 'Jeszcze'])->status);

        $this->save($this->reload($post), ['comments' => '1', 'status' => 'published']);
        $this->app->settings()->set('comments.who', 'signed-in');
        self::assertStringNotContainsString('name="email"', $visitor(), 'Only people signed in.');
        self::assertSame(403, $this->post('/comments', $comment + ['body' => 'Anonim'])->status);
        // A visitor signed in to their account writes under its name and address.
        $members = $this->app->members();
        $ewa = $members->register('ewa@example.com', 'Ewa', 'correct horse battery staple') ?? self::fail();
        $members->confirm($ewa);
        $this->app->session()->set('member', ['id' => $ewa, 'print' => Members::fingerprint($members->find($ewa) ?? self::fail())]);
        self::$db->run('DELETE FROM sends');
        $this->post('/comments', ['entry' => (string) $post->id, 'token' => $token, 'website' => '', 'body' => 'Od Ewy']);
        self::assertSame(
            ['name' => 'Ewa', 'email' => 'ewa@example.com'],
            self::$db->one("SELECT name, email FROM comments WHERE body = 'Od Ewy'"),
        );
        $this->app->session()->remove('member');

        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/comments')->status, 'Approving a comment publishes it.');
    }

    public function testSearchEnginesAndLinkPreviewsReadAPostsOwnSettingsOrElseItsTitleSummaryAndImage(): void
    {
        $this->signIn('editor');
        $this->app->settings()->set('site.url', 'https://example.com');
        $this->app->settings()->set('site.name', 'Kawiarnia');
        $photo = $this->image();
        $this->post('/admin/posts', [
            'title' => 'Kawa', 'excerpt' => 'Jak parzymy kawę.', 'body' => '<p>Tekst.</p>', 'status' => 'published',
            'image_id' => (string) $photo,
        ]);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $visitor = fn (): string => $this->app->handle(new Request('GET', '/kawa', ''))->body;
        $page = $visitor();
        self::assertStringContainsString('<title>Kawa · Kawiarnia</title>', $page);
        self::assertStringContainsString('<meta name="description" content="Jak parzymy kawę.">', $page, 'Its summary.');
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/kawa">', $page);
        self::assertStringContainsString('<meta property="og:type" content="article">', $page);
        $image = '<meta property="og:image" content="https://example.com/uploads/2026/12/kawa.jpg">';
        self::assertStringContainsString($image, $page, 'Its image.');
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $page);
        self::assertStringNotContainsString('noindex', $page);

        $long = $this->save($post, ['seo' => ['title' => str_repeat('a', 191)], 'status' => 'published']);
        self::assertSame(422, $long->status);
        self::assertStringContainsString('Tytuł w wyszukiwarce może mieć najwyżej 190 znaków.', $long->body);

        $banner = self::$db->insert('media', [
            'path' => '2026/12/baner.png', 'filename' => 'baner.png', 'mime' => 'image/png', 'size' => 100,
            'width' => 1200, 'height' => 630, 'created_at' => Database::now(),
        ]);
        $seo = ['title' => 'Kawa po polsku – przepis', 'description' => 'Przepis   na kawę.', 'image' => (string) $banner];
        $seo['noindex'] = '1';
        self::assertSame(302, $this->save($this->reload($post), ['seo' => $seo, 'status' => 'published'])->status);
        self::assertSame(
            ['title' => 'Kawa po polsku – przepis', 'description' => 'Przepis na kawę.', 'image' => $banner, 'noindex' => true],
            $this->reload($post)->seo,
        );
        $page = $visitor();
        self::assertStringContainsString('<title>Kawa po polsku – przepis</title>', $page, 'The whole title, as set.');
        self::assertStringContainsString('<meta name="description" content="Przepis na kawę.">', $page);
        self::assertStringContainsString('<meta property="og:image" content="https://example.com/uploads/2026/12/baner.png">', $page);
        self::assertStringContainsString('<meta property="og:image:width" content="1200">', $page);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $page);
        $form = $this->get('/admin/posts/' . $post->id)->body;
        self::assertStringContainsString('value="Kawa po polsku – przepis"', $form, 'The form shows them.');

        // The focus keyword, checked on what was saved.
        $this->save($this->reload($post), ['seo' => $seo + ['keyword' => 'kawa'], 'status' => 'published']);
        $form = $this->get('/admin/posts/' . $post->id)->body;
        $item = '(?:(?!</li>).)*';
        self::assertMatchesRegularExpression('#checks__item--passed">' . $item . 'W tytule w wyszukiwarce</li>#s', $form, 'Kawa.');
        self::assertMatchesRegularExpression('#class="checks__item">' . $item . 'Co najmniej 300 słów tekstu</li>#s', $form, 'Too short.');
        $long = $this->save($this->reload($post), ['seo' => ['keyword' => str_repeat('k', 101)], 'status' => 'published']);
        self::assertSame(422, $long->status);

        $cleared = ['title' => '', 'description' => '', 'image' => '', 'noindex' => '', 'keyword' => ''];
        $this->save($this->reload($post), ['seo' => $cleared, 'status' => 'published']);
        self::assertSame([], $this->reload($post)->seo);
        self::assertSame(null, self::$db->value('SELECT seo FROM content WHERE id = ' . $post->id));
    }

    public function testAPostIsFiledUnderCategoriesAndTags(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $news = self::$db->insert('terms', ['taxonomy' => 'category', 'locale' => 'pl', 'name' => 'Aktualności', 'slug' => 'aktualnosci']);
        $english = self::$db->insert('terms', ['taxonomy' => 'category', 'locale' => 'en', 'name' => 'News', 'slug' => 'news']);
        $this->signIn('editor');
        $this->post('/admin/posts', [
            'title' => 'Kawa', 'categories' => [(string) $news], 'category' => ' Porady ', 'tags' => 'kawa, Herbata ,KAWA, ',
            'status' => 'published',
        ]);
        $post = $this->app->entries()->findByPath('pl', '/kawa') ?? self::fail('Not created');
        $filed = fn (Entry $entry): array => array_map(
            static fn (array $term): string => $term['taxonomy'] . ':' . $term['name'],
            $this->app->terms()->of($entry->id),
        );
        self::assertSame(['category:Aktualności', 'category:Porady', 'tag:Herbata', 'tag:kawa'], $filed($post), 'One tag per address.');

        $editor = $this->get('/admin/posts/' . $post->id)->body;
        self::assertMatchesRegularExpression('#value="' . $news . '" checked>\s*Aktualności#', $editor);
        self::assertStringContainsString('value="Herbata, kawa"', $editor);
        $page = $this->get('/kawa')->body;
        self::assertStringContainsString('href="/category/porady">Porady</a>', $page);
        self::assertStringContainsString('href="/tag/kawa">#kawa</a>', $page);

        $refused = $this->save($post, ['categories' => [(string) $english], 'tags' => 'nowy']);
        self::assertSame(422, $refused->status, 'A category of another language.');
        self::assertStringContainsString('Wybierz z listy, w języku wpisu.', $refused->body);
        self::assertSame(422, $this->save($post, ['tags' => implode(',', range(1, 21))])->status);
        self::assertSame(422, $this->save($post, ['category' => '!!!'])->status);
        self::assertCount(4, $filed($post), 'Nothing changed by a refused save.');
        self::assertSame(302, $this->save($post, ['tags' => implode(',', [...range(1, 20), '20'])])->status, 'Twenty, once each.');

        self::assertSame(302, $this->save($this->reload($post), ['categories' => [(string) $news], 'tags' => ''])->status);
        self::assertSame(['category:Aktualności'], $filed($post), 'What is not sent again is taken off.');
    }

    public function testACategoryListsItsLivePostsAPageAtATime(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $terms = $this->app->terms();
        $entries = $this->app->entries();
        $file = static function (Entry $post, string $locale) use ($terms): void {
            $terms->file($post->id, $locale, 'category', $terms->check('category', $locale, [], ['Porady']));
        };
        for ($day = 1; $day <= 13; $day++) {
            $when = sprintf('2026-01-%02d 10:00:00', $day);
            $live = ['status' => Entries::PUBLISHED, 'published_at' => $when];
            $file($entries->create('post', 'pl', ['title' => 'Porada ' . $day] + $live, null), 'pl');
        }
        $file($entries->create('post', 'pl', ['title' => 'Szkic porady'], null), 'pl');
        $entries->create('post', 'pl', ['title' => 'Bez kategorii', 'status' => Entries::PUBLISHED], null);
        $file($entries->create('post', 'en', ['title' => 'Tip', 'status' => Entries::PUBLISHED], null), 'en');

        $first = $this->get('/category/porady');
        self::assertSame(200, $first->status);
        self::assertStringContainsString('<h1 class="archive__title">Porady</h1>', $first->body);
        self::assertSame(12, substr_count($first->body, 'class="l-posts__card"'));
        self::assertStringContainsString('href="/porada-13">Porada 13</a>', $first->body, 'Newest first.');
        self::assertStringContainsString('href="/category/porady?page=2" rel="next"', $first->body);
        self::assertStringContainsString('.l-posts__grid{', $first->body, 'The cards bring their CSS.');
        self::assertStringNotContainsString('Szkic', $first->body);
        self::assertStringNotContainsString('Bez kategorii', $first->body);

        $second = $this->get('/category/porady', ['page' => '2'])->body;
        self::assertSame(1, substr_count($second, 'class="l-posts__card"'));
        self::assertStringContainsString('href="/porada-1">', $second);
        self::assertStringContainsString('href="/category/porady" rel="prev"', $second);
        self::assertStringNotContainsString('rel="next"', $second);
        self::assertSame(404, $this->get('/category/porady', ['page' => '3'])->status);
        self::assertSame(404, $this->get('/category/porady', ['page' => (string) PHP_INT_MAX])->status, 'Not an error.');
        self::assertSame(404, $this->get('/tag/porady')->status);
        self::assertSame(404, $this->get('/category/inne')->status);
        $english = $this->get('/en/category/porady')->body;
        self::assertStringContainsString('href="/en/tip">Tip</a>', $english);
        self::assertStringNotContainsString('Porada', $english);
    }

    public function testThePublishedPostTemplateDrawsEveryPost(): void
    {
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/posts/template')->status, 'A design permission.');
        $this->signIn('admin');
        $opened = $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        self::assertSame(['template', Entries::DRAFT], [$template->type, $template->status]);
        self::assertStringEndsWith('/admin/pages/' . $template->id, (string) $opened->header('Location'));
        $this->get('/admin/posts/template');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM content WHERE type = 'template'"), 'Made once.');
        $early = $this->get('/admin/pages/' . $template->id);
        self::assertStringEndsWith('/admin/posts', (string) $early->header('Location'), 'No post to show it on.');

        $post = $this->app->entries()->create('post', 'pl', [
            'title' => 'Kawa', 'body' => self::text('<p>Parzymy kawę.</p>'), 'image_id' => $this->image(), 'status' => Entries::PUBLISHED,
        ], null);
        $this->app->terms()->file($post->id, 'pl', 'tag', ['ids' => [], 'names' => ['kawa']]);
        $this->app->entries()->create('post', 'en', ['title' => 'Coffee', 'status' => Entries::PUBLISHED], null);
        self::assertStringContainsString('class="entry__date"', $this->get('/kawa')->body, 'A draft template draws nothing.');

        $editor = $this->get('/admin/pages/' . $template->id)->body;
        self::assertStringContainsString('src="/kawa?editor=1&amp;template=' . $template->id . '"', $editor, 'Shown on the newest post.');
        $drawn = $this->postJson('/admin/pages/' . $template->id . '/render', ['body' => $template->body]);
        self::assertStringContainsString('>Kawa</h1>', (string) (json_decode($drawn->body, true)['html'] ?? ''));
        $preview = $this->get('/kawa', ['editor' => '1', 'template' => (string) $template->id])->body;
        self::assertStringContainsString('class="l-post-title__title"', $preview, 'The editor shows the draft.');
        $other = $this->get('/kawa', ['editor' => '1', 'template' => (string) $post->id])->body;
        self::assertStringContainsString('class="entry__date"', $other, 'Only a template.');

        $this->app->entries()->update($template, ['status' => Entries::PUBLISHED]);
        $page = $this->get('/kawa')->body;
        self::assertStringContainsString('<h1 class="l-post-title__title">Kawa</h1>', $page);
        self::assertStringContainsString('<p>Parzymy kawę.</p>', $page);
        self::assertStringContainsString('src="/uploads/2026/12/kawa.jpg"', $page);
        self::assertStringContainsString('href="/tag/kawa">#kawa</a>', $page);
        self::assertStringNotContainsString('entry__date', $page, 'Not the theme\'s post template.');
        $english = $this->get('/en/coffee')->body;
        self::assertStringContainsString('>Coffee</h1>', $english, 'The first language\'s template, until one is translated.');
        self::assertSame(404, $this->get(Entries::POST_TEMPLATE)->status, 'Never on its own.');
    }

    public function testAPostBuiltAsALayoutIsDrawnWholeInTheTemplate(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $this->app->entries()->update($template, ['status' => Entries::PUBLISHED]);
        // As one comes in from Elementor: a styled column, and a second section.
        $layout = self::text('<p>Pierwsza część.</p>');
        $layout['sections'][0]['children'][0]['style'] = ['desktop' => ['background-color' => '#123456']];
        $layout['sections'][] = ['id' => 'more', 'type' => 'section', 'children' => [
            ['id' => 'morecolumn', 'type' => 'column', 'children' => [
                ['id' => 'moretext', 'type' => 'text', 'content' => ['html' => '<p>Druga część.</p>']],
            ]],
        ]];
        $this->app->entries()->create('post', 'pl', ['title' => 'Relacja', 'body' => $layout, 'status' => Entries::PUBLISHED], null);

        $page = $this->get('/relacja')->body;
        self::assertStringContainsString('<h1 class="l-post-title__title">Relacja</h1>', $page);
        self::assertStringContainsString('<p>Pierwsza część.</p>', $page);
        self::assertStringContainsString('<p>Druga część.</p>', $page);
        self::assertStringContainsString('background-color:#123456', $page, 'With its own styles.');
    }

    public function testTheTemplateEditorOffersThePostImageAsABackground(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $this->app->entries()->create('post', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);

        $editor = $this->get('/admin/pages/' . $template->id)->body;
        self::assertStringContainsString('"postImage":"Obraz wpisu"', $editor);
        self::assertStringContainsString('"template":true', $editor, 'The editor knows it edits the post template.');
        self::assertStringContainsString("'post-image'", (string) file_get_contents(__DIR__ . '/../../public/assets/editor.js'));
    }

    public function testASectionInThePostTemplateUsesThePostsImageAsItsBackground(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'style' => ['desktop' => [
            'background-color' => '#123456', 'background-image' => 'post-image', 'background-size' => 'cover',
        ]], 'children' => [['id' => 'c', 'type' => 'column', 'children' => []]]]]], null, true, true, static fn (int $id): ?array => null);
        $this->app->entries()->update($template, ['body' => $body, 'status' => Entries::PUBLISHED]);
        $this->app->entries()->create('post', 'pl', [
            'title' => 'Kawa', 'image_id' => $this->image(), 'status' => Entries::PUBLISHED,
        ], null);
        $this->app->entries()->create('post', 'pl', ['title' => 'Herbata', 'status' => Entries::PUBLISHED], null);

        self::assertStringContainsString(
            '.l-n-s{background-color:#123456;background-image:url(/uploads/2026/12/kawa.jpg);background-size:cover}',
            $this->get('/kawa')->body,
        );
        $plain = $this->get('/herbata')->body;
        self::assertStringContainsString('.l-n-s{background-color:#123456;background-size:cover}', $plain, 'Without an image, the colour.');
    }

    public function testAHeadingInThePostTemplateTakesItsWordsFromThePost(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $heading = static fn (string $id, string $source): array
            => ['id' => $id, 'type' => 'heading', 'content' => ['html' => 'Dodaj tu tekst', 'tag' => 'h3', 'source' => $source]];
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [
                $heading('first', 'title'), $heading('second', 'excerpt'), $heading('third', 'field:subtitle'),
                $heading('fourth', 'site:tagline'),
            ]],
        ]]]], null, true, true, static fn (int $id): ?array => null);
        $this->app->entries()->update($template, ['body' => $body, 'status' => Entries::PUBLISHED]);
        $post = $this->app->entries()->create('post', 'pl', ['title' => 'Kawa & ciasto', 'status' => Entries::PUBLISHED], null);
        $this->app->entries()->update($post, ['excerpt' => 'Krótko']);
        $this->app->settings()->set('site.tagline', 'Dobra kawa');

        $page = $this->get('/kawa-ciasto')->body;
        self::assertStringContainsString('>Kawa &amp; ciasto</h3>', $page);
        self::assertStringContainsString('>Krótko</h3>', $page);
        self::assertStringContainsString('>Dobra kawa</h3>', $page, 'A site source reads the setting.');
        self::assertStringContainsString('>Dodaj tu tekst</h3>', $page, 'A field the post lacks leaves the static text.');
    }

    public function testASitemapListsThePagesAndTheCategoriesWithPosts(): void
    {
        $entries = $this->app->entries();
        $terms = $this->app->terms();
        $entries->create('page', 'pl', ['title' => 'Bez', 'status' => Entries::PUBLISHED, 'published_at' => '2025-01-01 10:00:00'], null);
        $entries->create('page', 'pl', ['title' => 'Akcja', 'status' => Entries::PUBLISHED, 'published_at' => '2025-02-01 10:00:00'], null);
        $entries->create('page', 'pl', ['title' => 'Szkic'], null);
        $post = $entries->create('post', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], null);
        $terms->file($post->id, 'pl', 'category', $terms->check('category', 'pl', [], ['Porady', 'Aktualności']));
        $draft = $entries->create('post', 'pl', ['title' => 'Szkic wpisu'], null);
        $terms->file($draft->id, 'pl', 'category', $terms->check('category', 'pl', [], ['Puste']));
        $sitemap = ['id' => 'map', 'type' => 'sitemap', 'content' => ['columns' => 2, 'tag' => 'h3', 'sections' => [
            ['source' => 'page', 'title' => 'Strony', 'order' => 'az'],
            ['source' => 'category', 'title' => 'Kategorie', 'order' => 'za'],
            ['source' => 'category', 'title' => 'Wszystkie', 'order' => 'az', 'empty' => true],
        ]]];
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [$sitemap]],
        ]]]], null, true, true, static fn (int $id): ?array => null);
        $entries->create('page', 'pl', [
            'title' => 'Mapa', 'body' => $body, 'status' => Entries::PUBLISHED, 'published_at' => '2025-03-01 10:00:00',
        ], null);

        $page = $this->get('/mapa')->body;
        self::assertStringContainsString('<div class="l-sitemap__wrap l-sitemap--c2">', $page);
        self::assertStringContainsString('<h3 class="l-sitemap__title">Strony</h3>', $page);
        self::assertMatchesRegularExpression('#href="/akcja">Akcja</a>.*href="/bez">Bez</a>.*href="/mapa">Mapa</a>#s', $page, 'A to Z.');
        self::assertStringNotContainsString('Szkic', $page, 'A draft stays out.');
        self::assertMatchesRegularExpression(
            '#href="/category/porady">Porady</a>.*href="/category/aktualnosci">Aktualności</a>.*Wszystkie#s',
            $page,
            'Z to A, and only categories with a live post.',
        );
        self::assertSame(1, substr_count($page, '>Puste</a>'), 'An empty one shows only where the list asks for it.');
    }

    public function testAPostTemplateTellsWhoWroteThePostAndLinksTheNextOne(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $blocks = [
            ['id' => 'summary', 'type' => 'post-excerpt'],
            ['id' => 'info', 'type' => 'post-info', 'content' => ['items' => [
                ['type' => 'author', 'icon' => 'user-circle'], ['type' => 'date', 'before' => 'Dnia'], ['type' => 'time'],
                ['type' => 'terms'], ['type' => 'terms', 'taxonomy' => 'tag'], ['type' => 'custom', 'text' => 'Hej'],
            ]]],
            ['id' => 'near', 'type' => 'post-navigation', 'content' => [
                'previous' => 'Poprzedni', 'next' => 'Następny', 'category' => true,
            ]],
            ['id' => 'all', 'type' => 'post-navigation', 'content' => ['previous' => 'Wcześniej', 'next' => 'Później', 'arrows' => false]],
        ];
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => $blocks],
        ]]]], null, true, true, static fn (int $id): ?array => null);
        $this->app->entries()->update($template, ['body' => $body, 'status' => Entries::PUBLISHED]);

        $entries = $this->app->entries();
        $terms = $this->app->terms();
        $roleId = (int) (new Roles(self::$db))->idOf('author');
        $author = $this->app->users()->create('jan@example.com', 'Jan Nowak', $roleId, 'correct horse battery staple');
        $post = function (string $title, string $day, string $category, ?int $by = null, string $name = '') use ($entries, $terms): Entry {
            $post = $entries->create('post', 'pl', [
                'title' => $title, 'status' => Entries::PUBLISHED, 'published_at' => '2026-01-' . $day . ' 10:00:00',
                'author_name' => $name,
            ], $by);
            $terms->file($post->id, 'pl', 'category', $terms->check('category', 'pl', [], [$category]));

            return $post;
        };
        $first = $post('Pierwszy', '01', 'Porady', null, ' Anna "Vrede"  Jezienicka ');
        $entries->update($first, ['excerpt' => 'Krótko & zwięźle']);
        $post('Drugi', '02', 'Inne', $author);
        $post('Trzeci', '03', 'Porady');
        $entries->create('post', 'pl', ['title' => 'Jutro', 'status' => Entries::PUBLISHED, 'published_at' => '2099-01-01 10:00:00'], null);

        $html = (string) preg_replace('/>\s+</', '><', $this->get('/pierwszy')->body);
        self::assertStringContainsString('<div class="l-w l-post-excerpt">Krótko &amp; zwięźle</div>', $html);
        self::assertStringContainsString('<span class="l-post-info__icon"><svg', $html);
        $imported = '<span class="l-post-info__text">Anna &quot;Vrede&quot; Jezienicka</span>';
        self::assertStringContainsString($imported, $html, 'An imported author.');
        self::assertStringContainsString('<span class="l-post-info__text">Dnia 1 stycznia 2026</span>', $html, 'The month in Polish.');
        self::assertStringContainsString('<span class="l-post-info__text">11:00</span>', $html, 'The site\'s time.');
        self::assertStringContainsString('<span class="l-post-info__text"><a href="/category/porady">Porady</a></span>', $html);
        self::assertStringContainsString('<span class="l-post-info__text">Hej</span>', $html);
        self::assertSame(5, substr_count($html, 'class="l-post-info__item"'), 'No tags, so nothing for them.');
        $second = $this->get('/drugi')->body;
        self::assertStringContainsString('<span class="l-post-info__text">Jan Nowak</span>', $second, 'A person of the site.');

        $last = (string) preg_replace('/>\s+</', '><', $this->get('/trzeci')->body);
        $link = '<a class="l-post-navigation__link" href="';
        self::assertStringContainsString($link . '/pierwszy" rel="prev"><span class="l-post-navigation__arrow">', $last);
        self::assertStringContainsString('<span class="l-post-navigation__label">Poprzedni</span>'
            . '<span class="l-post-navigation__title">Pierwszy</span>', $last, 'The one before in the same category.');
        self::assertStringContainsString($link . '/drugi" rel="prev"><span class="l-post-navigation__words">', $last, 'No arrow.');
        self::assertStringNotContainsString('rel="next"', $last, 'Nothing published after it yet.');
        self::assertStringContainsString('href="/trzeci" rel="next"', $second);
    }

    public function testATemplateDrawsTheCommentsWhereItPutsThemAndTheAuthor(): void
    {
        $this->signIn('admin');
        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $blocks = [
            ['id' => 'who', 'type' => 'post-author'],
            ['id' => 'talk', 'type' => 'post-comments'],
            ['id' => 'summary', 'type' => 'post-excerpt'],
        ];
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => $blocks],
        ]]]], null, true, true, static fn (int $id): ?array => null);
        $this->app->entries()->update($template, ['body' => $body, 'status' => Entries::PUBLISHED]);
        $post = $this->app->entries()->create('post', 'pl', [
            'title' => 'Kawa', 'status' => Entries::PUBLISHED, 'author_name' => 'Anna Vrede Jezienicka', 'excerpt' => 'Krótko',
        ], null);

        $html = (string) preg_replace('/>\s+</', '><', $this->get('/kawa')->body);
        self::assertStringContainsString(
            '<span class="l-post-author__avatar" aria-hidden="true">AV</span>'
            . '<span class="l-post-author__name">Anna Vrede Jezienicka</span>',
            $html,
        );
        self::assertStringNotContainsString('id="comments"', $html, 'Off until the site takes comments.');

        $this->app->settings()->set('comments.enabled', true);
        $html = $this->get('/kawa')->body;
        self::assertSame(1, substr_count($html, 'id="comments"'), 'Where the template put them, not below the text too.');
        self::assertLessThan(strpos($html, 'l-post-excerpt'), strpos($html, 'id="comments"'));
        self::assertStringContainsString('name="entry" value="' . $post->id . '"', $html);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        self::assertSame(200, $response->status, $response->body);
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, mixed> a layout of one text block, as the article editor keeps a post */
    private static function text(string $html): array
    {
        return ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [
            ['id' => 'column', 'type' => 'column', 'children' => [['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]]]],
        ]]]];
    }

    public function testAPersonsBioAndPictureShowInTheAuthorBlock(): void
    {
        $this->signIn('admin');
        $user = $this->app->auth()->user() ?? self::fail('Not signed in');
        $image = $this->image();
        $profile = ['name' => $user->name, 'email' => $user->email, 'locale' => ''];

        $refused = $this->post('/admin/account', $profile + ['bio' => str_repeat('a', 501), 'picture' => '']);
        self::assertSame(422, $refused->status);
        $elsewhere = $this->post('/admin/account', $profile + ['bio' => 'x', 'picture' => '9999']);
        self::assertSame(422, $elsewhere->status, 'An image of the library.');
        self::assertSame('', $this->app->users()->find($user->id)?->bio);

        $bio = "  Pisze o <kawie>.\r\nI o herbacie.  ";
        $saved = $this->post('/admin/account', $profile + ['bio' => $bio, 'picture' => (string) $image]);
        self::assertSame(302, $saved->status);
        $person = $this->app->users()->find($user->id);
        self::assertSame(["Pisze o <kawie>.\nI o herbacie.", $image], [$person?->bio, $person?->pictureId]);

        $this->get('/admin/posts/template');
        $template = $this->app->entries()->findByPath('pl', Entries::POST_TEMPLATE) ?? self::fail('Not made');
        $body = Layout::clean(['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'c', 'type' => 'column', 'children' => [['id' => 'who', 'type' => 'post-author']]],
        ]]]], null, true, true, static fn (int $id): ?array => null);
        $this->app->entries()->update($template, ['body' => $body, 'status' => Entries::PUBLISHED]);
        $this->app->entries()->create('post', 'pl', ['title' => 'Kawa', 'status' => Entries::PUBLISHED], $user->id);

        $html = (string) preg_replace('/>\s+</', '><', $this->get('/kawa')->body);
        self::assertStringContainsString(
            '<img class="l-post-author__avatar l-post-author__picture" src="/uploads/2026/12/kawa.jpg"',
            $html,
        );
        self::assertStringContainsString('<p class="l-post-author__bio">Pisze o &lt;kawie&gt;.<br />', $html);
        self::assertStringNotContainsString('aria-hidden="true">', $html, 'The picture takes the initials\' place.');

        $this->post('/admin/account', $profile + ['bio' => '', 'picture' => '']);
        $html = (string) preg_replace('/>\s+</', '><', $this->get('/kawa')->body);
        self::assertStringContainsString('class="l-post-author__avatar" aria-hidden="true"', $html, 'Initials again.');
        self::assertStringNotContainsString('class="l-post-author__bio"', $html);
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
     * @param array<string, string|list<string>|array<string, string>> $changes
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

    /**
     * A post as an editor opened it a while ago, signed in as that editor: the post, and what its form sends unchanged.
     *
     * @return array{0: Entry, 1: array<string, string>}
     */
    private function opened(): array
    {
        $post = $this->app->entries()->create('post', 'pl', ['title' => 'Kariera', 'body' => self::text('<p>Tekst</p>')], null);
        // Earlier than any save in the test, whose times have whole seconds.
        self::$db->update('content', ['updated_at' => '2026-01-01 10:00:00'], ['id' => $post->id]);
        $this->signIn('editor');
        $form = $this->get('/admin/posts/' . $post->id)->body;
        preg_match('/name="base" value="([^"]*)"/', $form, $base) || self::fail('No base in the form.');

        return [$this->reload($post), [
            'body' => '<p>Tekst</p>',
            'updated_at' => '2026-01-01 10:00:00',
            'base' => html_entity_decode($base[1], ENT_QUOTES | ENT_HTML5),
        ]];
    }

    private function reload(Entry $entry): Entry
    {
        return $this->app->entries()->find($entry->id) ?? self::fail('Gone: ' . $entry->id);
    }

    public function testSeveralPostsAndEntriesAreChangedAtOnceWithTheSamePermissions(): void
    {
        $type = ['name' => 'Event', 'plural' => 'Events', 'base' => 'events', 'public' => true];
        Types::save($this->app->settings(), null, $type, false, ['pl']);
        $one = $this->app->entries()->create('post', 'pl', ['title' => 'Jeden'], null);
        $two = $this->app->entries()->create('post', 'pl', ['title' => 'Dwa'], null);
        $entry = $this->app->entries()->create('event', 'pl', ['title' => 'Koncert'], null);
        $roles = new Roles(self::$db);

        $this->signIn('author');
        self::assertSame(403, $this->post('/admin/posts/bulk', ['action' => 'publish', 'ids' => [$one->id]])->status);

        $editor = $this->signIn('editor');
        $all = [$one->id, $two->id, $entry->id];
        self::assertSame(302, $this->post('/admin/posts/bulk', ['action' => 'publish', 'ids' => $all])->status);
        self::assertSame(Entries::PUBLISHED, ($this->app->entries()->find($one->id) ?? self::fail())->status);
        $other = $this->app->entries()->find($entry->id) ?? self::fail();
        self::assertSame(Entries::DRAFT, $other->status, 'Another type is not in this list.');
        self::assertSame('post.published', (string) self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));

        $this->post('/admin/content/event/bulk', ['action' => 'publish', 'ids' => [$entry->id]]);
        self::assertSame(Entries::PUBLISHED, ($this->app->entries()->find($entry->id) ?? self::fail())->status);

        $this->post('/admin/posts/bulk', ['action' => 'unpublish', 'ids' => [$one->id]]);
        self::assertSame(Entries::DRAFT, ($this->app->entries()->find($one->id) ?? self::fail())->status);

        $role = $roles->create('Publisher', '', ['content.view', 'content.edit_any', 'content.publish']);
        $publisher = $this->app->users()->create('publisher@example.com', 'Publisher', $role, 'correct horse battery staple');
        $this->loginAs($publisher);
        self::assertSame(403, $this->post('/admin/posts/bulk', ['action' => 'delete', 'ids' => [$one->id]])->status);
        self::assertNotNull($this->app->entries()->find($one->id), 'No delete permission: nothing is deleted.');

        $this->loginAs($editor);
        $bare = new Request('POST', '/admin/posts/bulk', '', body: ['action' => 'delete', 'ids' => [$one->id]]);
        self::assertSame(419, $this->app->handle($bare)->status);
        self::assertStringContainsString('action="/admin/posts/bulk"', $this->get('/admin/posts')->body);
        $this->post('/admin/posts/bulk', ['action' => 'delete', 'ids' => [$one->id, $two->id]]);
        self::assertNull($this->app->entries()->find($one->id));
        self::assertNull($this->app->entries()->find($two->id));
        self::assertNotNull($this->app->entries()->find($entry->id));
    }
    private function signIn(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $this->loginAs($id);

        return $id;
    }

    private function loginAs(int $id): void
    {
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function review(Entry $post, string $decision): Response
    {
        return $this->post('/admin/posts/' . $post->id . '/review', ['decision' => $decision, 'updated_at' => (string) $post->pendingAt]);
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        $session = session_status() === PHP_SESSION_ACTIVE ? $this->app->session() : null;
        $cookies = $session === null ? [] : [$session->cookieName() => $session->id()];

        return $this->app->handle(new Request('GET', $path, '', $query, cookies: $cookies));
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
