<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * GET /api/v1/health: public on purpose, so deploy pipelines and uptime
 * monitors can probe a site without a token. It says only whether the site
 * answers and reaches its database; details are on /api/v1/metrics.
 *
 * GET /api/v1/metrics: for monitoring, with an API token that has the metrics scope.
 */
final class HealthController
{
    public function __construct(private readonly App $app)
    {
    }

    public function show(Request $request): Response
    {
        try {
            $this->app->db()->value('SELECT 1');
        } catch (\PDOException $exception) {
            $this->app->log->error('Health check cannot reach the database', ['message' => $exception->getMessage()]);

            return Response::json(['status' => 'fail'], 503);
        }

        return Response::json(['status' => 'ok']);
    }

    /** Every key here is read by the Zabbix template in docs/admins/zabbix-template-lumos.json (ZabbixTemplateTest). */
    public function metrics(Request $request): Response
    {
        return Response::json($this->figures());
    }

    /**
     * The site's health in figures, for monitoring and for Nox.
     *
     * @return array<string, mixed>
     */
    public function figures(): array
    {
        $db = $this->app->db();
        $day = gmdate('Y-m-d H:i:s', time() - 86400);
        $count = static fn (string $sql, array $params = []): int => (int) $db->value($sql, $params);
        $files = $this->app->settings()->get('integrity.last');
        $backups = $this->app->backups()->all();
        // ponytail: reads the last day of log lines on each call; fine for a poll every few minutes.
        $log = $this->app->log->recent(100000, time() - 86400);
        $logged = static fn (string ...$messages): int => count(array_filter(
            $log,
            static fn (array $entry): bool => in_array($entry['message'] ?? null, $messages, true),
        ));

        return [
            'version' => App::VERSION,
            'php' => PHP_VERSION,
            'database_updates_pending' => count($this->app->pendingMigrations()),
            'files' => [
                'checked_at' => is_array($files) ? (strtotime((string) ($files['at'] ?? '')) ?: 0) : 0,
                // -1: a copy without a file list, such as one from git.
                'differ' => is_array($files) ? array_sum(array_map(
                    static fn (string $kind): int => count((array) ($files[$kind] ?? [])),
                    ['changed', 'missing', 'added'],
                )) : -1,
            ],
            'security' => [
                'failed_sign_ins_24h' => $count('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0 AND created_at >= ?', [$day]),
                'refused_requests_24h' => $logged('A request was refused by the firewall', 'The admin refused an address off the list'),
            ],
            'errors_24h' => count(array_filter($log, static fn (array $entry): bool => ($entry['level'] ?? null) === 'error')),
            'tasks_failing' => $count('SELECT COUNT(*) FROM tasks WHERE error IS NOT NULL'),
            'last_backup_at' => $backups === [] ? 0 : $backups[0]['time'],
            'content' => [
                'changes_24h' => $count("SELECT COUNT(*) FROM audit_log WHERE action NOT LIKE 'auth.%' AND created_at >= ?", [$day]),
                'submissions_24h' => $count('SELECT COUNT(*) FROM form_submissions WHERE created_at >= ?', [$day]),
                'comments_waiting' => $count("SELECT COUNT(*) FROM comments WHERE status = 'pending'"),
            ],
        ];
    }
}
