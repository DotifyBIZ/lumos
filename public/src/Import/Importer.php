<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Translator;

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
 * Each step is a class of its own (ImportTerms, ImportEntries, ImportLinks and the rest), which returns whether there
 * is more of it; Importer keeps the run and the helpers the steps share.
 *
 * @phpstan-import-type Person from ImportUsers
 * @phpstan-import-type Script from ImportScripts
 * @phpstan-type State array{site: string, address: string, name: string, step: string, page: int, offset: int,
 *                           totals: array<string, int>, counts: array<string, array{created: int, updated: int, skipped: int}>,
 *                           problems: list<array{kind: string, id: int, title: string, reason: string}>,
 *                           front: array{shows: string, page: int}, logo?: int, kit?: int, kit_read?: bool, types?: list<string>,
 *                           identity?: array{name: string, favicon: int, timezone: string, tagline?: string}, dates?: string,
 *                           discussion?: array{open: bool, registered: bool},
 *                           theme?: array{style: array<string, array<string, string>>, name: bool, tagline: bool, search: bool},
 *                           widgets?: array<string, int>, custom?: list<string>, dry?: bool, locales?: list<string>, language?: string,
 *                           fonts?: list<string>, roster?: list<Person>, picks?: array<int, string>, entra?: bool, scripts?: list<Script>,
 *                           items?: list<array{kind: string, id: int, title: string, what: string}>,
 *                           started_at: string, finished_at: string|null}
 */
final class Importer
{
    public const STATE = 'import.state';

    public const TOKEN = 'import.token';

    /** What a dry run maps, in import_map beside the import's own. */
    private const DRY = 'dry:';

    /**
     * The steps, in order: what entries point at comes in before them, and links are rewritten last. The templates
     * and the kit come first: when the kit does not arrive, the import stops before it writes any content.
     */
    public const STEPS = [
        'templates', 'category', 'tag', 'media', 'users', 'calculators', 'page', 'post', 'custom', 'parents', 'parts', 'menus', 'comments',
        'submissions',
        'links', 'redirects', 'fonts', 'scripts', 'done',
    ];

    /**
     * Post types that hold a plugin's or WordPress's own things, not a site's content: left out of the import.
     * ponytail: a list of the ones seen; a site with another plugin's type gets it as a content type to delete.
     */
    private const NOT_CONTENT = '/^(attachment|revision|nav_menu_item|custom_css|customize_changeset|oembed_cache|user_request|'
        . 'wp_|acf-|elementor_|e-|ea_|jetpack|ppma|wpcf7|wpforms|jet-|elementskit|cost-calc|flamingo|polylang_mo|wpcode)/';

    /** Seconds a media step takes new files for; the rest wait for the next step, so a slow site never runs one into the limit. */
    public const STEP_SECONDS = 20;

    /** Problems kept for the report; the count of the rest is still kept. */
    private const MAX_PROBLEMS = 300;

    public const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** The bodies of what comes in, with the converter they share. */
    private readonly ImportLayouts $layouts;

    /** Whether this is a dry run, as the state says. */
    private bool $dry = false;

    public function __construct(
        private readonly App $app,
        private readonly Client $client,
        private readonly ?int $userId,
        private readonly ?\Closure $clock = null,
    ) {
        $this->layouts = new ImportLayouts($this, $app, $client, $userId);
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
     * The look the old site's WordPress theme drew: GeneratePress's from the settings the exporter sends (1.4.1 and
     * later), Hello Elementor's from its name alone.
     *
     * @param array<mixed> $manifest
     * @return array{theme?: array{style: array<string, array<string, string>>, name: bool, tagline: bool, search: bool}}
     */
    private static function theme(array $manifest): array
    {
        $theme = GeneratePress::read($manifest['options']['theme']['generate_settings'] ?? null)
            ?? HelloElementor::read($manifest['site']['theme'] ?? null);

        return $theme === null ? [] : ['theme' => $theme];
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
                // An exporter older than 1.4 does not count them, and has no users to send.
                ...(isset($manifest['users']) ? ['user' => (int) $manifest['users']] : []),
            ],
            'counts' => [],
            'problems' => [],
            'front' => ['shows' => (string) ($front['shows'] ?? ''), 'page' => (int) ($front['page'] ?? 0)],
            'logo' => (int) ($site['logo'] ?? 0),
            // The look GeneratePress draws, from its settings (exporter 1.4.1 and later).
            ...self::theme($manifest),
            // WordPress's date format, as lists of posts showed their dates.
            'dates' => is_string($site['formats']['date'] ?? null) ? mb_substr($site['formats']['date'], 0, 40) : '',
            'kit' => (int) ($manifest['kit'] ?? 0),
            'identity' => [
                'name' => is_string($site['name'] ?? null) ? trim($site['name']) : '',
                // WordPress's tagline, which it calls the description.
                'tagline' => is_string($site['description'] ?? null) ? trim($site['description']) : '',
                // The exporter calls WordPress's site icon "icon".
                'favicon' => (int) ($site['icon'] ?? 0),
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
        $scripts = ImportScripts::fromManifest($manifest);
        if ($scripts !== []) {
            $state['scripts'] = $scripts;
        }
        if ($state['kit'] > 0 && !in_array('elementor_library', $state['types'], true)) {
            throw new ValidationException(['kit' => ImportTemplates::NO_KIT]);
        }
        // A real import waits for the admin to choose who comes over (choose); a dry run takes everyone.
        if (!$dry && ($state['totals']['user'] ?? 0) > 0) {
            $state['roster'] = (new ImportUsers($this, $this->app, $this->client))->roster();
        }
        $this->app->settings()->set(self::STATE, $state);

        return $state;
    }

    /**
     * Who of the old site's people comes over, and as what (a role's slug, or ImportUsers::MEMBER); the rest stay
     * behind. The import goes on from here.
     *
     * @param array<int, string> $picks by their id on the old site
     */
    public static function choose(App $app, array $picks, bool $entra): void
    {
        $state = self::state($app);
        if ($state === null || !isset($state['roster'])) {
            return;
        }
        unset($state['roster']);
        $state['picks'] = $picks;
        $state['entra'] = $entra;
        $app->settings()->set(self::STATE, $state);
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
        if (isset($state['roster'])) {
            return $state;
        }
        $this->dry = $state['dry'] ?? false;
        $more = match ($state['step']) {
            'category', 'tag' => (new ImportTerms($this, $this->app, $this->client))->terms($state),
            'media' => (new ImportMedia($this, $this->app, $this->client, $this->userId))->media($state),
            'users' => (new ImportUsers($this, $this->app, $this->client))->users($state),
            'calculators' => (new ImportCalculators($this, $this->app, $this->client))->calculators($state),
            'templates' => (new ImportTemplates($this, $this->app, $this->client))->templates($state),
            'page', 'post' => (new ImportEntries($this, $this->app, $this->client, $this->userId, $this->layouts))->entries($state),
            'custom' => (new ImportEntries($this, $this->app, $this->client, $this->userId, $this->layouts))->custom($state),
            'parents' => (new ImportEntries($this, $this->app, $this->client, $this->userId, $this->layouts))->parents($state),
            'parts' => (new ImportParts($this, $this->app, $this->userId, $this->layouts))->parts($state),
            'menus' => (new ImportMenus($this, $this->app, $this->client))->menus($state),
            'comments' => (new ImportComments($this, $this->app, $this->client))->comments($state),
            'submissions' => (new ImportSubmissions($this, $this->app, $this->client))->submissions($state),
            'links' => (new ImportLinks($this, $this->app, $this->userId))->links($state),
            'redirects' => (new ImportRedirects($this, $this->app, $this->client))->redirects($state),
            'fonts' => (new ImportFonts($this, $this->app))->fonts($state),
            'scripts' => (new ImportScripts($this, $this->client))->scripts($state),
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

    // ---- Helpers -----------------------------------------------------------------------------------

    /** Seconds by the importer's clock: a test gives its own. */
    public function now(): float
    {
        return ($this->clock ?? static fn (): float => microtime(true))();
    }

    /** Whether this is a dry run, as the state says. */
    public function dry(): bool
    {
        return $this->dry;
    }

    /**
     * An address on the old site as a path here; any other address as it was.
     *
     * @param State $state
     */
    public function localUrl(array $state, string $url): string
    {
        return str_starts_with($url, $state['address']) ? '/' . ltrim(substr($url, strlen($state['address'])), '/') : $url;
    }

    /**
     * The language of an item: one of the old site's that this site does not have yet becomes one of its languages,
     * so a site in two languages comes in in two; the old site's own language becomes the main one of a site that has
     * no pages or posts yet. Without one, the old site's own language.
     *
     * @param State $state
     */
    public function locale(array &$state, mixed $code): string
    {
        $locales = [...$this->app->contentLocales(), ...($state['locales'] ?? [])];
        $code = is_string($code) && $code !== '' ? strtolower(substr($code, 0, 2)) : ($state['language'] ?? '');
        if ($code !== '' && !in_array($code, $locales, true) && Translator::isLocaleCode($code)) {
            // A site with no pages or posts of its own yet takes the old site's language as its main one, so the old
            // home page is the home page at / and not under /<code>.
            $main = $code === ($state['language'] ?? '')
                && $this->app->db()->one("SELECT id FROM content WHERE type IN ('page', 'post') LIMIT 1") === null;
            if ($this->dry) {
                $state['locales'][] = $code;
            } else {
                $this->app->settings()->set('content.locales', $main ? [$code, ...$locales] : [...$locales, $code]);
            }
            $this->count($state, 'language', 'created', ['title' => $code]);

            return $code;
        }

        return in_array($code, $locales, true) ? $code : $locales[0];
    }

    /**
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    public static function items(array $list): array
    {
        return array_values(array_filter(is_array($list['items'] ?? null) ? $list['items'] : [], 'is_array'));
    }

    /**
     * Moves to the next page of a list; false when it was the last.
     *
     * @param State                $state
     * @param array<string, mixed> $list
     */
    public function next(array &$state, array $list): bool
    {
        if (($list['more'] ?? false) !== true) {
            return false;
        }
        $state['page']++;

        return true;
    }

    public function mapped(string $site, string $kind, int $sourceId): ?int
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
    public function key(string $site): string
    {
        return $this->dry ? self::dryKey($site) : $site;
    }

    private static function dryKey(string $site): string
    {
        return substr(self::DRY . $site, 0, 190);
    }

    /** @param array<string, mixed> $item */
    public function map(string $site, string $kind, array $item, int $targetId): void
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
    public function maps(string $site, ?string $kind, array $kinds = [], int $offset = 0, ?int $limit = null): array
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
    public function count(array &$state, string $kind, string $what, array $item = []): void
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
    public function problem(array &$state, string $kind, array $item, string $reason): void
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
    public function note(array &$state, string $kind, array $item, string $reason): void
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
