<?php

declare(strict_types=1);

namespace Dotify\Lumos\Database;

use PDO;
use PDOStatement;

/**
 * The connection to MySQL or MariaDB. Every query binds its values; table and
 * column names that come from code are checked against a strict pattern.
 * Times are stored in UTC.
 */
final class Database
{
    private const IDENTIFIER = '/^[a-z_][a-z0-9_]*$/';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{host?: string, port?: int|string, name?: string, user?: string, password?: string, socket?: string} $config
     */
    public static function connect(array $config): self
    {
        $socket = (string) ($config['socket'] ?? '');
        $dsn = $socket !== ''
            ? 'mysql:unix_socket=' . $socket
            : 'mysql:host=' . ($config['host'] ?? 'localhost') . ';port=' . (int) ($config['port'] ?? 3306);
        $dsn .= ';dbname=' . ($config['name'] ?? '') . ';charset=utf8mb4';

        $pdo = new PDO($dsn, (string) ($config['user'] ?? ''), (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<string|int, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : ':' . ltrim($key, ':'),
                $value,
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string|int, mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $this->assertIdentifiers([$table, ...$columns]);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)),
        );
        $this->run($sql, $data);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where equality conditions joined with AND
     */
    public function update(string $table, array $data, array $where): int
    {
        if ($data === [] || $where === []) {
            return 0;
        }
        $this->assertIdentifiers([$table, ...array_keys($data), ...array_keys($where)]);
        $params = [];
        $set = [];
        foreach ($data as $column => $value) {
            $set[] = $column . ' = :set_' . $column;
            $params['set_' . $column] = $value;
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', $table, implode(', ', $set), $this->whereClause($where, $params));

        return $this->run($sql, $params)->rowCount();
    }

    /** @param array<string, mixed> $where equality conditions joined with AND */
    public function delete(string $table, array $where): int
    {
        if ($where === []) {
            return 0;
        }
        $this->assertIdentifiers([$table, ...array_keys($where)]);
        $params = [];
        $sql = sprintf('DELETE FROM %s WHERE %s', $table, $this->whereClause($where, $params));

        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Takes a named lock, waiting up to $wait seconds: false when another request still holds it. Lock names are
     * server-wide, so the name carries this database's, and sites that share a MySQL server never wait for each other.
     */
    public function lock(string $name, int $wait = 0): bool
    {
        return (int) $this->value("SELECT GET_LOCK(CONCAT(?, ':', MD5(IFNULL(DATABASE(), ''))), ?)", [$name, $wait]) === 1;
    }

    public function unlock(string $name): void
    {
        $this->value("SELECT RELEASE_LOCK(CONCAT(?, ':', MD5(IFNULL(DATABASE(), ''))))", [$name]);
    }

    /** UTC now, formatted for a DATETIME column. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $where
     * @param array<string, mixed> $params filled with the bound values
     */
    private function whereClause(array $where, array &$params): string
    {
        $parts = [];
        foreach ($where as $column => $value) {
            if ($value === null) {
                $parts[] = $column . ' IS NULL';
                continue;
            }
            $parts[] = $column . ' = :where_' . $column;
            $params['where_' . $column] = $value;
        }

        return implode(' AND ', $parts);
    }

    /** @param list<string> $names */
    private function assertIdentifiers(array $names): void
    {
        foreach ($names as $name) {
            if (preg_match(self::IDENTIFIER, $name) !== 1) {
                throw new \InvalidArgumentException('Not a valid SQL identifier: ' . $name);
            }
        }
    }
}
