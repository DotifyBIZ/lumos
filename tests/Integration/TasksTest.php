<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Tasks;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Work on a schedule: each task when it is due, once, whoever starts it. */
#[RunTestsInSeparateProcesses]
final class TasksTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
    }

    public function testATaskRunsWhenDueOnceAndAFailureStopsNoOther(): void
    {
        $runs = 0;
        $tasks = new Tasks(self::$db, $this->app->log, [
            'hourly' => ['label' => 'Hourly', 'every' => 3600, 'run' => function () use (&$runs): void {
                $runs++;
            }],
            'broken' => ['label' => 'Broken', 'every' => 60, 'run' => static function (): void {
                throw new \RuntimeException('The disk is full.');
            }],
        ]);
        $now = 1_800_000_000;

        self::assertSame(['hourly' => null, 'broken' => 'The disk is full.'], $tasks->run('cron', $now));
        self::assertSame([], $tasks->run('visit', $now + 30), 'nothing is due yet');
        self::assertSame(['broken' => 'The disk is full.'], $tasks->run('visit', $now + 60));
        self::assertSame(1, $runs);
        self::assertSame(['hourly', 'broken'], array_keys($tasks->run('cron', $now + 3600)));
        self::assertSame(2, $runs);

        $report = $tasks->report();
        self::assertSame(['ran_at' => gmdate('Y-m-d H:i:s', $now + 3600), 'started_by' => 'cron', 'error' => null], $report['hourly']);
        self::assertSame('The disk is full.', $report['broken']['error']);
    }

    public function testATaskHeldByAnotherRunWaitsUntilTheHoldEnds(): void
    {
        $runs = 0;
        $tasks = new Tasks(self::$db, $this->app->log, [
            'daily' => ['label' => 'Daily', 'every' => 86400, 'run' => function () use (&$runs): void {
                $runs++;
            }],
        ]);
        $now = 1_800_000_000;
        // Another run took it a minute ago and has not finished.
        self::$db->insert('tasks', ['name' => 'daily', 'running_until' => gmdate('Y-m-d H:i:s', $now - 60 + Tasks::HOLD_SECONDS)]);

        self::assertSame([], $tasks->run('cron', $now));
        self::assertSame(0, $runs);
        self::assertSame(['daily' => null], $tasks->run('cron', $now + Tasks::HOLD_SECONDS), 'a run that crashed holds it no longer');
        self::assertSame(1, $runs);
    }

    public function testATaskStillRunningPastItsHoldIsNotStartedAgain(): void
    {
        $runs = 0;
        $tasks = new Tasks(self::$db, $this->app->log, [
            'daily' => ['label' => 'Daily', 'every' => 86400, 'run' => function () use (&$runs): void {
                $runs++;
            }],
        ]);
        // A long backup on another connection: its table hold has ended, its lock has not.
        $other = Database::connect(self::databaseConfig());
        self::assertTrue($other->lock('lumos_task_' . substr(md5('daily'), 0, 12)));
        $now = 1_800_000_000;
        self::$db->insert('tasks', ['name' => 'daily', 'running_until' => gmdate('Y-m-d H:i:s', $now - 1)]);

        self::assertSame([], $tasks->run('cron', $now));
        self::assertSame(0, $runs);
        $other->unlock('lumos_task_' . substr(md5('daily'), 0, 12));
        self::assertSame(['daily' => null], $tasks->run('cron', $now));
        self::assertSame(1, $runs);
    }

    public function testCronRunsTheTasksAndModulesAddTheirs(): void
    {
        $runs = 0;
        $this->app->events->addFilter('tasks', static function (array $tasks) use (&$runs): array {
            return $tasks + [
                'module.report' => ['label' => 'Report', 'every' => 300, 'run' => function () use (&$runs): void {
                    $runs++;
                }],
                'too-often' => ['label' => 'Too often', 'every' => 1, 'run' => static fn () => null],
                'Not a name' => ['label' => 'Bad', 'every' => 300, 'run' => static fn () => null],
            ];
        });

        // Not every day here: the test would back up the uploads folder of this checkout.
        $this->app->settings()->set('backups.daily', false);
        self::assertSame([
            'search', 'integrity', 'privacy', 'links', 'schedule', 'images', 'backup', 'module.report',
        ], array_keys($this->app->tasks()->all()));
        self::assertSame(0, $this->app->console(['index.php', 'tasks']));
        self::assertSame(1, $runs);
        self::assertSame('cron', $this->app->tasks()->report()['search']['started_by']);
    }
}
