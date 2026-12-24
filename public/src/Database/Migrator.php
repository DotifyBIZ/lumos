<?php

declare(strict_types=1);

namespace Dotify\Lumos\Database;

/**
 * Applies the numbered .sql files of the core and of each enabled module, once
 * each, in file-name order. Migrations only move forward. MySQL commits every
 * schema change on its own, so how many statements of a file ran is kept as
 * each one succeeds: a file that failed halfway goes on where it stopped when it
 * is run again, and is recorded once all of it ran.
 */
final class Migrator
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Migration files not applied yet.
     *
     * @param array<string, string> $sources version prefix => directory ("" is the core)
     * @return array<string, string> version => file path
     */
    public function pending(array $sources): array
    {
        $this->ensureTable();
        $applied = array_flip(array_map('strval', array_column(
            $this->db->all('SELECT version FROM schema_migrations'),
            'version',
        )));

        $pending = [];
        foreach ($sources as $prefix => $directory) {
            foreach (self::files($directory) as $name => $file) {
                $version = $prefix === '' ? $name : $prefix . ':' . $name;
                if (!isset($applied[$version])) {
                    $pending[$version] = $file;
                }
            }
        }

        return $pending;
    }

    /**
     * @param array<string, string> $sources version prefix => directory ("" is the core)
     * @return list<string> the versions applied by this call
     */
    public function migrate(array $sources): array
    {
        $pending = $this->pending($sources);
        if ($pending === []) {
            return [];
        }
        $this->db->run(
            'CREATE TABLE IF NOT EXISTS schema_migration_progress (
                version VARCHAR(190) NOT NULL PRIMARY KEY,
                statements INT UNSIGNED NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
        $progress = array_column($this->db->all('SELECT version, statements FROM schema_migration_progress'), 'statements', 'version');

        $done = [];
        foreach ($pending as $version => $file) {
            $ran = (int) ($progress[$version] ?? 0);
            foreach (self::splitStatements((string) file_get_contents($file)) as $index => $statement) {
                if ($index < $ran) {
                    continue;
                }
                $this->db->run($statement);
                $this->db->run(
                    'INSERT INTO schema_migration_progress (version, statements) VALUES (?, ?) ON DUPLICATE KEY UPDATE statements = ?',
                    [$version, $index + 1, $index + 1],
                );
            }
            $this->db->insert('schema_migrations', ['version' => $version, 'applied_at' => Database::now()]);
            $this->db->delete('schema_migration_progress', ['version' => $version]);
            $done[] = $version;
        }

        return $done;
    }

    /**
     * The .sql files of a directory, sorted by name.
     *
     * @return array<string, string> file name without extension => path
     */
    public static function files(string $directory): array
    {
        $files = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $named = [];
        foreach ($files as $file) {
            $named[basename($file, '.sql')] = $file;
        }

        return $named;
    }

    /**
     * What a migration changes, in a line an administrator understands: its
     * "-- Summary:" comment, which public/lang translates. Null without one.
     */
    public static function summary(string $file): ?string
    {
        return preg_match('/^-- Summary: (.+)$/m', (string) file_get_contents($file), $match) === 1 ? trim($match[1]) : null;
    }

    /**
     * Splits a file into statements on semicolons outside quoted strings and
     * comments. Line comments ("-- " and "#") are dropped; block comments are
     * kept as they are, so MySQL still sees its "/*!" version hints.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $quote = null;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                $buffer .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $buffer .= $sql[++$i];
                } elseif ($char === $quote) {
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $buffer .= $sql[++$i];
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            $lineComment = $char === '#'
                || ($char === '-' && ($sql[$i + 1] ?? '') === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true));
            if ($lineComment) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                $buffer .= "\n";
                continue;
            }

            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $buffer .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $buffer .= $char;
                continue;
            }

            if ($char === ';') {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    private function ensureTable(): void
    {
        $this->db->run(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(190) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }
}
