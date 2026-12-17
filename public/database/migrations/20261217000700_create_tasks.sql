-- When each scheduled task last ran, what started it (cron or a visit) and
-- what failed, if anything. A run holds the task until running_until, so two
-- starts at once do not run it twice (Tasks).
-- Summary: Scheduled tasks run on time, started by cron or, without it, by visits.
CREATE TABLE tasks (
    name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    ran_at DATETIME NULL,
    started_by VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    error VARCHAR(500) NULL,
    running_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
