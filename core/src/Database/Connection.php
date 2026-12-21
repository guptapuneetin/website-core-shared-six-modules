<?php

declare(strict_types=1);

namespace Platform\Core\Database;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * A thin, deliberate wrapper over PDO.
 *
 * Deliberate because the alternative — handing PDO around directly — is what leads to
 * string-built SQL. Every method here takes bound parameters, and there is no method that
 * accepts a fragment of SQL assembled from user input. Where a caller genuinely needs a
 * dynamic column or direction (sorting a table, say), it passes through an allow-list,
 * because that is the only safe way: identifiers cannot be bound as parameters.
 *
 * SQLite and MySQL are both first-class. SQLite needs no server and is the right default
 * for a single-site install; MySQL is what a shared host usually offers and what a client
 * with several users should be on. Everything below is written to behave the same on both,
 * and the test suite runs against SQLite.
 */
final class Connection
{
    private PDO $pdo;

    private function __construct(PDO $pdo, private readonly string $driver)
    {
        $this->pdo = $pdo;
    }

    /**
     * Open a connection from a configuration array.
     *
     * @param array{driver?:string,database?:string,host?:string,port?:int|string,
     *              username?:string,password?:string,charset?:string} $config
     */
    public static function open(array $config): self
    {
        $driver = strtolower((string)($config['driver'] ?? 'sqlite'));

        if ($driver === 'sqlite') {
            $path = (string)($config['database'] ?? '');
            if ($path === '') {
                throw new RuntimeException('No SQLite database path was configured.');
            }
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException("The database directory could not be created: {$dir}");
                }
            }
            $pdo = new PDO('sqlite:' . $path, null, null, self::options());
            // Foreign keys are off by default in SQLite, which quietly turns every
            // "on delete cascade" in the migrations into a no-op.
            $pdo->exec('PRAGMA foreign_keys = ON');
            // Write-ahead logging lets a reader work while a writer commits. On a shared
            // host with one web process this matters less, but it costs nothing.
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');

            return new self($pdo, 'sqlite');
        }

        if ($driver === 'mysql') {
            $charset = (string)($config['charset'] ?? 'utf8mb4');
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                (string)($config['host'] ?? '127.0.0.1'),
                (int)($config['port'] ?? 3306),
                (string)($config['database'] ?? ''),
                $charset
            );
            try {
                $pdo = new PDO($dsn, (string)($config['username'] ?? ''), (string)($config['password'] ?? ''), self::options());
            } catch (PDOException $e) {
                // The message carries the DSN, and the DSN carries the database name and
                // host. Those belong in a log, not in anything a visitor might see.
                throw new RuntimeException('The database connection failed. Check the credentials in config.', 0, $e);
            }
            // Without this, MySQL silently truncates oversized values and accepts
            // '0000-00-00' as a date, so a bug becomes bad data instead of an error.
            $pdo->exec("SET sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

            return new self($pdo, 'mysql');
        }

        throw new RuntimeException("Unsupported database driver: {$driver}");
    }

    /** @return array<int,mixed> */
    private static function options(): array
    {
        return [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Real prepared statements, not strings interpolated by the driver.
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ];
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<string|int,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st;
    }

    /**
     * Every row.
     *
     * @param array<string|int,mixed> $params
     * @return list<array<string,mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * The first row, or null. Null rather than false, so a caller cannot mistake a missing
     * row for a row of falsy values.
     *
     * @param array<string|int,mixed> $params
     * @return array<string,mixed>|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string|int,mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();

        return $v === false ? null : $v;
    }

    /**
     * Insert and return the new id.
     *
     * @param array<string,mixed> $data column => value
     */
    public function insert(string $table, array $data): int
    {
        if ($data === []) {
            throw new RuntimeException('Nothing to insert.');
        }
        $cols = array_keys($data);
        self::assertIdentifiers($table, $cols);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quote($table),
            implode(', ', array_map([$this, 'quote'], $cols)),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        $this->run($sql, array_values($data));

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Update rows matching a where clause, and return how many changed.
     *
     * @param array<string,mixed> $data  column => value
     * @param array<string,mixed> $where column => value, combined with AND
     */
    public function update(string $table, array $data, array $where): int
    {
        if ($data === [] || $where === []) {
            // An update with no where clause changes the whole table. That is almost never
            // what the caller meant, so it is an error rather than a silent catastrophe.
            throw new RuntimeException('An update needs both values and a where clause.');
        }
        self::assertIdentifiers($table, [...array_keys($data), ...array_keys($where)]);
        $set = implode(', ', array_map(fn($c) => $this->quote($c) . ' = ?', array_keys($data)));
        $cond = implode(' AND ', array_map(fn($c) => $this->quote($c) . ' = ?', array_keys($where)));
        $st = $this->run(
            sprintf('UPDATE %s SET %s WHERE %s', $this->quote($table), $set, $cond),
            [...array_values($data), ...array_values($where)]
        );

        return $st->rowCount();
    }

    /**
     * Delete rows matching a where clause, and return how many went.
     *
     * @param array<string,mixed> $where column => value, combined with AND
     */
    public function delete(string $table, array $where): int
    {
        if ($where === []) {
            throw new RuntimeException('A delete needs a where clause.');
        }
        self::assertIdentifiers($table, array_keys($where));
        $cond = implode(' AND ', array_map(fn($c) => $this->quote($c) . ' = ?', array_keys($where)));

        return $this->run(
            sprintf('DELETE FROM %s WHERE %s', $this->quote($table), $cond),
            array_values($where)
        )->rowCount();
    }

    /**
     * Run a closure inside a transaction, committing on return and rolling back on throw.
     *
     * Nested calls join the outer transaction rather than starting a second one, because
     * neither driver supports real nesting and a nested commit would otherwise end the
     * outer transaction early.
     *
     * @template T
     * @param callable(self):T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $work($this);
        }
        $this->pdo->beginTransaction();
        try {
            $result = $work($this);
            // Guarded, because MySQL commits the open transaction implicitly as soon as the
            // closure runs any DDL — CREATE TABLE, CREATE INDEX, ALTER. By the time control
            // returns here there is nothing left to commit, and an unguarded commit() throws
            // "There is no active transaction", failing work that in fact succeeded.
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Whether this driver can roll back schema changes.
     *
     * False on MySQL, where DDL commits implicitly. It is worth asking before assuming a
     * migration is all-or-nothing: on MySQL it is not, which is why migrations must be
     * written to be safely re-runnable (CREATE TABLE IF NOT EXISTS, ensureIndex) rather than
     * relying on a rollback that will not happen.
     */
    public function hasTransactionalSchema(): bool
    {
        return $this->driver === 'sqlite';
    }

    /**
     * Create an index unless it already exists.
     *
     * This exists because `CREATE INDEX IF NOT EXISTS` is SQLite syntax that MySQL rejects
     * outright, so a migration written that way does not merely behave differently on MySQL —
     * it fails, and the package cannot be installed there at all. Existence is checked first
     * and the index created with plain, portable syntax.
     *
     * @param list<string> $columns
     */
    public function ensureIndex(string $table, string $name, array $columns, bool $unique = false): void
    {
        if ($columns === []) {
            throw new RuntimeException("Index {$name} needs at least one column.");
        }
        self::assertIdentifiers($table, [...$columns, $name]);

        if ($this->indexExists($table, $name)) {
            return;
        }

        $this->run(sprintf(
            'CREATE %sINDEX %s ON %s (%s)',
            $unique ? 'UNIQUE ' : '',
            $this->quote($name),
            $this->quote($table),
            implode(', ', array_map([$this, 'quote'], $columns))
        ));
    }

    public function indexExists(string $table, string $name): bool
    {
        if ($this->driver === 'sqlite') {
            // Index names are database-wide in SQLite, so the table is not part of the test.
            return $this->value(
                "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?",
                [$name]
            ) !== null;
        }

        // In MySQL an index name is scoped to its table, so both are needed.
        return $this->value(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$table, $name]
        ) !== null;
    }

    public function tableExists(string $table): bool
    {
        if ($this->driver === 'sqlite') {
            return $this->value(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?",
                [$table]
            ) !== null;
        }

        return $this->value(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        ) !== null;
    }

    /** Quote an identifier for the current driver. */
    public function quote(string $identifier): string
    {
        self::assertIdentifiers($identifier, []);

        return $this->driver === 'mysql' ? '`' . $identifier . '`' : '"' . $identifier . '"';
    }

    /**
     * Identifiers cannot be bound as parameters, so any table or column name reaching SQL
     * is checked against a strict pattern first. Callers pass literals; this guards the
     * case where one day somebody passes a request value instead.
     *
     * @param list<string> $columns
     */
    private static function assertIdentifiers(string $table, array $columns): void
    {
        foreach ([$table, ...$columns] as $name) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new RuntimeException("Unsafe SQL identifier: {$name}");
            }
        }
    }
}
