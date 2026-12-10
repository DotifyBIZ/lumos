<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Response;

/**
 * After Lumos is updated, its database may need changes too. Until they are
 * made, the admin opens on this screen (App::guardAdmin), which says in plain
 * words what will change; an administrator applies the changes with one button.
 */
final class UpdateController extends Controller
{
    public function show(): Response
    {
        $pending = $this->app->pendingMigrations();
        if ($pending === []) {
            return $this->app->redirect('/admin');
        }

        return $this->page('admin/update', ['changes' => array_values(array_unique(array_map(
            fn (string $file): string => $this->t(Migrator::summary($file) ?? 'Changes to how Lumos stores its data.'),
            $pending,
        )))]);
    }

    public function run(): Response
    {
        $db = $this->app->db();
        // One update at a time: a second click, or a second administrator, is told to wait.
        if ((int) $db->value("SELECT GET_LOCK('lumos_update', 0)") !== 1) {
            $message = $this->t('The update is already running. Wait a moment, then reload the page.');

            return $this->redirectWith('/admin/update', 'warning', $message);
        }
        try {
            $done = (new Migrator($db))->migrate(['' => $this->app->root . '/database/migrations']);
        } catch (\Throwable $exception) {
            $this->app->log->error('The database update failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->redirectWith(
                '/admin/update',
                'danger',
                $this->t('The update stopped. Nothing after the failed change was applied; the details are in the log.'),
            );
        } finally {
            $db->value("SELECT RELEASE_LOCK('lumos_update')");
        }
        if ($done !== []) {
            $this->audit('system.database_updated', 'database', ['changes' => implode(', ', $done)]);
        }

        return $this->redirectWith('/admin', 'success', $this->t('The database is up to date.'));
    }
}
