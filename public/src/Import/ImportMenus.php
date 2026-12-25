<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The menus step of an import (Importer).
 *
 * @phpstan-import-type State from Importer
 */
final class ImportMenus
{
    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * The site's menus, in the theme's places of the same name; a site whose theme names other places gives its
     * first menu to the first place here. Every menu is kept in import_map for the converter as well.
     *
     * @param State $state
     */
    public function menus(array &$state): bool
    {
        $data = $this->client->get('menus');
        $menus = [];
        foreach (is_array($data['menus'] ?? null) ? $data['menus'] : [] as $menu) {
            if (is_array($menu)) {
                $menus[(int) ($menu['id'] ?? 0)] = $menu;
                $this->run->map($state['site'], 'menu', $menu, 0);
            }
        }
        $theme = Menus::locations($this->app->root . '/themes/' . $this->app->theme(), 'en');
        $places = array_keys($theme);
        $chosen = [];
        foreach (is_array($data['locations'] ?? null) ? $data['locations'] : [] as $location) {
            $key = (string) ($location['location'] ?? '');
            if (in_array($key, $places, true) && isset($menus[(int) ($location['menu'] ?? 0)])) {
                $chosen[$key] = $menus[(int) $location['menu']];
            }
        }
        // A theme that shows a menu still gets one when the old site placed none, as Elementor sites pick theirs in widgets.
        if ($chosen === [] && $places !== [] && $menus !== []) {
            $chosen[$places[0]] = reset($menus);
        }
        $locale = $this->app->contentLocales()[0];
        $menusHere = $this->app->menus();
        // Every menu is one of the site's own as well, under the key its slug gives, which the menu blocks name.
        foreach ($menus as $menu) {
            $slug = (string) ($menu['slug'] ?? '');
            $name = trim((string) ($menu['name'] ?? '')) ?: ($slug ?: 'Menu');
            try {
                $key = Menus::key($slug ?: $name);
                $chosen[$this->run->dry() ? $key : $menusHere->add($name, $theme, $key)] = $menu;
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'menu', $menu + ['title' => $name], $exception->first());
            }
        }
        foreach ($chosen as $place => $menu) {
            try {
                $items = $this->menuItems($state, $menu);
                if (!$this->run->dry()) {
                    $menusHere->save($place, $locale, $items, $menusHere->version($place, $locale));
                }
                $this->run->count($state, 'menu', 'created', $menu);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'menu', $menu + ['title' => (string) ($menu['name'] ?? '')], $exception->first());
            }
        }

        return false;
    }

    /**
     * A WordPress menu as a Lumos menu: a flat list in order, each item one level below its parent, at most three levels.
     *
     * @param State                $state
     * @param array<string, mixed> $menu
     * @return list<array{id: string, label: string, entry: int|null, url: string|null, depth: int}>
     */
    private function menuItems(array $state, array $menu): array
    {
        $items = array_values(array_filter(is_array($menu['items'] ?? null) ? $menu['items'] : [], 'is_array'));
        usort($items, static fn (array $a, array $b): int => (int) ($a['order'] ?? 0) <=> (int) ($b['order'] ?? 0));
        $children = [];
        foreach ($items as $item) {
            $children[(int) ($item['parent'] ?? 0)][] = $item;
        }
        $entries = $this->app->entries();
        $list = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$list, $children, $state, $entries): void {
            foreach ($children[$parent] ?? [] as $item) {
                $object = (string) ($item['object'] ?? '');
                $objectId = (int) ($item['object_id'] ?? 0);
                $entryId = $this->run->mapped($state['site'], in_array($object, ['page', 'post'], true) ? $object : 'entry', $objectId);
                $entry = $entryId === null ? null : $entries->find($entryId);
                $label = trim((string) ($item['title'] ?? ''));
                $list[] = [
                    'id' => 'w' . (int) ($item['id'] ?? 0),
                    // A page's own title is left out, so the menu follows the page when it is renamed.
                    'label' => mb_substr($entry !== null && $label === $entry->title ? '' : $label, 0, 100),
                    'entry' => $entry?->id,
                    'url' => $entry === null ? $this->run->localUrl($state, (string) ($item['url'] ?? '')) : null,
                    'depth' => min($depth, Menus::MAX_DEPTH),
                ];
                $walk((int) ($item['id'] ?? 0), $depth + 1);
            }
        };
        $walk(0, 0);

        return array_slice($list, 0, Menus::MAX_ITEMS);
    }
}
