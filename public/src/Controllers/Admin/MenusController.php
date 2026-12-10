<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The menus: one for each place the theme names, in each language. The list
 * is edited in the browser (assets/menus.js) and sent as JSON in one field;
 * saving checks it again (Menus::clean) and refuses it if someone else saved
 * the menu in the meantime.
 */
final class MenusController extends Controller
{
    public function edit(Request $request): Response
    {
        [$locations, $location, $locale] = $this->place($request->query);
        $menus = $this->app->menus();

        return $this->form(
            $locations,
            $location,
            $locale,
            $location === null ? [] : $menus->items($location, $locale),
            $location === null ? '' : $menus->version($location, $locale),
        );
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
        $pages = array_column($this->pages($locale), 'id');
        try {
            $this->app->menus()->save($location, $locale, Menus::clean($input, $pages), $version);
        } catch (ValidationException $exception) {
            return $this->form($locations, $location, $locale, self::shape($input), $version, $this->t($exception->first()), 422);
        } catch (HttpException $exception) {
            if ($exception->status !== 409) {
                throw $exception;
            }

            return $this->form($locations, $location, $locale, self::shape($input), $version, $this->t($exception->getMessage()), 409);
        }
        $this->audit('menu.updated', 'menu:' . $location, ['locale' => $locale]);

        return $this->redirectWith(
            '/admin/menus?' . http_build_query(['location' => $location, 'locale' => $locale]),
            'success',
            $this->t('The menu is saved.'),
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
        $locations = Menus::locations($this->app->root . '/themes/' . $this->app->theme(), $this->app->translator()->locale());
        $location = $input['location'] ?? null;
        $locales = $this->app->contentLocales();
        $locale = $input['locale'] ?? null;

        return [
            $locations,
            is_string($location) && isset($locations[$location]) ? $location : (array_key_first($locations) ?? null),
            is_string($locale) && in_array($locale, $locales, true) ? $locale : $locales[0],
        ];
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
     * @return list<array{label: string, entry: int|null, url: string|null, depth: int}>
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
     * @param list<array{label: string, entry: int|null, url: string|null, depth: int}> $items
     */
    private function form(
        array $locations,
        ?string $location,
        string $locale,
        array $items,
        string $version,
        ?string $error = null,
        int $status = 200,
    ): Response {
        return $this->page('admin/menus', [
            'locations' => $locations,
            'location' => $location,
            'locale' => $locale,
            'locales' => $this->app->contentLocales(),
            'items' => $items,
            'pages' => $this->pages($locale),
            'version' => $version,
            'error' => $error,
        ], $status);
    }
}
