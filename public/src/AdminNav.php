<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * The admin menu: items from the core and from modules (filter "admin.nav"), sorted into a few short sections.
 *
 * An item's "group" is one of the keys content, site, people, settings, maintenance, or '' for the top of the
 * menu. Older modules name a group by its title ("Content", "System", "People"); those land in the nearest key.
 * Any other name becomes a section of its own, after the five.
 */
final class AdminNav
{
    /** Sections open on first sight; the one holding the current page is always open. */
    private const OPEN = ['content', 'site'];

    /** Old group names, in English, and the section each now belongs to. */
    private const LEGACY = ['Content' => 'content', 'People' => 'people', 'System' => 'settings'];

    /**
     * @param list<mixed> $items
     * @return list<array{key: string, title: string, open: bool, items: list<array<string, mixed>>}>
     */
    public static function sections(array $items, ?Auth\User $user, string $path, Translator $t): array
    {
        $titles = [
            '' => '', 'content' => $t->t('Content'), 'site' => $t->t('Website'), 'people' => $t->t('People'),
            'settings' => $t->t('Settings'), 'maintenance' => $t->t('Maintenance'),
        ];
        $alias = self::LEGACY;
        foreach (self::LEGACY as $name => $key) {
            $alias[$t->t($name)] = $key;
        }
        $sections = array_fill_keys(array_keys($titles), []);
        foreach ($items as $item) {
            $permission = is_array($item) ? $item['permission'] ?? null : null;
            if (
                !is_array($item) || !is_string($item['path'] ?? null) || ($permission !== null && !$user?->can((string) $permission))
                || (($item['owner'] ?? false) === true && $user?->isOwner() !== true)
            ) {
                continue;
            }
            $group = (string) ($item['group'] ?? '');
            $group = isset($titles[$group]) ? $group : ($alias[$group] ?? $group);
            if (!isset($titles[$group])) {
                $titles[$group] = $group;
                $sections[$group] = [];
            }
            $item['current'] = self::isCurrent((string) $item['path'], $path);
            $sections[$group][] = $item;
        }
        // Only the closest match is current: /admin/import/links, not /admin/import as well.
        $best = 0;
        foreach ($sections as $links) {
            foreach ($links as $item) {
                $best = $item['current'] ? max($best, strlen((string) $item['path'])) : $best;
            }
        }
        $out = [];
        foreach ($sections as $key => $links) {
            foreach ($links as $i => $item) {
                $links[$i]['current'] = $item['current'] && strlen((string) $item['path']) === $best;
            }
            if ($links !== []) {
                $current = in_array(true, array_column($links, 'current'), true);
                $open = $current || in_array($key, self::OPEN, true);
                $out[] = ['key' => (string) $key, 'title' => $titles[$key], 'open' => $open, 'items' => $links];
            }
        }

        return $out;
    }

    private static function isCurrent(string $href, string $path): bool
    {
        return $href === '/admin' ? $path === '/admin' : ($path === $href || str_starts_with($path, $href . '/'));
    }
}
