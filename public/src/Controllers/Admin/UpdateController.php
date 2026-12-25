<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Updates Lumos to the newest release as steps the screen runs one by one (assets/update.js), each its own short
 * request for a shared host's time limit: back up, download, install, then the database changes, made by the new
 * code (App::migrate). The screen also shows a database change that failed, and tries it again.
 */
final class UpdateController extends Controller
{
    public function show(): Response
    {
        $latest = $this->latest();
        $failed = $this->app->settings()->get(App::MIGRATION_FAILED);
        if ($latest === null && !is_array($failed)) {
            return $this->app->redirect('/admin/packages');
        }

        return $this->page('admin/update', [
            'version' => App::VERSION,
            'latest' => $latest['version'] ?? null,
            'failed' => $latest === null ? (string) ($failed['message'] ?? '') : null,
            'run' => $this->app->session()->pull('update.run') === true,
        ]);
    }

    /** Starts the update the owner confirmed: the screen opens again and runs its steps. */
    public function start(): Response
    {
        $this->app->session()->set('update.run', true);

        return $this->app->redirect('/admin/update');
    }

    /**
     * One step, for assets/update.js: what it got to, or why it stopped.
     *
     * @param array<string, string> $params
     */
    public function step(Request $request, array $params): Response
    {
        $step = $params['step'] ?? '';
        if ($step !== 'database' && $this->app->nox()->connected()) {
            return Response::jsonError(403, 'nox', $this->t('Nox updates this site.'));
        }
        $db = $this->app->db();
        if (!$db->lock('lumos_update')) {
            return Response::jsonError(409, 'busy', $this->t('An update is already running.'));
        }
        @set_time_limit(0);
        // Where the release waits between its download and its install; one update runs at a time.
        $file = $this->app->packages()->workFolder() . '/update.zip';
        try {
            if ($step === 'backup') {
                $this->app->backups()->create(time());
            }
            if ($step === 'database' && !$this->app->migrate(60)) {
                return Response::jsonError(409, 'busy', $this->t('An update is already running.'));
            }

            return Response::json(match ($step) {
                'download' => $this->download($file),
                'install' => $this->install($file),
                default => ['version' => App::VERSION],
            });
        } catch (ValidationException $exception) {
            $reason = $exception->errors['update'] ?? $exception->errors['package'] ?? 'This zip cannot be used.';

            return Response::jsonError(422, 'update', $this->t($reason));
        } catch (\Throwable $exception) {
            $this->app->log->error('An update step failed', ['step' => $step, 'message' => $exception->getMessage()]);

            return match ($step) {
                'database' => Response::jsonError(500, 'database', $this->t('A database change failed.'), [
                    'detail' => $exception->getMessage(),
                ]),
                'backup' => Response::jsonError(500, 'update', $this->t('The backup failed, so nothing was changed.')),
                default => Response::jsonError(500, 'update', $this->t('The package cannot be unpacked here.')),
            };
        } finally {
            $db->unlock('lumos_update');
        }
    }

    /** @return array<string, string> */
    private function download(string $file): array
    {
        $latest = $this->latest() ?? throw new ValidationException(['update' => 'Lumos is up to date.']);
        is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true);
        $this->app->updates()->download($latest['zip'], $file);

        return [];
    }

    /** @return array<string, string> */
    private function install(string $file): array
    {
        try {
            $migrations = (int) $this->app->db()->value('SELECT COUNT(*) FROM schema_migrations');
            $package = $this->app->packages()->install($file, $migrations);
        } finally {
            @unlink($file);
        }
        $this->app->settings()->set(PackagesController::LATEST, null);
        $this->audit('package.installed', 'release:lumos', ['version' => $package['version']]);
        $this->app->checkFiles();

        return ['version' => $package['version']];
    }

    /** @return array{version: string, zip: string}|null the newer release the last check found; none when Nox updates */
    private function latest(): ?array
    {
        if ($this->app->nox()->connected()) {
            return null;
        }
        $latest = $this->app->settings()->get(PackagesController::LATEST);
        $version = is_array($latest) ? (string) ($latest['version'] ?? '') : '';
        if (!is_array($latest) || !is_string($latest['zip'] ?? null) || !version_compare($version, App::VERSION, '>')) {
            return null;
        }

        return ['version' => $version, 'zip' => $latest['zip']];
    }
}
