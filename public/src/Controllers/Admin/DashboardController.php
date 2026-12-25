<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\LinkCheck;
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
        if ($user->can('settings.manage') || $user->isOwner()) {
            $checks = (new SiteHealth($this->app))->checks($now);
            $problems = $user->can('settings.manage')
                ? count(array_filter($checks, static fn (array $check): bool => $check['state'] === SiteHealth::PROBLEM))
                : 0;
            $noBackup = $user->isOwner() && $checks['backup']['state'] === SiteHealth::PROBLEM;
        }

        // Each to-do is one row that links to where it is handled: only what waits, only what the user may open.
        $tr = $this->app->translator();
        $todos = [];
        $add = static function (string $icon, int $count, string $text, string $href) use (&$todos): void {
            if ($count > 0) {
                $todos[] = ['icon' => $icon, 'text' => $text, 'href' => $href];
            }
        };
        $comments = $moderate ? $this->app->comments()->waiting() : 0;
        $reviews = $moderate
            ? array_column($db->all(
                "SELECT type = 'post' AS post, COUNT(*) AS n FROM content
                 WHERE pending_at IS NOT NULL AND type <> 'template' GROUP BY post",
            ), 'n', 'post')
            : [];
        $pages = (int) ($reviews[0] ?? 0);
        $posts = (int) ($reviews[1] ?? 0);
        $links = $moderate ? (new LinkCheck($this->app))->count() : 0;
        $plural = static fn (string $one, string $many, int $n): string => $tr->plural($one, $many, $n);
        $add(
            'queue-list',
            $comments,
            $plural('%d comment to approve', '%d comments to approve', $comments),
            '/admin/comments?status=pending',
        );
        $add('inbox', $submissions, $plural('%d new form message', '%d new form messages', $submissions), '/admin/submissions');
        $review = 'clipboard-document-check';
        $add($review, $pages, $plural('%d page to review', '%d pages to review', $pages), '/admin/pages');
        $add($review, $posts, $plural('%d post to review', '%d posts to review', $posts), '/admin/posts');
        $add('archive-box', (int) $noBackup, $tr->t('There is no backup from the last 7 days.'), '/admin/backups');
        // A newer release the last check found (no request to GitHub here); a site Nox manages updates through Nox.
        $latest = $this->app->settings()->get(PackagesController::LATEST);
        $newer = $user->isOwner() && !$this->app->nox()->connected() && is_array($latest)
            && version_compare((string) ($latest['version'] ?? ''), App::VERSION, '>') ? (string) $latest['version'] : '';
        $add('arrow-path', (int) ($newer !== ''), $tr->t('Lumos %s is out.', $newer), '/admin/update');
        $add(
            'exclamation-triangle',
            $problems,
            $plural('%d site health check needs a look.', '%d site health checks need a look.', $problems),
            '/admin/health',
        );
        $add('link', $links, $plural('%d broken link to fix', '%d broken links to fix', $links), '/admin/import/links');

        return $this->page('admin/dashboard', [
            'todos' => $todos,
            'secured' => $this->twoFactor()->isEnabled($user),
            'databaseFailed' => $user->isOwner() && is_array($this->app->settings()->get(App::MIGRATION_FAILED)),
            'drafts' => $drafts,
            'visits' => $user->can('content.view') ? $this->app->statistics()->summary(7, $now)['views'] : 0,
            'activity' => $user->can('audit.view') ? $this->app->audit()->recent(5) : [],
        ]);
    }
}
