<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;

/**
 * Work done on a schedule rather than for a request. One runner starts each task that is due: cron, every minute,
 * with `php index.php tasks`, or else a visit, after its page has been sent (App::run). Each task is held in the
 * database while it runs, so two starts at once run it once. Modules add tasks through the "tasks" filter.
 *
 * @phpstan-type Task array{label: string, every: int, run: \Closure(): void}
 */
final class Tasks
{
    /** How long a run holds its task in the table; the named lock in run() holds it for as long as it runs. */
    public const HOLD_SECONDS = 900;

    /** The shortest time between two runs of a task, as cron starts it once a minute. */
    public const MIN_EVERY = 60;

    /** @param array<string, Task> $tasks by name */
    public function __construct(private readonly Database $db, private readonly Logger $log, private readonly array $tasks)
    {
    }

    /** @return array<string, Task> */
    public function all(): array
    {
        return $this->tasks;
    }

    /** @return list<string> the tasks due at $now (a Unix time) and not running */
    public function due(int $now): array
    {
        $rows = [];
        foreach ($this->db->all('SELECT name, ran_at, running_until FROM tasks') as $row) {
            $rows[(string) $row['name']] = $row;
        }
        $due = [];
        foreach ($this->tasks as $name => $task) {
            $ran = $rows[$name]['ran_at'] ?? null;
            $until = $rows[$name]['running_until'] ?? null;
            $busy = $until !== null && strtotime($until . ' UTC') > $now;
            if (!$busy && ($ran === null || strtotime($ran . ' UTC') + $task['every'] <= $now)) {
                $due[] = $name;
            }
        }

        return $due;
    }

    /**
     * Runs each task due at $now once. A task that fails is logged and kept for the admin, and the others still run.
     *
     * @param 'cron'|'visit' $by
     * @return array<string, string|null> the tasks that ran, each with what failed
     */
    public function run(string $by, int $now): array
    {
        $ran = [];
        foreach ($this->due($now) as $name) {
            // A named lock lasts as long as the run, however long, and goes with the connection if PHP dies; the hold
            // in the table is what the admin sees, and frees a task whose lock the server lost.
            $lock = 'lumos_task_' . substr(md5($name), 0, 12);
            if (!$this->db->lock($lock)) {
                continue;
            }
            try {
                if (!$this->hold($name, $this->tasks[$name]['every'], $now)) {
                    continue;
                }
                $error = null;
                try {
                    ($this->tasks[$name]['run'])();
                } catch (\Throwable $exception) {
                    $error = mb_substr($exception->getMessage(), 0, 500);
                    $this->log->error('A scheduled task failed', ['task' => $name, 'type' => $exception::class, 'message' => $error]);
                }
                $this->db->update(
                    'tasks',
                    ['ran_at' => gmdate('Y-m-d H:i:s', $now), 'started_by' => $by, 'error' => $error, 'running_until' => null],
                    ['name' => $name],
                );
                $ran[$name] = $error;
            } finally {
                $this->db->unlock($lock);
            }
        }

        return $ran;
    }

    /** @return array<string, array{ran_at: string|null, started_by: string|null, error: string|null}> the last run of each task */
    public function report(): array
    {
        $report = [];
        foreach ($this->db->all('SELECT name, ran_at, started_by, error FROM tasks') as $row) {
            $report[(string) $row['name']] = [
                'ran_at' => $row['ran_at'] === null ? null : (string) $row['ran_at'],
                'started_by' => $row['started_by'] === null ? null : (string) $row['started_by'],
                'error' => $row['error'] === null ? null : (string) $row['error'],
            ];
        }

        return $report;
    }

    /** Takes the task for this run, unless another run holds it or has just run it. */
    private function hold(string $name, int $every, int $now): bool
    {
        $this->db->run('INSERT IGNORE INTO tasks (name) VALUES (?)', [$name]);
        $at = gmdate('Y-m-d H:i:s', $now);

        return $this->db->run(
            'UPDATE tasks SET running_until = ? WHERE name = ? AND (running_until IS NULL OR running_until <= ?)
             AND (ran_at IS NULL OR ran_at <= ?)',
            [gmdate('Y-m-d H:i:s', $now + self::HOLD_SECONDS), $name, $at, gmdate('Y-m-d H:i:s', $now - $every)],
        )->rowCount() === 1;
    }
}
