<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Controllers\Admin\PackagesController;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Installs a newer release on its own when the owner switched automatic updates on, as the update screen does: after a
 * backup, one update at a time. Never on a site Nox manages: there an update waits for an approved iTop change. The
 * new code makes its database changes on the next request (App::migrateIfChanged). What happened is kept for the
 * packages screen (LAST) and the activity log.
 */
final class AutoUpdate
{
    public const ON = 'updates.auto';

    /** The last automatic update: ok, version, from, at (UTC), and when it failed, why. */
    public const LAST = 'updates.auto_last';

    public function __construct(private readonly App $app)
    {
    }

    public function run(int $now): void
    {
        $settings = $this->app->settings();
        if (!$settings->bool(self::ON) || $this->app->nox()->connected()) {
            return;
        }
        try {
            $latest = $this->app->updates()->latest();
        } catch (ValidationException) {
            return;
        }
        $settings->set(PackagesController::LATEST, $latest);
        $db = $this->app->db();
        if ($latest === null || !$db->lock('lumos_update')) {
            return;
        }
        $file = $this->app->packages()->workFolder() . '/update.zip';
        $done = ['version' => $latest['version'], 'from' => App::VERSION, 'at' => gmdate('Y-m-d H:i:s', $now)];
        $reason = 'The backup failed, so nothing was changed.';
        try {
            $this->app->backups()->create($now);
            $reason = 'The release cannot be downloaded now. Try again later.';
            is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true);
            $this->app->updates()->download($latest['zip'], $file);
            $reason = 'The package cannot be unpacked here.';
            $migrations = (int) $db->value('SELECT COUNT(*) FROM schema_migrations');
            $package = $this->app->packages()->install($file, $migrations);
            $settings->set(PackagesController::LATEST, null);
            $settings->set(self::LAST, ['ok' => true] + $done);
            $details = ['version' => $package['version'], 'automatic' => true];
            $this->app->audit()->record(null, 'package.installed', 'release:lumos', '', $details);
            $this->app->checkFiles();
        } catch (\Throwable $exception) {
            if ($exception instanceof ValidationException) {
                $reason = $exception->errors['update'] ?? $exception->errors['package'] ?? $reason;
            }
            $this->app->log->error('An automatic update failed', ['version' => $latest['version'], 'message' => $exception->getMessage()]);
            $settings->set(self::LAST, ['ok' => false, 'reason' => $reason] + $done);
        } finally {
            @unlink($file);
            $db->unlock('lumos_update');
        }
    }
}
