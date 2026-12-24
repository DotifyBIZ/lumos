<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\Compare;
use Dotify\Lumos\SiteHealth;

/**
 * The API Nox reads, each request signed (Nox::verify, route option "nox").
 *
 * GET /api/nox/v1/site: the site, its versions, theme and modules, and its health in figures.
 * POST /api/nox/v1/update?change=…: a module, theme or Lumos zip as the body (application/zip). The site is backed
 * up, the package put in place, the database changed, and the site read back as Nox reads it; when any of that
 * fails, the files and, if it changed, the database go back as they were.
 * POST /api/nox/v1/rollback?change=…: takes back the last pushed update, within ROLLBACK_FOR of it.
 * GET /api/nox/v1/backups: the backups kept here, the newest first.
 * POST /api/nox/v1/restore?backup=…&change=…: backs the site up, then restores that backup.
 *
 * @phpstan-type Pushed array{kind: string, key: string, version: string, backup: string, migrations: int, change: string, at: int}
 */
final class NoxController
{
    /** The last pushed update, so it can be taken back. */
    private const LAST = 'nox.last';

    /** Seconds after an update that Nox may still take it back here; later, a backup is restored in the admin. */
    public const ROLLBACK_FOR = 3600;

    private const CHANGE = '/^[A-Za-z0-9_.:-]{1,64}$/D';

    private const DATABASE_FAILED = 'A database change failed.';

    public function __construct(private readonly App $app)
    {
    }

    public function site(Request $request): Response
    {
        $settings = $this->app->settings();
        $theme = $this->app->theme();
        $manifest = json_decode((string) @file_get_contents($this->app->root . '/themes/' . $theme . '/theme.json'), true);
        $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';

        return Response::json([
            'site' => [
                'name' => $settings->string('site.name', 'Lumos'),
                'url' => rtrim($settings->string('site.url', $this->app->request()->origin()), '/'),
                'languages' => $this->app->contentLocales(),
            ],
            'versions' => [
                'lumos' => App::VERSION,
                'php' => PHP_VERSION,
                'database' => (string) $this->app->db()->value('SELECT VERSION()'),
            ],
            'theme' => ['key' => $theme, 'version' => $version],
            'modules' => array_map(static fn (array $module): array => [
                'key' => $module['key'],
                'name' => $module['name'],
                'version' => $module['version'],
                'on' => $module['on'],
                'error' => $module['error'],
            ], $this->app->modules()->all()),
            'health' => (new HealthController($this->app))->figures() + ['checks' => (new SiteHealth($this->app))->checks(time())],
            'migration' => $this->migration(),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * How far the check of an imported site is: Nox's migration checklist reads it.
     *
     * @return array{pages_total: int, pages_signed_off: int, needs_work: int}
     */
    private function migration(): array
    {
        try {
            $counts = (new Compare($this->app->db()))->counts();
        } catch (\PDOException) {
            // ponytail: the table comes with a migration that may not have run yet.
            $counts = ['total' => 0, 'signed_off' => 0, 'needs_work' => 0];
        }

        return ['pages_total' => $counts['total'], 'pages_signed_off' => $counts['signed_off'], 'needs_work' => $counts['needs_work']];
    }

    public function update(Request $request): Response
    {
        $change = $this->change($request);
        if ($change === null) {
            return $this->error(422, 'change_required', 'Say which change record this update belongs to.');
        }
        $db = $this->app->db();
        // One update at a time, as in the admin (UpdateController).
        if (!$db->lock('lumos_update')) {
            return $this->error(409, 'busy', 'An update is already running.');
        }
        $packages = $this->app->packages();
        $file = $packages->workFolder() . '/nox-' . bin2hex(random_bytes(6)) . '.zip';
        try {
            @set_time_limit(0);
            $folder = is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true);
            if (!$folder || @file_put_contents($file, $request->rawBody) === false) {
                return $this->error(500, 'not_installed', 'The package cannot be unpacked here.');
            }
            try {
                $package = $packages->inspect($file);
            } catch (ValidationException $exception) {
                return $this->error(422, 'invalid_package', $exception->errors['package'] ?? 'This zip cannot be used.');
            }
            try {
                $backup = $this->app->backups()->create(time());
            } catch (\Throwable $exception) {
                $this->app->log->error('The backup before a pushed update failed', ['message' => $exception->getMessage()]);

                return $this->error(500, 'backup_failed', 'The backup failed, so nothing was changed.');
            }
            $pushed = $package + ['backup' => $backup, 'migrations' => $this->migrations(), 'change' => $change, 'at' => time()];
            try {
                $packages->install($file, $pushed['migrations']);
            } catch (ValidationException $exception) {
                return $this->error(500, 'not_installed', $exception->errors['package'] ?? 'This zip cannot be used.');
            }
            $failed = $this->settle($package);
            if ($failed !== null) {
                // A change that failed halfway is not counted among the migrations, so the database goes back too.
                $this->undo($pushed, $failed === self::DATABASE_FAILED);
                $this->audit('nox.update_failed', $package, ['change' => $change, 'reason' => $failed]);

                $reason = $this->app->translator()->t($failed);

                return $this->error(500, 'rolled_back', 'The update failed and was taken back.', ['reason' => $reason]);
            }
        } finally {
            @unlink($file);
            $db->unlock('lumos_update');
        }
        $this->app->settings()->set(self::LAST, $pushed);
        $this->audit('package.installed', $package, ['version' => $package['version'], 'change' => $change, 'by' => 'Nox']);
        $this->app->checkFiles();

        return Response::json(['package' => $package, 'backup' => $backup, 'change' => $change]);
    }

    public function rollback(Request $request): Response
    {
        $change = $this->change($request);
        $pushed = $this->app->settings()->get(self::LAST);
        if (!is_array($pushed) || $change === null || ($pushed['change'] ?? null) !== $change) {
            return $this->error(404, 'not_found', 'This change was not the last update pushed here.');
        }
        if (time() - (int) ($pushed['at'] ?? 0) > self::ROLLBACK_FOR) {
            return $this->error(409, 'too_late', 'It is too late to take this update back here. Restore its backup in the admin.');
        }
        $db = $this->app->db();
        if (!$db->lock('lumos_update')) {
            return $this->error(409, 'busy', 'An update is already running.');
        }
        try {
            /** @var Pushed $pushed */
            $this->undo($pushed);
        } catch (\Throwable $exception) {
            $this->app->log->error('Taking back a pushed update failed', ['message' => $exception->getMessage()]);

            return $this->error(500, 'rollback_failed', 'The update could not be taken back. Restore its backup in the admin.');
        } finally {
            $db->unlock('lumos_update');
        }
        $this->app->settings()->set(self::LAST, null);
        $package = ['kind' => $pushed['kind'], 'key' => $pushed['key']];
        $this->audit('nox.rolled_back', $package, ['change' => $change]);
        $this->app->checkFiles();

        return Response::json(['rolled_back' => $package, 'change' => $change]);
    }

    public function backups(Request $request): Response
    {
        $backups = array_map(
            static fn (array $backup): array => ['name' => $backup['name'], 'size' => $backup['size'], 'created' => $backup['time']],
            $this->app->backups()->all(),
        );

        return Response::json(['backups' => $backups])->withHeader('Cache-Control', 'no-store');
    }

    public function restore(Request $request): Response
    {
        $change = $this->change($request);
        if ($change === null) {
            return $this->error(400, 'change_required', 'Say which change record this restore belongs to.');
        }
        $name = $request->query['backup'] ?? null;
        $backups = $this->app->backups();
        if (!is_string($name) || $backups->file($name) === null) {
            return $this->error(404, 'not_found', 'This backup is not kept here.');
        }
        $db = $this->app->db();
        if (!$db->lock('lumos_update')) {
            return $this->error(409, 'busy', 'An update is already running.');
        }
        try {
            // As in the admin: the site as it is now is kept first, so a restore can be undone.
            $before = $backups->create(time(), $name);
            $backups->restore($name);
        } catch (\Throwable $exception) {
            $this->app->log->error('A restore asked for by Nox failed', ['message' => $exception->getMessage()]);

            return $this->error(500, 'restore_failed', 'The backup could not be restored.');
        } finally {
            $db->unlock('lumos_update');
        }
        try {
            // Into the restored log, as in the admin.
            $this->app->audit()->record(null, 'backup.restored', 'backup:' . $name, $this->app->request()->ip(), [
                'before' => $before,
                'change' => $change,
                'by' => 'Nox',
            ]);
        } catch (\Throwable) {
        }

        return Response::json(['restored' => $name, 'before' => $before, 'change' => $change]);
    }

    /**
     * Makes the database changes the package brings, then reads the site as Nox does. Returns why that failed, or
     * null. A site that cannot be reached at all is not counted as failing: Nox reads it next.
     *
     * @param array{kind: string, key: string, version: string} $package
     */
    private function settle(array $package): ?string
    {
        try {
            // A visitor's request may have started the run on the new code already (App::handle): it waits for it.
            if (!$this->app->migrate(300)) {
                return self::DATABASE_FAILED;
            }
        } catch (\Throwable $exception) {
            $this->app->log->error('A database change of a pushed update failed', ['message' => $exception->getMessage()]);

            return self::DATABASE_FAILED;
        }
        $path = '/api/nox/v1/site';
        $base = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/');
        [$status, $body] = ($this->app->fetchSelf ?? self::curl())($base . $path, $this->app->nox()->headers('GET', $path, '', time()));
        if ($status === 0) {
            return null;
        }
        $site = json_decode($body, true);
        if ($status !== 200 || !is_array($site)) {
            return 'The site did not answer after the update.';
        }
        $running = match ($package['kind']) {
            'release' => $site['versions']['lumos'] ?? null,
            'module' => array_column(is_array($site['modules'] ?? null) ? $site['modules'] : [], 'version', 'key')[$package['key']] ?? null,
            default => $package['version'],
        };

        return $running === $package['version'] ? null : 'The site does not run the new version after the update.';
    }

    /**
     * Puts the files back, and the database too when the update changed it.
     *
     * @param Pushed $pushed
     */
    private function undo(array $pushed, bool $database = false): void
    {
        $this->app->packages()->back($pushed['kind'], $pushed['key']);
        if ($database || $this->migrations() !== $pushed['migrations']) {
            $this->app->backups()->restore($pushed['backup']);
        }
    }

    private function change(Request $request): ?string
    {
        $change = $request->query['change'] ?? null;

        return is_string($change) && preg_match(self::CHANGE, $change) === 1 ? $change : null;
    }

    private function migrations(): int
    {
        return (int) $this->app->db()->value('SELECT COUNT(*) FROM schema_migrations');
    }

    /**
     * @param array{kind: string, key: string} $package
     * @param array<string, scalar> $details
     */
    private function audit(string $action, array $package, array $details): void
    {
        $this->app->audit()->record(null, $action, $package['kind'] . ':' . $package['key'], $this->app->request()->ip(), $details);
    }

    /** @param array<string, string> $details */
    private function error(int $status, string $code, string $message, array $details = []): Response
    {
        $message = $this->app->translator()->t($message);

        return Response::jsonError($status, $code, $message, $details)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Reads the site over HTTP or HTTPS, without following redirects.
     *
     * @return \Closure(string, list<string>): array{int, string} the status, 0 when nothing answered, and the body
     */
    private static function curl(): \Closure
    {
        return static function (string $url, array $headers): array {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => 'Lumos',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);

            return [$status, is_string($body) ? $body : ''];
        };
    }
}
