<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\RemoteCopy;

/**
 * Backups (Backups): made daily and on request, downloaded, uploaded, restored, and copied off the host (RemoteCopy).
 * Owners only: a backup holds every account, and a restore replaces them.
 */
final class BackupsController extends Controller
{
    public function index(): Response
    {
        return $this->show([], []);
    }

    public function create(): Response
    {
        $backups = $this->app->backups();
        try {
            $name = $backups->create(time());
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/backups', 'danger', $this->t($exception->first()));
        }
        $this->audit('backup.created', 'backup:' . $name);
        try {
            $this->app->remoteCopy()->copy((string) $backups->file($name), $name, time());
        } catch (LumosException $exception) {
            $reason = $this->reason($exception);

            return $this->redirectWith('/admin/backups', 'warning', $this->t('The backup is made but not copied: %s', $reason));
        }

        return $this->redirectWith('/admin/backups', 'success', $this->t('The backup is made.'));
    }

    /** @param array<string, string> $params */
    public function download(Request $request, array $params): Response
    {
        $file = $this->app->backups()->file($params['name']) ?? throw HttpException::notFound();
        $this->audit('backup.downloaded', 'backup:' . $params['name']);

        return Response::file($file, 'application/zip', $params['name']);
    }

    public function upload(Request $request): Response
    {
        $file = $request->files['backup'] ?? null;
        $tmp = is_array($file) ? ($file['tmp_name'] ?? '') : '';
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
            $message = $this->t('The file did not arrive. A large backup can be copied into storage/backups instead.');

            return $this->redirectWith('/admin/backups', 'danger', $message);
        }
        try {
            $name = $this->app->backups()->keep($tmp, (string) ($file['name'] ?? ''));
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/backups', 'danger', $this->t($exception->errors['backup'] ?? 'This is not a Lumos backup.'));
        }
        $this->audit('backup.uploaded', 'backup:' . $name);

        return $this->redirectWith('/admin/backups', 'success', $this->t('The backup is uploaded.'));
    }

    /** @param array<string, string> $params */
    public function restore(Request $request, array $params): Response
    {
        $backups = $this->app->backups();
        if ($backups->file($params['name']) === null) {
            throw HttpException::notFound();
        }
        try {
            // The site as it is now is kept first, so a restore can be undone.
            $before = $backups->create(time(), $params['name']);
            $dropped = $backups->restore($params['name']);
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/backups', 'danger', $this->t($exception->errors['backup'] ?? 'This is not a Lumos backup.'));
        }
        try {
            // Into the restored log; the account that restored it may not be in the restored database.
            $this->app->audit()->record(null, 'backup.restored', 'backup:' . $params['name'], $request->ip(), ['before' => $before]);
        } catch (\Throwable) {
        }
        // Who is signed in may differ in the restored database.
        $this->app->auth()->logout();

        $message = $dropped
            ? $this->t('The backup is restored. Made with another key, it dropped authenticator apps, passkeys and mail passwords.')
            : $this->t('The backup is restored. Sign in again.');

        return $this->redirectWith('/admin/login', 'success', $message);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        if (!$this->app->backups()->delete($params['name'])) {
            throw HttpException::notFound();
        }
        $this->audit('backup.deleted', 'backup:' . $params['name']);

        return $this->redirectWith('/admin/backups', 'success', $this->t('The backup is deleted.'));
    }

    /** Where copies go, and whether a backup is made every day. */
    public function remote(Request $request): Response
    {
        $input = [];
        foreach (['target', ...RemoteCopy::FIELDS, ...RemoteCopy::SECRETS] as $field) {
            $input[$field] = $request->input($field);
        }
        try {
            $this->app->remoteCopy()->save($input);
        } catch (ValidationException $exception) {
            return $this->show($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->app->settings()->set('backups.daily', $request->input('daily') === '1');
        $this->audit('backup.settings', 'backups', ['target' => $input['target']]);

        return $this->redirectWith('/admin/backups', 'success', $this->t('Settings saved.'));
    }

    private function reason(LumosException $exception): string
    {
        return $exception->getCode() > 0
            ? $this->t('The server refused the copy (HTTP %d).', $exception->getCode())
            : $this->t($exception->getMessage());
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function show(array $errors, array $old, int $status = 200): Response
    {
        $settings = $this->app->settings();
        $values = ['target' => $this->app->remoteCopy()->target(), 'daily' => $settings->bool('backups.daily', true) ? '1' : ''];
        foreach (RemoteCopy::FIELDS as $field) {
            $values[$field] = $settings->string('backups.' . $field);
        }

        return $this->page('admin/backups', [
            'backups' => $this->app->backups()->all(),
            'errors' => $errors,
            'values' => $values,
            'old' => $old,
            'secrets' => array_combine(RemoteCopy::SECRETS, array_map(
                static fn (string $field): bool => $settings->hasSecret('backups.' . $field),
                RemoteCopy::SECRETS,
            )),
            'run' => $this->app->tasks()->report()['backup'] ?? null,
        ], $status);
    }
}
