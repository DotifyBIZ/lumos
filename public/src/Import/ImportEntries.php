<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Html;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Utils\Slug;

/**
 * The entry steps of an import (Importer): pages, posts and the site's own post types with their fields and search
 * settings, then the parents step that places pages and links translations.
 *
 * @phpstan-import-type State from Importer
 * @phpstan-import-type Type from Types
 */
final class ImportEntries
{
    /** The slug of a page whose parent has not come in yet, until the parents step gives it its own. */
    private const TEMPORARY = 'lumos-import-';

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
        private readonly ?int $userId,
        private readonly ImportLayouts $layouts,
    ) {
    }

    /**
     * Pages or posts, as the step says, or the entries of one of the site's own post types.
     *
     * @param State $state
     */
    public function entries(array &$state, ?string $wordpress = null): bool
    {
        $type = $wordpress === null ? $state['step'] : 'entry';
        $list = $this->client->get('entries', ['type' => $wordpress ?? $type, 'page' => $state['page']]);
        $entries = $this->app->entries();
        // Posts and pages keep their fields apart from the added types' (Types::fieldsOf), but are mapped the same way.
        $kind = null;
        if ($wordpress === null) {
            $kind = [
                'key' => $type, 'name' => '', 'plural' => '', 'base' => '', 'public' => true,
                'fields' => Types::fieldsOf($this->app->settings(), $type),
            ];
        }
        foreach (Importer::items($list) as $item) {
            if ($wordpress !== null) {
                $kind ??= $this->type($state, $wordpress, $item);
                if ($kind === null) {
                    $this->run->problem($state, 'entry', $item, 'Its post type could not become a content type.');
                    continue;
                }
            }
            $id = (int) ($item['id'] ?? 0);
            $locale = $this->run->locale($state, is_array($item['language'] ?? null) ? ($item['language']['code'] ?? null) : null);
            $title = trim((string) ($item['title'] ?? ''));
            $slug = rawurldecode((string) ($item['slug'] ?? ''));
            $status = in_array($item['status'] ?? '', ['publish', 'future'], true) ? Entries::PUBLISHED : Entries::DRAFT;
            $input = [
                'title' => mb_substr($title === '' ? ($slug === '' ? '#' . $id : $slug) : $title, 0, 300),
                'slug' => $slug,
                'status' => $status,
                'body' => $this->layouts->layout($state, $item),
                'image_id' => $this->run->mapped($state['site'], 'media', (int) ($item['image'] ?? 0)),
            ];
            // Elementor's page templates and its "hide title": a page built with Elementor takes the whole width, as the
            // old themes gave it Elementor's own; Canvas leaves out the header and footer too.
            $elementor = is_array($item['elementor'] ?? null) ? $item['elementor'] : [];
            $template = (string) ($item['template'] ?? '');
            $builder = ($elementor['mode'] ?? null) === 'builder';
            $input['frame'] = match (true) {
                $template === 'elementor_canvas' => 'canvas',
                $builder || $template === 'elementor_header_footer' => 'full',
                default => 'theme',
            };
            $input['show_title'] = !in_array($template, ['elementor_canvas', 'elementor_header_footer'], true)
                && (($elementor['settings']['hide_title'] ?? '') !== 'yes');
            // A page keeps its date too: a list of pages, newest first, comes in the old site's order.
            $input['published_at'] = is_string($item['date'] ?? null) ? $item['date'] : null;
            if ($type !== 'page') {
                $input['excerpt'] = mb_substr(trim(strip_tags((string) ($item['excerpt'] ?? ''))), 0, 1000);
                $input['author_name'] = is_string($item['author'] ?? null) ? $item['author'] : '';
                if (is_bool($item['comments'] ?? null)) {
                    $input['comments'] = $item['comments'];
                }
            }
            // Kept as they are here when the old site has none.
            $seo = $this->seo($state, is_array($item['seo'] ?? null) ? $item['seo'] : [], $input['title']);
            if ($seo !== []) {
                $input['seo'] = $seo;
            }
            [$kind, $input['fields']] = $this->fields($state, $item, $kind);
            try {
                $mapped = $this->run->mapped($state['site'], $type, $id);
                $current = $mapped === null ? null : $entries->find($mapped);
                // Below its parent from the start, so that /about/team and /services/team do not meet at the root. A
                // parent that has not come in yet: a temporary address, until the parents step.
                $parent = $type === 'page' ? (int) ($item['parent'] ?? 0) : 0;
                if ($parent !== 0) {
                    // One a dry run would make is 0: not in yet.
                    $parentId = $this->run->mapped($state['site'], 'page', $parent) ?: null;
                    if ($parentId !== null) {
                        $input['parent_id'] = $parentId;
                    } elseif ($current === null) {
                        $input['slug'] = self::TEMPORARY . $id;
                    }
                }
                // WordPress keeps posts and pages apart, so they can share a slug; here an address is one. What finds its
                // address taken comes in at the next free one, and its old address redirects there (the redirects step).
                $first = $input['slug'];
                for ($n = 2;; $n++) {
                    try {
                        if ($this->run->dry()) {
                            $entries->check($kind['key'], $locale, $input, $current);
                            $entry = null;
                        } elseif ($current !== null) {
                            $entry = $entries->update($current, $input, null, $this->userId);
                        } else {
                            $entry = $entries->create($kind['key'], $locale, $input, $this->userId);
                        }
                        break;
                    } catch (ValidationException $exception) {
                        if ($exception->first() !== Entries::ADDRESS_TAKEN || $n > 50 || $input['slug'] === '') {
                            throw $exception;
                        }
                        $input['slug'] = Slug::make($first) . '-' . $n;
                    }
                }
                if ($input['slug'] !== $first) {
                    $this->run->note(
                        $state,
                        $type,
                        ['id' => $id, 'title' => $input['title'] . ' → ' . ($entry->path ?? '/' . $input['slug'])],
                        'Something else had its address, so it came in at the address shown.',
                    );
                }
                $this->run->count($state, $type, $current === null ? 'created' : 'updated', $item);
                // Written by someone who came over in the users step: theirs, under their name here.
                $author = $this->run->mapped($state['site'], 'user', (int) ($item['author_id'] ?? 0));
                if ($entry !== null && $author !== null && $author > 0) {
                    $this->app->db()->update('content', ['author_id' => $author, 'author_name' => ''], ['id' => $entry->id]);
                }
            } catch (ValidationException $exception) {
                $this->run->problem($state, $type, $item, $exception->first());
                continue;
            }
            if ($type === 'post' && $entry !== null) {
                $terms = is_array($item['terms'] ?? null) ? $item['terms'] : [];
                foreach (['category' => 'category', 'tag' => 'post_tag'] as $taxonomy => $source) {
                    $ids = [];
                    foreach (is_array($terms[$source] ?? null) ? $terms[$source] : [] as $termId) {
                        $ids[] = $this->run->mapped($state['site'], $taxonomy, (int) $termId);
                    }
                    $ids = array_values(array_unique(array_filter($ids, is_int(...))));
                    $this->app->terms()->file($entry->id, $entry->locale, $taxonomy, ['ids' => $ids, 'names' => []]);
                }
            }
            $this->run->map($state['site'], $type, $item, ($entry ?? $current)->id ?? 0);
        }

        return $this->run->next($state, $list);
    }

    /**
     * The entries of the site's own post types, one type after another: offset counts the types done.
     *
     * @param State $state
     */
    public function custom(array &$state): bool
    {
        $custom = $state['custom'] ?? [];
        if (!isset($custom[$state['offset']])) {
            return false;
        }
        if ($this->entries($state, $custom[$state['offset']])) {
            return true;
        }
        $state['offset']++;
        $state['page'] = 1;

        return isset($custom[$state['offset']]);
    }

    /**
     * The content type a WordPress post type comes in as: the one made before, or one made now, named after it,
     * at the address its first entry's has, without the entry's own part; internal when it has no address of its own.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     * @return Type|null
     */
    private function type(array &$state, string $wordpress, array $item): ?array
    {
        $settings = $this->app->settings();
        $key = Types::keyOf($wordpress);
        $type = Types::find($settings, $key);
        if ($type !== null) {
            return $type;
        }
        $address = (string) ($item['address'] ?? '');
        $segments = array_values(array_filter(explode('/', trim((string) parse_url($address, PHP_URL_PATH), '/'))));
        array_pop($segments);
        $public = $segments !== [] && !str_contains($address, '?');
        $name = mb_substr(ucfirst(str_replace(['_', '-'], ' ', $wordpress)), 0, 60);
        $input = [
            'name' => $name, 'plural' => $name, 'base' => $public ? implode('-', array_map(rawurldecode(...), $segments)) : $key,
            'public' => $public,
        ];
        try {
            $type = $this->run->dry()
                ? ['key' => $key, 'fields' => []] + $input
                : Types::save($settings, $key, $input, false, $this->app->contentLocales());
        } catch (ValidationException $exception) {
            $this->run->note($state, 'entry', $item, $exception->first());

            return null;
        }
        // A dry run makes no type, so it meets the type again on each page: counted on the first.
        if (!$this->run->dry() || $state['page'] === 1) {
            $this->run->count($state, 'type', 'created', ['title' => $name]);
        }

        return $type;
    }

    /**
     * An entry's custom fields as its type's fields, added to the type when it first meets them, and their values: a
     * list, as a repeater keeps it, does not come in, nor do the settings of plugins. The old site's field groups do
     * not say what a field holds (ACF's fields are not exported), so a new field's kind is read from its first value:
     * a date as ACF keeps it (20260627) is a date, a web address a link, a plain number a number, else text. A later
     * value the kind does not take widens the field to text, which takes every value: nothing is lost.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     * @param Type                 $type
     * @return array{0: Type, 1: array<string, string>}
     */
    private function fields(array &$state, array $item, array $type): array
    {
        $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];
        $keys = array_column($type['fields'], 'key', 'label');
        $kinds = array_column($type['fields'], 'kind', 'key');
        $values = [];
        $added = [];
        $widened = [];
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            $internal = preg_match('/^(_|ppma_|rank_math_|yoast|footnotes$|eael_|elementor_)/i', $name) === 1;
            if ($internal || !is_scalar($value) || trim((string) $value) === '' || mb_strlen($name) > 60) {
                continue;
            }
            $key = $keys[$name] ?? null;
            if ($key === null && count($type['fields']) + count($added) < Fields::MAX) {
                $key = substr((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($name)), 0, 40);
                $key = preg_match('/^[a-z]/', $key) === 1 ? $key : 'field_' . substr($key, 0, 34);
                $kind = self::kindOf(trim((string) $value));
                $added[] = ['key' => $key, 'label' => $name, 'kind' => $kind];
                $keys[$name] = $key;
                $kinds[$key] = $kind;
            }
            if ($key !== null) {
                $raw = mb_substr(trim((string) $value), 0, 1000);
                $converted = self::convert($kinds[$key] ?? 'text', $raw);
                if ($converted === null) {
                    $kinds[$key] = 'text';
                    $widened[$key] = true;
                }
                $values[$key] = $converted ?? $raw;
            }
        }
        $added = array_map(static fn (array $field): array => ['kind' => $kinds[$field['key']]] + $field, $added);
        if ($added + $widened !== [] && !$this->run->dry()) {
            $rows = array_map(
                static fn (array $row): array => isset($widened[$row['key']]) ? ['kind' => 'text', 'options' => ''] + $row : $row,
                Fields::rows($type['fields']),
            );
            $rows = [...$rows, ...$added];
            if (in_array($type['key'], ['page', 'post'], true)) {
                $type['fields'] = Types::saveFields($this->app->settings(), $type['key'], $rows);
            } else {
                $type = Types::save($this->app->settings(), $type['key'], [
                    'name' => $type['name'], 'plural' => $type['plural'], 'base' => $type['base'], 'public' => $type['public'],
                    'fields' => $rows,
                ], true, $this->app->contentLocales());
            }
            // A key made twice gets a suffix: values follow the key the type kept for each label.
            $kept = array_column($type['fields'], 'key', 'label');
            foreach ($added as $field) {
                if (($kept[$field['label']] ?? $field['key']) !== $field['key'] && isset($values[$field['key']])) {
                    $values[$kept[$field['label']]] = $values[$field['key']];
                }
            }
        }

        return [$type, array_intersect_key($values, array_flip(array_column($type['fields'], 'key')))];
    }

    /** The kind a custom field's first value shows. */
    private static function kindOf(string $value): string
    {
        return match (true) {
            self::convert('date', $value) !== null && preg_match('/^\d{8}$|^\d{4}-\d{2}-\d{2}/', $value) === 1 => 'date',
            preg_match('#^https?://\S+$#i', $value) === 1 => 'link',
            preg_match('/^-?(0|[1-9]\d{0,13})(\.\d+)?$/', $value) === 1 => 'number',
            default => 'text',
        };
    }

    /** A value as a field of the kind keeps it, or null when it is not one. */
    private static function convert(string $kind, string $value): ?string
    {
        $date = preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(?:[ T].*)?$/', $value, $part) === 1 ? "$part[1]-$part[2]-$part[3]" : '';
        $day = $date === '' ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return match ($kind) {
            'date' => $day !== false && $day->format('Y-m-d') === $date ? $date : null,
            'link' => Html::url($value),
            'number' => is_numeric($value) && abs((float) $value) < 1e15 ? $value : null,
            default => $value,
        };
    }

    /**
     * Yoast's or Rank Math's search title, description, focus keyword, social image and noindex as an entry's search
     * settings. Their variables are filled in as the old site showed them; those that change with the page are left out.
     *
     * @param State                $state
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function seo(array $state, array $meta, string $title): array
    {
        $known = ['title' => $title, 'sitename' => $state['name'], 'sep' => '–'];
        $text = static function (mixed $value, string $variables) use ($known): string {
            $fill = static fn (array $match): string => $known[$match[1]] ?? '';
            $filled = preg_replace_callback($variables, $fill, is_string($value) ? $value : '');

            return trim((string) preg_replace(['/\s+/u', '/^[\s–|-]+|[\s–|-]+$/u'], [' ', ''], (string) $filled));
        };
        $yoast = static fn (string $key): string => $text($meta['_yoast_wpseo_' . $key] ?? null, '/%%([a-z_]+)%%/');
        $rankMath = static fn (string $key): string => $text($meta['rank_math_' . $key] ?? null, '/%([a-z_]+)(?:\([^)%]*\))?%/');
        $image = $yoast('opengraph-image-id') ?: $rankMath('facebook_image_id');
        $robots = $meta['rank_math_robots'] ?? null;

        return Entries::seo([
            'title' => mb_substr($yoast('title') ?: $rankMath('title'), 0, 190),
            'description' => mb_substr($yoast('metadesc') ?: $rankMath('description'), 0, 320),
            'keyword' => mb_substr(trim($yoast('focuskw') ?: explode(',', $rankMath('focus_keyword'))[0]), 0, 100),
            'image' => ctype_digit($image) ? $this->run->mapped($state['site'], 'media', (int) $image) ?? 0 : 0,
            'noindex' => $yoast('meta-robots-noindex') === '1' || (is_array($robots) && in_array('noindex', $robots, true)),
        ]);
    }

    /**
     * Places each imported page below the one it was below, now that all are in, and links the translations.
     *
     * @param State $state
     */
    public function parents(array &$state): bool
    {
        if ($this->run->dry()) {
            return false;
        }
        $entries = $this->app->entries();
        foreach ($this->run->maps($state['site'], 'page') as $row) {
            $parent = (int) ($row['item']['parent'] ?? 0);
            $entry = $entries->find($row['target']);
            $parentId = $parent === 0 ? null : $this->run->mapped($state['site'], 'page', $parent);
            $temporary = $entry !== null && str_starts_with($entry->slug, self::TEMPORARY);
            if ($entry === null || ($entry->parentId === $parentId && !$temporary)) {
                continue;
            }
            try {
                $input = ['parent_id' => $parentId];
                if ($temporary) {
                    $input['slug'] = rawurldecode((string) ($row['item']['slug'] ?? ''));
                }
                $entries->update($entry, $input, null, $this->userId);
                if ($temporary) {
                    // Nobody has seen the temporary address, so nothing leads from it.
                    $this->app->db()->run(
                        'DELETE FROM redirects WHERE locale = ? AND (path = ? OR path LIKE ?)',
                        [$entry->locale, $entry->path, $entry->path . '/%'],
                    );
                }
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'page', $row['item'], $exception->first());
            }
        }
        // Polylang's or WPML's translations, once every entry has come in: each pair is met from both sides, and
        // linked once.
        foreach (['page', 'post', 'entry'] as $kind) {
            foreach ($this->run->maps($state['site'], $kind) as $row) {
                $translations = $row['item']['language']['translations'] ?? null;
                foreach (is_array($translations) ? $translations : [] as $sourceId) {
                    $entry = $entries->find($row['target']);
                    $targetId = is_numeric($sourceId) ? $this->run->mapped($state['site'], $kind, (int) $sourceId) : null;
                    $other = $targetId === null ? null : $entries->find($targetId);
                    if (
                        $entry === null || $other === null || $other->locale === $entry->locale
                        || $entries->translation($entry, $other->locale)?->id === $other->id
                    ) {
                        continue;
                    }
                    try {
                        $entries->link($entry, $other->locale, $other);
                    } catch (ValidationException $exception) {
                        $this->run->problem($state, $kind, $row['item'], $exception->first());
                    }
                }
            }
        }

        return false;
    }
}
