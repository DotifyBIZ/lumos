<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Calculator\Calculators;
use Dotify\Lumos\Content\Comments;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Html;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Controllers\SiteController;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Translator;
use Dotify\Lumos\Utils\Slug;

/**
 * Imports a WordPress site through its exporter (ADR 0004), one short step at a
 * time, so that each request of the admin's browser ends well within a shared
 * host's time limit. The state of a running import is kept in the settings and
 * its token as a secret. What each old item became is kept in import_map, so a
 * second import updates instead of copying, and links are rewritten at the end,
 * once everything they may point at is in.
 *
 * Pages and posts built with Elementor come in as Lumos layouts (Elementor);
 * the rest as their text. Elementor's templates and kit come in first, kept in
 * import_map, so the kit's global colours and fonts can be resolved. The
 * entries of the site's own post types come in as content types' (Types),
 * their custom fields as fields of the kind their values show (date, link, number, else text); they are mapped as
 * kind entry. Yoast's or Rank Math's search settings come in with each entry, and the redirects of Redirection,
 * Rank Math and Yoast Premium as the site's own.
 *
 * A dry run takes the same steps and writes nothing: it reads the site, converts the layouts and checks what it would
 * store, asks for each new media file without downloading it, and names what it counts. What it would map it keeps
 * apart in import_map, and forgets at the end.
 *
 * @phpstan-import-type Type from Types
 * @phpstan-import-type Popup from ThemeParts
 * @phpstan-type State array{site: string, address: string, name: string, step: string, page: int, offset: int,
 *                           totals: array<string, int>, counts: array<string, array{created: int, updated: int, skipped: int}>,
 *                           problems: list<array{kind: string, id: int, title: string, reason: string}>,
 *                           front: array{shows: string, page: int}, logo?: int, kit?: int, kit_read?: bool, types?: list<string>,
 *                           identity?: array{name: string, favicon: int, timezone: string},
 *                           discussion?: array{open: bool, registered: bool},
 *                           widgets?: array<string, int>, custom?: list<string>, dry?: bool, locales?: list<string>, language?: string,
 *                           fonts?: list<string>,
 *                           items?: list<array{kind: string, id: int, title: string, what: string}>,
 *                           started_at: string, finished_at: string|null}
 */
final class Importer
{
    public const STATE = 'import.state';

    public const TOKEN = 'import.token';

    /** The slug of a page whose parent has not come in yet, until the parents step gives it its own. */
    private const TEMPORARY = 'lumos-import-';

    /** What a dry run maps, in import_map beside the import's own. */
    private const DRY = 'dry:';

    /**
     * The steps, in order: what entries point at comes in before them, and links are rewritten last. The templates
     * and the kit come first: when the kit does not arrive, the import stops before it writes any content.
     */
    public const STEPS = [
        'templates', 'category', 'tag', 'media', 'calculators', 'page', 'post', 'custom', 'parents', 'parts', 'menus', 'comments',
        'links', 'redirects', 'fonts', 'done',
    ];

    /**
     * Post types that hold a plugin's or WordPress's own things, not a site's content: left out of the import.
     * ponytail: a list of the ones seen; a site with another plugin's type gets it as a content type to delete.
     */
    private const NOT_CONTENT = '/^(attachment|revision|nav_menu_item|custom_css|customize_changeset|oembed_cache|user_request|'
        . 'wp_|acf-|elementor_|e-|ea_|jetpack|ppma|wpcf7|wpforms|jet-|elementskit|cost-calc)/';

    /** Said when the manifest names a kit that does not come in: its branding would be lost without a word. */
    private const NO_KIT = 'The Elementor kit of the site could not be read. Update Lumos Exporter on the site to 1.1.1 or later.';

    /** Said when the exporter has no comments route: it is older than the one that reads them. */
    private const NO_COMMENTS = 'The comments of the site were not read. Update Lumos Exporter on the site.';

    /** Media files downloaded in one step. */
    private const FILES_PER_STEP = 5;

    /** Seconds a media step takes new files for; the rest wait for the next step, so a slow site never runs one into the limit. */
    private const STEP_SECONDS = 20;

    /** Elementor's single templates; one shown on posts becomes the post template. */
    private const SINGLE = ['single', 'single-post'];

    /** Problems kept for the report; the count of the rest is still kept. */
    private const MAX_PROBLEMS = 300;

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** The converter of this step, made when the first Elementor page needs it. */
    private ?Elementor $elementor = null;

    /** @var array<string, int>|null the library's images by their address on the old site, once asked for */
    private ?array $addresses = null;

    /** Whether this is a dry run, as the state says. */
    private bool $dry = false;

    public function __construct(
        private readonly App $app,
        private readonly Client $client,
        private readonly ?int $userId,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @return State|null the import that is running or finished, if there is one */
    public static function state(App $app): ?array
    {
        $state = $app->settings()->get(self::STATE);

        /** @var State|null */
        return is_array($state) ? $state : null;
    }

    /** Forgets the import's state and token; what it brought in stays, and so does import_map. */
    public static function clear(App $app): void
    {
        $state = self::state($app);
        if ($state !== null) {
            $app->db()->run('DELETE FROM import_map WHERE site = ?', [self::dryKey($state['site'])]);
        }
        $app->settings()->set(self::STATE, null);
        $app->settings()->setSecret(self::TOKEN, '');
    }

    /**
     * Reads the site's manifest and starts the import, or a dry run of it.
     *
     * @return State
     * @throws ValidationException
     */
    public function start(string $address, bool $dry = false): array
    {
        $manifest = $this->client->get('manifest');
        $site = is_array($manifest['site'] ?? null) ? $manifest['site'] : [];
        $counts = is_array($manifest['counts'] ?? null) ? $manifest['counts'] : [];
        $front = is_array($site['front'] ?? null) ? $site['front'] : [];
        $state = [
            'site' => $this->client->site(),
            'address' => $address,
            'name' => mb_substr(is_string($site['name'] ?? null) ? $site['name'] : $address, 0, 200),
            'step' => self::STEPS[0],
            'page' => 1,
            'offset' => 0,
            'totals' => [
                'media' => (int) ($manifest['media'] ?? 0),
                'page' => (int) ($counts['page'] ?? 0),
                'post' => (int) ($counts['post'] ?? 0),
            ],
            'counts' => [],
            'problems' => [],
            'front' => ['shows' => (string) ($front['shows'] ?? ''), 'page' => (int) ($front['page'] ?? 0)],
            'logo' => (int) ($site['logo'] ?? 0),
            'kit' => (int) ($manifest['kit'] ?? 0),
            'identity' => [
                'name' => is_string($site['name'] ?? null) ? trim($site['name']) : '',
                'favicon' => (int) ($site['favicon'] ?? 0),
                'timezone' => is_string($site['timezone'] ?? null) ? trim($site['timezone']) : '',
            ],
            'types' => array_map(strval(...), array_keys($counts)),
            // Whether new posts took comments and only from registered users: an older exporter does not say.
            ...(is_array($site['comments'] ?? null) ? ['discussion' => [
                'open' => ($site['comments']['open'] ?? false) === true,
                'registered' => ($site['comments']['registered'] ?? false) === true,
            ]] : []),
            'custom' => array_values(array_filter(
                array_map(strval(...), array_keys($counts)),
                static fn (string $type): bool => !in_array($type, ['post', 'page'], true) && preg_match(self::NOT_CONTENT, $type) !== 1
                    && (int) $counts[$type] > 0,
            )),
            'widgets' => [],
            'dry' => $dry,
            'language' => strtolower(substr(is_string($site['language'] ?? null) ? $site['language'] : '', 0, 2)),
            'started_at' => Database::now(),
            'finished_at' => null,
        ];
        if ($state['kit'] > 0 && !in_array('elementor_library', $state['types'], true)) {
            throw new ValidationException(['kit' => self::NO_KIT]);
        }
        $this->app->settings()->set(self::STATE, $state);

        return $state;
    }

    /**
     * Runs one step of the import and keeps where it got to.
     *
     * @return State
     * @throws ValidationException when the site cannot be read; the step runs again next time
     */
    public function step(): array
    {
        $state = self::state($this->app) ?? throw new \LogicException('No import is running.');
        $this->dry = $state['dry'] ?? false;
        $more = match ($state['step']) {
            'category', 'tag' => $this->terms($state),
            'media' => $this->media($state),
            'calculators' => $this->calculators($state),
            'templates' => $this->templates($state),
            'page', 'post' => $this->entries($state),
            'custom' => $this->custom($state),
            'parents' => $this->parents($state),
            'parts' => $this->parts($state),
            'menus' => $this->menus($state),
            'comments' => $this->comments($state),
            'links' => $this->links($state),
            'redirects' => $this->redirects($state),
            'fonts' => $this->fonts($state),
            default => false,
        };
        if (!$more && $state['step'] !== 'done') {
            $state['step'] = self::STEPS[(int) array_search($state['step'], self::STEPS, true) + 1] ?? 'done';
            $state['page'] = 1;
            $state['offset'] = 0;
            if ($state['step'] === 'done') {
                $state['finished_at'] = Database::now();
                $this->app->settings()->setSecret(self::TOKEN, '');
                $this->app->db()->run('DELETE FROM import_map WHERE site = ?', [self::dryKey($state['site'])]);
            }
        }
        $this->app->settings()->set(self::STATE, $state);

        return $state;
    }

    // ---- The steps: each returns whether there is more of it ----------------------------------------

    /** @param State $state */
    private function terms(array &$state): bool
    {
        $taxonomy = $state['step'];
        $list = $this->client->get('terms', ['taxonomy' => $taxonomy === 'tag' ? 'post_tag' : 'category', 'page' => $state['page']]);
        foreach (self::items($list) as $item) {
            $locale = $this->locale($state, $item['language'] ?? null);
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($item['name'] ?? '')));
            $slug = Slug::make(rawurldecode((string) ($item['slug'] ?? '')), 100) ?: Slug::make($name, 100);
            if ($name === '' || $slug === '') {
                $this->problem($state, $taxonomy, $item, 'It has no name.');
                continue;
            }
            $name = mb_substr($name, 0, 100);
            $db = $this->app->db();
            $mapped = $this->mapped($state['site'], $taxonomy, (int) ($item['id'] ?? 0));
            if ($mapped !== null && $db->value('SELECT id FROM terms WHERE id = ?', [$mapped]) !== null) {
                if (!$this->dry) {
                    $db->run('UPDATE IGNORE terms SET name = ?, slug = ? WHERE id = ?', [$name, $slug, $mapped]);
                }
                $this->count($state, $taxonomy, 'updated', $item);
            } else {
                if (!$this->dry) {
                    $sql = 'INSERT IGNORE INTO terms (taxonomy, locale, slug, name) VALUES (?, ?, ?, ?)';
                    $db->run($sql, [$taxonomy, $locale, $slug, $name]);
                }
                $address = [$taxonomy, $locale, $slug];
                $mapped = (int) $db->value('SELECT id FROM terms WHERE taxonomy = ? AND locale = ? AND slug = ?', $address);
                $this->count($state, $taxonomy, 'created', $item);
            }
            $this->map($state['site'], $taxonomy, $item, $mapped);
        }

        $more = $this->next($state, $list);
        if (!$more && $taxonomy === 'category' && !$this->dry) {
            // Every category is in now, so a parent that came later in the list is found.
            foreach ($this->maps($state['site'], 'category') as $row) {
                $parent = $this->mapped($state['site'], 'category', (int) ($row['item']['parent'] ?? 0));
                $this->app->db()->run('UPDATE terms SET parent_id = ? WHERE id = ?', [$parent, $row['target']]);
            }
        }

        return $more;
    }

    /** @param State $state */
    private function media(array &$state): bool
    {
        $began = $this->now();
        $taken = 0;
        $list = $this->client->get('media', ['page' => $state['page']]);
        $items = self::items($list);
        $media = $this->app->media();
        foreach (array_slice($items, $state['offset'], self::FILES_PER_STEP) as $item) {
            if ($taken++ > 0 && $this->now() - $began >= self::STEP_SECONDS) {
                break; // the offset says where the next step goes on
            }
            $state['offset']++;
            $id = (int) ($item['id'] ?? 0);
            $alt = (string) ($item['alt'] ?? '');
            $mapped = $this->mapped($state['site'], 'media', $id);
            if ($mapped !== null && $media->find($mapped) !== null) {
                if (!$this->dry) {
                    $media->updateAlt($mapped, $alt);
                }
                $this->map($state['site'], 'media', $item, $mapped);
                $this->count($state, 'media', 'updated', $item);
                continue;
            }
            $address = (string) ($item['address'] ?? '');
            $name = basename((string) (parse_url($address, PHP_URL_PATH) ?? '')) ?: 'file';
            $path = (string) tempnam(sys_get_temp_dir(), 'lumos-import-');
            try {
                if ($this->dry) {
                    // What the library refuses by its name, then whether the site gives the file, without downloading it.
                    if (!isset(Media::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                        $refused = 'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF, SVG or PDF.';
                        throw new ValidationException(['file' => $refused]);
                    }
                    $this->client->check($address);
                    $stored = ['id' => 0];
                } else {
                    $this->client->download($address, $path, $media->maxFileBytes());
                    $stored = $media->storeFile($path, rawurldecode($name), $this->userId);
                    $media->updateAlt($stored['id'], $alt);
                }
                $this->map($state['site'], 'media', $item, $stored['id']);
                $this->count($state, 'media', 'created', $item);
            } catch (ValidationException $exception) {
                $this->problem($state, 'media', $item + ['title' => $name], $exception->first());
            } finally {
                @unlink($path);
            }
        }
        if ($state['offset'] < count($items)) {
            return true;
        }
        $state['offset'] = 0;

        return $this->next($state, $list);
    }

    /**
     * Elementor's templates and kit, kept as the site sent them: the kit's colours and fonts for the pages that
     * follow, the templates for the Theme Builder to place. The kit's Theme Style becomes the site's (SiteStyle).
     *
     * @param State $state
     */
    private function templates(array &$state): bool
    {
        if (!in_array('elementor_library', $state['types'] ?? [], true)) {
            return false;
        }
        $list = $this->client->get('entries', ['type' => 'elementor_library', 'page' => $state['page']]);
        foreach (self::items($list) as $item) {
            $this->map($state['site'], 'template', $item, 0);
            $settings = $item['elementor']['settings'] ?? null;
            if ((int) ($item['id'] ?? 0) === ($state['kit'] ?? 0) && is_array($settings) && $settings !== []) {
                $state['kit_read'] = true;
                // The kit's colours become the brand's, which the converted layouts point at; the site's own stay.
                $palette = $this->app->palette();
                $colors = array_column($palette->all(), null, 'key');
                foreach (Elementor::palette($settings) as $color) {
                    $colors[$color['key']] = $color;
                }
                try {
                    $style = Elementor::theme($settings);
                    if (!$this->dry) {
                        $palette->save(array_values($colors));
                        $this->app->settings()->set(SiteStyle::SETTING, $style);
                    }
                    $this->count($state, 'setting', 'updated', $item);
                } catch (ValidationException $exception) {
                    $this->note($state, 'template', $item, $exception->first());
                }
            }
        }

        if ($this->next($state, $list)) {
            return true;
        }
        // Nothing but templates is written by now: the steps after this one bring in the content.
        if (($state['kit'] ?? 0) > 0 && !($state['kit_read'] ?? false)) {
            throw new ValidationException(['kit' => self::NO_KIT]);
        }

        return false;
    }

    /**
     * The entries of the site's own post types, one type after another: offset counts the types done.
     *
     * @param State $state
     */
    private function custom(array &$state): bool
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
     * Stylemix's cost calculators as calculators of the Calculator module, before the pages that place them; its
     * templates stay behind. Without the module they are left out, and the report says how to bring them.
     *
     * @param State $state
     */
    private function calculators(array &$state): bool
    {
        if (!in_array('cost-calc', $state['types'] ?? [], true)) {
            return false;
        }
        if (!in_array('calculator', $this->app->modules()->enabled(), true)) {
            $reason = 'Cost calculators need the Calculator module. Turn it on under Modules and import again.';
            $this->problem($state, 'calculator', ['title' => 'Cost Calculator'], $reason);

            return false;
        }
        $list = $this->client->get('entries', ['type' => 'cost-calc', 'page' => $state['page']]);
        $calculators = new Calculators($this->app->db());
        foreach (self::items($list) as $item) {
            if (($item['status'] ?? '') !== 'publish') {
                $this->count($state, 'calculator', 'skipped');
                continue;
            }
            [$definition, $left] = Calculators::fromStylemix(is_array($item['fields'] ?? null) ? $item['fields'] : []);
            $name = trim((string) ($item['title'] ?? '')) ?: 'Calculator';
            $id = $this->mapped($state['site'], 'calculator', (int) ($item['id'] ?? 0));
            $id = $id !== null && $calculators->find($id) !== null ? $id : null;
            $this->count($state, 'calculator', $id === null ? 'created' : 'updated', $item);
            if (!$this->dry) {
                $id ??= $calculators->create($name);
                $calculators->save($id, $name, $definition);
            }
            $this->map($state['site'], 'calculator', $item, $id ?? 0);
            $this->note($state, 'calculator', $item, 'Set its currency: the plugin kept it in its own settings.');
            foreach ($left as $field) {
                $named = ['id' => $item['id'] ?? 0, 'title' => $name . ' – ' . $field];
                $this->note($state, 'calculator', $named, 'This field could not come in.');
            }
        }

        return $this->next($state, $list);
    }

    /**
     * Pages or posts, as the step says, or the entries of one of the site's own post types.
     *
     * @param State $state
     */
    private function entries(array &$state, ?string $wordpress = null): bool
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
        foreach (self::items($list) as $item) {
            if ($wordpress !== null) {
                $kind ??= $this->type($state, $wordpress, $item);
                if ($kind === null) {
                    $this->problem($state, 'entry', $item, 'Its post type could not become a content type.');
                    continue;
                }
            }
            $id = (int) ($item['id'] ?? 0);
            $locale = $this->locale($state, is_array($item['language'] ?? null) ? ($item['language']['code'] ?? null) : null);
            $title = trim((string) ($item['title'] ?? ''));
            $slug = rawurldecode((string) ($item['slug'] ?? ''));
            $status = in_array($item['status'] ?? '', ['publish', 'future'], true) ? Entries::PUBLISHED : Entries::DRAFT;
            $input = [
                'title' => mb_substr($title === '' ? ($slug === '' ? '#' . $id : $slug) : $title, 0, 300),
                'slug' => $slug,
                'status' => $status,
                'body' => $this->layout($state, $item),
                'image_id' => $this->mapped($state['site'], 'media', (int) ($item['image'] ?? 0)),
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
            if ($type !== 'page') {
                $input['excerpt'] = mb_substr(trim(strip_tags((string) ($item['excerpt'] ?? ''))), 0, 1000);
                $input['published_at'] = is_string($item['date'] ?? null) ? $item['date'] : null;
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
                $mapped = $this->mapped($state['site'], $type, $id);
                $current = $mapped === null ? null : $entries->find($mapped);
                // Below its parent from the start, so that /about/team and /services/team do not meet at the root. A
                // parent that has not come in yet: a temporary address, until the parents step.
                $parent = $type === 'page' ? (int) ($item['parent'] ?? 0) : 0;
                if ($parent !== 0) {
                    // One a dry run would make is 0: not in yet.
                    $parentId = $this->mapped($state['site'], 'page', $parent) ?: null;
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
                        if ($this->dry) {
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
                    $this->note(
                        $state,
                        $type,
                        ['id' => $id, 'title' => $input['title'] . ' → ' . ($entry->path ?? '/' . $input['slug'])],
                        'Something else had its address, so it came in at the address shown.',
                    );
                }
                $this->count($state, $type, $current === null ? 'created' : 'updated', $item);
            } catch (ValidationException $exception) {
                $this->problem($state, $type, $item, $exception->first());
                continue;
            }
            if ($type === 'post' && $entry !== null) {
                $terms = is_array($item['terms'] ?? null) ? $item['terms'] : [];
                foreach (['category' => 'category', 'tag' => 'post_tag'] as $taxonomy => $source) {
                    $ids = [];
                    foreach (is_array($terms[$source] ?? null) ? $terms[$source] : [] as $termId) {
                        $ids[] = $this->mapped($state['site'], $taxonomy, (int) $termId);
                    }
                    $ids = array_values(array_unique(array_filter($ids, is_int(...))));
                    $this->app->terms()->file($entry->id, $entry->locale, $taxonomy, ['ids' => $ids, 'names' => []]);
                }
            }
            $this->map($state['site'], $type, $item, ($entry ?? $current)->id ?? 0);
        }

        return $this->next($state, $list);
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
            $type = $this->dry
                ? ['key' => $key, 'fields' => []] + $input
                : Types::save($settings, $key, $input, false, $this->app->contentLocales());
        } catch (ValidationException $exception) {
            $this->note($state, 'entry', $item, $exception->first());

            return null;
        }
        // A dry run makes no type, so it meets the type again on each page: counted on the first.
        if (!$this->dry || $state['page'] === 1) {
            $this->count($state, 'type', 'created', ['title' => $name]);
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
        if ($added + $widened !== [] && !$this->dry) {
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
     * An entry's body: its Elementor layout converted, or else its text. Widgets that could not be converted are counted.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     * @return array{v: int, sections: list<array<string, mixed>>}
     */
    private function layout(array &$state, array $item): array
    {
        $elementor = is_array($item['elementor'] ?? null) ? $item['elementor'] : [];
        $data = $elementor['data'] ?? null;
        if (($elementor['mode'] ?? null) === 'builder' && is_array($data) && $data !== []) {
            $this->elementor ??= $this->converter($state);
            try {
                $body = Layout::clean($this->elementor->layout($data), null, true, true, $this->image(...));
                foreach ($this->elementor->missing as $widget => $count) {
                    $state['widgets'][$widget] = ($state['widgets'][$widget] ?? 0) + $count;
                }

                return $body;
            } catch (ValidationException) {
                $type = (string) ($item['type'] ?? 'page');
                $this->note($state, $type, $item, 'Its Elementor layout could not be read; its text came in instead.');
            }
        }

        return $this->body(self::html($this->textImages($state, $item, (string) ($item['content'] ?? ''))));
    }

    /**
     * The images in an entry's text as images of the library: by WordPress's wp-image-<id> class, or else by address,
     * a resized copy's (-1024x451) as its original's. One that is not in the library is left out, and the report says so.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function textImages(array &$state, array $item, string $html): string
    {
        $left = 0;
        $html = (string) preg_replace_callback('/<img\b[^>]*>/i', function (array $found) use ($state, &$left): string {
            $tag = (string) preg_replace('/\sdata-media\s*=\s*("[^"]*"|\'[^\']*\'|\S+)/i', '', $found[0]);
            $id = preg_match('/\bwp-image-(\d+)\b/', $tag, $class) === 1 ? $this->mapped($state['site'], 'media', (int) $class[1]) : null;
            if ($id === null && preg_match('/\ssrc\s*=\s*["\']?([^"\'\s>]+)/i', $tag, $src) === 1) {
                $id = $this->mediaAt($state, html_entity_decode($src[1]));
            }
            if ($id === null) {
                $left++;

                return '';
            }

            return '<img data-media="' . $id . '"' . substr($tag, 4);
        }, $html);
        if ($left > 0) {
            $reason = 'An image in its text is not in the library, so it is left out.';
            $this->note($state, (string) ($item['type'] ?? 'page'), $item, $reason);
        }

        return $html;
    }

    /**
     * The library's image that came from an address on the old site, or from a resized copy of it.
     *
     * @param State $state
     */
    private function mediaAt(array $state, string $address): ?int
    {
        $plain = static fn (string $url): string => (string) preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', strtok($url, '?#') ?: '');
        if ($this->addresses === null) {
            $this->addresses = [];
            foreach ($this->maps($state['site'], 'media') as $row) {
                $this->addresses[$plain((string) ($row['item']['address'] ?? ''))] = $row['target'];
            }
        }

        return $this->addresses[$plain($address)] ?? null;
    }

    /**
     * The converter, with the images that came in and the kit's colours and fonts.
     *
     * @param State $state
     */
    private function converter(array $state): Elementor
    {
        $kit = ['colors' => [], 'fonts' => []];
        $theme = [];
        foreach ($this->maps($state['site'], 'template') as $row) {
            $settings = $row['item']['elementor']['settings'] ?? null;
            if ((int) ($row['item']['id'] ?? 0) === ($state['kit'] ?? 0) && is_array($settings)) {
                $kit = Elementor::kit($settings);
                $theme = $settings;
            }
        }
        $library = function (?int $id): ?array {
            $item = $id === null ? null : $this->app->media()->find($id);
            $image = $id === null ? null : $this->app->media()->image($id);

            return $id === null || $item === null || $image === null ? null : ['id' => $id, 'alt' => (string) $item['alt']] + $image;
        };
        $media = fn (int $sourceId): ?array => $library($this->mapped($state['site'], 'media', $sourceId));
        // YouTube's picture of a video, copied into the library once, so the page shows it without asking YouTube.
        $poster = function (string $video) use ($state, $library): ?array {
            // ponytail: the map's source ids are numbers, so a video's is the CRC32 of its id; two sharing one share a poster.
            $source = crc32($video);
            $id = $this->mapped($state['site'], 'youtube', $source);
            if ($id !== null && $this->app->media()->find($id) !== null) {
                return $library($id);
            }
            if ($this->dry) {
                return null;
            }
            $path = (string) tempnam(sys_get_temp_dir(), 'lumos-import-');
            try {
                $this->client->download('https://i.ytimg.com/vi/' . $video . '/hqdefault.jpg', $path, $this->app->media()->maxFileBytes());
                $stored = $this->app->media()->storeFile($path, $video . '.jpg', $this->userId);
                $this->map($state['site'], 'youtube', ['id' => $source, 'video' => $video], $stored['id']);

                return $library($stored['id']);
            } catch (ValidationException) {
                return null;
            } finally {
                @unlink($path);
            }
        };

        $category = fn (int $sourceId): ?int => $this->mapped($state['site'], 'category', $sourceId);

        return new Elementor($media, $kit['colors'], $kit['fonts'], $state['address'], $poster, $category, $theme);
    }

    /**
     * Places each imported page below the one it was below, now that all are in, and links the translations.
     *
     * @param State $state
     */
    private function parents(array &$state): bool
    {
        if ($this->dry) {
            return false;
        }
        $entries = $this->app->entries();
        foreach ($this->maps($state['site'], 'page') as $row) {
            $parent = (int) ($row['item']['parent'] ?? 0);
            $entry = $entries->find($row['target']);
            $parentId = $parent === 0 ? null : $this->mapped($state['site'], 'page', $parent);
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
                $this->problem($state, 'page', $row['item'], $exception->first());
            }
        }
        // Polylang's or WPML's translations, once every entry has come in: each pair is met from both sides, and
        // linked once.
        foreach (['page', 'post', 'entry'] as $kind) {
            foreach ($this->maps($state['site'], $kind) as $row) {
                $translations = $row['item']['language']['translations'] ?? null;
                foreach (is_array($translations) ? $translations : [] as $sourceId) {
                    $entry = $entries->find($row['target']);
                    $targetId = is_numeric($sourceId) ? $this->mapped($state['site'], $kind, (int) $sourceId) : null;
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
                        $this->problem($state, $kind, $row['item'], $exception->first());
                    }
                }
            }
        }

        return false;
    }

    /**
     * Elementor's Theme Builder: each header and footer becomes a theme part, converted, published if it was, and shown
     * where its conditions say, their pages and posts the ones that came in. A single template for posts becomes the
     * post template, and a published 404 template the page-not-found template, whole width without its title. Kept in
     * import_map as part, single and missing.
     *
     * @param State $state
     */
    private function parts(array &$state): bool
    {
        $locale = $this->app->contentLocales()[0];
        $entries = $this->app->entries();
        $templates = $this->maps($state['site'], 'template');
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
                'body' => $this->layout($state, $item),
            ] + ($missing ? ['frame' => 'full', 'show_title' => false] : []);
            $map = $single ? 'single' : ($missing ? 'missing' : 'part');
            // A part still holding widgets Lumos lacks waits as a draft, so the theme's own keeps showing until it is whole.
            if (str_contains(json_encode($input['body'], self::JSON), '"type":"missing"')) {
                $input['status'] = Entries::DRAFT;
                $this->note($state, 'part', $item, 'Some of its widgets are not converted yet, so it waits as a draft.');
            }
            $id = (int) ($item['id'] ?? 0);
            try {
                $mapped = $this->mapped($state['site'], $map, $id);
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
                if ($this->dry) {
                    $entries->check('template', $locale, $input, $current);
                }
                $entry = match (true) {
                    $this->dry => null,
                    $current === null => $entries->create('template', $locale, $input, $this->userId),
                    default => $entries->update($current, $input, null, $this->userId),
                };
                $this->count($state, 'part', $current === null ? 'created' : 'updated', $item);
            } catch (ValidationException $exception) {
                $this->problem($state, 'part', $item, $exception->first());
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
            $this->map($state['site'], $map, $item, ($entry ?? $current)->id ?? 0);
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
            $this->note($state, 'part', $item, $reason);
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
                $id = $this->mapped($state['site'], $one[1], (int) $one[2]);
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
        $this->note($state, 'part', $best, $why);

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
        foreach ($db->all($sql, [$this->key($state['site'])]) as $row) {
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
        foreach ($db->all($sql, [$this->key($state['site'])]) as $row) {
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

    /**
     * The site's menus, in the theme's places of the same name; a site whose theme names other places gives its
     * first menu to the first place here. Every menu is kept in import_map for the converter as well.
     *
     * @param State $state
     */
    private function menus(array &$state): bool
    {
        $data = $this->client->get('menus');
        $menus = [];
        foreach (is_array($data['menus'] ?? null) ? $data['menus'] : [] as $menu) {
            if (is_array($menu)) {
                $menus[(int) ($menu['id'] ?? 0)] = $menu;
                $this->map($state['site'], 'menu', $menu, 0);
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
                $chosen[$this->dry ? $key : $menusHere->add($name, $theme, $key)] = $menu;
            } catch (ValidationException $exception) {
                $this->problem($state, 'menu', $menu + ['title' => $name], $exception->first());
            }
        }
        foreach ($chosen as $place => $menu) {
            try {
                $items = $this->menuItems($state, $menu);
                if (!$this->dry) {
                    $menusHere->save($place, $locale, $items, $menusHere->version($place, $locale));
                }
                $this->count($state, 'menu', 'created', $menu);
            } catch (ValidationException $exception) {
                $this->problem($state, 'menu', $menu + ['title' => (string) ($menu['name'] ?? '')], $exception->first());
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
                $entryId = $this->mapped($state['site'], in_array($object, ['page', 'post'], true) ? $object : 'entry', $objectId);
                $entry = $entryId === null ? null : $entries->find($entryId);
                $label = trim((string) ($item['title'] ?? ''));
                $list[] = [
                    'id' => 'w' . (int) ($item['id'] ?? 0),
                    // A page's own title is left out, so the menu follows the page when it is renamed.
                    'label' => mb_substr($entry !== null && $label === $entry->title ? '' : $label, 0, 100),
                    'entry' => $entry?->id,
                    'url' => $entry === null ? $this->localUrl($state, (string) ($item['url'] ?? '')) : null,
                    'depth' => min($depth, Menus::MAX_DEPTH),
                ];
                $walk((int) ($item['id'] ?? 0), $depth + 1);
            }
        };
        $walk(0, 0);

        return array_slice($list, 0, Menus::MAX_ITEMS);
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
            'image' => ctype_digit($image) ? $this->mapped($state['site'], 'media', (int) $image) ?? 0 : 0,
            'noindex' => $yoast('meta-robots-noindex') === '1' || (is_array($robots) && in_array('noindex', $robots, true)),
        ]);
    }

    /**
     * The redirects of Redirection, Rank Math and Yoast Premium as the site's own, all permanent. Patterns, and those
     * that answer with an error rather than lead on, stay behind; the report names them. One there already is kept.
     * First, each published entry's old address leads to where it is now, as /news/post/ does to /post.
     *
     * @param State $state
     */
    private function redirects(array &$state): bool
    {
        $list = $this->client->get('redirects', ['page' => $state['page']]);
        $redirects = $this->app->redirects();
        $locales = $this->app->contentLocales();
        $base = rtrim((string) parse_url($state['address'], PHP_URL_PATH), '/');
        // An address on the old site as a path here; one written below its home as well.
        $here = function (string $address) use ($state, $base): string {
            if (str_starts_with($address, $state['address']) || preg_match('~^[a-z][a-z0-9+.-]*:~i', $address) === 1) {
                return $this->localUrl($state, $address);
            }
            $path = '/' . ltrim($address, '/');

            return $base !== '' && str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : $path;
        };
        // On every page, so a redirect on a later one leads straight to where an entry is now too.
        $moved = [];
        foreach ($this->maps($state['site'], null, ['page', 'post', 'entry']) as $row) {
            $entry = $this->app->entries()->find($row['target']);
            $old = $here((string) ($row['item']['address'] ?? ''));
            if ($entry !== null && $entry->status === 'published' && str_starts_with($old, '/') && !str_contains($old, '?')) {
                $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
                $moved[rtrim($old, '/')] = ['from' => $old, 'to' => $home . $entry->path];
            }
        }
        // The entries' and the archives' own old addresses come in once, with the first page.
        $own = $state['page'] === 1 ? [...array_values($moved), ...$this->archiveRedirects($state)] : [];
        foreach ([...$own, ...self::items($list)] as $item) {
            $from = rawurldecode($here((string) ($item['from'] ?? '')));
            $to = trim((string) ($item['to'] ?? ''));
            $to = $to === '' ? '' : $here($to);
            // Straight to the page: Lumos's own addresses end without a slash.
            $to = str_starts_with($to, '/') && !str_contains($to, '?') ? (rtrim($to, '/') ?: '/') : $to;
            // An entry's old address, as one of its redirects leads to it: where it is now, in one step.
            $to = $moved[$to]['to'] ?? $to;
            $named = ['title' => $from . ' → ' . $to];
            if (rtrim($from, '/') === rtrim($to, '/') || rtrim($from, '/') === '') {
                continue;
            }
            if (($item['match'] ?? 'exact') !== 'exact' || $to === '') {
                $this->problem($state, 'redirect', $named, 'Only a redirect from one address to another comes in.');
                continue;
            }
            [$locale, $path] = Redirects::split($locales, $from);
            if ($redirects->find($locale, $path) !== null) {
                $this->count($state, 'redirect', 'skipped', $named);
                continue;
            }
            try {
                if (!$this->dry) {
                    $redirects->add($locales, $from, $to);
                }
                $this->count($state, 'redirect', 'created', $named);
            } catch (ValidationException $exception) {
                $this->problem($state, 'redirect', $named, $exception->first());
            }
        }

        return $this->next($state, $list);
    }

    /**
     * Each category's and tag's old archive address, and its /page/N/ forms, to the archive here. The address is the
     * term's link when the exporter sends it, else WordPress's own base with the parents above (/category/a/b).
     * ponytail: WordPress's ten posts a page is assumed; a site that shows more has the pages beyond it unredirected.
     *
     * @param State $state
     * @return list<array{from: string, to: string}>
     */
    private function archiveRedirects(array $state): array
    {
        $db = $this->app->db();
        $home = $this->app->contentLocales()[0];
        $made = [];
        foreach (['category', 'tag'] as $kind) {
            $rows = $this->maps($state['site'], $kind);
            $byId = [];
            foreach ($rows as $row) {
                $byId[(int) ($row['item']['id'] ?? 0)] = $row['item'];
            }
            foreach ($rows as $row) {
                $term = $db->one('SELECT locale, slug FROM terms WHERE id = ?', [$row['target']]);
                if ($term === null) {
                    continue;
                }
                $old = (string) ($row['item']['link'] ?? '');
                if ($old === '') {
                    $slugs = [];
                    for ($up = $row['item'], $n = 0; $up !== [] && $n < 10; $up = $byId[(int) ($up['parent'] ?? 0)] ?? [], $n++) {
                        array_unshift($slugs, rawurldecode((string) ($up['slug'] ?? '')));
                    }
                    $old = '/' . $kind . '/' . implode('/', $slugs);
                }
                $to = ($term['locale'] === $home ? '' : '/' . $term['locale']) . '/' . $kind . '/' . $term['slug'];
                $posts = (int) $db->value(
                    "SELECT COUNT(*) FROM content_terms ct JOIN content c ON c.id = ct.content_id
                     WHERE ct.term_id = ? AND c.type = 'post' AND c.status = 'published'",
                    [$row['target']],
                );
                $made[] = ['from' => $old, 'to' => $to];
                $pages = max(1, (int) ceil($posts / SiteController::PER_PAGE));
                for ($n = 2; $n <= (int) ceil($posts / 10); $n++) {
                    $at = min($n, $pages);
                    $made[] = ['from' => rtrim($old, '/') . '/page/' . $n, 'to' => $to . ($at > 1 ? '?page=' . $at : '')];
                }
            }
        }

        return $made;
    }

    /** Seconds by the importer's clock: a test gives its own. */
    private function now(): float
    {
        return ($this->clock ?? static fn (): float => microtime(true))();
    }

    /**
     * The approved comments of posts that came in, in the order they were written. Lumos shows its comments in one
     * list, so a reply comes in after the comment it answers, not under it. Their status here is approved, whatever
     * the site sent. An exporter without the route is noted, and the import goes on without comments.
     *
     * @param State $state
     */
    private function comments(array &$state): bool
    {
        try {
            $list = $this->client->get('comments', ['page' => $state['page']]);
        } catch (ValidationException $exception) {
            if (!isset($exception->errors['route'])) {
                throw $exception;
            }
            $this->note($state, 'comment', [], self::NO_COMMENTS);

            return false;
        }
        $comments = $this->app->comments();
        foreach (self::items($list) as $item) {
            $post = $this->mapped($state['site'], 'post', (int) ($item['post'] ?? 0));
            if ($post === null) {
                $this->count($state, 'comment', 'skipped');
                continue;
            }
            $name = (string) ($item['author'] ?? '');
            $named = $item + ['title' => $name];
            $current = $this->mapped($state['site'], 'comment', (int) ($item['id'] ?? 0));
            $current = $current !== null && $this->app->db()->value('SELECT id FROM comments WHERE id = ?', [$current]) !== null
                ? $current
                : null;
            try {
                $text = (string) ($item['content'] ?? '');
                if ($this->dry) {
                    Comments::clean($name, $text);
                    $id = 0;
                } else {
                    $id = $comments->import($current, $post, $name, $text, (string) ($item['date'] ?? ''));
                }
                $this->map($state['site'], 'comment', $item, $id);
                $this->count($state, 'comment', $current === null ? 'created' : 'updated', $named);
            } catch (ValidationException $exception) {
                $this->problem($state, 'comment', $named, $exception->first());
            }
        }

        return $this->next($state, $list);
    }

    /**
     * Rewrites links in imported entries: addresses on the old site that became entries or media here point
     * here, a page at a time. The last of them also sets the front page and the logo.
     *
     * @param State $state
     */
    private function links(array &$state): bool
    {
        if ($this->dry) {
            $this->identity($state);

            return false;
        }
        $began = $this->now();
        $rows = $this->maps($state['site'], null, ['page', 'post', 'entry', 'part', 'single', 'missing'], $state['offset'], 50);
        $replace = $this->linkMap($state);
        $entries = $this->app->entries();
        foreach ($rows as $taken => $row) {
            if ($taken > 0 && $this->now() - $began >= self::STEP_SECONDS) {
                return true; // the offset says where the next step goes on
            }
            $state['offset']++;
            $entry = $entries->find($row['target']);
            if ($entry === null) {
                continue;
            }
            $body = json_encode($entry->body, self::JSON);
            $rewritten = self::relink($body, $replace);
            if ($rewritten !== $body) {
                try {
                    $body = Layout::clean(json_decode($rewritten, true), $entry->body, true, true, $this->image(...));
                    $entries->update($entry, ['body' => $body], null, $this->userId);
                } catch (ValidationException $exception) {
                    $this->problem($state, $entry->type, $row['item'], $exception->first());
                }
            }
        }
        if (count($rows) === 50) {
            return true;
        }
        if ($state['front']['shows'] === 'page' && $state['front']['page'] > 0) {
            $front = $this->mapped($state['site'], 'page', $state['front']['page']);
            if ($front !== null) {
                $this->app->settings()->set('site.front_page', $front);
            }
        }
        $logo = $this->mapped($state['site'], 'media', $state['logo'] ?? 0);
        if ($logo !== null && $this->app->media()->image($logo) !== null) {
            $this->app->settings()->set('site.logo', $logo);
        }
        $this->identity($state);

        return false;
    }

    /**
     * The site's name, icon and time zone, which WordPress keeps and Elementor's site identity writes. Lumos keeps no
     * tagline, so that stays behind. Comments are turned on when the old site took them. A dry run counts them and
     * writes nothing.
     *
     * @param State $state
     */
    private function identity(array &$state): void
    {
        $identity = $state['identity'] ?? ['name' => '', 'favicon' => 0, 'timezone' => ''];
        $settings = $this->app->settings();
        $name = mb_substr($identity['name'], 0, 190);
        if ($name !== '') {
            if (!$this->dry) {
                $settings->set('site.name', $name);
            }
            $this->count($state, 'setting', 'updated');
        }
        $icon = $this->mapped($state['site'], 'media', $identity['favicon']);
        if ($icon !== null && ($this->dry || $this->app->media()->image($icon) !== null)) {
            if (!$this->dry) {
                $settings->set('site.favicon', $icon);
            }
            $this->count($state, 'setting', 'updated');
        }
        // Comments: turned on when the old site took them on new posts, for whoever it took them from. A site whose
        // comments are already on keeps its own choice.
        $discussion = $state['discussion'] ?? null;
        if ($discussion !== null && $discussion['open'] && !$settings->bool('comments.enabled')) {
            if (!$this->dry) {
                $settings->set('comments.enabled', true);
                $settings->set('comments.who', $discussion['registered'] ? 'signed-in' : 'everyone');
            }
            $this->count($state, 'setting', 'updated');
        }
        if ($identity['timezone'] !== '') {
            if (in_array($identity['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                if (!$this->dry) {
                    $settings->set('site.timezone', $identity['timezone']);
                }
                $this->count($state, 'setting', 'updated');
            } else {
                $reason = 'Lumos keeps a time zone by its name, such as Europe/Warsaw, not as an offset from UTC. Set it under Settings.';
                $this->note($state, 'setting', ['title' => $identity['timezone']], $reason);
            }
        }
    }

    /**
     * The fonts the imported layouts and the kit's style use, kept on this site (Fonts), one family a step. A family
     * Google Fonts does not have is noted; its text shows in the theme's font.
     *
     * @param State $state
     */
    private function fonts(array &$state): bool
    {
        if ($this->dry) {
            return false;
        }
        // The families are read from every imported layout once, on the first step, and kept in the state.
        if (!isset($state['fonts'])) {
            $families = [];
            $bodies = [$this->app->settings()->get(SiteStyle::SETTING)];
            foreach ($this->maps($state['site'], null, ['page', 'post', 'entry', 'part', 'single', 'missing']) as $row) {
                $bodies[] = $this->app->entries()->find($row['target'])?->body;
            }
            foreach ($bodies as $body) {
                $json = $body === null ? '' : (string) json_encode($body, self::JSON);
                preg_match_all('/font-family":"\\\\"([A-Za-z0-9 ]{1,60})\\\\"/', $json, $match);
                foreach ($match[1] as $family) {
                    $families[$family] = true;
                }
            }
            $families = array_map(strval(...), array_keys($families));
            sort($families);
            $state['fonts'] = $families;

            return $families !== [];
        }
        $began = $this->now();
        $taken = 0;
        $fonts = $this->app->fonts();
        while (($family = $state['fonts'][$state['offset']] ?? null) !== null) {
            if ($taken++ > 0 && $this->now() - $began >= self::STEP_SECONDS) {
                return true;
            }
            $state['offset']++;
            try {
                $had = $fonts->has($family);
                $fonts->add($family);
                $this->count($state, 'font', $had ? 'updated' : 'created');
            } catch (ValidationException $exception) {
                $this->problem($state, 'font', ['name' => $family], $exception->first());
            }
        }

        return false;
    }

    /**
     * Old addresses and what they became, as they appear inside JSON: with their slashes as they are.
     *
     * @param State $state
     * @return array<string, string>
     */
    private function linkMap(array $state): array
    {
        $map = [];
        $locales = $this->app->contentLocales();
        foreach ($this->maps($state['site'], null, ['page', 'post', 'entry']) as $row) {
            $entry = $this->app->entries()->find($row['target']);
            $old = (string) ($row['item']['address'] ?? '');
            if ($entry !== null && $old !== '') {
                $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
                $map[$old] = $home . $entry->path;
                $map[rtrim($old, '/')] = $home . $entry->path;
                // WordPress's own short links, and the converter's for Elementor's dynamic ones.
                $id = (int) ($row['item']['id'] ?? 0);
                $map[$state['address'] . '?p=' . $id] = $home . $entry->path;
                $map[$state['address'] . '?page_id=' . $id] = $home . $entry->path;
            }
        }
        // Stylemix's calculators placed by their shortcode, whole JSON strings for the same reason.
        foreach ($this->maps($state['site'], 'calculator') as $row) {
            $map['"stm-calc-' . (int) ($row['item']['id'] ?? 0) . '"'] = '"' . $row['target'] . '"';
        }
        // The converter's popup links, whole JSON strings so #elementor-popup-24 never cuts into one to 2408.
        foreach ($this->maps($state['site'], 'part') as $row) {
            $map['"#elementor-popup-' . (int) ($row['item']['id'] ?? 0) . '"'] = '"#popup-' . $row['target'] . '"';
        }
        foreach ($this->maps($state['site'], 'media') as $row) {
            $item = $this->app->media()->find($row['target']);
            $old = (string) ($row['item']['address'] ?? '');
            if ($item !== null && $old !== '') {
                $map[$old] = Media::urlPath($item);
            }
        }
        unset($map['']);

        return $map;
    }

    /**
     * $text with each whole old address in $map replaced by what it became, keeping a query or fragment after it. An
     * address that runs on into a longer one is another address: the front page's https://site/ is not the start of
     * https://site/menu.html, nor ?p=12 of ?p=123.
     *
     * @param array<string, string> $map
     */
    private static function relink(string $text, array $map): string
    {
        return (string) preg_replace_callback(
            '~"(?:#elementor-popup-|stm-calc-)\d+"|https?://[^\s"\'<>()\\\\]+~',
            static function (array $match) use ($map): string {
                $url = $match[0];
                foreach ([strlen($url), strcspn($url, '#'), strcspn($url, '?#')] as $end) {
                    $old = substr($url, 0, $end);
                    if (isset($map[$old])) {
                        return $map[$old] . substr($url, $end);
                    }
                }

                return $url;
            },
            $text,
        );
    }

    // ---- Helpers -----------------------------------------------------------------------------------

    /**
     * An address on the old site as a path here; any other address as it was.
     *
     * @param State $state
     */
    private function localUrl(array $state, string $url): string
    {
        return str_starts_with($url, $state['address']) ? '/' . ltrim(substr($url, strlen($state['address'])), '/') : $url;
    }

    /**
     * The language of an item: one of the old site's that this site does not have yet becomes one of its languages,
     * so a site in two languages comes in in two. Without one, the old site's own language.
     *
     * @param State $state
     */
    private function locale(array &$state, mixed $code): string
    {
        $locales = [...$this->app->contentLocales(), ...($state['locales'] ?? [])];
        $code = is_string($code) && $code !== '' ? strtolower(substr($code, 0, 2)) : ($state['language'] ?? '');
        if ($code !== '' && !in_array($code, $locales, true) && Translator::isLocaleCode($code)) {
            if ($this->dry) {
                $state['locales'][] = $code;
            } else {
                $this->app->settings()->set('content.locales', [...$locales, $code]);
            }
            $this->count($state, 'language', 'created', ['title' => $code]);

            return $code;
        }

        return in_array($code, $locales, true) ? $code : $locales[0];
    }

    /**
     * WordPress text as HTML: block markers go, and text written without paragraphs gets them, as WordPress
     * itself adds them when it shows the text.
     */
    private static function html(string $content): string
    {
        $content = (string) preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $content);
        if (preg_match('/<(p|div|h[1-6]|ul|ol|table|blockquote|figure)[\s>]/i', $content) === 1) {
            return trim($content);
        }
        // ponytail: wpautop's simplest case, paragraphs and line breaks; shortcodes stay as text.
        $paragraphs = preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($content))) ?: [];

        return implode('', array_map(
            static fn (string $paragraph): string => '<p>' . str_replace("\n", '<br>', trim($paragraph)) . '</p>',
            array_filter($paragraphs, static fn (string $paragraph): bool => trim($paragraph) !== ''),
        ));
    }

    /**
     * Text as a layout of one text block, as the article editor keeps a post.
     *
     * @return array{v: int, sections: list<array<string, mixed>>}
     */
    private function body(string $html): array
    {
        $text = ['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]];
        $document = ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [
            ['id' => 'column', 'type' => 'column', 'children' => [$text]],
        ]]]];

        return Layout::clean($document, null, true, true, $this->image(...));
    }

    /** @return array{src: string, width: int|null, height: int|null}|null */
    private function image(int $id): ?array
    {
        return $this->app->media()->image($id);
    }

    /**
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    private static function items(array $list): array
    {
        return array_values(array_filter(is_array($list['items'] ?? null) ? $list['items'] : [], 'is_array'));
    }

    /**
     * Moves to the next page of a list; false when it was the last.
     *
     * @param State                $state
     * @param array<string, mixed> $list
     */
    private function next(array &$state, array $list): bool
    {
        if (($list['more'] ?? false) !== true) {
            return false;
        }
        $state['page']++;

        return true;
    }

    private function mapped(string $site, string $kind, int $sourceId): ?int
    {
        if ($sourceId <= 0) {
            return null;
        }
        $sql = 'SELECT target_id FROM import_map WHERE site = ? AND kind = ? AND source_id = ?';
        $target = $this->app->db()->value($sql, [$this->key($site), $kind, $sourceId]);
        // A dry run sees what imports brought in before, until it meets the item itself.
        if ($target === null && $this->dry) {
            $target = $this->app->db()->value($sql, [$site, $kind, $sourceId]);
        }

        return $target === null ? null : (int) $target;
    }

    /** Where import_map keeps a site's items: a dry run keeps its own apart. */
    private function key(string $site): string
    {
        return $this->dry ? self::dryKey($site) : $site;
    }

    private static function dryKey(string $site): string
    {
        return substr(self::DRY . $site, 0, 190);
    }

    /** @param array<string, mixed> $item */
    private function map(string $site, string $kind, array $item, int $targetId): void
    {
        $this->app->db()->run(
            'INSERT INTO import_map (site, kind, source_id, target_id, data, imported_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), data = VALUES(data), imported_at = VALUES(imported_at)',
            [$this->key($site), $kind, (int) ($item['id'] ?? 0), $targetId, json_encode($item, self::JSON), Database::now()],
        );
    }

    /**
     * What earlier steps brought in, with the items as the old site sent them.
     *
     * @param list<string> $kinds used when $kind is null
     * @return list<array{target: int, item: array<string, mixed>}>
     */
    private function maps(string $site, ?string $kind, array $kinds = [], int $offset = 0, ?int $limit = null): array
    {
        $kinds = $kind === null ? $kinds : [$kind];
        $rows = $this->app->db()->all(
            'SELECT target_id, data FROM import_map WHERE site = ? AND kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')
             ORDER BY id' . ($limit === null ? '' : ' LIMIT ' . $limit . ' OFFSET ' . $offset),
            [$this->key($site), ...$kinds],
        );

        return array_map(static function (array $row): array {
            $item = json_decode((string) $row['data'], true);

            return ['target' => (int) $row['target_id'], 'item' => is_array($item) ? $item : []];
        }, $rows);
    }

    /**
     * Counts an item; a dry run names it too, so its report shows what the import would do.
     *
     * @param State                          $state
     * @param 'created'|'updated'|'skipped' $what
     * @param array<string, mixed>           $item
     */
    private function count(array &$state, string $kind, string $what, array $item = []): void
    {
        if ($this->dry && $item !== [] && count($state['items'] ?? []) < self::MAX_PROBLEMS) {
            $state['items'][] = [
                'kind' => $kind,
                'id' => (int) ($item['id'] ?? 0),
                'title' => mb_substr((string) ($item['title'] ?? $item['name'] ?? ''), 0, 200),
                'what' => $what,
            ];
        }
        $counts = $state['counts'][$kind] ?? ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $state['counts'][$kind] = [
            'created' => $counts['created'] + ($what === 'created' ? 1 : 0),
            'updated' => $counts['updated'] + ($what === 'updated' ? 1 : 0),
            'skipped' => $counts['skipped'] + ($what === 'skipped' ? 1 : 0),
        ];
    }

    /**
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function problem(array &$state, string $kind, array $item, string $reason): void
    {
        $this->count($state, $kind, 'skipped');
        $this->note($state, $kind, $item, $reason);
    }

    /**
     * Something the report shows about an item that did come in.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function note(array &$state, string $kind, array $item, string $reason): void
    {
        if (count($state['problems']) < self::MAX_PROBLEMS) {
            $state['problems'][] = [
                'kind' => $kind,
                'id' => (int) ($item['id'] ?? 0),
                'title' => mb_substr((string) ($item['title'] ?? $item['name'] ?? ''), 0, 200),
                'reason' => $reason,
            ];
        }
    }
}
