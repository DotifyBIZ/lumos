<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\SiteHealth;

/** The dashboard: what needs the user's attention, each part only for those who may open its screen. */
final class DashboardController extends Controller
{
    public function show(): Response
    {
        $user = $this->user();
        $db = $this->app->db();
        $now = time();
        $moderate = $user->can('content.publish');
        $drafts = ['count' => 0, 'items' => []];
        if ($user->can('content.view')) {
            $where = "status = 'draft' AND type <> 'template'";
            $drafts['count'] = (int) $db->value("SELECT COUNT(*) FROM content WHERE $where");
            $rows = $db->all(
                "SELECT id, type, path, title, publish_at FROM content WHERE $where ORDER BY updated_at DESC, id DESC LIMIT 5",
            );
            $links = $this->entryLinks(array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'type' => (string) $row['type'],
                'path' => (string) $row['path'], 'title' => (string) $row['title'],
            ], $rows));
            foreach ($rows as $i => $row) {
                $drafts['items'][] = ['title' => $links[$i][1], 'href' => $links[$i][2], 'scheduled' => $row['publish_at'] !== null];
            }
        }
        // ponytail: "new" is the last 7 days; remembering when each user last looked needs a column.
        $submissions = $moderate
            ? (int) $db->value('SELECT COUNT(*) FROM form_submissions WHERE created_at >= ?', [gmdate('Y-m-d H:i:s', $now - 7 * 86400)])
            : 0;
        // Backups are the owner's; health is for those who change the settings.
        $problems = 0;
        $noBackup = false;
        $lastBackup = null;
        if ($user->can('settings.manage') || $user->isOwner()) {
            $checks = (new SiteHealth($this->app))->checks($now);
            $problems = $user->can('settings.manage')
                ? count(array_filter($checks, static fn (array $check): bool => $check['state'] === SiteHealth::PROBLEM))
                : 0;
            $noBackup = $user->isOwner() && $checks['backup']['state'] === SiteHealth::PROBLEM;
            $lastBackup = $checks['backup']['value'];
        }

        return $this->page('admin/dashboard', [
            'secured' => $this->twoFactor()->isEnabled($user),
            'databaseFailed' => $user->isOwner() && is_array($this->app->settings()->get(App::MIGRATION_FAILED)),
            'drafts' => $drafts,
            'comments' => $moderate ? $this->app->comments()->waiting() : 0,
            'submissions' => $submissions,
            'visits' => $user->can('content.view') ? $this->app->statistics()->summary(7, $now)['views'] : 0,
            'problems' => $problems,
            'noBackup' => $noBackup,
            'lastBackup' => is_int($lastBackup) ? gmdate('Y-m-d H:i:s', $lastBackup) : null,
            'activity' => $user->can('audit.view') ? $this->app->audit()->recent(5) : [],
        ]);
    }
}
