<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The parts step of an import (Importer): Elementor's Theme Builder templates as theme parts and templates.
 *
 * @phpstan-import-type State from Importer
 * @phpstan-import-type Popup from ThemeParts
 */
final class ImportParts
{
    /** Elementor's single templates; one shown on posts becomes the post template. */
    private const SINGLE = ['single', 'single-post'];

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly ?int $userId,
        private readonly ImportLayouts $layouts,
    ) {
    }

    /**
     * Elementor's Theme Builder: each header and footer becomes a theme part, converted, published if it was, and shown
     * where its conditions say, their pages and posts the ones that came in. A single template for posts becomes the
     * post template, and a published 404 template the page-not-found template, whole width without its title. Kept in
     * import_map as part, single and missing.
     *
     * @param State $state
     */
    public function parts(array &$state): bool
    {
        $locale = $this->app->contentLocales()[0];
        $entries = $this->app->entries();
        $templates = $this->run->maps($state['site'], 'template');
        $postTemplate = $this->postTemplate($state, $templates);
        foreach ($templates as $row) {
            $item = $row['item'];
            $kind = (string) ($item['elementor']['type'] ?? '');
            $conditions = $this->conditions($state, $item['elementor']['conditions'] ?? []);
            $single = in_array($kind, self::SINGLE, true);
            $missing = $kind === 'error-404';
            $skip = match (true) {
                $single => (int) ($item['id'] ?? 0) !== $postTemplate,
                $missing => ($item['status'] ?? '') !== 'publish',
                default => !in_array($kind, ThemeParts::PARTS, true),
            };
            if ($skip) {
                continue;
            }
            $input = [
                'title' => mb_substr(trim((string) ($item['title'] ?? '')) ?: $kind, 0, 300),
                'status' => ($item['status'] ?? '') === 'publish' ? Entries::PUBLISHED : Entries::DRAFT,
                'body' => $this->layouts->layout($state, $item),
            ] + ($missing ? ['frame' => 'full', 'show_title' => false] : []);
            $map = $single ? 'single' : ($missing ? 'missing' : 'part');
            // A part still holding widgets Lumos lacks waits as a draft, so the theme's own keeps showing until it is whole.
            // One that was a draft on the old site too is no news.
            if ($input['status'] === Entries::PUBLISHED && str_contains(json_encode($input['body'], Importer::JSON), '"type":"missing"')) {
                $input['status'] = Entries::DRAFT;
                $this->run->note($state, 'part', $item, 'Some of its widgets are not converted yet, so it waits as a draft.');
            }
            $id = (int) ($item['id'] ?? 0);
            try {
                $mapped = $this->run->mapped($state['site'], $map, $id);
                $current = $mapped === null ? null : $entries->find($mapped);
                $slug = match ($map) {
                    'single' => ltrim(Entries::POST_TEMPLATE, '/'),
                    'missing' => ltrim(Entries::NOT_FOUND, '/'),
                    default => 'lumos-' . $kind . '-' . $id,
                };
                // Not kept yet, as when a run stopped between making it and mapping it: the template at its address.
                $found = $current === null ? $entries->findByPath($locale, '/' . $slug) : null;
                $current ??= $found?->type === 'template' ? $found : null;
                $input += $current === null ? ['slug' => $slug] : [];
                if ($this->run->dry()) {
                    $entries->check('template', $locale, $input, $current);
                }
                $entry = match (true) {
                    $this->run->dry() => null,
                    $current === null => $entries->create('template', $locale, $input, $this->userId),
                    default => $entries->update($current, $input, null, $this->userId),
                };
                $this->run->count($state, 'part', $current === null ? 'created' : 'updated', $item);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'part', $item, $exception->first());
                continue;
            }
            if ($map === 'part') {
                $popup = $kind === 'popup' ? $this->popup($state, $item) : null;
                // Elementor prints a popup without conditions only where a link opens it: here, on every page.
                if ($popup !== null && $conditions === []) {
                    [$conditions, $popup['trigger']] = [['include/general'], 'link'];
                }
                if ($entry !== null) {
                    $this->app->themeParts()->save($entry->id, $kind, $conditions, $popup);
                }
            }
            $this->run->map($state['site'], $map, $item, ($entry ?? $current)->id ?? 0);
        }

        return false;
    }

    /**
     * An Elementor popup's settings: opened on page load after its delay, as often as its timing allows, and as
     * wide as its page settings say. Other triggers (on leaving, on scrolling) are left to its link, with a note.
     *
     * @param State $state
     * @param array<string, mixed> $item
     * @return Popup
     */
    private function popup(array &$state, array $item): array
    {
        $elementor = is_array($item['elementor'] ?? null) ? $item['elementor'] : [];
        $display = is_array($elementor['popup'] ?? null) ? $elementor['popup'] : [];
        $triggers = is_array($display['triggers'] ?? null) ? $display['triggers'] : [];
        $timing = is_array($display['timing'] ?? null) ? $display['timing'] : [];
        $settings = is_array($elementor['settings'] ?? null) ? $elementor['settings'] : [];
        $width = $settings['width'] ?? null;
        $load = ($triggers['page_load'] ?? '') === 'yes';
        if (array_diff(array_keys($triggers, 'yes', true), ['page_load']) !== []) {
            $reason = 'Lumos opens a popup from its link or when the page loads; its other triggers are left out.';
            $this->run->note($state, 'part', $item, $reason);
        }

        return ThemeParts::popup([
            'trigger' => $load ? 'load' : 'link',
            'delay' => $load ? (int) ($triggers['page_load_delay'] ?? 0) : 0,
            'times' => ($timing['times'] ?? '') === 'yes' ? (int) ($timing['times_times'] ?? 0) : 0,
            'width' => is_array($width) && ($width['unit'] ?? 'px') === 'px' ? ($width['size'] ?? null) : null,
            'place' => ['top' => 'top', 'bottom' => 'bottom'][$settings['vertical_position'] ?? ''] ?? 'middle',
            // Elementor's switches are on until turned off, which stores them empty.
            'full' => is_array($width) && in_array($width['unit'] ?? '', ['vw', '%'], true) && (float) ($width['size'] ?? 0) >= 100,
            'backdrop' => ($settings['overlay'] ?? 'yes') !== '',
            'close' => ($settings['close_button'] ?? 'yes') !== '',
        ]);
    }

    /**
     * Elementor's conditions with the ids of what came in here; ones Lumos cannot keep (by author, in a category, a
     * child of) are left out.
     *
     * @param State $state
     * @return list<string>
     */
    private function conditions(array $state, mixed $rules): array
    {
        $kept = [];
        foreach (is_array($rules) ? $rules : [] as $rule) {
            if (!is_string($rule) || preg_match('#^(include|exclude)/(.+)$#', $rule, $match) !== 1) {
                continue;
            }
            $target = $match[2];
            if (str_starts_with($target, 'archive')) {
                $target = 'archive';
            } elseif (preg_match('#^singular/(page|post)/(\d+)$#', $target, $one) === 1) {
                $id = $this->run->mapped($state['site'], $one[1], (int) $one[2]);
                $target = $id === null ? '' : 'singular/' . $one[1] . '/' . $id;
            }
            $rule = $match[1] . '/' . $target;
            try {
                $kept = [...$kept, ...ThemeParts::clean([$rule])];
            } catch (ValidationException) {
                // Not a condition Lumos keeps.
            }
        }

        return array_values(array_unique($kept));
    }

    /**
     * The id of the single template that becomes the post template, or 0: one shown on every post, else, as Lumos
     * has one post template, the one whose categories hold the most posts that came in.
     *
     * @param State                                                  $state
     * @param list<array{target: int, item: array<string, mixed>}> $templates
     */
    private function postTemplate(array &$state, array $templates): int
    {
        $best = null;
        $most = 0;
        foreach ($templates as $row) {
            $item = $row['item'];
            if (!in_array($item['elementor']['type'] ?? null, self::SINGLE, true)) {
                continue;
            }
            $rules = is_array($item['elementor']['conditions'] ?? null) ? $item['elementor']['conditions'] : [];
            if (self::forPosts($this->conditions($state, $rules))) {
                return (int) ($item['id'] ?? 0);
            }
            $covered = $this->postsIn($state, $rules);
            if ($covered > $most) {
                [$best, $most] = [$item, $covered];
            }
        }
        if ($best === null) {
            return 0;
        }
        $why = 'Lumos has one post template: this one was shown in some categories only, and now every post uses it.';
        $this->run->note($state, 'part', $best, $why);

        return (int) ($best['id'] ?? 0);
    }

    /**
     * How many of the posts that came in Elementor's category conditions cover: in_category is the category itself,
     * in_category_children any category below it.
     *
     * @param State        $state
     * @param array<mixed> $rules
     */
    private function postsIn(array $state, array $rules): int
    {
        $wanted = [];
        foreach ($rules as $rule) {
            if (is_string($rule) && preg_match('#^include/singular/in_category(_children)?/(\d+)$#', $rule, $match) === 1) {
                $wanted[(int) $match[2]] = $match[1] !== '';
            }
        }
        if ($wanted === []) {
            return 0;
        }
        $db = $this->app->db();
        $parents = [];
        $sql = "SELECT source_id, JSON_EXTRACT(data, '$.parent') AS parent FROM import_map WHERE site = ? AND kind = 'category'";
        foreach ($db->all($sql, [$this->run->key($state['site'])]) as $row) {
            $parents[(int) $row['source_id']] = (int) $row['parent'];
        }
        $matches = static function (int $category) use ($wanted, $parents): bool {
            if (($wanted[$category] ?? null) === false) {
                return true;
            }
            for ($id = $parents[$category] ?? 0, $hops = 0; $id > 0 && $hops < 20; $id = $parents[$id] ?? 0, $hops++) {
                if (($wanted[$id] ?? null) === true) {
                    return true;
                }
            }

            return false;
        };
        $covered = 0;
        $sql = "SELECT JSON_EXTRACT(data, '$.terms.category') AS categories FROM import_map WHERE site = ? AND kind = 'post'";
        foreach ($db->all($sql, [$this->run->key($state['site'])]) as $row) {
            $categories = json_decode((string) $row['categories'], true);
            $covered += is_array($categories) && array_filter(array_map('intval', $categories), $matches) !== [] ? 1 : 0;
        }

        return $covered;
    }

    /**
     * Whether a single template's conditions show it on posts.
     *
     * @param list<string> $conditions
     */
    private static function forPosts(array $conditions): bool
    {
        return array_intersect($conditions, ['include/general', 'include/singular', 'include/singular/post']) !== [];
    }
}
