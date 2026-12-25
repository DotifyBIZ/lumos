<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;

/** Content types made in the admin: their entries' list and editor, and their pages on the site. */
final class TypesTest extends DatabaseTestCase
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

    public function testATypeMadeInTheAdminGetsAListAnEditorAndPages(): void
    {
        $this->signIn('admin');
        $made = $this->post('/admin/types', ['name' => 'Wydarzenie', 'plural' => 'Wydarzenia', 'base' => '', 'public' => '1']);
        self::assertSame(302, $made->status);
        self::assertStringEndsWith('/admin/types/wydarzenie', (string) $made->header('Location'));
        self::assertSame(
            [
                'key' => 'wydarzenie', 'name' => 'Wydarzenie', 'plural' => 'Wydarzenia', 'base' => 'wydarzenia', 'public' => true,
                'fields' => [],
            ],
            Types::find($this->app->settings(), 'wydarzenie'),
            'The address made from the name of many.',
        );
        self::assertStringContainsString('href="/admin/content/wydarzenie"', $this->get('/admin')->body, 'In the menu.');

        self::assertSame(200, $this->get('/admin/content/wydarzenie/new')->status);
        $created = $this->post('/admin/content/wydarzenie', [
            'title' => 'Zlot', 'body' => '<p>Spotykamy się w lesie.</p>', 'excerpt' => '', 'image_id' => '', 'published_at' => '',
            'status' => 'published', 'categories' => ['1'], 'tags' => 'las',
        ]);
        self::assertSame(302, $created->status);
        $entry = $this->app->entries()->findByPath('pl', '/wydarzenia/zlot') ?? self::fail('Not under the type\'s address.');
        self::assertSame(['wydarzenie', Entries::PUBLISHED], [$entry->type, $entry->status]);
        self::assertStringEndsWith('/admin/content/wydarzenie/' . $entry->id, (string) $created->header('Location'));
        self::assertSame([], $this->app->terms()->of($entry->id), 'No categories or tags.');
        self::assertSame('entry.published', self::$db->value('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1'));
        self::assertStringContainsString('Zlot', $this->get('/admin/content/wydarzenie')->body);
        self::assertSame(404, $this->get('/admin/posts/' . $entry->id)->status, 'Not a post.');
        self::assertSame(200, $this->get('/admin/content/wydarzenie/' . $entry->id)->status);

        $page = $this->get('/wydarzenia/zlot');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('<p>Spotykamy się w lesie.</p>', $page->body);
        $list = $this->get('/wydarzenia');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('Wydarzenia', $list->body);
        self::assertStringContainsString('href="/wydarzenia/zlot"', $list->body, 'Its entries, at its address.');

        $type = ['name' => 'Wydarzenie', 'plural' => 'Wydarzenia'];
        $moved = $this->post('/admin/types/wydarzenie', $type + ['base' => 'zloty', 'public' => '1']);
        self::assertSame(422, $moved->status, 'Its entries keep their addresses.');
        self::assertStringContainsString('id="base-error"', $moved->body);
        self::assertSame(422, $this->post('/admin/types/wydarzenie/delete', [])->status, 'Not while it has entries.');

        $internal = $this->post('/admin/types/wydarzenie', $type + ['base' => 'wydarzenia', 'public' => '']);
        self::assertSame(302, $internal->status);
        self::assertSame(404, $this->get('/wydarzenia/zlot')->status, 'An internal type has no pages on the site.');
        self::assertSame(404, $this->get('/wydarzenia')->status);

        $this->app->entries()->delete($entry);
        self::assertSame(302, $this->post('/admin/types/wydarzenie/delete', [])->status);
        self::assertSame([], Types::all($this->app->settings()));
        self::assertSame(404, $this->get('/admin/content/wydarzenie')->status);
    }

    public function testAnEntryKeepsItsTypesFieldsCheckedAndTheThemeShowsThem(): void
    {
        $this->signIn('admin');
        $poster = self::$db->insert('media', [
            'path' => '2026/06/plakat.jpg', 'filename' => 'plakat.jpg', 'mime' => 'image/jpeg', 'size' => 100,
            'width' => 800, 'height' => 600, 'created_at' => Database::now(),
        ]);
        $type = ['name' => 'Wydarzenie', 'plural' => 'Wydarzenia', 'base' => '', 'public' => '1'];
        $refused = $this->post('/admin/types', $type + ['fields' => [['label' => 'Rodzaj', 'kind' => 'choice', 'options' => '']]]);
        self::assertSame(422, $refused->status, 'A choice needs choices.');
        self::assertStringContainsString('id="fields-error"', $refused->body);
        self::assertSame(302, $this->post('/admin/types', $type + ['fields' => [
            ['key' => '', 'label' => 'Dzień', 'kind' => 'date', 'options' => '', 'required' => '1'],
            ['key' => '', 'label' => 'Rodzaj', 'kind' => 'choice', 'options' => 'Zlot, Warsztat'],
            ['key' => '', 'label' => 'Plakat', 'kind' => 'image'],
            ['key' => '', 'label' => '', 'kind' => 'text'],
        ]])->status);
        $fields = Types::find($this->app->settings(), 'wydarzenie')['fields'] ?? [];
        self::assertSame(['dzien', 'rodzaj', 'plakat'], array_column($fields, 'key'));
        $form = $this->get('/admin/types/wydarzenie')->body;
        self::assertStringContainsString('value="Zlot, Warsztat"', $form, 'The choices, joined again.');

        $entry = [
            'title' => 'Zlot', 'body' => '<p>W lesie.</p>', 'excerpt' => '', 'image_id' => '', 'published_at' => '',
            'status' => 'published',
        ];
        $bad = $this->post('/admin/content/wydarzenie', $entry + ['fields' => ['dzien' => '', 'rodzaj' => 'Koncert']]);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('id="field_dzien-error"', $bad->body, 'Required.');
        self::assertStringContainsString('id="field_rodzaj-error"', $bad->body, 'Not one of the choices.');
        self::assertNull($this->app->entries()->findByPath('pl', '/wydarzenia/zlot'), 'Nothing was saved.');

        $values = ['dzien' => '2026-06-21', 'rodzaj' => 'Zlot', 'plakat' => (string) $poster];
        $saved = $this->post('/admin/content/wydarzenie', $entry + ['fields' => $values]);
        self::assertSame(302, $saved->status);
        $stored = $this->app->entries()->findByPath('pl', '/wydarzenia/zlot') ?? self::fail('Not saved.');
        self::assertSame(['dzien' => '2026-06-21', 'rodzaj' => 'Zlot', 'plakat' => (string) $poster], $stored->fields);
        self::assertStringContainsString('value="2026-06-21"', $this->get('/admin/content/wydarzenie/' . $stored->id)->body);

        $page = $this->get('/wydarzenia/zlot')->body;
        self::assertStringContainsString('<dt>Dzień</dt>', $page);
        self::assertStringContainsString('<dd>21.06.2026</dd>', $page);
        self::assertStringContainsString('<dd>Zlot</dd>', $page);
        self::assertStringContainsString('src="/uploads/2026/06/plakat.jpg"', $page);
    }

    public function testARepeaterOfGroupsWithARelationSavesAndShowsInATemplate(): void
    {
        $this->signIn('admin');
        $talk = $this->app->entries()->create('post', 'pl', ['title' => 'O lesie', 'status' => 'published'], null);
        $draft = $this->app->entries()->create('post', 'pl', ['title' => 'Szkic'], null);
        $type = ['name' => 'Wydarzenie', 'plural' => 'Wydarzenia', 'base' => '', 'public' => '1'];
        self::assertSame(302, $this->post('/admin/types', $type + ['fields' => [
            ['key' => '', 'label' => 'Prelegenci', 'kind' => 'repeater'],
            ['key' => '', 'label' => 'Imię', 'kind' => 'text', 'required' => '1', 'inside' => '1'],
            ['key' => '', 'label' => 'Wykład', 'kind' => 'entry:post', 'inside' => '1'],
        ]])->status);
        $form = $this->get('/admin/types/wydarzenie')->body;
        self::assertStringContainsString('<option value="entry:post" selected>', $form, 'Kept as it was chosen.');
        self::assertSame(2, preg_match_all('/name="fields\[[12]\]\[inside\]"[^>]*checked>/', $form), 'Both inside the repeater.');

        $editor = $this->get('/admin/content/wydarzenie/new')->body;
        self::assertStringContainsString('name="fields[prelegenci.0.imie]"', $editor, 'An empty row to start the list with.');
        self::assertStringContainsString('<option value="' . $talk->id . '">O lesie</option>', $editor, 'The posts to point to.');

        $entry = ['title' => 'Zlot', 'body' => '', 'excerpt' => '', 'image_id' => '', 'published_at' => '', 'status' => 'published'];
        self::assertSame(302, $this->post('/admin/content/wydarzenie', $entry + ['fields' => [
            'prelegenci.0.imie' => 'Anna', 'prelegenci.0.wyklad' => (string) $talk->id,
            'prelegenci.1.imie' => '', 'prelegenci.1.wyklad' => '',
            'prelegenci.2.imie' => 'Jan', 'prelegenci.2.wyklad' => (string) $draft->id,
        ]])->status);
        $stored = $this->app->entries()->findByPath('pl', '/wydarzenia/zlot') ?? self::fail('Not saved.');
        self::assertSame(
            ['prelegenci.0.imie' => 'Anna', 'prelegenci.0.wyklad' => (string) $talk->id, 'prelegenci.1.imie' => 'Jan',
                'prelegenci.1.wyklad' => (string) $draft->id],
            $stored->fields,
        );
        $editor = $this->get('/admin/content/wydarzenie/' . $stored->id)->body;
        self::assertStringContainsString('name="fields[prelegenci.2.imie]"', $editor, 'Its rows and one more.');

        $page = $this->get('/wydarzenia/zlot')->body;
        self::assertStringContainsString('<dt>Prelegenci</dt>', $page);
        self::assertSame(2, substr_count($page, '<dl class="entry__row">'));
        self::assertStringContainsString('<dd><a href="' . $talk->path . '">O lesie</a></dd>', $page, 'The talk, linked.');
        self::assertStringNotContainsString('Szkic', $page, 'A draft is not shown.');
    }

    public function testPostsAndPagesGetTheirFieldsOnTheTypesScreen(): void
    {
        $this->signIn('admin');
        $list = $this->get('/admin/types')->body;
        self::assertStringContainsString('href="/admin/types/post"', $list);
        self::assertStringContainsString('href="/admin/types/page"', $list);
        $form = $this->get('/admin/types/page')->body;
        self::assertStringNotContainsString('name="base"', $form, 'Only the fields: pages are not added types.');

        foreach (['post' => 'Ocena', 'page' => 'Podtytuł'] as $key => $label) {
            $kind = $key === 'post' ? 'number' : 'text';
            $saved = $this->post('/admin/types/' . $key, ['fields' => [['key' => '', 'label' => $label, 'kind' => $kind]]]);
            self::assertSame(302, $saved->status, $key);
            $stored = Types::fieldsOf($this->app->settings(), $key)[0] ?? [];
            self::assertSame([$key === 'post' ? 'ocena' : 'podtytul', $kind], [$stored['key'] ?? null, $stored['kind'] ?? null], $key);
        }
        self::assertStringContainsString('value="Podtytuł"', $this->get('/admin/types/page')->body);
        $refused = $this->post('/admin/types/page', ['fields' => [['label' => 'Rodzaj', 'kind' => 'choice', 'options' => '']]]);
        self::assertSame(422, $refused->status, 'Checked as an added type is.');
        self::assertStringContainsString('id="fields-error"', $refused->body);
        self::assertSame(404, $this->post('/admin/types/page/delete', [])->status);
        self::assertSame([], Types::all($this->app->settings()));

        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/types/page')->status);
    }

    public function testRefusesWhatItCannotUse(): void
    {
        $this->signIn('editor');
        self::assertSame(403, $this->get('/admin/types')->status, 'Only those who manage settings.');

        $this->signIn('admin');
        $this->app->entries()->create('page', 'pl', ['title' => 'Zespół'], null);
        foreach (
            [
                [['name' => 'Wpis', 'plural' => 'Wpisy', 'base' => 'admin'], 'base'],
                [['name' => 'Wpis', 'plural' => 'Wpisy', 'base' => 'category'], 'base'],
                [['name' => '', 'plural' => 'Wpisy', 'base' => ''], 'name'],
                [['name' => 'Post', 'plural' => str_repeat('x', 61), 'base' => 'posty'], 'plural'],
            ] as [$input, $field]
        ) {
            $refused = $this->post('/admin/types', $input + ['public' => '1']);
            self::assertSame(422, $refused->status, $field);
            self::assertStringContainsString('id="' . $field . '-error"', $refused->body, $field);
        }
        self::assertSame([], Types::all($this->app->settings()), 'Nothing was saved.');

        // A built-in key is never taken: the type is stored under its address.
        self::assertSame(302, $this->post('/admin/types', ['name' => 'Post', 'plural' => 'Posty', 'base' => '', 'public' => '1'])->status);
        self::assertSame(['posty'], array_keys(Types::all($this->app->settings())));
        $taken = $this->post('/admin/types', ['name' => 'Artykuł', 'plural' => 'Artykuły', 'base' => 'posty', 'public' => '1']);
        self::assertSame(422, $taken->status, 'One address, one type.');
        self::assertSame(404, $this->get('/admin/content/nope')->status);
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
}
