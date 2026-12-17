<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The menus: one for each place the theme names, and the site's own, in each
 * language. The list
 * is edited in the browser (assets/menus.js) and sent as JSON in one field;
 * saving checks it again (Menus::clean) and merges it with a save someone else
 * made in the meantime (Menus::save).
 */
final class MenusController extends Controller
{
    public function edit(Request $request): Response
    {
        [$locations, $location, $locale] = $this->place($request->query);
        $menus = $this->app->menus();

        $items = $location === null ? [] : $menus->items($location, $locale);

        return $this->form($locations, $location, $locale, $items, $location === null ? '' : $menus->version($location, $locale), $items);
    }

    public function create(Request $request): Response
    {
        try {
            $key = $this->app->menus()->add($request->input('name'), $this->theme());
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/menus', 'danger', $this->t($exception->first()));
        }
        $this->audit('menu.created', 'menu:' . $key);

        return $this->redirectWith('/admin/menus?' . http_build_query(['location' => $key]), 'success', $this->t('The menu is added.'));
    }

    public function delete(Request $request): Response
    {
        $key = $request->input('location');
        $this->app->menus()->remove($key);
        $this->audit('menu.deleted', 'menu:' . $key);

        return $this->redirectWith('/admin/menus', 'success', $this->t('The menu is deleted.'));
    }

    public function update(Request $request): Response
    {
        [$locations, $location, $locale] = $this->place($request->body);
        // Only the place and language asked for: a save never lands in another menu.
        if ($location === null || $location !== $request->input('location') || $locale !== $request->input('locale')) {
            throw HttpException::notFound();
        }
        $input = json_decode((string) $request->input('items'), true);
        $version = (string) $request->input('version');
        $base = json_decode((string) $request->input('base'), true);
        $pages = $this->pages($locale);
        try {
            $mine = Menus::clean($input, array_column($pages, 'id'));
            $saved = $this->app->menus()->save($location, $locale, $mine, $version, $base);
        } catch (ValidationException $exception) {
            return $this->form($locations, $location, $locale, self::shape($input), $version, $base, $this->t($exception->first()), 422);
        } catch (HttpException $exception) {
            if ($exception->status !== 409) {
                throw $exception;
            }

            $message = $this->t($exception->getMessage());

            return $this->form($locations, $location, $locale, self::shape($input), $version, $base, $message, 409);
        }
        if ($saved['conflicts'] !== []) {
            // Held back: the merge, built on their save, with what this person had in each item that clashed.
            $titles = array_column($pages, 'title', 'id');
            $yours = [];
            foreach ($saved['conflicts'] as $id) {
                $item = array_column($mine, null, 'id')[$id] ?? null;
                $yours[$id] = $item === null
                    ? $this->t('You removed it.')
                    : trim($item['label'] . ' → ' . ($item['entry'] === null ? $item['url'] : ($titles[$item['entry']] ?? '')), ' →');
            }

            return $this->form(
                $locations,
                $location,
                $locale,
                $saved['items'],
                $this->app->menus()->version($location, $locale),
                $saved['stored'],
                $this->t('Not saved: someone else changed the same things. Theirs is kept and marked; your version is shown beside it.'),
                409,
                $yours,
            );
        }
        $this->audit('menu.updated', 'menu:' . $location, ['locale' => $locale]);

        return $this->redirectWith(
            '/admin/menus?' . http_build_query(['location' => $location, 'locale' => $locale]),
            'success',
            $saved['merged'] ? $this->t('Saved, together with changes someone else saved meanwhile.') : $this->t('The menu is saved.'),
        );
    }

    /**
     * The places the theme names, the one asked for (else the first) and the language asked for (else the main one).
     *
     * @param array<string, mixed> $input
     * @return array{array<string, string>, string|null, string}
     */
    private function place(array $input): array
    {
        $locations = $this->theme() + $this->app->menus()->own();
        $location = $input['location'] ?? null;
        $locales = $this->app->contentLocales();
        $locale = $input['locale'] ?? null;

        return [
            $locations,
            is_string($location) && isset($locations[$location]) ? $location : (array_key_first($locations) ?? null),
            is_string($locale) && in_array($locale, $locales, true) ? $locale : $locales[0],
        ];
    }

    /** @return array<string, string> the places the theme names, by key, in the admin's language */
    private function theme(): array
    {
        return Menus::locations($this->app->root . '/themes/' . $this->app->theme(), $this->app->translator()->locale());
    }

    /** @return list<array{id: int, title: string, depth: int, draft: bool}> the pages in this language, each below its parent */
    private function pages(string $locale): array
    {
        $pages = [];
        foreach ($this->app->entries()->listing('page') as $page) {
            if ($page['locale'] === $locale) {
                $pages[] = [
                    'id' => $page['id'],
                    'title' => $page['title'],
                    'depth' => substr_count($page['path'], '/') - 1,
                    'draft' => $page['status'] !== 'published',
                ];
            }
        }

        return $pages;
    }

    /**
     * A menu sent back after a refused save, in the shape the editor reads, so nothing is lost.
     *
     * @return list<array{id: string|null, label: string, entry: int|null, url: string|null, depth: int}>
     */
    private static function shape(mixed $input): array
    {
        $items = [];
        foreach (is_array($input) ? array_slice(array_values($input), 0, Menus::MAX_ITEMS) : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $entry = is_int($item['entry'] ?? null) ? $item['entry'] : null;
            $items[] = [
                // The editor gives an item without a usable id a new one.
                'id' => is_string($item['id'] ?? null) && preg_match('/^[a-z0-9]{1,16}$/D', $item['id']) === 1 ? $item['id'] : null,
                'label' => is_string($item['label'] ?? null) ? mb_substr($item['label'], 0, 100) : '',
                'entry' => $entry,
                'url' => $entry === null ? (is_string($item['url'] ?? null) ? substr($item['url'], 0, 2000) : '') : null,
                'depth' => is_int($item['depth'] ?? null) ? max(0, min(Menus::MAX_DEPTH, $item['depth'])) : 0,
            ];
        }

        return $items;
    }

    /**
     * @param array<string, string> $locations
     * @param list<array{id: string|null, label: string, entry: int|null, url: string|null, depth: int}> $items
     * @param mixed                 $base the menu as it was opened, which a later save merges from
     * @param array<string, string> $yours by item id, what this person had in items that clashed with someone else's save
     */
    private function form(
        array $locations,
        ?string $location,
        string $locale,
        array $items,
        string $version,
        mixed $base,
        ?string $error = null,
        int $status = 200,
        array $yours = [],
    ): Response {
        return $this->page('admin/menus', [
            'locations' => $locations,
            'own' => array_keys($this->app->menus()->own()),
            'location' => $location,
            'locale' => $locale,
            'locales' => $this->app->contentLocales(),
            'items' => $items,
            'pages' => $this->pages($locale),
            'version' => $version,
            'base' => $base,
            'error' => $error,
            'yours' => $yours,
        ], $status);
    }
}
