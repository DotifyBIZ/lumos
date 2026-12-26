<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * The site's health as a few plain checks, each good, a warning or a problem: the admin screen (Admin\HealthController)
 * and Nox (NoxController::site) read the same answer. The thresholds are the constants; state() and ageState() hold
 * the rules, so they can be tested without a site.
 */
final class SiteHealth
{
    public const GOOD = 'good';

    public const WARNING = 'warning';

    public const PROBLEM = 'problem';

    /** Free disk, in bytes, below which the state is a warning or a problem. */
    public const DISK_WARNING = 500 * 1048576;

    public const DISK_PROBLEM = 100 * 1048576;

    /** Age in seconds of the last backup, from which the state is a warning or a problem. */
    public const BACKUP_WARNING = 86400;

    public const BACKUP_PROBLEM = 7 * 86400;

    /** The same for the last run of any task. */
    public const TASK_WARNING = 3600;

    public const TASK_PROBLEM = 86400;

    /** The same for the last mail test. */
    public const MAIL_WARNING = 30 * 86400;

    public const MAIL_PROBLEM = 90 * 86400;

    /** Failed sign-ins in the last 24 hours, from which the state is a warning or a problem. */
    public const SIGN_INS_WARNING = 10;

    public const SIGN_INS_PROBLEM = 50;

    /** Where the last mail test is recorded (Admin\MailController::test). */
    public const MAIL_TESTED = 'mail.tested';

    public function __construct(private readonly App $app)
    {
    }

    /**
     * The state of a figure where lower is worse: free disk.
     */
    public static function state(?int $value, int $warning, int $problem): string
    {
        return match (true) {
            $value === null => self::GOOD,
            $value < $problem => self::PROBLEM,
            $value < $warning => self::WARNING,
            default => self::GOOD,
        };
    }

    /** The state of a figure where higher is worse, an age or a count; null is "never", a problem. */
    public static function ageState(?int $value, int $warning, int $problem): string
    {
        return match (true) {
            $value === null || $value >= $problem => self::PROBLEM,
            $value >= $warning => self::WARNING,
            default => self::GOOD,
        };
    }

    /**
     * Each check: its state and its value. A time is a Unix time, null when it never happened; the disk is bytes,
     * null when the host does not say; the off-site copy is the time of the last copy, null before one or with none set;
     * the page cache is the pages kept, null when it is off; the migrations are those pending, or the error of a database
     * change that failed (App::migrate).
     *
     * @return array<string, array{state: string, value: int|string|null}>
     */
    public function checks(int $now): array
    {
        $app = $this->app;
        $db = $app->db();
        $free = @disk_free_space($app->root . '/storage');
        $free = $free === false ? null : (int) $free;
        $backups = $app->backups()->all();
        $backup = $backups === [] ? null : $backups[0]['time'];
        $ran = array_filter(array_map(
            static fn (array $task): int => $task['ran_at'] === null ? 0 : (int) strtotime($task['ran_at'] . ' UTC'),
            $app->tasks()->report(),
        ));
        $copy = $app->remoteCopy();
        $sent = $copy->result();
        $task = $ran === [] ? null : max($ran);
        $failing = (int) $db->value('SELECT COUNT(*) FROM tasks WHERE error IS NOT NULL') > 0;
        $mail = $app->settings()->get(self::MAIL_TESTED);
        $mailAt = is_array($mail) && is_int($mail['at'] ?? null) ? $mail['at'] : null;
        $mailOk = is_array($mail) && ($mail['ok'] ?? false) === true;
        $signIns = (int) $db->value(
            'SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0 AND created_at >= ?',
            [gmdate('Y-m-d H:i:s', $now - 86400)],
        );
        $pending = count($app->pendingMigrations());
        $failed = $app->settings()->get(App::MIGRATION_FAILED);
        $folder = $app->root . '/storage/cache/pages';
        $pages = $app->pageCache === null ? null : count(glob($folder . '/*.json') ?: []);

        return [
            'php' => ['state' => self::GOOD, 'value' => PHP_VERSION],
            'database' => ['state' => self::GOOD, 'value' => (string) $db->value('SELECT VERSION()')],
            'disk' => ['state' => self::state($free, self::DISK_WARNING, self::DISK_PROBLEM), 'value' => $free],
            'backup' => [
                'state' => self::ageState($backup === null ? null : $now - $backup, self::BACKUP_WARNING, self::BACKUP_PROBLEM),
                'value' => $backup,
            ],
            'offsite' => [
                'state' => match (true) {
                    $copy->target() === '' => self::GOOD,
                    $sent === null => self::WARNING,
                    default => $sent['ok'] ? self::GOOD : self::PROBLEM,
                },
                'value' => $sent['at'] ?? null,
            ],
            'task' => [
                'state' => $failing
                    ? self::PROBLEM
                    : self::ageState($task === null ? null : $now - $task, self::TASK_WARNING, self::TASK_PROBLEM),
                'value' => $task,
            ],
            'mail' => [
                'state' => match (true) {
                    $mailAt === null => self::WARNING,
                    !$mailOk => self::PROBLEM,
                    default => self::ageState($now - $mailAt, self::MAIL_WARNING, self::MAIL_PROBLEM),
                },
                'value' => $mailAt,
            ],
            'cache' => [
                'state' => $pages !== null && is_dir($folder) && !is_writable($folder) ? self::PROBLEM : self::GOOD,
                'value' => $pages,
            ],
            'sign_ins' => ['state' => self::ageState($signIns, self::SIGN_INS_WARNING, self::SIGN_INS_PROBLEM), 'value' => $signIns],
            'migrations' => [
                'state' => $pending === 0 && !is_array($failed) ? self::GOOD : self::PROBLEM,
                'value' => is_array($failed) ? (string) ($failed['message'] ?? '') : $pending,
            ],
            // GD makes the smaller copies of images (Media::makeCopies) and keeps them as WebP (Media::webp); without WebP
            // they stay as uploaded, and without GD pages send the originals.
            'images' => function_exists('imagecreatetruecolor')
                ? [
                    'state' => function_exists('imagewebp') ? self::GOOD : self::WARNING,
                    'value' => implode(' · ', array_filter([
                        'GD ' . (string) (gd_info()['GD Version'] ?? ''),
                        function_exists('imagewebp') ? 'WebP' : '',
                        Media\Media::readsHeic() ? 'HEIC' : '',
                    ])),
                ]
                : ['state' => self::WARNING, 'value' => null],
        ];
    }
}
