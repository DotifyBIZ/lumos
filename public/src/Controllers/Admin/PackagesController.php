<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Owners upload a module, a theme or a Lumos release as a zip, or update Lumos to its newest release, and can go
 * back to the release before while the database is as it was (Packages, Updates). A release is put in place only
 * after a backup of the site.
 */
final class PackagesController extends Controller
{
    /** The newest release found by the last check: version and zip. */
    private const LATEST = 'updates.latest';

    public function index(): Response
    {
        $latest = $this->app->settings()->get(self::LATEST);
        $previous = $this->app->packages()->previous();
        $newer = is_array($latest) && version_compare((string) ($latest['version'] ?? ''), App::VERSION, '>');

        return $this->page('admin/packages', [
            'version' => App::VERSION,
            'latest' => $newer ? (string) $latest['version'] : null,
            'previous' => $previous['version'] ?? null,
            'back' => $previous !== null && $previous['migrations'] === $this->migrations(),
            'files' => $this->app->settings()->get('integrity.last'),
        ]);
    }

    /** Checks Lumos's own files against the release now, as the daily task does. */
    public function files(): Response
    {
        $found = $this->app->checkFiles();
        if ($found === null) {
            return $this->redirectWith('/admin/packages', 'danger', $this->t('This copy of Lumos has no file list to check against.'));
        }
        $count = count($found['changed']) + count($found['missing']) + count($found['added']);

        if ($count === 0) {
            return $this->redirectWith('/admin/packages', 'success', $this->t('The files match the release.'));
        }
        $message = $this->app->translator()->plural('%d file differs from the release.', '%d files differ from the release.', $count);

        return $this->redirectWith('/admin/packages', 'danger', $message);
    }

    public function upload(Request $request): Response
    {
        $file = $request->files['package'] ?? null;
        $tmp = is_array($file) ? ($file['tmp_name'] ?? '') : '';
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
            $message = $this->t('The file did not arrive. It may be larger than the host allows.');

            return $this->redirectWith('/admin/packages', 'danger', $message);
        }
        try {
            if ($this->app->packages()->inspect($tmp)['kind'] === 'release' && !$this->backup()) {
                return $this->redirectWith('/admin/packages', 'danger', $this->t('The backup failed, so nothing was changed.'));
            }
            $package = $this->app->packages()->install($tmp, $this->migrations());
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/packages', 'danger', $this->t($exception->errors['package'] ?? 'This zip cannot be used.'));
        }
        $this->audit('package.installed', $package['kind'] . ':' . $package['key'], ['version' => $package['version']]);
        $this->app->checkFiles();

        return match ($package['kind']) {
            'module' => $this->redirectWith('/admin/modules', 'success', $this->t('The module is in place. Turn it on here.')),
            'theme' => $this->redirectWith('/admin/settings', 'success', $this->t('The theme is in place. Choose it here.')),
            'release' => $this->redirectWith('/admin', 'success', $this->t('Lumos %s is in place.', $package['version'])),
        };
    }

    public function check(): Response
    {
        try {
            $latest = $this->app->updates()->latest();
        } catch (ValidationException $exception) {
            $reason = $exception->errors['update'] ?? 'The releases cannot be read now. Try again later.';

            return $this->redirectWith('/admin/packages', 'danger', $this->t($reason));
        }
        $this->app->settings()->set(self::LATEST, $latest);

        return $latest === null
            ? $this->redirectWith('/admin/packages', 'success', $this->t('Lumos is up to date.'))
            : $this->redirectWith('/admin/packages', 'success', $this->t('Lumos %s is out.', $latest['version']));
    }

    public function update(): Response
    {
        $latest = $this->app->settings()->get(self::LATEST);
        if (!is_array($latest) || !is_string($latest['zip'] ?? null)) {
            return $this->app->redirect('/admin/packages');
        }
        $file = $this->app->root . '/storage/packages/download-' . bin2hex(random_bytes(6)) . '.zip';
        @set_time_limit(0);
        try {
            is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true);
            $this->app->updates()->download($latest['zip'], $file);
            if (!$this->backup()) {
                return $this->redirectWith('/admin/packages', 'danger', $this->t('The backup failed, so nothing was changed.'));
            }
            $package = $this->app->packages()->install($file, $this->migrations());
        } catch (ValidationException $exception) {
            $reason = $exception->errors['update'] ?? $exception->errors['package'] ?? 'This zip cannot be used.';

            return $this->redirectWith('/admin/packages', 'danger', $this->t($reason));
        } finally {
            @unlink($file);
        }
        $this->app->settings()->set(self::LATEST, null);
        $this->audit('package.installed', 'release:lumos', ['version' => $package['version']]);
        $this->app->checkFiles();

        return $this->redirectWith('/admin', 'success', $this->t('Lumos %s is in place.', $package['version']));
    }

    public function back(): Response
    {
        $previous = $this->app->packages()->previous();
        if ($previous !== null && $previous['migrations'] !== $this->migrations()) {
            $message = $this->t('The database has changed since the update. Restore the backup made before it first.');

            return $this->redirectWith('/admin/packages', 'danger', $message);
        }
        try {
            $version = $this->app->packages()->back();
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/packages', 'danger', $this->t($exception->errors['package'] ?? 'This zip cannot be used.'));
        }
        $this->audit('package.back', 'release:lumos', ['version' => $version]);
        $this->app->checkFiles();

        return $this->redirectWith('/admin/packages', 'success', $this->t('Lumos %s is back.', $version));
    }

    /** Backs the site up before a release goes in; false when that failed. */
    private function backup(): bool
    {
        @set_time_limit(0);
        try {
            $this->app->backups()->create(time());

            return true;
        } catch (\Throwable $exception) {
            $this->app->log->error('The backup before an update failed', ['message' => $exception->getMessage()]);

            return false;
        }
    }

    /** How many migrations the database has had: a release can be gone back from while this stays the same. */
    private function migrations(): int
    {
        return (int) $this->app->db()->value('SELECT COUNT(*) FROM schema_migrations');
    }
}
