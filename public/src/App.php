<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Auth\ApiTokens;
use Dotify\Lumos\Auth\Members;
use Dotify\Lumos\Auth\Auth;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Content\Comments;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Content\Schedule;
use Dotify\Lumos\Content\Search;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Drafts;
use Dotify\Lumos\Content\Forms;
use Dotify\Lumos\Content\Live;
use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Content\Palette;
use Dotify\Lumos\Content\Terms;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Controllers\AccountController;
use Dotify\Lumos\Controllers\Admin;
use Dotify\Lumos\Controllers\HealthController;
use Dotify\Lumos\Controllers\InstallController;
use Dotify\Lumos\Controllers\NoxController;
use Dotify\Lumos\Controllers\SiteController;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\DatabaseUnavailable;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Http\PageCache;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Http\Route;
use Dotify\Lumos\Http\Router;
use Dotify\Lumos\Http\Session;
use Dotify\Lumos\Import\LinkCheck;
use Dotify\Lumos\Media\Fonts;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Security\Firewall;
use Dotify\Lumos\Security\Integrity;
use Dotify\Lumos\Security\SecurityHeaders;
use Dotify\Lumos\Security\WebAuthn\WebAuthn;
use Dotify\Lumos\Utils\Ip;

/**
 * The application: reads the configuration, connects the services, matches the
 * request to a route, applies the checks the route asks for and sends the
 * response. Controllers receive the application in their constructor and use
 * the services it holds.
 */
final class App
{
    public const VERSION = '0.8.0';

    /** The migration folders as the last run found them (migrationFingerprint()). */
    public const MIGRATED = 'migrations.fingerprint';

    /** The last run that failed: the migration, its error and when. */
    public const MIGRATION_FAILED = 'migrations.failed';

    /** Seconds after a failed run before a request tries again. */
    public const RETRY_MIGRATION = 300;

    /** Whether a page asked for at another address (a second domain, plain HTTP) moves to the site's own. */
    public const ONE_ADDRESS = 'site.one_address';

    public readonly Events $events;

    public readonly Router $router;

    public readonly Logger $log;

    private ?Config $config = null;

    private ?Database $db = null;

    private ?Crypto $crypto = null;

    private ?Settings $settings = null;

    private ?Session $session = null;

    private ?Csrf $csrf = null;

    private ?Translator $translator = null;

    private ?Users $users = null;

    private ?Media $media = null;

    private ?Auth $auth = null;

    private ?Audit $audit = null;

    private ?Entries $entries = null;

    private ?Menus $menus = null;

    private ?Search $search = null;

    private ?Terms $terms = null;

    private ?Comments $comments = null;
    private ?Redirects $redirects = null;

    private ?Mailer $mailer = null;

    private ?Forms $forms = null;

    private ?ThemeParts $themeParts = null;

    private ?Fonts $fonts = null;

    private ?Palette $palette = null;

    private ?Tasks $tasks = null;

    /** Where modules are found: modules/; tests set their own. */
    public ?string $modulesDirectory = null;

    private ?Modules $modules = null;

    /** Where backups are kept: storage/backups; tests set their own. */
    public ?string $backupsDirectory = null;

    /** @var (\Closure(non-empty-string, string, list<string>, ?string): array{0: int, 1: string})|null sends a copy's requests; tests set their own */
    public ?\Closure $sendBackup = null;

    /** @var (\Closure(string): ?RemoteStore)|null the store a copy goes to, by target; tests set their own */
    public ?\Closure $backupStore = null;

    /** @var (\Closure(string, string|null): ?string)|null what reads the releases of Lumos; tests set their own */
    public ?\Closure $fetchUpdate = null;

    /** Finished pages for visitors: set by run(), so a test that calls handle() sees every page made afresh. */
    public ?PageCache $pageCache = null;

    /** @var (\Closure(string): ?string)|null what reads Google Fonts; tests set their own */
    public ?\Closure $fetchFonts = null;

    /** @var (\Closure(string, string): bool)|null whether an old page may be framed here (Import\Client::frameable); tests set their own */
    public ?\Closure $frameable = null;

    /** @var (\Closure(string, list<string>): array{int, string})|null how the site reads itself after a pushed update; tests set their own */
    public ?\Closure $fetchSelf = null;

    /** Where modules, themes and Lumos itself are put in place: the root; tests set their own. */
    public ?string $packagesRoot = null;

    private string $locale = 'en';

    private ?Request $request = null;

    /** @var list<callable(): void>|null what runs after the response; null outside App::run */
    private ?array $later = null;

    public function __construct(public readonly string $root, ?Config $config = null, private readonly ?string $uploadsDirectory = null)
    {
        $this->events = new Events();
        $this->router = new Router();
        $this->log = new Logger($root . '/storage/logs', bin2hex(random_bytes(8)));
        $this->config = $config;
    }

    public function run(): void
    {
        try {
            $this->pageCache = new PageCache($this->root . '/storage/cache/pages');
            $this->later = [];
            $this->handle(Request::fromGlobals())->send();
            $this->runLater();
            $this->runTasksAfterResponse();
        } catch (\Throwable $exception) {
            // handle() answers every error itself; this only catches a failure while doing so.
            error_log('Lumos: ' . $exception::class . ': ' . $exception->getMessage());
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
                header("Content-Security-Policy: default-src 'none'");
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: no-store');
            }
            echo 'Something went wrong.';
        }
    }

    /**
     * `php index.php tasks`, which cron starts once a minute: runs the tasks that are due, and says on stderr what
     * failed, which cron mails to the host's owner. Returns the exit code.
     *
     * @param list<string> $argv
     */
    public function console(array $argv): int
    {
        if (($argv[1] ?? '') !== 'tasks' || !$this->isInstalled()) {
            fwrite(STDERR, "Usage, on an installed site: php index.php tasks\n");

            return 2;
        }
        try {
            $this->modules()->load($this);
            $failed = array_filter($this->tasks()->run('cron', time()), is_string(...));
        } catch (\Throwable $exception) {
            $failed = ['tasks' => $exception->getMessage()];
        }
        foreach ($failed as $name => $error) {
            fwrite(STDERR, $name . ': ' . $error . "\n");
        }

        return $failed === [] ? 0 : 1;
    }

    /** Handles one request and always returns a response, errors included. */
    public function handle(Request $request): Response
    {
        $started = microtime(true);
        $this->request = $request;
        $area = 'site';
        $kept = null;
        try {
            $installed = $this->isInstalled();
            $refused = !$installed || $this->config()->firewall() ? Firewall::refuses($request) : null;
            if ($refused !== null) {
                $this->log->warning('A request was refused by the firewall', [
                    'rule' => $refused,
                    'ip' => $request->ip(),
                    'path' => $request->path,
                ]);

                return $this->finish(Response::text('Forbidden', 403), 'api');
            }
            // Decided before anything is read: a kept page is sent without opening the database.
            $kept = $installed ? $this->pageCache?->key($request) : null;
            $page = $kept === null ? null : $this->pageCache->get($kept, time());
            if ($page !== null) {
                return $page;
            }
            // Pages are kept only at the site's own address, so another one always reaches this.
            $moved = $installed ? $this->toOwnAddress($request) : null;
            if ($moved !== null) {
                return $this->finish($moved, 'site');
            }
            if ($installed) {
                $this->modules()->load($this);
            }
            $installed ? $this->registerRoutes() : $this->registerInstallRoutes();

            $match = $this->router->match($request->method, $request->path);
            if ($match->route === null && !$installed) {
                return $this->finish($this->notInstalled($request), 'install');
            }
            if ($match->route === null) {
                if ($match->allowedMethods !== []) {
                    throw new HttpException(405, 'Method not allowed', ['Allow' => implode(', ', $match->allowedMethods)]);
                }
                throw HttpException::notFound();
            }
            $area = $match->route->area();
            if ($match->route->option('boot', true) !== false) {
                $this->boot($request);
                $updating = $this->migrateIfChanged($request, $area);
                if ($updating !== null) {
                    return $this->finish($updating, $area);
                }
            }

            $response = $this->finish($this->dispatch($request, $match->route, $match->params), $area);
            // A beacon from a page or the editor (route option "clears" false) changes nothing a page shows.
            $clears = $match->route->option('clears', true) !== false;
            if ($this->pageCache !== null && $request->changesState() && $clears && ($area !== 'site' || $this->visitor() !== null)) {
                // ponytail: any change in the admin clears every page; per-page clearing if sites grow large.
                $this->pageCache->clear();
            }
            // Only pages asked for at the site's own address: any other Host header would add files without end.
            if ($kept !== null && $area === 'site' && $this->atOwnAddress($request)) {
                $this->pageCache?->put($kept, $response, $this->keptUntil(), $started);
            }

            return $response;
        } catch (HttpException $exception) {
            return $this->finish($this->httpError($request, $exception, $area), $area);
        } catch (DatabaseUnavailable $exception) {
            $this->log->error('The database could not be opened', ['message' => $exception->getMessage(), 'path' => $request->path]);

            return $this->databaseDown($request, $kept, $area);
        } catch (\Throwable $exception) {
            $this->log->error('Unhandled exception', [
                'type' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile() . ':' . $exception->getLine(),
                'path' => $request->path,
            ]);

            return $this->finish($this->serverError($request, $area), $area);
        }
    }

    public function isInstalled(): bool
    {
        return $this->config !== null || Config::exists($this->root);
    }

    public function config(): Config
    {
        return $this->config ??= Config::load($this->root);
    }

    public function db(): Database
    {
        try {
            return $this->db ??= Database::connect($this->config()->database());
        } catch (\PDOException $exception) {
            throw new DatabaseUnavailable($exception->getMessage(), 0, $exception);
        }
    }

    public function crypto(): Crypto
    {
        return $this->crypto ??= new Crypto($this->config()->appKey());
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db(), $this->crypto());
    }

    public function session(): Session
    {
        if ($this->session === null) {
            $request = $this->request();
            $idleMinutes = $this->isInstalled() ? $this->settings()->int('security.session_idle_minutes', 120) : 120;
            $this->session = new Session(
                $this->root . '/storage/sessions',
                $request->isSecure(),
                $request->basePath,
                max(5, $idleMinutes) * 60,
            );
        }

        return $this->session;
    }

    public function users(): Users
    {
        return $this->users ??= new Users($this->db(), $this->crypto());
    }

    public function media(): Media
    {
        return $this->media ??= new Media(
            $this->db(),
            $this->uploadsDirectory ?? $this->root . '/uploads',
            Media::limitBytes($this->settings()->int('media.max_upload_mb', 20)),
            max(1, $this->settings()->int('media.max_upload_mb', 20)) * 1048576,
            log: $this->log,
        );
    }

    public function palette(): Palette
    {
        return $this->palette ??= new Palette($this->settings());
    }

    public function fonts(): Fonts
    {
        return $this->fonts ??= new Fonts(
            $this->settings(),
            $this->uploadsDirectory ?? $this->root . '/uploads',
            $this->fetchFonts ?? static function (string $url): ?string {
                // Only Google Fonts' own addresses, which Fonts builds or reads from its CSS.
                if (preg_match('#^https://fonts\.(googleapis|gstatic)\.com/#', $url) !== 1) {
                    return null;
                }
                $curl = curl_init($url);
                curl_setopt_array($curl, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => 20,
                    // Google gives woff2 files to a browser that reads them.
                    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) '
                        . 'Chrome/131.0 Safari/537.36',
                ]);
                $body = curl_exec($curl);
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                curl_close($curl);

                return $status === 200 && is_string($body) ? $body : null;
            },
        );
    }

    public function audit(): Audit
    {
        return $this->audit ??= new Audit($this->db());
    }

    public function entries(): Entries
    {
        return $this->entries ??= new Entries($this->db(), $this->contentLocales(), fn (): array => Types::bases($this->settings()));
    }

    public function search(): Search
    {
        return $this->search ??= new Search($this->db(), $this->entries(), $this->settings());
    }

    public function packages(): Packages
    {
        return new Packages($this->packagesRoot ?? $this->root, self::VERSION);
    }

    public function updates(): Updates
    {
        return new Updates($this->fetchUpdate ?? Updates::curl(), self::VERSION);
    }

    public function backups(): Backups
    {
        return new Backups(
            $this->db(),
            $this->crypto(),
            $this->backupsDirectory ?? $this->root . '/storage/backups',
            $this->uploadsDirectory ?? $this->root . '/uploads',
            $this->root . '/database/migrations',
        );
    }

    public function remoteCopy(): RemoteCopy
    {
        return new RemoteCopy($this->settings(), $this->sendBackup, $this->backupStore);
    }

    /**
     * Checks Lumos's own files against its release and keeps the answer (setting "integrity.last"); what differs is
     * logged as a warning. Null for a copy without a file list.
     *
     * @return array{at: string, changed: list<string>, missing: list<string>, added: list<string>}|null
     */
    public function checkFiles(): ?array
    {
        $found = (new Integrity($this->root))->check();
        $last = $found === null ? null : ['at' => Database::now()] + $found;
        $this->settings()->set('integrity.last', $last);
        if ($found !== null && ($found['changed'] !== [] || $found['missing'] !== [] || $found['added'] !== [])) {
            $this->log->warning('Files differ from the release', $found);
        }

        return $last;
    }

    /** The scheduled tasks: Lumos's own, then the modules' ("tasks" filter); one that is not a task is left out. */
    public function tasks(): Tasks
    {
        if ($this->tasks === null) {
            $tasks = $this->events->filter('tasks', [
                // Read ahead, so the first search after a change does not wait for it.
                'search' => ['label' => 'Search index', 'every' => 900, 'run' => function (): void {
                    $this->search()->refresh($this->entries()->indexable(Types::public($this->settings())));
                }],
                'integrity' => ['label' => 'File check', 'every' => 86400, 'run' => function (): void {
                    $this->checkFiles();
                }],
                'privacy' => ['label' => 'Privacy clean-up', 'every' => 86400, 'run' => function (): void {
                    $this->privacy()->prune(time());
                }],
                // A batch of entries each time, from where the last stopped.
                'links' => ['label' => 'Link check', 'every' => 900, 'run' => function (): void {
                    (new LinkCheck($this))->scan(100);
                }],
                // A manual publish at the time an editor chose.
                'schedule' => ['label' => 'Scheduled publishing', 'every' => 60, 'run' => function (): void {
                    (new Schedule($this))->apply(Database::now());
                }],
                // A batch of the images that have no copies yet, such as a library from before them.
                'images' => ['label' => 'Smaller image copies', 'every' => 300, 'run' => function (): void {
                    if ($this->media()->makeMissingCopies(20) > 0) {
                        $this->pageCache?->clear();
                    }
                }],
                // A newer release, when the owner switched automatic updates on (never on a site Nox manages).
                'updates' => ['label' => 'Automatic updates', 'every' => 21600, 'run' => function (): void {
                    (new AutoUpdate($this))->run(time());
                }],
                'backup' => ['label' => 'Daily backup', 'every' => 86400, 'run' => function (): void {
                    if ($this->settings()->bool('backups.daily', true)) {
                        $name = $this->backups()->create(time());
                        $this->remoteCopy()->copy((string) $this->backups()->file($name), $name, time());
                    }
                }],
            ]);
            $valid = [];
            foreach (is_array($tasks) ? $tasks : [] as $name => $task) {
                if (
                    is_string($name) && preg_match('/^[a-z][a-z0-9._-]{0,63}$/', $name) === 1 && is_array($task)
                    && is_string($task['label'] ?? null) && is_int($task['every'] ?? null) && $task['every'] >= Tasks::MIN_EVERY
                    && ($task['run'] ?? null) instanceof \Closure
                ) {
                    $valid[$name] = ['label' => $task['label'], 'every' => $task['every'], 'run' => $task['run']];
                }
            }
            $this->tasks = new Tasks($this->db(), $this->log, $valid);
        }

        return $this->tasks;
    }

    public function menus(): Menus
    {
        return $this->menus ??= new Menus($this->db(), $this->settings());
    }

    public function comments(): Comments
    {
        return $this->comments ??= new Comments($this->db());
    }

    public function apiTokens(): ApiTokens
    {
        return new ApiTokens($this->db());
    }

    public function statistics(): Statistics
    {
        return new Statistics($this->db(), $this->settings());
    }

    public function consent(): Consent
    {
        return new Consent($this->db(), $this->settings(), $this->fonts(), $this->contentLocales());
    }

    public function privacy(): Privacy
    {
        return new Privacy($this->db(), $this->settings(), $this->root . '/storage/logs');
    }

    public function live(): Live
    {
        return new Live($this->db());
    }

    public function drafts(): Drafts
    {
        return new Drafts($this->db());
    }

    public function nox(): Nox
    {
        return new Nox($this->db(), $this->settings());
    }

    public function members(): Members
    {
        return new Members($this->db(), $this->users());
    }

    /**
     * The visitor's account signed in on the site, or null; a request without a session starts none. Ends with
     * the password: a session made before it changed is signed out.
     *
     * @return array{id: int, email: string, name: string, password_hash: string, confirmed_at: string|null,
     *               created_at: string, last_login_at: string|null}|null
     */
    public function member(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !isset($this->request()->cookies[$this->session()->cookieName()])) {
            return null;
        }
        $this->session()->start();
        $signed = $this->session()->get('member');
        $member = is_array($signed) && is_int($signed['id'] ?? null) ? $this->members()->find($signed['id']) : null;
        if ($member === null || !hash_equals(Members::fingerprint($member), (string) ($signed['print'] ?? ''))) {
            if ($signed !== null) {
                $this->session()->remove('member');
            }

            return null;
        }

        return $member;
    }

    public function redirects(): Redirects
    {
        return $this->redirects ??= new Redirects($this->db());
    }

    public function forms(): Forms
    {
        return $this->forms ??= new Forms($this->db());
    }

    public function mailer(): Mailer
    {
        return $this->mailer ??= new Mailer($this->settings());
    }

    public function terms(): Terms
    {
        return $this->terms ??= new Terms($this->db());
    }

    public function themeParts(): ThemeParts
    {
        return $this->themeParts ??= new ThemeParts($this->db());
    }

    /**
     * The languages the site publishes content in, the default first: until
     * more are added, the one chosen at installation.
     *
     * @return list<string>
     */
    public function contentLocales(): array
    {
        $locales = array_values(array_filter($this->settings()->list('content.locales'), Translator::isLocaleCode(...)));

        return $locales === [] ? [$this->settings()->string('site.locale', 'en')] : $locales;
    }

    /**
     * The migrations not applied yet: Lumos was updated and its database was not.
     *
     * @return array<string, string> version => file path
     */
    public function pendingMigrations(): array
    {
        return (new Migrator($this->db()))->pending($this->migrationSources());
    }

    /**
     * Applies the migrations not applied yet, one run at a time (lock "lumos_migrate"), waiting up to $wait seconds for
     * a run already going. Called after an update puts new code in place, and by handle() when the migration folders
     * changed since the last run. False when another run still holds the lock. A failure is kept (MIGRATION_FAILED),
     * logged and thrown; a later run that succeeds forgets it.
     *
     * @throws \Throwable what the failed migration threw
     */
    public function migrate(int $wait = 0): bool
    {
        $db = $this->db();
        if (!$db->lock('lumos_migrate', $wait)) {
            return false;
        }
        $migrator = new Migrator($db);
        $sources = $this->migrationSources();
        try {
            $done = $migrator->migrate($sources);
        } catch (\Throwable $exception) {
            // What ran before it is recorded, so the first one still pending is the one that failed.
            $failed = (string) array_key_first($migrator->pending($sources));
            $this->settings()->set(self::MIGRATION_FAILED, ['version' => $failed, 'message' => $exception->getMessage(), 'at' => time()]);
            $this->log->error('A database change failed', ['version' => $failed, 'message' => $exception->getMessage()]);

            throw $exception;
        } finally {
            $db->unlock('lumos_migrate');
        }
        $this->settings()->set(self::MIGRATED, $this->migrationFingerprint($sources));
        if ($this->settings()->get(self::MIGRATION_FAILED) !== null) {
            $this->settings()->set(self::MIGRATION_FAILED, null);
        }
        if ($done !== []) {
            $changes = ['changes' => implode(', ', $done)];
            $this->audit()->record(null, 'system.database_updated', 'database', $this->request()->ip(), $changes);
        }

        return true;
    }

    /**
     * When the migration folders differ from the last run's, applies what they bring. Null when the request goes on,
     * or a 503 while another request runs them: the run takes seconds. A failure never stops the site or the admin:
     * it is shown to owners, and tried again on a request at most once every RETRY_MIGRATION seconds.
     */
    private function migrateIfChanged(Request $request, string $area): ?Response
    {
        $settings = $this->settings();
        if ($settings->get(self::MIGRATED) === $this->migrationFingerprint($this->migrationSources())) {
            return null;
        }
        $failed = $settings->get(self::MIGRATION_FAILED);
        if (is_array($failed) && time() - (int) ($failed['at'] ?? 0) < self::RETRY_MIGRATION) {
            return null;
        }
        try {
            if ($this->migrate()) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $title = $this->translator()->t('Updating');
        $message = $this->translator()->t('The site is being updated. It is back in a moment.');
        $response = $area === 'api' || $request->wantsJson()
            ? Response::jsonError(503, 'updating', $message)
            : Response::html($this->errorPage(503, $title, $message), 503);

        return $response->withHeader('Retry-After', '10')->withHeader('Cache-Control', 'no-store');
    }

    /**
     * What the migration folders hold, cheaply: their modification times, which change when a file is added. A
     * merged migration is never edited, so only an added one matters.
     *
     * @param array<string, string> $sources
     */
    private function migrationFingerprint(array $sources): string
    {
        $times = array_map(static fn (string $folder): int => (int) @filemtime($folder), $sources);

        return (string) json_encode($times);
    }

    /** @return array<string, string> the core's migrations, then those of the modules turned on, for the Migrator */
    public function migrationSources(): array
    {
        return ['' => $this->root . '/database/migrations', ...$this->modules()->migrations($this->modules()->enabled())];
    }

    public function modules(): Modules
    {
        return $this->modules ??= new Modules(
            $this->db(),
            $this->settings(),
            $this->log,
            $this->modulesDirectory ?? $this->root . '/modules',
        );
    }

    /** The active theme: a folder in themes/, the default one when the setting names none that exists. */
    public function theme(): string
    {
        $name = $this->settings()->string('site.theme', 'default');

        return preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) === 1 && is_dir($this->root . '/themes/' . $name) ? $name : 'default';
    }

    /**
     * The origins the active theme's pages load from, as its theme.json names them under "sources"
     * (directive => list); SecurityHeaders drops any it does not allow.
     *
     * @return array<mixed>
     */
    private function themeSources(): array
    {
        try {
            $file = $this->root . '/themes/' . $this->theme() . '/theme.json';
            $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        } catch (\Throwable) {
            return [];
        }

        return is_array($manifest) && is_array($manifest['sources'] ?? null) ? $manifest['sources'] : [];
    }

    /** Who is signed in to the admin. Starts the session. */
    public function auth(): Auth
    {
        if ($this->auth === null) {
            $this->session()->start();
            $this->auth = new Auth($this->session(), $this->users(), $this->db(), $this->audit(), $this->request());
        }

        return $this->auth;
    }

    /** Passkeys are bound to the site address recorded at installation. */
    public function webAuthn(): WebAuthn
    {
        $url = $this->settings()->string('site.url');
        $parts = parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($host === '') {
            throw new \LogicException('The site address is not set, so passkeys cannot be used.');
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return new WebAuthn($host, $this->settings()->string('site.name', 'Lumos'), $origin);
    }

    public function csrf(): Csrf
    {
        return $this->csrf ??= new Csrf($this->session());
    }

    public function translator(): Translator
    {
        return $this->translator ??= new Translator($this->locale, $this->languageDirectories());
    }

    /** Changes the interface language for the rest of this request. */
    public function setLocale(string $locale): void
    {
        if (Translator::isLocaleCode($locale) && $locale !== $this->locale) {
            $this->locale = $locale;
            $this->translator = null;
        }
    }

    public function request(): Request
    {
        return $this->request ?? throw new \LogicException('No request is being handled.');
    }

    /**
     * Folders holding lang/<code>.php files: the core first, so modules and themes can override.
     *
     * @return list<string>
     */
    public function languageDirectories(): array
    {
        return [$this->root . '/lang', ...($this->modules?->languageDirectories() ?? [])];
    }

    /** @param list<string> $extraPaths template folders searched before the core views */
    public function view(array $extraPaths = []): View
    {
        $request = $this->request();

        return new View(
            [...$extraPaths, $this->root . '/views'],
            $this->translator(),
            $request->basePath,
            [
                'app' => $this,
                'request' => $request,
                'timezone' => $this->isInstalled() && $this->settings !== null ? $this->settings->string('site.timezone', 'UTC') : 'UTC',
            ],
            self::VERSION,
        );
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->view()->render($template, $data), $status);
    }

    /** @param array<string, string|int> $query */
    public function url(string $path, array $query = []): string
    {
        return View::path($this->request()->basePath, $path, $query);
    }

    public function redirect(string $path, int $status = 302): Response
    {
        return Response::redirect($this->url($path), $status);
    }

    /**
     * Runs $work once the response is sent (App::run), or at once when there is none to wait for, as in tests and
     * the command line.
     *
     * @param callable(): void $work
     */
    public function afterResponse(callable $work): void
    {
        if ($this->later === null) {
            $work();

            return;
        }
        $this->later[] = $work;
    }

    /** Closes the connection where PHP can, so the visitor does not wait, then runs what afterResponse() kept. */
    private function runLater(): void
    {
        $later = $this->later ?? [];
        $this->later = null;
        if ($later === []) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            // ponytail: under mod_php the connection stays open; the page has its full length, so it shows at once.
            flush();
        }
        ignore_user_abort(true);
        foreach ($later as $work) {
            try {
                $work();
            } catch (\Throwable $exception) {
                $this->log->error('Work after the response failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);
            }
        }
    }

    /**
     * Without cron, a visit starts the tasks that are due once its page is sent and the connection closed. Where PHP
     * cannot close it first, only cron starts them, as the visitor would wait.
     */
    private function runTasksAfterResponse(): void
    {
        $close = match (true) {
            function_exists('fastcgi_finish_request') => fastcgi_finish_request(...),
            function_exists('litespeed_finish_request') => litespeed_finish_request(...),
            default => null,
        };
        if ($close === null || !$this->isInstalled()) {
            return;
        }
        try {
            $now = time();
            if ($this->tasks()->due($now) === []) {
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $close();
            ignore_user_abort(true);
            $this->tasks()->run('visit', $now);
        } catch (\Throwable) {
            // ponytail: a database still waiting for its update has no tasks table; cron reports real failures.
        }
    }

    /** Someone signed in, who may change what visitors see; null for a visitor, without starting a session. */
    private function visitor(): ?User
    {
        return isset($this->request()->cookies[$this->session()->cookieName()]) ? $this->auth()->user() : null;
    }

    /**
     * When the owner chose one address, a page asked for at another (a second domain, plain HTTP) moves there for good.
     * Only GET and HEAD: a form sent elsewhere is not resent.
     */
    private function toOwnAddress(Request $request): ?Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || !$this->settings()->bool(self::ONE_ADDRESS)) {
            return null;
        }
        $url = rtrim($this->settings()->string('site.url'), '/');
        // The scheme a trusted proxy says, or a site behind one would send itself in circles.
        $request->trustProxies($this->settings()->list('security.trusted_proxies'));
        if ($url === '' || $this->atOwnAddress($request)) {
            return null;
        }
        $query = $request->query === [] ? '' : '?' . http_build_query($request->query);

        return Response::redirect($url . $request->path . $query, 301);
    }

    private function atOwnAddress(Request $request): bool
    {
        $here = $request->origin() . $request->basePath;

        return strcasecmp(rtrim($this->settings()->string('site.url', $here), '/'), $here) === 0;
    }

    /** Until when a page made now may be kept: an hour, or less if an entry goes live before then. */
    private function keptUntil(): int
    {
        $now = time();
        $next = $this->entries()->nextLive(gmdate('Y-m-d H:i:s', $now));

        return min($now + PageCache::KEEP_SECONDS, $next === null ? PHP_INT_MAX : (int) strtotime($next . ' UTC'));
    }

    private function boot(Request $request): void
    {
        $request->trustProxies($this->settings()->list('security.trusted_proxies'));
        $this->setLocale($this->settings()->string('site.locale', 'en'));
    }

    private function registerRoutes(): void
    {
        $r = $this->router;
        $r->get('/api/v1/health', [HealthController::class, 'show'], ['area' => 'api', 'boot' => false]);
        $r->get('/api/v1/metrics', [HealthController::class, 'metrics'], ['area' => 'api', 'scope' => 'metrics']);
        $r->get('/api/nox/v1/site', [NoxController::class, 'site'], ['area' => 'api', 'nox' => true]);
        $r->post('/api/nox/v1/update', [NoxController::class, 'update'], ['area' => 'api', 'nox' => true]);
        $r->post('/api/nox/v1/rollback', [NoxController::class, 'rollback'], ['area' => 'api', 'nox' => true]);
        $r->get('/api/nox/v1/backups', [NoxController::class, 'backups'], ['area' => 'api', 'nox' => true]);
        $r->post('/api/nox/v1/restore', [NoxController::class, 'restore'], ['area' => 'api', 'nox' => true]);

        // Signing in. These are the only admin routes open to visitors.
        $open = ['area' => 'admin', 'auth' => false];
        $r->get('/admin/login', [Admin\LoginController::class, 'form'], $open);
        $r->post('/admin/login', [Admin\LoginController::class, 'password'], $open);
        $r->get('/admin/login/verify', [Admin\LoginController::class, 'secondStep'], $open);
        $r->post('/admin/login/verify', [Admin\LoginController::class, 'verifyCode'], $open);
        $r->post('/admin/login/passkey/options', [Admin\LoginController::class, 'passkeyOptions'], $open);
        $r->post('/admin/login/passkey', [Admin\LoginController::class, 'passkey'], $open);
        $r->get('/admin/password/{token}', [Admin\LoginController::class, 'setPasswordForm'], $open);
        $r->post('/admin/password/{token}', [Admin\LoginController::class, 'setPassword'], $open);

        $admin = ['area' => 'admin'];
        $r->post('/admin/logout', [Admin\LoginController::class, 'logout'], $admin);
        $r->get('/admin/confirm', [Admin\ConfirmController::class, 'form'], $admin);
        $r->post('/admin/confirm', [Admin\ConfirmController::class, 'confirm'], $admin);
        $r->post('/admin/confirm/passkey/options', [Admin\ConfirmController::class, 'passkeyOptions'], $admin);
        $r->post('/admin/confirm/passkey', [Admin\ConfirmController::class, 'passkey'], $admin);
        $r->get('/admin', [Admin\DashboardController::class, 'show'], $admin);

        $confirm = $admin + ['confirm' => true];
        $r->get('/admin/account', [Admin\AccountController::class, 'show'], $admin);
        $r->post('/admin/account', [Admin\AccountController::class, 'saveProfile'], $confirm);
        $r->post('/admin/account/password', [Admin\AccountController::class, 'changePassword'], $admin);
        $r->post('/admin/account/language', [Admin\AccountController::class, 'saveLanguage'], $admin);
        $r->get('/admin/account/two-factor', [Admin\AccountController::class, 'totpSetup'], $admin);
        $r->post('/admin/account/two-factor', [Admin\AccountController::class, 'enableTotp'], $confirm);
        $r->post('/admin/account/two-factor/disable', [Admin\AccountController::class, 'disableTotp'], $confirm);
        $r->post('/admin/account/recovery-codes', [Admin\AccountController::class, 'recoveryCodes'], $confirm);
        $r->post('/admin/account/passkeys/options', [Admin\AccountController::class, 'passkeyOptions'], $confirm);
        $r->post('/admin/account/passkeys', [Admin\AccountController::class, 'addPasskey'], $confirm);
        $r->post('/admin/account/passkeys/{id:\d+}/delete', [Admin\AccountController::class, 'deletePasskey'], $confirm);
        $r->post('/admin/account/sessions/{id:[0-9a-f]{64}}/revoke', [Admin\AccountController::class, 'revokeSession'], $admin);

        $r->get('/admin/statistics', [Admin\StatisticsController::class, 'index'], $admin + ['permission' => 'content.view']);
        $r->post('/admin/statistics', [Admin\StatisticsController::class, 'update'], $admin + ['permission' => 'settings.manage']);
        $r->get('/admin/health', [Admin\HealthController::class, 'index'], $admin + ['permission' => 'settings.manage']);
        $r->get('/admin/cookies', [Admin\CookiesController::class, 'index'], $admin + ['permission' => 'settings.manage']);
        $r->post('/admin/cookies', [Admin\CookiesController::class, 'update'], $admin + ['permission' => 'settings.manage']);
        $r->post('/admin/cookies/again', [Admin\CookiesController::class, 'again'], $admin + ['permission' => 'settings.manage']);

        $users = $admin + ['permission' => 'users.manage'];
        $r->get('/admin/users', [Admin\UsersController::class, 'index'], $users);
        $r->get('/admin/users/new', [Admin\UsersController::class, 'create'], $users);
        $r->post('/admin/users', [Admin\UsersController::class, 'store'], $users + ['confirm' => true]);
        $r->get('/admin/users/{id:\d+}', [Admin\UsersController::class, 'edit'], $users);
        $r->post('/admin/users/{id:\d+}', [Admin\UsersController::class, 'update'], $users + ['confirm' => true]);
        $r->post('/admin/users/{id:\d+}/invite', [Admin\UsersController::class, 'invite'], $users + ['confirm' => true]);
        $r->post('/admin/users/{id:\d+}/entra-claim', [Admin\UsersController::class, 'entraClaim'], $users + ['confirm' => true]);
        $r->post('/admin/users/{id:\d+}/reset-two-factor', [Admin\UsersController::class, 'resetTwoFactor'], $users + ['confirm' => true]);
        $r->post('/admin/users/{id:\d+}/delete', [Admin\UsersController::class, 'delete'], $users + ['confirm' => true]);

        $r->get('/admin/members', [Admin\MembersController::class, 'index'], $users);
        $r->post('/admin/members', [Admin\MembersController::class, 'update'], $users);
        $r->post('/admin/members/{id:\d+}/delete', [Admin\MembersController::class, 'delete'], $users);

        $roles = $admin + ['permission' => 'roles.manage'];
        $r->get('/admin/roles', [Admin\RolesController::class, 'index'], $roles);
        $r->post('/admin/roles', [Admin\RolesController::class, 'save'], $roles + ['confirm' => true]);
        $r->post('/admin/roles/new', [Admin\RolesController::class, 'store'], $roles + ['confirm' => true]);
        $r->post('/admin/roles/{id:\d+}/delete', [Admin\RolesController::class, 'delete'], $roles + ['confirm' => true]);

        $r->get('/admin/activity', [Admin\ActivityController::class, 'index'], $admin + ['permission' => 'audit.view']);

        $settings = $admin + ['permission' => 'settings.manage'];
        $r->get('/admin/settings', [Admin\SettingsController::class, 'edit'], $settings);
        $r->post('/admin/settings', [Admin\SettingsController::class, 'update'], $settings + ['confirm' => true]);
        $r->get('/admin/mail', [Admin\MailController::class, 'edit'], $settings);
        $r->post('/admin/mail', [Admin\MailController::class, 'update'], $settings + ['confirm' => true]);
        $r->post('/admin/mail/test', [Admin\MailController::class, 'test'], $settings);
        // Approving a comment publishes it.
        $moderate = $admin + ['permission' => 'content.publish'];
        $r->get('/admin/comments', [Admin\CommentsController::class, 'index'], $moderate);
        $r->post('/admin/comments/{id:\d+}/approve', [Admin\CommentsController::class, 'approve'], $moderate);
        $r->post('/admin/comments/{id:\d+}/delete', [Admin\CommentsController::class, 'delete'], $moderate);
        // A redirect changes what visitors reach.
        $r->get('/admin/redirects', [Admin\RedirectsController::class, 'index'], $moderate);
        $r->post('/admin/redirects', [Admin\RedirectsController::class, 'add'], $moderate);
        $r->post('/admin/redirects/{id:\d+}/delete', [Admin\RedirectsController::class, 'delete'], $moderate);
        $r->post('/admin/redirects/missing/{id:\d+}/forget', [Admin\RedirectsController::class, 'forget'], $moderate);
        $r->get('/admin/search', [Admin\SearchController::class, 'index'], $moderate);
        // Each kind of result is checked in the controller: anyone signed in may search what they may see.
        $r->get('/admin/find', [Admin\FindController::class, 'index'], $admin);
        $r->post('/admin/search/synonyms', [Admin\SearchController::class, 'synonyms'], $moderate);
        $r->post('/admin/search/pinned', [Admin\SearchController::class, 'pin'], $moderate);
        $r->post('/admin/search/pinned/{index:\d+}/delete', [Admin\SearchController::class, 'unpin'], $moderate);
        $r->post('/admin/search/terms/{id:\d+}/forget', [Admin\SearchController::class, 'forget'], $moderate);
        $r->get('/admin/submissions', [Admin\SubmissionsController::class, 'index'], $moderate);
        $r->post('/admin/submissions/{id:\d+}/delete', [Admin\SubmissionsController::class, 'delete'], $moderate);
        $terms = $admin + ['permission' => 'content.edit_any'];
        $r->get('/admin/terms', [Admin\TermsController::class, 'index'], $terms);
        $r->get('/admin/terms/{id:\d+}', [Admin\TermsController::class, 'edit'], $terms);
        $r->post('/admin/terms/{id:\d+}', [Admin\TermsController::class, 'update'], $terms);
        $r->post('/admin/terms/{id:\d+}/delete', [Admin\TermsController::class, 'delete'], $terms);
        $r->get('/admin/types', [Admin\TypesController::class, 'index'], $settings);
        $r->post('/admin/types', [Admin\TypesController::class, 'store'], $settings);
        $r->get('/admin/types/{key:[a-z][a-z0-9_-]*}', [Admin\TypesController::class, 'edit'], $settings);
        $r->post('/admin/types/{key:[a-z][a-z0-9_-]*}', [Admin\TypesController::class, 'update'], $settings);
        $r->post('/admin/types/{key:[a-z][a-z0-9_-]*}/delete', [Admin\TypesController::class, 'delete'], $settings + ['confirm' => true]);

        $pages = $admin + ['permission' => 'content.view'];
        $r->get('/admin/pages', [Admin\PagesController::class, 'index'], $pages);
        $r->get('/admin/pages/new', [Admin\PagesController::class, 'create'], $admin + ['permission' => 'content.create']);
        $r->get('/admin/pages/not-found', [Admin\PagesController::class, 'notFound'], $admin + ['permission' => 'content.design']);
        $r->post('/admin/pages', [Admin\PagesController::class, 'store'], $admin + ['permission' => 'content.create']);
        $r->post('/admin/pages/sections', [Admin\PagesController::class, 'section'], $admin + ['permission' => 'content.design']);
        // Who may change which page is checked per page, in the controller.
        $r->post('/admin/pages/bulk', [Admin\PagesController::class, 'bulk'], $pages);
        $r->get('/admin/pages/{id:\d+}', [Admin\PagesController::class, 'edit'], $pages);
        $r->post('/admin/pages/{id:\d+}', [Admin\PagesController::class, 'update'], $pages);
        $r->post('/admin/pages/{id:\d+}/render', [Admin\PagesController::class, 'render'], $pages + ['clears' => false]);
        $r->get('/admin/pages/{id:\d+}/revisions', [Admin\PagesController::class, 'revisions'], $pages);
        $r->get('/admin/pages/{id:\d+}/revisions/{revision:\d+}', [Admin\PagesController::class, 'revision'], $pages);
        $r->get('/admin/pages/{id:\d+}/revisions/{revision:\d+}/compare', [Admin\PagesController::class, 'compare'], $pages);
        $r->post('/admin/pages/{id:\d+}/editing', [Admin\PagesController::class, 'editing'], $pages + ['clears' => false]);
        $r->post('/admin/pages/{id:\d+}/live', [Admin\PagesController::class, 'live'], $pages + ['clears' => false]);
        $r->post('/admin/pages/{id:\d+}/draft', [Admin\PagesController::class, 'draft'], $pages + ['clears' => false]);
        $r->post('/admin/pages/{id:\d+}/translations', [Admin\PagesController::class, 'translate'], $pages);
        $r->post('/admin/pages/{id:\d+}/review', [Admin\PagesController::class, 'review'], $pages);
        $r->get('/admin/posts/template', [Admin\PostsController::class, 'template'], $admin + ['permission' => 'content.design']);
        // Posts, and the entries of the content types admins add (Types), are written in the same editor.
        foreach (['/admin/posts', '/admin/content/{type:[a-z][a-z0-9_-]*}'] as $entries) {
            $r->get($entries, [Admin\PostsController::class, 'index'], $pages);
            $r->get($entries . '/new', [Admin\PostsController::class, 'create'], $admin + ['permission' => 'content.create']);
            $r->post($entries, [Admin\PostsController::class, 'store'], $admin + ['permission' => 'content.create']);
            $r->get($entries . '/{id:\d+}', [Admin\PostsController::class, 'edit'], $pages);
            $r->post($entries . '/bulk', [Admin\PostsController::class, 'bulk'], $pages);
            $r->post($entries . '/{id:\d+}', [Admin\PostsController::class, 'update'], $pages);
            $r->post($entries . '/{id:\d+}/review', [Admin\PostsController::class, 'review'], $pages);
            $r->post($entries . '/{id:\d+}/editing', [Admin\PostsController::class, 'editing'], $pages + ['clears' => false]);
            $r->post($entries . '/{id:\d+}/live', [Admin\PostsController::class, 'live'], $pages + ['clears' => false]);
            $r->post($entries . '/{id:\d+}/draft', [Admin\PostsController::class, 'draft'], $pages + ['clears' => false]);
            $r->post(
                $entries . '/{id:\d+}/delete',
                [Admin\PostsController::class, 'delete'],
                $admin + ['permission' => 'content.delete', 'confirm' => true],
            );
        }
        $r->post(
            '/admin/pages/{id:\d+}/delete',
            [Admin\PagesController::class, 'delete'],
            $admin + ['permission' => 'content.delete', 'confirm' => true],
        );

        $media = $admin + ['permission' => 'media.upload'];
        $r->get('/admin/menus', [Admin\MenusController::class, 'edit'], $admin + ['permission' => 'menus.manage']);
        $r->post('/admin/menus', [Admin\MenusController::class, 'update'], $admin + ['permission' => 'menus.manage']);
        $r->post('/admin/menus/new', [Admin\MenusController::class, 'create'], $admin + ['permission' => 'menus.manage']);
        $r->post('/admin/menus/delete', [Admin\MenusController::class, 'delete'], $admin + ['permission' => 'menus.manage']);
        $parts = $admin + ['permission' => 'themes.manage'];
        $r->get('/admin/theme-parts', [Admin\ThemePartsController::class, 'index'], $parts);
        $r->post('/admin/theme-parts', [Admin\ThemePartsController::class, 'store'], $parts);
        $r->get('/admin/theme-parts/{id:\d+}', [Admin\ThemePartsController::class, 'edit'], $parts);
        $r->post('/admin/theme-parts/{id:\d+}', [Admin\ThemePartsController::class, 'update'], $parts);
        $r->get('/admin/theme-parts/{id:\d+}/delete', [Admin\ThemePartsController::class, 'confirmDelete'], $parts);
        $r->post('/admin/theme-parts/{id:\d+}/delete', [Admin\ThemePartsController::class, 'delete'], $parts);
        $brand = $admin + ['permission' => 'themes.manage'];
        $r->get('/admin/brand', [Admin\BrandController::class, 'edit'], $brand);
        $r->post('/admin/brand', [Admin\BrandController::class, 'update'], $brand);
        $r->post('/admin/brand/fonts', [Admin\BrandController::class, 'addFont'], $brand);
        $r->post('/admin/brand/fonts/delete', [Admin\BrandController::class, 'removeFont'], $brand);
        $modules = $admin + ['permission' => 'modules.manage'];
        $r->get('/admin/modules', [Admin\ModulesController::class, 'index'], $modules);
        $r->post('/admin/modules/{key:[a-z][a-z0-9-]*}/enable', [Admin\ModulesController::class, 'enable'], $modules + ['confirm' => true]);
        $r->post(
            '/admin/modules/{key:[a-z][a-z0-9-]*}/disable',
            [Admin\ModulesController::class, 'disable'],
            $modules + ['confirm' => true],
        );
        // The import publishes and writes HTML, styles, menus and settings, so it needs the rights to do each.
        $import = $admin + ['permission' => [
            'import.run', 'content.publish', 'content.html', 'content.design', 'menus.manage', 'settings.manage',
        ]];
        $r->get('/admin/import', [Admin\ImportController::class, 'show'], $import);
        // Signing a page off says the import is right: content.publish, as publishing it is.
        $compare = $admin + ['permission' => 'content.publish'];
        $r->get('/admin/import/compare', [Admin\CompareController::class, 'index'], $compare);
        $r->get('/admin/import/compare/{id:[0-9]+}', [Admin\CompareController::class, 'show'], $compare);
        $r->post('/admin/import/compare/{id:[0-9]+}', [Admin\CompareController::class, 'save'], $compare);
        $r->get('/admin/import/links', [Admin\LinkCheckController::class, 'index'], $moderate);
        $r->post('/admin/import/links/check', [Admin\LinkCheckController::class, 'run'], $moderate);
        $r->post('/admin/import/links/{id:\d+}/redirect', [Admin\LinkCheckController::class, 'makeRedirect'], $moderate);
        $r->post('/admin/import/links/{id:\d+}/dismiss', [Admin\LinkCheckController::class, 'dismiss'], $moderate);
        // A backup holds every account and its sign-in, and a restore replaces them: only owners.
        $backups = $admin + ['owner' => true];
        $r->get('/admin/backups', [Admin\BackupsController::class, 'index'], $backups);
        $r->post('/admin/backups', [Admin\BackupsController::class, 'create'], $backups);
        $r->post('/admin/backups/upload', [Admin\BackupsController::class, 'upload'], $backups + ['confirm' => true]);
        $r->post('/admin/backups/remote', [Admin\BackupsController::class, 'remote'], $backups + ['confirm' => true]);
        $backup = '/admin/backups/{name:' . Backups::NAME . '}';
        $r->get($backup, [Admin\BackupsController::class, 'download'], $backups);
        $r->post($backup . '/restore', [Admin\BackupsController::class, 'restore'], $backups + ['confirm' => true]);
        $r->post($backup . '/delete', [Admin\BackupsController::class, 'delete'], $backups + ['confirm' => true]);
        $r->get('/admin/privacy', [Admin\PrivacyController::class, 'index'], $backups);
        $r->get('/admin/nox', [Admin\NoxController::class, 'index'], $backups);
        $r->post('/admin/nox', [Admin\NoxController::class, 'connect'], $backups + ['confirm' => true]);
        $r->post('/admin/nox/disconnect', [Admin\NoxController::class, 'disconnect'], $backups + ['confirm' => true]);
        // Deliberately open: the link is signed by Nox, works once and expires (Nox::verifyLink).
        $r->get('/admin/nox/support', [Admin\NoxController::class, 'support'], ['area' => 'admin', 'auth' => false]);
        $r->post('/admin/privacy', [Admin\PrivacyController::class, 'update'], $backups);
        $r->post('/admin/privacy/export', [Admin\PrivacyController::class, 'export'], $backups + ['confirm' => true]);
        $r->post('/admin/privacy/erase', [Admin\PrivacyController::class, 'erase'], $backups + ['confirm' => true]);
        $r->post('/admin/privacy/page', [Admin\PrivacyController::class, 'policy'], $backups);
        $r->get('/admin/security', [Admin\SecurityController::class, 'edit'], $backups);
        $r->post('/admin/security', [Admin\SecurityController::class, 'update'], $backups + ['confirm' => true]);
        $r->get('/admin/packages', [Admin\PackagesController::class, 'index'], $backups);
        $r->post('/admin/packages', [Admin\PackagesController::class, 'upload'], $backups + ['confirm' => true]);
        $r->post('/admin/packages/check', [Admin\PackagesController::class, 'check'], $backups);
        $r->post('/admin/packages/files', [Admin\PackagesController::class, 'files'], $backups);
        $r->post('/admin/packages/automatic', [Admin\PackagesController::class, 'automatic'], $backups);
        $r->get('/admin/update', [Admin\UpdateController::class, 'show'], $backups);
        $r->post('/admin/update', [Admin\UpdateController::class, 'start'], $backups + ['confirm' => true]);
        $r->post('/admin/update/{step:backup|download|install}', [Admin\UpdateController::class, 'step'], $backups + ['confirm' => true]);
        // Only makes the changes the code on the site brings, as any request would.
        $r->post('/admin/update/{step:database}', [Admin\UpdateController::class, 'step'], $backups);
        $r->post('/admin/packages/back', [Admin\PackagesController::class, 'back'], $backups + ['confirm' => true]);
        $tokens = $admin + ['permission' => 'tokens.manage'];
        $r->get('/admin/tokens', [Admin\TokensController::class, 'index'], $tokens);
        $r->post('/admin/tokens', [Admin\TokensController::class, 'create'], $tokens + ['confirm' => true]);
        $r->post('/admin/tokens/{id:\d+}/revoke', [Admin\TokensController::class, 'revoke'], $tokens);
        $r->post('/admin/import', [Admin\ImportController::class, 'start'], $import + ['confirm' => true]);
        $r->post('/admin/import/users', [Admin\ImportController::class, 'users'], $import + ['confirm' => true]);
        $r->post('/admin/import/scripts/{index:[0-9]+}', [Admin\ImportController::class, 'script'], $import);
        $r->post('/admin/import/step', [Admin\ImportController::class, 'step'], $import);
        $r->post('/admin/import/clear', [Admin\ImportController::class, 'clear'], $import);
        $r->get('/admin/media', [Admin\MediaController::class, 'index'], $admin);
        // Uploading needs media.upload; looking at the library needs either permission, which the controller checks.
        // An upload larger than post_max_size arrives empty, with no token: the controller checks it itself.
        $r->post('/admin/media', [Admin\MediaController::class, 'upload'], $media + ['csrf' => false]);
        $r->get('/admin/media/library', [Admin\MediaController::class, 'library'], $admin);
        $r->get('/admin/media/{id:\d+}', [Admin\MediaController::class, 'show'], $admin);
        $r->post('/admin/media/{id:\d+}/alt', [Admin\MediaController::class, 'alt'], $admin);
        $r->get('/admin/media/{id:\d+}/delete', [Admin\MediaController::class, 'confirmDelete'], $admin + ['permission' => 'media.manage']);
        $r->post(
            '/admin/media/{id:\d+}/delete',
            [Admin\MediaController::class, 'delete'],
            $admin + ['permission' => 'media.manage', 'confirm' => true],
        );

        $this->events->dispatch('routes.register', ['router' => $r]);

        // Last, after the modules' routes: any other address is looked up as content,
        // except below the admin, API and installer, which keep their own 404.
        // Deliberately public: anyone may send a comment, which waits for approval.
        $r->post('/comments', [SiteController::class, 'comment']);
        // Deliberately public: anyone may send a form a page shows.
        $r->post('/forms', [SiteController::class, 'form']);
        // Deliberately public: each page counts its view (Statistics).
        $r->post('/stats', [SiteController::class, 'stats'], ['clears' => false]);
        $r->post('/consent', [SiteController::class, 'consent'], ['clears' => false]);
        // Deliberately public: visitors register and sign in to their own accounts; /account itself needs one.
        $account = ['session' => true];
        $r->get('/account', [AccountController::class, 'show'], $account);
        $r->post('/account', [AccountController::class, 'update'], $account);
        $r->post('/account/delete', [AccountController::class, 'delete'], $account);
        $r->get('/account/sign-in', [AccountController::class, 'signInForm'], $account);
        $r->post('/account/sign-in', [AccountController::class, 'signIn'], $account);
        $r->post('/account/sign-out', [AccountController::class, 'signOut'], $account);
        $r->get('/account/register', [AccountController::class, 'registerForm'], $account);
        $r->post('/account/register', [AccountController::class, 'register'], $account);
        $r->get('/account/confirm', [AccountController::class, 'confirm'], $account);
        $r->get('/account/forgot', [AccountController::class, 'forgotForm'], $account);
        $r->post('/account/forgot', [AccountController::class, 'forgot'], $account);
        $r->get('/account/reset', [AccountController::class, 'resetForm'], $account);
        $r->post('/account/reset', [AccountController::class, 'reset'], $account);
        $r->get('/', [SiteController::class, 'show'], ['fallback' => true]);
        $r->get('/{path:(?!(?:admin|api|install)(?:/|$)).+}', [SiteController::class, 'show'], ['fallback' => true]);
    }

    /** Before installation only the installer answers; every other path leads to it. */
    private function registerInstallRoutes(): void
    {
        $this->router->get('/install', [InstallController::class, 'show'], ['area' => 'install', 'boot' => false]);
        $this->router->post('/install', [InstallController::class, 'submit'], ['area' => 'install', 'boot' => false]);
    }

    /** Null when the request may go on, or the response that sends the visitor elsewhere first. */
    private function guardAdmin(Request $request, Route $route): ?Response
    {
        $user = $this->auth()->user();
        if ($user === null) {
            if ($request->wantsJson()) {
                throw new HttpException(401, 'Sign in to continue.');
            }
            if ($request->method === 'GET') {
                $this->session()->set('auth.intended', $request->path);
            }

            return $this->redirect('/admin/login');
        }
        if ($user->locale !== null) {
            $this->setLocale($user->locale);
        }
        // One permission, or a list that all must be held.
        $permissions = $route->option('permission');
        $missing = array_filter(is_array($permissions) ? $permissions : [$permissions], static fn (mixed $permission): bool
            => is_string($permission) && !$user->can($permission));
        if ($missing !== [] || ($route->option('owner') === true && !$user->isOwner())) {
            throw HttpException::forbidden('You do not have permission to do this.');
        }
        if ($route->option('confirm') === true && $request->changesState() && !$this->auth()->confirmedRecently()) {
            if ($request->wantsJson()) {
                throw HttpException::forbidden('Confirm it is you, then try again.');
            }
            $body = $request->body;
            unset($body[Csrf::FIELD]);
            $this->session()->set('confirm.pending', ['user_id' => $user->id, 'path' => $request->path, 'body' => $body]);

            return $this->redirect('/admin/confirm');
        }

        return null;
    }

    /**
     * The admin, sign-in included, answers only to the addresses on the list under Security, if there is one.
     *
     * @throws HttpException
     */
    private function guardAddress(Request $request): void
    {
        $allowed = $this->settings()->list('security.admin_addresses');
        if ($allowed !== [] && $this->config()->adminAllowlist() && !Ip::matchesAny($request->ip(), $allowed)) {
            $this->log->warning('The admin refused an address off the list', ['ip' => $request->ip(), 'path' => $request->path]);
            throw HttpException::forbidden('The admin does not open from this address.');
        }
    }

    /** @param array<string, string> $params */
    private function dispatch(Request $request, Route $route, array $params): Response
    {
        $area = $route->area();
        if ($area === 'admin') {
            $this->guardAddress($request);
        }
        // Visitors' own accounts keep a session on the site too (route option "session").
        if ($area === 'admin' || $area === 'install' || $route->option('session') === true) {
            $this->session()->start();
            if ($request->changesState() && $route->option('csrf', true) !== false && !$this->csrf()->isValid($request)) {
                throw new HttpException(419, 'The form has expired. Go back, reload the page and try again.');
            }
        }
        $scope = $route->option('scope');
        if ($area === 'api' && is_string($scope)) {
            $this->apiTokens()->authorize($request, $scope);
        }
        if ($area === 'api' && $route->option('nox') === true) {
            $this->nox()->verify($request, time());
        }
        if ($area === 'admin' && $route->option('auth', true) !== false) {
            $redirect = $this->guardAdmin($request, $route);
            if ($redirect !== null) {
                return $redirect;
            }
        }

        $handler = $route->handler;
        if (is_array($handler) && count($handler) === 2 && is_string($handler[0]) && is_string($handler[1])) {
            [$class, $method] = $handler;
            $response = (new $class($this))->{$method}($request, $params);
        } elseif (is_callable($handler)) {
            $response = $handler($request, $params, $this);
        } else {
            throw new \LogicException('Route ' . $route->pattern . ' has no valid handler.');
        }
        if (!$response instanceof Response) {
            throw new \LogicException('Route ' . $route->pattern . ' did not return a response.');
        }

        return $response;
    }

    private function finish(Response $response, string $area): Response
    {
        $extra = [];
        if ($area === 'site') {
            try {
                $extra = $this->events->filter('csp.site', []);
            } catch (\Throwable $exception) {
                $this->log->error('The csp.site filter failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);
            }
        }
        $extra = is_array($extra) ? array_merge_recursive($extra, $response->csp) : $response->csp;
        if ($area === 'site') {
            $extra = array_merge_recursive($extra, $this->themeSources());
        }
        SecurityHeaders::apply($response, $area, $this->request()->isSecure(), $extra, $this->hstsEnabled());
        $response->withHeader('X-Request-Id', $this->log->requestId());

        return $response;
    }

    /**
     * HSTS only when the settings were read and allow it: a site that turned it
     * off must never send it, not even on a 404 that never read the settings.
     */
    private function hstsEnabled(): bool
    {
        try {
            return $this->settings?->bool('security.hsts', true) ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The error page, or plain HTML when even that cannot be rendered. */
    /**
     * While the database cannot be opened: the last kept version of the page, even an old one, or else a 503 that
     * search engines and monitors read as a short outage.
     */
    private function databaseDown(Request $request, ?string $kept, string $area): Response
    {
        $page = $kept === null ? null : $this->pageCache?->stale($kept, time());
        if ($page !== null) {
            return $page->withHeader('Cache-Control', 'no-store');
        }
        $title = $this->translator()->t('Back in a moment');
        $message = $this->translator()->t('The site cannot be reached right now. Try again in a minute.');
        $response = $area === 'api' || $request->wantsJson()
            ? Response::jsonError(503, 'unavailable', $message)
            : Response::html($this->errorPage(503, $title, $message), 503);

        return $response->withHeader('Retry-After', '60')->withHeader('Cache-Control', 'no-store');
    }

    private function errorPage(int $status, string $title, string $message): string
    {
        try {
            return $this->view()->render('errors/message', ['status' => $status, 'title' => $title, 'message' => $message]);
        } catch (\Throwable $exception) {
            $this->log->error('The error page failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);

            return '<!doctype html><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title><h1>'
                . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($message) . '</p>';
        }
    }

    private function notInstalled(Request $request): Response
    {
        if ($request->path === '/api/v1/health') {
            return Response::json(['status' => 'not-installed'], 503);
        }

        return $this->redirect('/install');
    }

    private function httpError(Request $request, HttpException $exception, string $area): Response
    {
        if ($area === 'api' || $request->wantsJson()) {
            $code = match ($exception->status) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                409 => 'conflict',
                419 => 'csrf_token_mismatch',
                429 => 'rate_limited',
                default => 'error',
            };
            $response = Response::jsonError($exception->status, $code, $this->translator()->t($exception->getMessage()));
        } else {
            $response = Response::html($this->errorPage(
                $exception->status,
                $this->translator()->t($exception->status === 404 ? 'Page not found' : 'This did not work'),
                $this->translator()->t($exception->getMessage()),
            ), $exception->status);
        }
        foreach ($exception->headers as $name => $value) {
            $response->withHeader($name, $value);
        }

        return $response;
    }

    private function serverError(Request $request, string $area): Response
    {
        if ($area === 'api' || $request->wantsJson()) {
            return Response::jsonError(500, 'server_error', 'Something went wrong. Reference: ' . $this->log->requestId());
        }

        try {
            $html = $this->view()->render('errors/message', [
                'status' => 500,
                'title' => $this->translator()->t('Something went wrong'),
                'message' => $this->translator()->t('The error has been recorded. Reference: %s', $this->log->requestId()),
            ]);
        } catch (\Throwable) {
            $html = '<!doctype html><title>Error</title><p>Something went wrong. Reference: '
                . htmlspecialchars($this->log->requestId()) . '</p>';
        }

        return Response::html($html, 500);
    }
}
