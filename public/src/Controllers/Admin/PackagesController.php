<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Owners upload a module, a theme or a Lumos release as a zip (Packages). A release is put in place only after
 * a backup of the site.
 */
final class PackagesController extends Controller
{
    public function index(): Response
    {
        return $this->page('admin/packages', ['version' => App::VERSION]);
    }

    public function upload(Request $request): Response
    {
        $file = $request->files['package'] ?? null;
        $tmp = is_array($file) ? ($file['tmp_name'] ?? '') : '';
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
            $message = $this->t('The file did not arrive. It may be larger than the host allows.');

            return $this->redirectWith('/admin/packages', 'danger', $message);
        }
        $packages = $this->app->packages();
        try {
            if ($packages->inspect($tmp)['kind'] === 'release') {
                @set_time_limit(0);
                try {
                    $this->app->backups()->create(time());
                } catch (\Throwable $exception) {
                    $this->app->log->error('The backup before an update failed', ['message' => $exception->getMessage()]);

                    return $this->redirectWith('/admin/packages', 'danger', $this->t('The backup failed, so nothing was changed.'));
                }
            }
            $package = $packages->install($tmp);
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/packages', 'danger', $this->t($exception->errors['package'] ?? 'This zip cannot be used.'));
        }
        $this->audit('package.installed', $package['kind'] . ':' . $package['key'], ['version' => $package['version']]);

        return match ($package['kind']) {
            'module' => $this->redirectWith('/admin/modules', 'success', $this->t('The module is in place. Turn it on here.')),
            'theme' => $this->redirectWith('/admin/settings', 'success', $this->t('The theme is in place. Choose it here.')),
            'release' => $this->redirectWith('/admin', 'success', $this->t('Lumos %s is in place.', $package['version'])),
        };
    }
}
