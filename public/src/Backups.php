<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Security\Crypto;
use PDO;

/**
 * Backups of the site: one zip holding the database as SQL, one statement a line, and the uploaded files. They are
 * kept in storage/backups, where a backup copied over FTP shows too. A restore puts the database and the files back
 * as they were; on an install with another app key, what was encrypted with the old one cannot be read and is
 * dropped: secret settings, authenticator apps, recovery codes and passkeys (whose handle is keyed). Passwords
 * keep working. The site's address stays this install's. A restore that fails leaves the database as it was, and a
 * backup and a restore never run at the same time.
 */
final class Backups
{
    /** How many backups are kept here; the oldest go first. */
    public const KEEP = 7;

    /** A backup's name, as Lumos writes it or as someone names one they upload. */
    public const NAME = '[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.zip';

    private const MANIFEST = 'manifest.json';

    private const SQL = 'database.sql';

    /** Rows in one INSERT, and roughly the most bytes, so a line stays small enough to read and run. */
    private const ROWS = 200;

    private const BYTES = 1_000_000;

    /** A name as the dump quotes it. */
    private const NAME_SQL = '`(?:[^`]|``)+`';

    /** A foreign key as SHOW CREATE TABLE writes it. */
    private const FOREIGN_KEY = 'CONSTRAINT ' . self::NAME_SQL . ' FOREIGN KEY \([^)]*\) REFERENCES (?:' . self::NAME_SQL . '\.)?'
        . self::NAME_SQL . ' \([^)]*\)(?: ON (?:DELETE|UPDATE) (?:RESTRICT|CASCADE|SET NULL|NO ACTION|SET DEFAULT))*';

    /** A restore loads the backup into tables named with this prefix, and moves the tables they replace to OLD. */
    private const LOADING = '_restore_';

    private const OLD = '_old_';

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly string $directory,
        private readonly string $uploads,
        private readonly string $migrations,
    ) {
    }

    /** @return list<array{name: string, size: int, time: int}> the backups kept here, the newest first */
    public function all(): array
    {
        $backups = [];
        foreach (glob($this->directory . '/*.zip') ?: [] as $file) {
            if (preg_match('/^' . self::NAME . '$/', basename($file)) === 1) {
                $backups[] = ['name' => basename($file), 'size' => (int) filesize($file), 'time' => (int) filemtime($file)];
            }
        }
        usort($backups, static fn (array $a, array $b): int => $b['time'] <=> $a['time'] ?: strcmp($b['name'], $a['name']));

        return $backups;
    }

    /** The file of a backup kept here, or null. */
    public function file(string $name): ?string
    {
        $file = $this->directory . '/' . $name;

        return preg_match('/^' . self::NAME . '$/', $name) === 1 && is_file($file) ? $file : null;
    }

    /**
     * Backs up the database and the uploaded files now, keeps the newest few (and $spare, about to be restored),
     * and returns the new backup's name.
     */
    public function create(int $now, string $spare = ''): string
    {
        return $this->exclusively(fn (): string => $this->write($now, $spare));
    }

    private function write(int $now, string $spare): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new Exceptions\LumosException('The backups folder cannot be created.');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $name = 'lumos-' . gmdate('Ymd-His', $now) . '-' . bin2hex(random_bytes(3)) . '.zip';
        $sql = (string) tempnam(sys_get_temp_dir(), 'lumos-sql');
        $part = $this->directory . '/' . $name . '.part';
        try {
            $this->dump($sql);
            $zip = new \ZipArchive();
            if ($zip->open($part, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new Exceptions\LumosException('The backup cannot be written.');
            }
            $zip->addFromString(self::MANIFEST, (string) json_encode([
                'lumos' => 'backup',
                'format' => 1,
                'version' => App::VERSION,
                'created_at' => gmdate('Y-m-d H:i:s', $now),
                'schema' => $this->schema(),
                'key' => $this->keyId(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $zip->addFile($sql, self::SQL);
            foreach ($this->uploadedFiles() as $relative) {
                $zip->addFile($this->uploads . '/' . $relative, 'uploads/' . $relative);
            }
            if (!$zip->close()) {
                throw new Exceptions\LumosException('The backup cannot be written.');
            }
            rename($part, $this->directory . '/' . $name);
        } finally {
            @unlink($sql);
            @unlink($part);
        }
        foreach (array_slice($this->all(), self::KEEP) as $old) {
            if ($old['name'] !== $spare) {
                @unlink($this->directory . '/' . $old['name']);
            }
        }

        return $name;
    }

    public function delete(string $name): bool
    {
        $file = $this->file($name);

        return $file !== null && @unlink($file);
    }

    /** Keeps an uploaded backup here, once it reads as one. Returns its name. */
    public function keep(string $uploaded, string $name): string
    {
        $this->open($uploaded)->close();
        $name = preg_match('/^' . self::NAME . '$/', $name) === 1 ? $name : 'uploaded-' . gmdate('Ymd-His') . '.zip';
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new Exceptions\LumosException('The backups folder cannot be created.');
        }
        if (!@copy($uploaded, $this->directory . '/' . $name)) {
            throw new Exceptions\LumosException('The backup cannot be written.');
        }

        return $name;
    }

    /**
     * Puts the database and the uploaded files back as the backup holds them. Returns whether what was encrypted
     * with another app key was dropped.
     */
    public function restore(string $name): bool
    {
        $file = $this->file($name) ?? throw new ValidationException(['backup' => 'This backup is not here.']);
        $zip = $this->open($file);
        $manifest = json_decode((string) $zip->getFromName(self::MANIFEST), true);
        // Only a core version says which Lumos made it; a backup from before 0.2.1 may name a module's ("key:version").
        $schema = is_array($manifest) && is_string($manifest['schema'] ?? null) ? $manifest['schema'] : '';
        if (!str_contains($schema, ':') && strcmp($schema, $this->latestMigration()) > 0) {
            throw new ValidationException(['backup' => 'This backup was made by a newer Lumos. Update this site first.']);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        return $this->exclusively(fn (): bool => $this->put($zip, $manifest));
    }

    /** Puts back what restore() has checked. */
    private function put(\ZipArchive $zip, mixed $manifest): bool
    {
        // The address belongs to this install, not to the content: a backup from another host keeps this one's.
        $address = $this->db->value("SELECT value FROM settings WHERE name = 'site.url'");
        $this->replaceDatabase($zip);
        if (is_string($address)) {
            $this->db->run(
                "INSERT INTO settings (name, value, updated_at) VALUES ('site.url', ?, UTC_TIMESTAMP())"
                . ' ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$address],
            );
        }

        $this->clearUploads();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (!str_starts_with($entry, 'uploads/') || str_ends_with($entry, '/')) {
                continue;
            }
            $target = $this->uploads . '/' . substr($entry, strlen('uploads/'));
            if (!is_dir(dirname($target))) {
                @mkdir(dirname($target), 0775, true);
            }
            $from = $zip->getStream($entry);
            $to = @fopen($target, 'wb');
            if ($from !== false && $to !== false) {
                stream_copy_to_stream($from, $to);
            }
            is_resource($from) && fclose($from);
            is_resource($to) && fclose($to);
        }
        $zip->close();

        $sameKey = is_array($manifest) && ($manifest['key'] ?? null) === $this->keyId();
        if (!$sameKey) {
            $this->dropUnreadable();
        }

        return !$sameKey;
    }

    /**
     * Loads the backup's tables under other names, swaps them in with one RENAME TABLE, which happens whole or not
     * at all, and drops the tables they replace. Until the swap the site's own tables are not touched, so a statement
     * that fails, a damaged backup or a process stopped halfway leaves them as they were.
     */
    private function replaceDatabase(\ZipArchive $zip): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            // What a restore stopped halfway left behind.
            $this->dropLeftovers();
            try {
                $keys = $this->load($zip);
                $swap = [];
                foreach ($this->tables() as $table) {
                    $swap[] = $table . ' TO ' . self::prefixed(self::OLD, $table);
                }
                foreach (array_keys($keys) as $table) {
                    $swap[] = self::prefixed(self::LOADING, $table) . ' TO ' . $table;
                }
                $pdo->exec('RENAME TABLE ' . implode(', ', $swap));
            } catch (\Throwable $exception) {
                $this->dropLeftovers();
                throw $exception;
            }
            $this->dropLeftovers();
            // A foreign key's name is unique in the whole database, so the keys come back once the old tables are gone.
            foreach ($keys as $table => $foreign) {
                if ($foreign !== []) {
                    $pdo->exec('ALTER TABLE ' . $table . ' ADD ' . implode(', ADD ', $foreign));
                }
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /**
     * Runs the backup's SQL into tables named with the LOADING prefix, without their foreign keys. Only the
     * statements a backup is written with are run, so none reaches the site's own tables.
     *
     * @return array<string, list<string>> each table loaded, quoted, with its foreign keys
     */
    private function load(\ZipArchive $zip): array
    {
        $refused = new ValidationException(['backup' => 'This is not a Lumos backup.']);
        $sql = $zip->getStream(self::SQL);
        if ($sql === false) {
            throw $refused;
        }
        $pdo = $this->db->pdo();
        $keys = [];
        $read = 0;
        try {
            while (($line = fgets($sql)) !== false) {
                $read += strlen($line);
                $line = rtrim($line, "\r\n");
                if ($line === '' || $line === 'SET NAMES utf8mb4;') {
                    continue;
                }
                if (preg_match('/^(CREATE TABLE|INSERT INTO) (' . self::NAME_SQL . ') /', $line, $match) !== 1) {
                    throw $refused;
                }
                [, $statement, $table] = $match;
                if ($statement === 'CREATE TABLE') {
                    preg_match_all('/' . self::FOREIGN_KEY . '/', $line, $foreign);
                    $keys[$table] = $foreign[0];
                    $line = (string) preg_replace('/,\s*' . self::FOREIGN_KEY . '/', '', $line);
                } elseif (!isset($keys[$table])) {
                    throw $refused;
                }
                $pdo->exec($statement . ' ' . self::prefixed(self::LOADING, $table) . substr($line, strlen($statement . ' ' . $table)));
            }
        } finally {
            fclose($sql);
        }
        // A damaged zip stops short: what was read is not the whole database.
        if ($keys === [] || $read !== ($zip->statName(self::SQL)['size'] ?? -1)) {
            throw $refused;
        }

        return $keys;
    }

    /** Drops the tables a restore works with: those it loads into, and those it has replaced. */
    private function dropLeftovers(): void
    {
        foreach ($this->tables(true) as $table) {
            $this->db->pdo()->exec('DROP TABLE ' . $table);
        }
    }

    /** A quoted name with a prefix: "`name`" becomes "`_old_name`". */
    private static function prefixed(string $prefix, string $table): string
    {
        return '`' . $prefix . substr($table, 1);
    }

    /**
     * Runs $work under the lock a backup and a restore share, so neither starts while the other runs.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function exclusively(callable $work): mixed
    {
        if (!$this->db->lock('lumos_backup')) {
            throw new ValidationException(['backup' => 'A backup or a restore is already running. Try again in a few minutes.']);
        }
        try {
            return $work();
        } finally {
            $this->db->unlock('lumos_backup');
        }
    }

    /**
     * Opens a zip that reads as a Lumos backup: a manifest, the database, and uploaded files whose names stay inside
     * the uploads folder and do not start with a dot, so one cannot replace its rules or reach another folder.
     */
    private function open(string $file): \ZipArchive
    {
        $zip = new \ZipArchive();
        $refused = new ValidationException(['backup' => 'This is not a Lumos backup.']);
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw $refused;
        }
        $manifest = json_decode((string) $zip->getFromName(self::MANIFEST), true);
        if (!is_array($manifest) || ($manifest['lumos'] ?? null) !== 'backup' || $zip->locateName(self::SQL) === false) {
            $zip->close();
            throw $refused;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (in_array($entry, [self::MANIFEST, self::SQL, 'uploads/'], true)) {
                continue;
            }
            if (!self::safeUpload($entry)) {
                $zip->close();
                throw $refused;
            }
        }

        return $zip;
    }

    /** An entry under uploads/ made of plain names: no "..", no empty part, none starting with a dot, no backslash. */
    private static function safeUpload(string $entry): bool
    {
        if (!str_starts_with($entry, 'uploads/') || str_contains($entry, '\\') || str_contains($entry, "\0")) {
            return false;
        }
        $parts = explode('/', rtrim(substr($entry, strlen('uploads/')), '/'));
        foreach ($parts as $part) {
            if ($part === '' || str_starts_with($part, '.') || str_contains($part, ':')) {
                return false;
            }
        }

        return true;
    }

    /** Writes every table, its rows included, as SQL with one statement a line, as they all were at one moment. */
    private function dump(string $file): void
    {
        $pdo = $this->db->pdo();
        $out = fopen($file, 'wb') ?: throw new Exceptions\LumosException('The backup cannot be written.');
        fwrite($out, "SET NAMES utf8mb4;\n");
        $quote = static fn (mixed $value): string => match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            is_float($value) => var_export($value, true),
            // Bytes that are not text, such as a hash, are written as hex.
            !mb_check_encoding((string) $value, 'UTF-8') => '0x' . bin2hex((string) $value),
            default => (string) $pdo->quote((string) $value),
        };
        // One snapshot for every table, so rows written meanwhile never leave the backup half old and half new.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $this->dumpTables($out, $quote);
        } finally {
            $pdo->exec('COMMIT');
            fclose($out);
        }
    }

    /**
     * @param resource $out
     * @param \Closure(mixed): string $quote
     */
    private function dumpTables($out, \Closure $quote): void
    {
        foreach ($this->tables() as $name) {
            $create = array_values($this->db->one('SHOW CREATE TABLE ' . $name) ?? [])[1] ?? '';
            fwrite($out, str_replace(["\r", "\n"], ' ', (string) $create) . ";\n");
            $rows = [];
            $bytes = 0;
            // ponytail: rows are read through a buffered query, so one table is held in memory while it is written.
            $select = $this->db->run('SELECT * FROM ' . $name);
            while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
                $line = '(' . implode(',', array_map($quote, $row)) . ')';
                $rows[] = $line;
                $bytes += strlen($line);
                if (count($rows) >= self::ROWS || $bytes >= self::BYTES) {
                    fwrite($out, 'INSERT INTO ' . $name . ' VALUES ' . implode(',', $rows) . ";\n");
                    $rows = [];
                    $bytes = 0;
                }
            }
            if ($rows !== []) {
                fwrite($out, 'INSERT INTO ' . $name . ' VALUES ' . implode(',', $rows) . ";\n");
            }
        }
    }

    /** @return list<string> the database's tables, quoted as names; with $leftovers, only those a restore works with */
    private function tables(bool $leftovers = false): array
    {
        $tables = [];
        foreach ($this->db->all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $row) {
            $name = (string) array_values($row)[0];
            if ((str_starts_with($name, self::LOADING) || str_starts_with($name, self::OLD)) === $leftovers) {
                $tables[] = '`' . str_replace('`', '``', $name) . '`';
            }
        }

        return $tables;
    }

    /** @return list<string> every uploaded file, relative to the uploads folder; its own rules are not part of it */
    private function uploadedFiles(): array
    {
        if (!is_dir($this->uploads)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            $relative = str_replace('\\', '/', substr((string) $item, strlen($this->uploads) + 1));
            if ($item instanceof \SplFileInfo && $item->isFile() && self::safeUpload('uploads/' . $relative)) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    /** Removes the uploaded files and their folders, keeping the folder's own rules (.htaccess). */
    private function clearUploads(): void
    {
        if (!is_dir($this->uploads)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $relative = str_replace('\\', '/', substr((string) $item, strlen($this->uploads) + 1));
            if (!$item instanceof \SplFileInfo || !self::safeUpload('uploads/' . $relative)) {
                continue;
            }
            $item->isDir() ? @rmdir((string) $item) : @unlink((string) $item);
        }
    }

    /** What was encrypted or keyed with another app key, and so cannot be used here. */
    private function dropUnreadable(): void
    {
        foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
            $value = json_decode((string) $row['value'], true);
            if (is_string($value) && $value !== '' && !$this->readable($value)) {
                $this->db->update('settings', ['value' => '""'], ['name' => $row['name']]);
            }
        }
        $this->db->run('UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE totp_secret IS NOT NULL');
        $this->db->run('DELETE FROM recovery_codes');
        $this->db->run('DELETE FROM passkeys');
    }

    /** Whether a stored setting is either plain or a secret this key opens. */
    private function readable(string $value): bool
    {
        if (!str_starts_with($value, 'v1:')) {
            return true;
        }
        try {
            $this->crypto->decrypt($value);

            return true;
        } catch (Exceptions\LumosException) {
            return false;
        }
    }

    /** Tells this site's app key apart from others, without saying anything about it. */
    private function keyId(): string
    {
        return bin2hex($this->crypto->hmac('backup-key', 'lumos'));
    }

    /** The newest core migration applied to the database; modules record theirs as "key:version". */
    private function schema(): string
    {
        return (string) $this->db->value("SELECT MAX(version) FROM schema_migrations WHERE version NOT LIKE '%:%'");
    }

    /** The newest migration this copy of Lumos knows. */
    private function latestMigration(): string
    {
        $names = array_map(static fn (string $file): string => basename($file, '.sql'), glob($this->migrations . '/*.sql') ?: []);

        return $names === [] ? '' : max($names);
    }
}
