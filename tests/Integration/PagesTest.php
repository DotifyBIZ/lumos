<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;

/** The page list and the editor: who may change what, saving, and the preview it draws. */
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

    public function testAMovedPageKeepsItsOldAddressesLeadingToItWithoutChainsOrLoops(): void
    {
        $this->signIn('editor');
        $about = $this->page('O nas', ['status' => 'published']);
        $this->page('Zespół', ['status' => 'published', 'parent_id' => $about->id]);
        $location = fn (string $path): string => $this->get($path)->status . ' ' . $this->get($path)->header('Location');

        self::assertSame(200, $this->save($about, ['slug' => 'o-firmie'])->status);
        self::assertSame('301 /o-firmie', $location('/o-nas'));
        self::assertSame('301 /o-firmie/zespol', $location('/o-nas/zespol'), 'And the pages below it.');
        $this->save($this->reload($about), ['slug' => 'firma']);
        self::assertSame('301 /firma', $location('/o-nas'), 'Straight there, not through /o-firmie.');
        self::assertSame('301 /firma', $location('/o-firmie'));
        $this->save($this->reload($about), ['slug' => 'o-nas']);
        self::assertSame(200, $this->get('/o-nas')->status, 'Back at its first address: no loop.');
        self::assertSame('301 /o-nas', $location('/firma'));
        self::assertNull($this->app->redirects()->find('pl', '/o-nas'));

        $draft = $this->page('Szkic');
        $this->save($draft, ['slug' => 'szkic-2']);
        self::assertNull($this->app->redirects()->find('pl', '/szkic'), 'Never public, so nothing to keep.');

        // Added in the admin.
        self::assertSame(302, $this->post('/admin/redirects', ['from' => '/stara-strona/', 'to' => '/o-nas'])->status);
        self::assertSame('301 /o-nas', $location('/stara-strona'));
        self::assertSame(2, (int) self::$db->value("SELECT hits FROM redirects WHERE path = '/stara-strona'"));
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        $this->post('/admin/redirects', ['from' => '/en/old', 'to' => 'https://example.com/new']);
        self::assertSame('301 https://example.com/new', $location('/en/old'));
        self::assertSame('https://example.com/new', $this->app->redirects()->find('en', '/old')['target'] ?? null);
        $this->post('/admin/redirects', ['from' => '/a', 'to' => '/b']);
        $refusals = [
            ['/b', '/a', 'Tamten adres prowadzi z powrotem tutaj'],
            ['/c', '/c', 'nie może prowadzić do samego siebie'],
            ['/admin/x', '/o-nas', 'Adresy panelu'],
            ['/d', 'javascript:alert(1)', 'zaczynający się od https://'],
            ['/e', '//evil.example', 'zaczynający się od https://'],
            ['/f', '/\\evil.example', 'zaczynający się od https://'],
            ['/a', '/o-nas', 'już prowadzi gdzie indziej'],
        ];
        foreach ($refusals as [$from, $to, $message]) {
            $refused = $this->post('/admin/redirects', ['from' => $from, 'to' => $to]);
            self::assertSame(422, $refused->status, $from . ' → ' . $to);
            self::assertStringContainsString($message, $refused->body);
        }
        self::assertStringContainsString('/stara-strona', $this->get('/admin/redirects')->body);
        $id = (int) self::$db->value("SELECT id FROM redirects WHERE path = '/stara-strona'");
        self::assertSame(302, $this->post('/admin/redirects/' . $id . '/delete', [])->status);
        self::assertSame(404, $this->get('/stara-strona')->status);

        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/redirects')->status);
    }

    public function testAMissingAddressShowsInTheLogWithItsCountAndARedirectOneClickAway(): void
    {
        $this->signIn('editor');
        $this->app->settings()->set('content.locales', ['pl', 'en']);
        self::assertSame(404, $this->get('/stary-cennik')->status);
        $this->get('/stary-cennik');
        $this->get('/en/old-prices');
        $this->get('/nowosci');
        $log = static fn (array $missing): array => array_map(
            static fn (array $miss): string => $miss['locale'] . $miss['path'] . ' ' . $miss['hits'],
            $missing,
        );
        self::assertSame(['pl/stary-cennik 2', 'pl/nowosci 1', 'en/old-prices 1'], $log($this->app->redirects()->missing()));

        $admin = $this->get('/admin/redirects')->body;
        self::assertStringContainsString('<code>/en/old-prices</code>', $admin);
        self::assertStringContainsString('href="/admin/redirects?from=%2Fen%2Fold-prices"', $admin);
        $form = $this->get('/admin/redirects', ['from' => '/stary-cennik'])->body;
        self::assertMatchesRegularExpression('#id="from"[^>]+value="/stary-cennik"#', $form, 'The old address is filled in.');
        self::assertStringContainsString(' autofocus>', $form);

        $this->page('Cennik', ['status' => 'published']);
        $this->post('/admin/redirects', ['from' => '/stary-cennik', 'to' => '/cennik']);
        $this->page('Nowości', ['status' => 'published']);
        $missing = $this->app->redirects()->missing();
        self::assertSame(['en/old-prices 1'], $log($missing), 'An address that leads on, or has a page by now, is off the log.');
        self::assertSame(302, $this->post('/admin/redirects/missing/' . $missing[0]['id'] . '/forget', [])->status);
        self::assertSame([], $this->app->redirects()->missing());

        // Only the most recently asked are kept.
        for ($i = 0; $i < Redirects::MISSED_KEPT; $i++) {
            self::$db->insert('not_found', ['locale' => 'pl', 'path' => '/skan-' . $i, 'last_at' => '2020-01-01 00:00:00']);
        }
        $this->get('/jeszcze-jeden');
        self::assertSame(Redirects::MISSED_KEPT, (int) self::$db->value('SELECT COUNT(*) FROM not_found'));
        self::assertSame(1, (int) self::$db->value("SELECT hits FROM not_found WHERE path = '/jeszcze-jeden'"));
    }

    public function testANestedPageTellsSearchEnginesTheTrailOfPagesAboveIt(): void
    {
        $this->app->settings()->set('site.url', 'https://example.com');
        $this->app->settings()->set('site.name', 'Kawiarnia');
        $about = $this->page('O nas', ['status' => 'published']);
        $team = $this->page('Zespół', ['status' => 'published', 'parent_id' => $about->id]);
        $this->page('Szkic', ['parent_id' => $team->id]);
        preg_match('#<script type="application/ld\+json">(.+?)</script>#', $this->get('/o-nas/zespol')->body, $json);
        $graph = json_decode($json[1] ?? '', true, flags: JSON_THROW_ON_ERROR)['@graph'];
        self::assertSame(['WebSite', 'Organization', 'BreadcrumbList'], array_column($graph, '@type'), 'A page is no article.');
        self::assertSame(
            [['Kawiarnia', 'https://example.com/'], ['O nas', 'https://example.com/o-nas'], ['Zespół', 'https://example.com/o-nas/zespol']],
            array_map(static fn (array $item): array => [$item['name'], $item['item']], $graph[2]['itemListElement']),
        );
        self::assertSame(404, $this->get('/o-nas/zespol/szkic')->status);
        $this->app->settings()->set('seo.schema', 'none');
        self::assertStringNotContainsString('application/ld+json', $this->get('/o-nas')->body);
    }

    public function testAPageKeepsItsSearchSettingsFromTheEditor(): void
    {
        $this->signIn('editor');
        $page = $this->page('O nas', ['status' => 'published']);
        $saved = $this->save($page, ['seo' => ['title' => 'O firmie', 'noindex' => true, 'other' => 'x']]);
        self::assertSame(200, $saved->status);
        self::assertSame([], $this->json($saved)['keyword'], 'No keyword, no checks.');
        $saved = $this->save($this->reload($page), ['seo' => ['title' => 'O firmie', 'noindex' => true, 'keyword' => 'firma']]);
        $checks = $this->json($saved)['keyword'];
        self::assertSame(['title' => true, 'address' => false], array_intersect_key($checks, ['title' => 1, 'address' => 1]));
        $this->save($this->reload($page), ['seo' => ['title' => 'O firmie', 'noindex' => true]]);
        self::assertSame(['title' => 'O firmie', 'noindex' => true], $this->reload($page)->seo, 'What it knows, nothing else.');
        self::assertSame(422, $this->save($this->reload($page), ['seo' => 'O firmie'])->status, 'Not an object.');
        self::assertStringContainsString('<title>O firmie</title>', $this->get('/o-nas')->body);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $this->get('/o-nas')->body);
        self::assertStringContainsString('"seo":{"title":"O firmie","noindex":true}', $this->get('/admin/pages/' . $page->id)->body);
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
        self::assertSame(403, $this->save($this->reload($own), ['title' => 'Nowa'])->status);
        self::assertSame('Kariera', $this->reload($own)->title);
    }

    public function testWithReviewsOnAChangeToALivePageGoesPublicOnlyOnceApproved(): void
    {
        $this->app->settings()->set('content.review', true);
        $author = $this->signIn('author');
        $this->post('/admin/pages', ['title' => 'Kariera']);
        $page = $this->entries()->findByPath('pl', '/kariera') ?? self::fail('Not created');

        self::assertSame(200, $this->save($page, ['status' => Entries::PUBLISHED])->status, 'The author sends the draft for review.');
        $sent = $this->reload($page);
        self::assertSame(Entries::DRAFT, $sent->status);
        self::assertSame($author, $sent->pendingBy);
        self::assertSame(403, $this->review($sent, true)->status, 'An author cannot approve.');

        $editor = $this->signIn('editor');
        self::assertSame(200, $this->review($sent, true)->status);
        $live = $this->reload($page);
        self::assertSame(Entries::PUBLISHED, $live->status);
        self::assertNull($live->pending);

        $this->signInAs($author);
        self::assertSame(200, $this->get('/admin/pages/' . $page->id)->status, 'With reviews on, an author may change their live page.');
        self::assertSame(403, $this->post('/admin/pages/' . $page->id . '/delete', [])->status, 'Deletes are not held for review.');
        self::assertSame(403, $this->postJson('/admin/pages/' . $page->id . '/translations', ['locale' => 'en', 'id' => 1])->status);
        self::assertNotNull($this->entries()->find($page->id));
        $saved = $this->json($this->save($live, ['title' => 'Praca']));
        self::assertSame('Author', $saved['review']['by']);
        self::assertSame('Praca', $saved['saved']['title'], 'The editor goes on from the change.');
        self::assertSame('Kariera', $this->reload($page)->title, 'Not public yet.');
        self::assertStringNotContainsString('Praca', $this->get('/kariera')->body);
        self::assertStringContainsString('Praca', $this->get('/admin/pages/' . $page->id)->body, 'The editor shows the change.');
        $again = $this->json($this->save($this->reload($page)->proposed(), ['title' => 'Praca u nas']));
        self::assertSame('Praca u nas', $again['saved']['title'], 'A second change replaces the first.');

        $this->signInAs($editor);
        $waiting = $this->reload($page);
        self::assertSame(409, $this->review($waiting, true, '2000-01-01 00:00:00')->status, 'Not a change the reviewer did not see.');
        self::assertSame(200, $this->review($waiting, false)->status);
        $rejected = $this->reload($page);
        self::assertSame('Kariera', $rejected->title);
        self::assertNull($rejected->pending);

        $this->signInAs($author);
        $this->save($rejected, ['title' => 'Praca']);
        $this->signInAs($editor);
        self::assertSame(200, $this->review($this->reload($page), true)->status);
        self::assertSame('Praca', $this->reload($page)->title);
        self::assertStringContainsString('Praca', $this->get('/kariera')->body);
        self::assertSame('Author', $this->entries()->revisions($page)[0]['saved_by'], 'Saved as its author made it.');
    }

    public function testAPublisherUnpublishesAndMovesPages(): void
    {
        $parent = $this->page('Oferta', ['status' => Entries::PUBLISHED]);
        $child = $this->page('Strony', ['parent_id' => $parent->id, 'status' => Entries::PUBLISHED]);
        $this->signIn('editor');

        self::assertSame(200, $this->save($parent, ['status' => Entries::DRAFT])->status);
        self::assertSame(Entries::DRAFT, $this->reload($parent)->status);
        self::assertSame('page.unpublished', $this->lastAction());

        self::assertSame(200, $this->save($this->reload($parent), ['slug' => 'uslugi'])->status);
        self::assertSame('/uslugi/strony', $this->reload($child)->path, 'The pages below move along.');
        self::assertSame(422, $this->save($this->reload($parent), ['parent_id' => $child->id])->status, 'Not under itself.');
        self::assertNull($this->reload($parent)->parentId);
    }

    public function testAnAuthorDoesNotMovePublishedPages(): void
    {
        $author = $this->signIn('author');
        $this->post('/admin/pages', ['title' => 'Oferta']);
        $own = $this->entries()->findByPath('pl', '/oferta') ?? self::fail('Not created');
        self::assertSame($author, $own->authorId);
        $child = $this->page('Strony', ['parent_id' => $own->id, 'status' => Entries::PUBLISHED]);

        $moved = $this->save($own, ['slug' => 'inna']);
        self::assertSame(422, $moved->status, 'The published page below would move in public.');
        self::assertArrayHasKey('slug', $this->json($moved)['error']['details']['errors']);
        self::assertSame('/oferta/strony', $this->reload($child)->path);
        self::assertSame(200, $this->save($own, ['title' => 'Nasza oferta'])->status, 'Staying put needs no publish.');
    }

    public function testTheCheckSeesTheStoredPage(): void
    {
        $page = $this->page('Kariera');
        self::$db->update('content', ['title' => 'Praca', 'updated_at' => '2030-01-01 00:00:00'], ['id' => $page->id]);

        $this->signIn('editor');
        self::assertSame(409, $this->save($page, ['title' => 'Stara'])->status);
        self::assertSame('Praca', $this->reload($page)->title);

        $seen = null;
        $this->entries()->update($page, ['title' => 'Inna'], function (Entry $current) use (&$seen): ?array {
            $seen = $current;

            return null;
        });
        self::assertSame(['Praca', '2030-01-01 00:00:00'], [$seen?->title, $seen?->updatedAt], 'Not the stale copy the caller had.');
    }

    public function testThePreviewOfTheFrontPageIsTheHome(): void
    {
        $front = $this->page('Start');
        $this->app->settings()->set('site.front_page', $front->id);
        $this->signIn('editor');

        self::assertSame('/?editor=1', $this->json($this->save($front, ['title' => 'Witaj']))['preview']);
    }

    public function testTheFrontPageIsTitledWithTheSitesName(): void
    {
        $this->app->settings()->set('site.name', 'Kawiarnia');
        $front = $this->page('Home v2.0', ['status' => 'published']);
        $this->app->settings()->set('site.front_page', $front->id);

        $home = $this->get('/')->body;
        self::assertStringContainsString('<title>Kawiarnia</title>', $home, 'Not the page\'s own name.');
        self::assertStringContainsString('<meta property="og:title" content="Kawiarnia">', $home);
        $this->app->entries()->update($this->reload($front), ['seo' => ['title' => 'Kawiarnia przy rynku']]);
        self::assertStringContainsString('<title>Kawiarnia przy rynku</title>', $this->get('/')->body, 'A search title of its own wins.');
    }

    public function testThePagesAreListedInTreeOrder(): void
    {
        $a = $this->page('A');
        $this->page('A b');
        $this->page('B', ['parent_id' => $a->id]);

        self::assertSame(['/a', '/a/b', '/a-b'], array_column($this->entries()->listing('page'), 'path'));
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

        $this->signIn('editor', null, 'editor2');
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

    public function testASaveMadeMeanwhileMerges(): void
    {
        $opened = $this->opened(['h1' => 'Witaj', 'h2' => 'Oferta']);
        $page = $this->entries()->find($opened['id']) ?? self::fail('Not created');
        $this->signIn('admin');
        $theirs = $opened['input']['body'];
        $theirs['sections'][0]['children'][0]['children'][1]['style'] = ['desktop' => ['title.color' => '#b4610e']];
        $theirs['sections'][0]['children'][0]['children'][] = ['id' => 'h3', 'type' => 'heading', 'content' => ['html' => 'Kontakt']];
        self::assertSame(200, $this->save($page, ['body' => $theirs])->status);

        // Someone who may not design changes the text of the widget whose style was just set.
        $this->signIn('editor');
        $mine = $opened['input']['body'];
        $mine['sections'][0]['children'][0]['children'][0]['content']['html'] = 'Dzień dobry';
        $mine['sections'][0]['children'][0]['children'][1]['content']['html'] = 'Oferta dla firm';
        $saved = $this->postJson('/admin/pages/' . $page->id, ['title' => 'Praca', 'body' => $mine] + $opened['input']);

        self::assertSame(200, $saved->status);
        self::assertTrue($this->json($saved)['merged']);
        $page = $this->reload($page);
        self::assertSame(
            ['Praca', 'Dzień dobry', 'Oferta dla firm', 'Kontakt'],
            [$page->title, self::html($page->body, 0), self::html($page->body, 1), self::html($page->body, 2)],
        );
        self::assertSame('#b4610e', $page->body['sections'][0]['children'][0]['children'][1]['style']['desktop']['title.color']);
        self::assertSame($page->body, $this->json($saved)['saved']['body'], 'The editor takes in the merge.');
    }

    public function testThePageEditorShowsAndSavesTheFieldsOfPages(): void
    {
        $editor = $this->signIn('editor');
        Types::saveFields($this->app->settings(), 'page', [
            ['label' => 'Podtytuł', 'kind' => 'text'], ['label' => 'Ocena', 'kind' => 'number'],
        ]);
        $opened = $this->opened(['h1' => 'Witaj']);
        $page = $this->entries()->find($opened['id']) ?? self::fail('Not created');
        $this->signIn('admin');
        self::assertSame(200, $this->save($page, ['fields' => ['podtytul' => 'Kim jesteśmy']])->status);
        $page = $this->reload($page);
        self::assertSame(['podtytul' => 'Kim jesteśmy'], $page->fields);
        $live = $this->json($this->postJson('/admin/pages/' . $page->id . '/live', ['epoch' => null, 'seq' => -1]));
        self::assertArrayNotHasKey('fields', $live['state']['fields'], 'Not edited together: an open editor never takes a value back.');
        $html = $this->get('/admin/pages/' . $page->id)->body;
        self::assertStringContainsString('"podtytul":"Kim jesteśmy"', $html);
        self::assertStringContainsString('"label":"Ocena"', $html);

        // The value is checked as an added type's are.
        $bad = $this->save($page, ['fields' => ['ocena' => 'dużo']]);
        self::assertSame(422, $bad->status);

        // Someone saved the other field meanwhile: each field merges by itself.
        $this->signInAs($editor);
        // Earlier than any save in the test, whose times have whole seconds.
        self::$db->update('content', ['updated_at' => '2026-01-01 10:00:00'], ['id' => $page->id]);
        $page = $this->reload($page);
        $base = $this->input($page) + ['fields' => ['podtytul' => 'Kim jesteśmy']];
        self::assertSame(200, $this->save($page, ['fields' => ['podtytul' => 'Kim jesteśmy', 'ocena' => '90']])->status);
        $mine = $this->postJson('/admin/pages/' . $page->id, [
            'fields' => ['podtytul' => 'Zespół'], 'base' => $base + ['body' => $page->body],
        ] + $base);
        self::assertSame(200, $mine->status);
        self::assertTrue($this->json($mine)['merged']);
        self::assertEquals(['ocena' => '90', 'podtytul' => 'Zespół'], $this->reload($page)->fields);

        // The same field changed on both sides: theirs is kept and nothing is saved.
        $held = $this->postJson('/admin/pages/' . $page->id, [
            'fields' => ['podtytul' => 'Inny'], 'base' => $base + ['body' => $page->body],
        ] + $base);
        self::assertSame(409, $held->status);
        self::assertSame('Zespół', $this->reload($page)->fields['podtytul']);
    }

    public function testAClashIsHeldToBeChecked(): void
    {
        $opened = $this->opened(['h1' => 'Witaj']);
        $page = $this->entries()->find($opened['id']) ?? self::fail('Not created');
        $this->signIn('editor');
        $theirs = $opened['input']['body'];
        $theirs['sections'][0]['children'][0]['children'][0]['content']['html'] = 'Ich';
        self::assertSame(200, $this->save($page, ['title' => 'Ich tytuł', 'body' => $theirs])->status);

        $mine = $opened['input']['body'];
        $mine['sections'][0]['children'][0]['children'][0]['content']['html'] = 'Moje';
        $held = $this->postJson('/admin/pages/' . $page->id, ['title' => 'Mój tytuł', 'body' => $mine] + $opened['input']);

        self::assertSame(409, $held->status);
        $merge = $this->json($held)['error']['details']['merge'];
        self::assertSame(['fields' => ['title'], 'nodes' => ['h1']], $merge['conflicts']);
        self::assertSame(['Ich tytuł', 'Ich'], [$merge['page']['title'], self::html($merge['body'], 0)]);
        $page = $this->reload($page);
        self::assertSame(['Ich tytuł', 'Ich'], [$page->title, self::html($page->body, 0)], 'Nothing is saved.');

        $checked = $merge['page'] + ['body' => $merge['body'], 'updated_at' => $merge['updatedAt'], 'base' => $merge['saved']];
        self::assertSame(200, $this->postJson('/admin/pages/' . $page->id, $checked)->status, 'Saving the merge it got back goes through.');
    }

    public function testAPageIsFramedFullWidthOrAloneAndMayHideItsTitle(): void
    {
        $page = $this->page('Kariera', ['status' => Entries::PUBLISHED]);
        $this->signIn('editor');
        self::assertSame(422, $this->save($page, ['frame' => 'wide'])->status, 'Only the frames there are.');
        self::assertSame(200, $this->save($page, ['frame' => 'full', 'show_title' => false])->status);
        $page = $this->reload($page);
        self::assertSame(['full', false], [$page->frame, $page->showTitle]);

        $html = $this->get('/kariera')->body;
        self::assertStringContainsString('site-main--full', $html);
        self::assertStringNotContainsString('entry__title', $html);
        self::assertStringContainsString('site-header', $html);

        self::assertSame(200, $this->save($page, ['frame' => 'canvas'])->status);
        self::assertStringNotContainsString('site-header', $this->get('/kariera')->body, 'Alone: no header.');
        self::assertSame('canvas', $this->json($this->save($this->reload($page), []))['saved']['frame']);

        self::assertSame(422, $this->save($this->reload($page), ['members_only' => 'yes'])->status);
        self::assertTrue($this->json($this->save($this->reload($page), ['members_only' => true]))['saved']['members_only']);
        self::assertTrue($this->reload($page)->membersOnly);
    }

    public function testANewPageMayStartFromAnotherPagesLayout(): void
    {
        $offer = $this->page('Oferta', ['body' => self::body([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Cennik']]])]);
        $this->entries()->update($offer, ['frame' => 'full', 'show_title' => false]);
        $this->signIn('editor');
        self::assertStringContainsString('<option value="' . $offer->id . '"', $this->get('/admin/pages/new')->body);

        self::assertSame(302, $this->post('/admin/pages', ['title' => 'Oferta zimowa', 'from' => (string) $offer->id])->status);
        $copy = $this->entries()->findByPath('pl', '/oferta-zimowa') ?? self::fail('Not created.');
        self::assertSame([$this->reload($offer)->body, 'full', false], [$copy->body, $copy->frame, $copy->showTitle]);

        self::assertSame(302, $this->post('/admin/pages', ['title' => 'Pusta', 'from' => ''])->status);
        self::assertSame(Layout::EMPTY, ($this->entries()->findByPath('pl', '/pusta') ?? self::fail())->body);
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
        $this->signIn('author', null, 'writer');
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

    public function testSeveralPagesArePublishedUnpublishedAndDeletedAtOnce(): void
    {
        $one = $this->page('Jeden');
        $two = $this->page('Dwa');
        $parent = $this->page('Oferta');
        $child = $this->page('Strony', ['parent_id' => $parent->id]);
        $front = $this->page('Start');
        $this->app->settings()->set('site.front_page', $front->id);
        $this->signIn('editor');
        $status = fn (Entry $entry): string => $this->reload($entry)->status;

        self::assertSame(302, $this->post('/admin/pages/bulk', ['action' => 'publish', 'ids' => [$one->id, $two->id]])->status);
        self::assertSame([Entries::PUBLISHED, Entries::PUBLISHED], [$status($one), $status($two)]);
        self::assertSame('page.published', $this->lastAction());

        $this->post('/admin/pages/bulk', ['action' => 'unpublish', 'ids' => [$one->id, $two->id]]);
        self::assertSame([Entries::DRAFT, Entries::DRAFT], [$status($one), $status($two)]);
        self::assertSame('page.unpublished', $this->lastAction());

        $this->post('/admin/pages/bulk', ['action' => 'delete', 'ids' => [$parent->id, $child->id, $front->id]]);
        self::assertNull($this->entries()->find($child->id), 'A page goes with the pages below it.');
        self::assertNull($this->entries()->find($parent->id));
        self::assertNotNull($this->entries()->find($front->id), 'The front page stays, as it does one by one.');
        self::assertNotNull($this->entries()->find($one->id));

        $list = $this->get('/admin/pages')->body;
        self::assertStringContainsString('name="ids[]"', $list);
        self::assertStringContainsString('action="/admin/pages/bulk"', $list);
        self::assertStringContainsString('aria-label="Otwórz na stronie"', $list);
        $named = '<span class="bulkbar__label">Usuń zaznaczone</span>';
        self::assertStringContainsString($named, $list, 'Icon-only on a phone, still named.');
    }

    public function testBulkActionsNeedTheSamePermissionsAsOneByOne(): void
    {
        $page = $this->page('Jeden');
        $published = $this->page('Dwa', ['status' => Entries::PUBLISHED]);
        $roles = new Roles(self::$db);

        $this->signIn('publisher', $roles->create('Publisher', '', ['content.view', 'content.edit_any', 'content.publish']));
        self::assertSame(403, $this->post('/admin/pages/bulk', ['action' => 'delete', 'ids' => [$page->id]])->status);
        self::assertNotNull($this->entries()->find($page->id), 'No delete permission: nothing is deleted.');
        self::assertSame(302, $this->post('/admin/pages/bulk', ['action' => 'publish', 'ids' => [$page->id]])->status);
        self::assertSame(Entries::PUBLISHED, $this->reload($page)->status);

        $this->signIn('cleaner', $roles->create('Cleaner', '', ['content.view', 'content.edit_any', 'content.delete']));
        self::assertSame(403, $this->post('/admin/pages/bulk', ['action' => 'unpublish', 'ids' => [$page->id]])->status);
        self::assertSame(Entries::PUBLISHED, $this->reload($page)->status);
        $this->post('/admin/pages/bulk', ['action' => 'delete', 'ids' => [$published->id]]);
        self::assertNotNull($this->entries()->find($published->id), 'A published page is not the cleaner\'s to remove.');

        $this->signIn('author');
        self::assertSame(403, $this->post('/admin/pages/bulk', ['action' => 'delete', 'ids' => [$page->id]])->status);
        self::assertSame(403, $this->post('/admin/pages/bulk', ['action' => 'publish', 'ids' => [$page->id]])->status);
    }

    public function testBulkNeedsTheCsrfTokenAndAFreshConfirmationToDelete(): void
    {
        $page = $this->page('Jeden');
        $this->signIn('editor');

        $bare = new Request('POST', '/admin/pages/bulk', '', body: ['action' => 'delete', 'ids' => [$page->id]]);
        self::assertSame(419, $this->app->handle($bare)->status);
        self::assertNotNull($this->entries()->find($page->id));

        $this->app->session()->set('auth.confirmed_at', time() - 3600);
        $response = $this->post('/admin/pages/bulk', ['action' => 'delete', 'ids' => [$page->id]]);
        self::assertSame('/admin/confirm', $response->header('Location'));
        self::assertNotNull($this->entries()->find($page->id), 'Not until it is confirmed it is them.');
    }
    public function testDeletingFollowsTheEditingRules(): void
    {
        $published = $this->page('Oferta', ['status' => Entries::PUBLISHED]);
        $front = $this->page('Start');
        $this->app->settings()->set('site.front_page', $front->id);

        $roles = new Roles(self::$db);
        $this->signIn('cleaner', $roles->create('Cleaner', '', ['content.view', 'content.delete']));
        self::assertSame(403, $this->post('/admin/pages/' . $published->id . '/delete', [])->status);
        self::assertNotNull($this->entries()->find($published->id));

        $this->signIn('editor');
        self::assertSame(302, $this->post('/admin/pages/' . $front->id . '/delete', [])->status);
        self::assertNotNull($this->entries()->find($front->id), 'The home page would be gone in every language.');
        self::assertSame(302, $this->post('/admin/pages/' . $published->id . '/delete', [])->status);
        self::assertNull($this->entries()->find($published->id));
    }

    public function testEverySaveKeepsAVersion(): void
    {
        $this->signIn('editor');
        $this->post('/admin/pages', ['title' => 'Kariera']);
        $page = $this->entries()->findByPath('pl', '/kariera') ?? self::fail('Not created');
        self::assertCount(1, $this->entries()->revisions($page), 'The new page is the first version.');

        self::assertSame(200, $this->save($page, ['title' => 'Praca'])->status);
        self::assertSame(200, $this->save($this->reload($page), ['status' => Entries::PUBLISHED])->status);
        $list = $this->json($this->get('/admin/pages/' . $page->id . '/revisions'))['revisions'];
        self::assertSame(['Praca', 'Kariera'], array_column($list, 'title'), 'Newest first; publishing changed neither title nor layout.');
        self::assertSame('Editor', $list[0]['saved_by']);

        $older = $this->json($this->get('/admin/pages/' . $page->id . '/revisions/' . $list[1]['id']));
        self::assertSame('Kariera', $older['title']);
        self::assertSame($page->body, $older['body']);

        $other = $this->page('Oferta');
        self::assertSame(404, $this->get('/admin/pages/' . $other->id . '/revisions/' . $list[1]['id'])->status, 'Only its own versions.');
        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/pages/' . $page->id . '/revisions')->status);
    }

    public function testASavedVersionComparesWithThePageWordByWord(): void
    {
        $this->signIn('editor');
        $page = $this->page('Kariera', ['body' => self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Szukamy ludzi']],
            ['id' => 'h2', 'type' => 'heading', 'content' => ['html' => 'Do usunięcia']],
        ])]);
        $page = $this->reload($page);
        $first = $this->entries()->revisions($page)[0]['id'];
        $body = self::body([
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Szukamy dobrych ludzi']],
            ['id' => 'h3', 'type' => 'heading', 'content' => ['html' => 'Nowy']],
        ]);
        self::assertSame(200, $this->save($page, ['title' => 'Praca', 'body' => $body])->status);

        $compare = $this->json($this->get('/admin/pages/' . $page->id . '/revisions/' . $first . '/compare'));
        self::assertSame(['old' => [['gone', 'Kariera']], 'new' => [['new', 'Praca']]], $compare['title']);
        $changes = array_column($compare['changes'], null, 'id');
        self::assertSame(['h1', 'h3', 'h2'], array_keys($changes), 'In the order of the page now, those gone after.');
        self::assertSame(['changed', 'added', 'removed'], array_column($compare['changes'], 'change'));
        self::assertSame(
            [['same', 'Szukamy '], ['new', 'dobrych '], ['same', 'ludzi']],
            $changes['h1']['texts'][0]['new'],
            'The words that came are marked.',
        );

        $now = $this->entries()->revisions($this->reload($page))[0]['id'];
        $same = $this->json($this->get('/admin/pages/' . $page->id . '/revisions/' . $now . '/compare'));
        self::assertSame(['title' => null, 'changes' => []], $same, 'The newest version is the page.');

        $other = $this->page('Oferta');
        self::assertSame(404, $this->get('/admin/pages/' . $other->id . '/revisions/' . $first . '/compare')->status);
        $this->signIn('author');
        self::assertSame(403, $this->get('/admin/pages/' . $page->id . '/revisions/' . $first . '/compare')->status);
    }

    public function testAPageKeepsItsNewestVersions(): void
    {
        $page = $this->page('Kariera');
        for ($i = 1; $i <= Entries::KEEP + 2; $i++) {
            $this->entries()->update($page, ['title' => 'Wersja ' . $i]);
        }
        $titles = array_column($this->entries()->revisions($page), 'title');
        self::assertCount(Entries::KEEP, $titles);
        self::assertSame('Wersja ' . (Entries::KEEP + 2), $titles[0]);
        self::assertSame('Wersja 3', $titles[Entries::KEEP - 1]);

        $this->entries()->delete($page);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM content_revisions'), 'They go with the page.');
    }

    public function testAVersionComesOnlyWithASave(): void
    {
        $page = $this->page('Kariera');
        $theirs = $this->page('Oferta');
        $this->signIn('editor');
        self::assertSame(409, $this->save($page, ['title' => 'Praca', 'updated_at' => '2000-01-01 00:00:00'])->status);
        self::assertCount(1, $this->entries()->revisions($page), 'A refused save keeps no version.');

        $html = '<p>' . str_repeat('a', Entries::MAX_BODY) . '</p>';
        $huge = self::body([['id' => 'x1', 'type' => 'text', 'content' => ['html' => $html]]]);
        $tooLarge = $this->save($page, ['body' => $huge]);
        self::assertSame(422, $tooLarge->status, 'Fifty copies of it would fill the database.');
        self::assertArrayHasKey('body', $this->json($tooLarge)['error']['details']['errors']);

        $this->signIn('author');
        $version = $this->entries()->revisions($theirs)[0]['id'];
        self::assertSame(403, $this->get('/admin/pages/' . $theirs->id . '/revisions/' . $version)->status, 'Not their draft.');
    }

    public function testPagesFromBeforeTheHistoryKeepWhatTheyHeld(): void
    {
        $page = $this->page('Kariera');
        $author = $this->signIn('editor');
        $this->save($page, ['title' => 'Praca']);
        self::$db->run('DROP TABLE content_revisions');
        self::$db->delete('schema_migrations', ['version' => '20261210000100_create_content_revisions']);

        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        self::assertSame(['Praca'], array_column($this->entries()->revisions($page), 'title'), 'What the page holds is its first version.');

        $this->save($this->reload($page), ['title' => 'Kariera']);
        self::$db->delete('users', ['id' => $author]);
        self::assertSame([null, null], array_column($this->entries()->revisions($page), 'saved_by'), 'Shown as someone.');
    }

    public function testEditorsSeeWhoElseHasThePageOpen(): void
    {
        $page = $this->page('Kariera');
        $editing = '/admin/pages/' . $page->id . '/editing';
        $this->signIn('editor', null, 'anna');
        self::assertSame(['editors' => [], 'updatedAt' => $page->updatedAt], $this->json($this->postJson($editing, [])), 'Not themselves.');

        $piotr = $this->signIn('editor', null, 'piotr');
        self::$db->update('content', ['updated_at' => '2026-01-01 10:00:00'], ['id' => $page->id]);
        self::assertSame(
            ['editors' => ['Anna'], 'updatedAt' => '2026-01-01 10:00:00'],
            $this->json($this->postJson($editing, [])),
            'The time of the last save, so the editor can tell that it lost the race.',
        );
        self::assertStringContainsString('Edytuje: Anna', $this->get('/admin/pages')->body);

        self::$db->run('UPDATE content_editors SET seen_at = :old', ['old' => gmdate('Y-m-d H:i:s', time() - Entries::EDITING_FOR - 1)]);
        self::assertSame([], $this->json($this->postJson($editing, []))['editors'], 'An editor that stopped checking in has left.');
        self::assertStringNotContainsString('Edytuje: Anna', $this->get('/admin/pages')->body);

        $this->postJson($editing, ['leave' => true]);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM content_editors WHERE user_id = ?', [$piotr]));

        $this->signIn('author');
        self::assertSame(403, $this->postJson($editing, [])->status, 'Only someone who may change the page.');
    }

    public function testTwoEditorsTypingInDifferentWidgetsSeeEachOtherWithoutSaving(): void
    {
        ['id' => $id] = $this->opened(['h1' => 'Praca', 'h2' => 'Zespół']);
        $live = '/admin/pages/' . $id . '/live';
        $anna = $this->signIn('editor', null, 'anna');
        $start = $this->json($this->postJson($live, ['epoch' => null, 'seq' => -1]));
        self::assertSame([1, 0], [$start['epoch'], $start['seq']]);
        self::assertSame('Praca', self::html($start['state']['body'], 0), 'Starts from the saved page.');
        $saved = $start['state'];
        $typed = static function (array $state, int $index, string $html): array {
            $state['body']['sections'][0]['children'][0]['children'][$index]['content']['html'] = $html;

            return $state;
        };

        $piotr = $this->signIn('editor', null, 'piotr');
        $send = fn (int $epoch, int $seq, array $mine): array => $this->json(
            $this->postJson($live, ['epoch' => $epoch, 'seq' => $seq, 'base' => $saved, 'mine' => $mine]),
        );
        $sent = $send(1, 0, $typed($saved, 1, 'Nasz zespół'));
        self::assertSame(1, $sent['seq']);
        self::assertSame(['Anna'], $sent['editors']);

        // Anna typed in the other heading from the same start, before she saw Piotr's change.
        $this->signInAs($anna);
        $both = $send(1, 0, $typed($saved, 0, 'Praca u nas'));
        self::assertSame(2, $both['seq']);
        self::assertSame(['Praca u nas', 'Nasz zespół'], [self::html($both['state']['body'], 0), self::html($both['state']['body'], 1)]);
        self::assertNull($this->json($this->postJson($live, ['epoch' => 1, 'seq' => 2]))['state'], 'Nothing new.');

        $this->signInAs($piotr);
        $seen = $this->json($this->postJson($live, ['epoch' => 1, 'seq' => 1]));
        self::assertSame('Praca u nas', self::html($seen['state']['body'], 0), 'Piotr sees Anna\'s change.');
        self::assertSame('Praca', self::html(($this->entries()->find($id) ?? self::fail())->body, 0), 'Nothing is saved.');

        // Both changed the same heading: the one who sent first keeps it.
        $late = $send(1, 1, $typed($saved, 0, 'Praca dla Ciebie'));
        self::assertSame('Praca u nas', self::html($late['state']['body'], 0));

        // Everyone left: the next to open starts again from the saved page; an editor still open from before sends again.
        self::$db->update('content_live', ['updated_at' => '2026-01-01 10:00:00'], ['content_id' => $id]);
        self::assertSame(['epoch' => 2, 'seq' => 0, 'title' => 'Praca'], (static fn (array $r): array => [
            'epoch' => $r['epoch'], 'seq' => $r['seq'], 'title' => self::html($r['state']['body'], 0),
        ])($this->json($this->postJson($live, ['epoch' => null, 'seq' => -1]))));
        $old = $send(1, 2, $typed($saved, 1, 'Ekipa'));
        self::assertSame([2, 'Zespół'], [$old['epoch'], self::html($old['state']['body'], 1)], 'Not merged into the new start.');

        self::assertSame(422, $this->postJson($live, ['epoch' => 2, 'seq' => 0, 'base' => $saved, 'mine' => ['body' => []]])->status);
        $this->signIn('author');
        self::assertSame(403, $this->postJson($live, ['epoch' => 2, 'seq' => 0])->status, 'Only someone who may change the page.');
    }

    public function testUnsavedChangesAreKeptAsAPrivateCopyUntilSavedOrDiscarded(): void
    {
        ['id' => $id, 'input' => $opened] = $this->opened(['h1' => 'Praca']);
        $draft = '/admin/pages/' . $id . '/draft';
        $anna = $this->signIn('editor', null, 'anna');
        $editor = fn (): array => json_decode(
            preg_match('#id="ed-config">(.*?)</script>#s', $this->get('/admin/pages/' . $id)->body, $m) === 1
                ? $m[1] : self::fail('No editor config.'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertNull($editor()['copy'], 'Nothing kept yet.');
        $body = $opened['body'];
        $body['sections'][0]['children'][0]['children'][0]['content']['html'] = 'Praca u nas<script>x()</script>';
        $page = [
            'title' => 'Kariera u nas', 'slug' => 'kariera', 'parent_id' => null, 'frame' => 'boxed', 'show_title' => true,
            'members_only' => false, 'seo' => [], 'publish_at' => '', 'unpublish_at' => '', 'fields' => [],
        ];
        $copy = ['updated_at' => $opened['updated_at'], 'base' => $opened, 'page' => $page, 'body' => $body];

        $headers = ['accept' => 'application/json', 'content-type' => 'application/json'];
        $bare = new Request('POST', $draft, '', body: $copy, headers: $headers);
        self::assertSame(419, $this->app->handle($bare)->status, 'A copy carries the form token, as every change does.');
        self::assertSame(422, $this->postJson($draft, ['page' => ['title' => 1] + $page] + $copy)->status);
        self::assertSame(422, $this->postJson($draft, ['base' => null] + $copy)->status);
        $huge = $copy;
        $huge['base']['body']['filler'] = str_repeat('x', 2 * Entries::MAX_BODY + 100_000);
        self::assertSame(422, $this->postJson($draft, $huge)->status, 'No larger than a save may be.');
        $before = self::$db->one('SELECT title, updated_at FROM content WHERE id = ?', [$id]);
        $revisions = self::$db->value('SELECT COUNT(*) FROM content_revisions');
        self::assertSame(200, $this->postJson($draft, $copy)->status);

        self::assertSame($before, self::$db->one('SELECT title, updated_at FROM content WHERE id = ?', [$id]), 'The page does not change.');
        self::assertSame($revisions, self::$db->value('SELECT COUNT(*) FROM content_revisions'), 'Nor its history.');
        $offered = $editor()['copy'];
        self::assertSame(['Kariera u nas', false], [$offered['page']['title'], $offered['changed']]);
        self::assertStringNotContainsString('script', self::html($offered['body'], 0), 'Cleaned as saving cleans it.');
        self::assertSame($opened['updated_at'], $offered['updated_at'], 'With the page it was made from, for the save to merge.');

        // Someone else's own copy, and their save, are theirs: Anna's copy stays and says the page was saved since.
        $piotr = $this->signIn('editor', null, 'piotr');
        self::assertNull($editor()['copy'], 'Only the person who made it sees it.');
        self::assertSame(200, $this->postJson($draft, $copy)->status);
        self::assertSame(200, $this->save($this->entries()->find($id) ?? self::fail(), ['title' => 'Oferty pracy'])->status);
        $left = (int) self::$db->value('SELECT COUNT(*) FROM content_drafts WHERE user_id = ?', [$piotr]);
        self::assertSame(0, $left, 'Saving removes it.');
        $this->signInAs($anna);
        self::assertTrue($editor()['copy']['changed']);

        self::assertSame(200, $this->postJson($draft, ['discard' => true])->status);
        self::assertNull($editor()['copy'], 'Discarded.');

        $this->signIn('author');
        self::assertSame(403, $this->postJson($draft, $copy)->status, 'Only someone who may change the page.');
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

    /**
     * A page of these headings, as an editor opened it a while ago: what it sends unchanged, with that version as the base.
     *
     * @param array<string, string> $headings id => text
     * @return array{id: int, input: array<string, mixed>}
     */
    private function opened(array $headings): array
    {
        $blocks = [];
        foreach ($headings as $id => $html) {
            $blocks[] = ['id' => $id, 'type' => 'heading', 'content' => ['html' => $html]];
        }
        $page = $this->page('Kariera', ['body' => self::body($blocks)]);
        // Earlier than any save in the test, whose times have whole seconds.
        self::$db->update('content', ['updated_at' => '2026-01-01 10:00:00'], ['id' => $page->id]);
        $input = $this->input($this->reload($page));

        return ['id' => $page->id, 'input' => $input + ['base' => $input]];
    }

    /**
     * The text of a heading in the first column.
     *
     * @param array<mixed> $body
     */
    private static function html(array $body, int $index): string
    {
        return $body['sections'][0]['children'][0]['children'][$index]['content']['html'];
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

    private function signIn(string $role, ?int $roleId = null, ?string $name = null): int
    {
        $name ??= $role;
        $roleId ??= (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($name . '@example.com', ucfirst($name), $roleId, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        return $id;
    }

    private function signInAs(int $id): void
    {
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
    }

    private function review(Entry $entry, bool $approve, ?string $at = null): Response
    {
        return $this->postJson('/admin/pages/' . $entry->id . '/review', ['approve' => $approve, 'at' => $at ?? $entry->pendingAt]);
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
