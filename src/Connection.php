<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

use Closure;
use DateTimeInterface;
use PDO;
use PDOException;
use PDOStatement;
use Stringable;
use Throwable;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Exception\ConnectionException;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Exception\QueryException;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Query\Grammar\Grammar;
use ZiraPHP\Orm\Query\Grammar\MySqlGrammar;
use ZiraPHP\Orm\Query\Grammar\PostgresGrammar;
use ZiraPHP\Orm\Query\Grammar\SqliteGrammar;
use ZiraPHP\Orm\Schema\Builder as SchemaBuilder;
use ZiraPHP\Orm\Schema\Grammar\MySqlSchemaGrammar;
use ZiraPHP\Orm\Schema\Grammar\PostgresSchemaGrammar;
use ZiraPHP\Orm\Schema\Grammar\SchemaGrammar;
use ZiraPHP\Orm\Schema\Grammar\SqliteSchemaGrammar;

/**
 * A database connection, with an optional read replica.
 *
 * Both PDO handles are opened on first use. Reads go to the replica unless:
 * a write already ran on this connection (it "sticks" to the primary so the
 * caller reads its own writes; call resetStickiness() between requests), a
 * transaction is open, or the replica failed to connect, in which case reads
 * fall back to the primary for the rest of the connection's life.
 */
final class Connection
{
    public const DRIVERS = ['mysql', 'pgsql', 'sqlite'];

    private ?PDO $pdo = null;

    private ?PDO $readPdo = null;

    private bool $sticky = false;

    private bool $replicaFailed = false;

    private int $transactions = 0;

    /** @var list<Closure(QueryExecuted): void> */
    private array $listeners = [];

    private readonly Grammar $grammar;

    private readonly SchemaGrammar $schemaGrammar;

    /**
     * @param Closure(): PDO $connector Opens the primary connection.
     * @param (Closure(): PDO)|null $readConnector Opens the read replica.
     */
    public function __construct(
        private readonly Closure $connector,
        private readonly string $driver,
        private readonly ?Closure $readConnector = null,
        private readonly string $name = 'default',
    ) {
        [$this->grammar, $this->schemaGrammar] = match ($driver) {
            'mysql' => [new MySqlGrammar(), new MySqlSchemaGrammar()],
            'pgsql' => [new PostgresGrammar(), new PostgresSchemaGrammar()],
            'sqlite' => [new SqliteGrammar(), new SqliteSchemaGrammar()],
            default => throw new ConfigurationException(sprintf(
                'Unsupported database driver "%s". Use one of: %s.',
                $driver,
                implode(', ', self::DRIVERS),
            )),
        };
    }

    /** Wrap an open PDO handle; the driver is read from it. */
    public static function fromPdo(PDO $pdo, string $name = 'default', ?PDO $readPdo = null): self
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $readPdo?->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return new self(
            static fn (): PDO => $pdo,
            is_string($driver) ? $driver : '',
            $readPdo === null ? null : static fn (): PDO => $readPdo,
            $name,
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDriverName(): string
    {
        return $this->driver;
    }

    public function getQueryGrammar(): Grammar
    {
        return $this->grammar;
    }

    public function getSchemaGrammar(): SchemaGrammar
    {
        return $this->schemaGrammar;
    }

    public function getSchemaBuilder(): SchemaBuilder
    {
        return new SchemaBuilder($this);
    }

    /** Start a query on a table. */
    public function table(string|Expression $table): Builder
    {
        return (new Builder($this))->from($table);
    }

    public function query(): Builder
    {
        return new Builder($this);
    }

    /** @param list<mixed> $bindings */
    public function raw(string $sql, array $bindings = []): Expression
    {
        return new Expression($sql, $bindings);
    }

    /** @throws ConnectionException */
    public function getPdo(): PDO
    {
        if ($this->pdo === null) {
            try {
                $this->pdo = ($this->connector)();
            } catch (PDOException $e) {
                throw new ConnectionException(
                    sprintf('Cannot connect to database "%s": %s', $this->name, $e->getMessage()),
                    0,
                    $e,
                );
            }
        }

        return $this->pdo;
    }

    /** The handle reads would use right now (the primary when the replica is bypassed). */
    public function getReadPdo(): PDO
    {
        if (!$this->usesReplica()) {
            return $this->getPdo();
        }
        if ($this->readPdo === null) {
            try {
                $this->readPdo = ($this->readConnector ?? $this->connector)();
            } catch (PDOException) {
                $this->replicaFailed = true;

                return $this->getPdo();
            }
        }

        return $this->readPdo;
    }

    /** Whether the next read would go to the replica. */
    public function usesReplica(): bool
    {
        return $this->readConnector !== null && !$this->sticky && !$this->replicaFailed && $this->transactions === 0;
    }

    /** Send every later read to the primary. */
    public function stickToPrimary(): void
    {
        $this->sticky = true;
    }

    /** Let reads use the replica again, e.g. at the start of a new request. */
    public function resetStickiness(): void
    {
        $this->sticky = false;
    }

    /**
     * @return array{
     *     name: string,
     *     driver: string,
     *     replica: bool,
     *     sticky: bool,
     *     replica_failed: bool,
     *     transactions: int,
     * }
     */
    public function status(): array
    {
        return [
            'name' => $this->name,
            'driver' => $this->driver,
            'replica' => $this->readConnector !== null,
            'sticky' => $this->sticky,
            'replica_failed' => $this->replicaFailed,
            'transactions' => $this->transactions,
        ];
    }

    /**
     * @param list<mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $bindings = [], bool $useReplica = true): array
    {
        $onReplica = $useReplica && $this->usesReplica();
        $pdo = $useReplica ? $this->getReadPdo() : $this->getPdo();
        // getReadPdo() may have fallen back to the primary.
        $onReplica = $onReplica && !$this->replicaFailed;

        return $this->run($sql, $bindings, $onReplica, function () use ($pdo, $sql, $bindings): array {
            $statement = $this->prepare($pdo, $sql, $bindings);
            $statement->execute();
            $rows = [];
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }

            return $rows;
        });
    }

    /**
     * @param list<mixed> $bindings
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = [], bool $useReplica = true): ?array
    {
        return $this->select($sql, $bindings, $useReplica)[0] ?? null;
    }

    /**
     * The first column of the first row, or null.
     *
     * @param list<mixed> $bindings
     */
    public function scalar(string $sql, array $bindings = [], bool $useReplica = true): mixed
    {
        $row = $this->selectOne($sql, $bindings, $useReplica);

        return $row === null ? null : (array_values($row)[0] ?? null);
    }

    /**
     * Run a write statement and return whether it succeeded.
     *
     * @param list<mixed> $bindings
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        $this->sticky = true;

        return $this->run($sql, $bindings, false, function () use ($sql, $bindings): bool {
            return $this->prepare($this->getPdo(), $sql, $bindings)->execute();
        });
    }

    /** @param list<mixed> $bindings */
    public function insert(string $sql, array $bindings = []): bool
    {
        return $this->statement($sql, $bindings);
    }

    /**
     * Run an UPDATE or DELETE and return the number of affected rows.
     *
     * @param list<mixed> $bindings
     */
    public function affectingStatement(string $sql, array $bindings = []): int
    {
        $this->sticky = true;

        return $this->run($sql, $bindings, false, function () use ($sql, $bindings): int {
            $statement = $this->prepare($this->getPdo(), $sql, $bindings);
            $statement->execute();

            return $statement->rowCount();
        });
    }

    /** @param list<mixed> $bindings */
    public function update(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
    }

    /** @param list<mixed> $bindings */
    public function delete(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
    }

    /**
     * Run a write that returns rows (e.g. INSERT ... RETURNING) on the primary.
     *
     * @param list<mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public function returning(string $sql, array $bindings = []): array
    {
        $this->sticky = true;

        return $this->select($sql, $bindings, false);
    }

    /** Run SQL without preparing it. Only for trusted SQL, e.g. from migrations. */
    public function unprepared(string $sql): bool
    {
        $this->sticky = true;

        return $this->run($sql, [], false, fn (): bool => $this->getPdo()->exec($sql) !== false);
    }

    public function lastInsertId(?string $sequence = null): int|string
    {
        $id = $this->getPdo()->lastInsertId($sequence);
        if ($id === false) {
            throw new DatabaseException('The driver could not return the last insert id.');
        }

        return ctype_digit($id) && strlen($id) < 19 ? (int) $id : $id;
    }

    /**
     * Run $callback in a transaction; commit when it returns, roll back if it throws.
     * Nested calls use savepoints.
     *
     * @template T
     * @param Closure(self): T $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback($this);
        } catch (Throwable $e) {
            $this->rollBack();

            throw $e;
        }
        $this->commit();

        return $result;
    }

    public function beginTransaction(): void
    {
        if ($this->transactions === 0) {
            $this->getPdo()->beginTransaction();
        } else {
            $this->getPdo()->exec('SAVEPOINT ' . $this->savepoint($this->transactions + 1));
        }
        ++$this->transactions;
    }

    public function commit(): void
    {
        $this->assertInTransaction('commit');
        if ($this->transactions === 1) {
            $this->getPdo()->commit();
        } else {
            $this->getPdo()->exec('RELEASE SAVEPOINT ' . $this->savepoint($this->transactions));
        }
        --$this->transactions;
    }

    public function rollBack(): void
    {
        $this->assertInTransaction('roll back');
        if ($this->transactions === 1) {
            $this->getPdo()->rollBack();
        } else {
            $this->getPdo()->exec('ROLLBACK TO SAVEPOINT ' . $this->savepoint($this->transactions));
        }
        --$this->transactions;
    }

    public function transactionLevel(): int
    {
        return $this->transactions;
    }

    /** @param Closure(QueryExecuted): void $listener Called after every statement. */
    public function listen(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** Close both handles; they reopen on next use. */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->readPdo = null;
        $this->transactions = 0;
    }

    /**
     * @template T
     * @param list<mixed> $bindings
     * @param Closure(): T $callback
     * @return T
     */
    private function run(string $sql, array $bindings, bool $onReplica, Closure $callback): mixed
    {
        $start = hrtime(true);
        try {
            $result = $callback();
        } catch (PDOException $e) {
            throw new QueryException($sql, $bindings, $e);
        }

        if ($this->listeners !== []) {
            $milliseconds = ((float) hrtime(true) - (float) $start) / 1e6;
            $event = new QueryExecuted($sql, $bindings, $milliseconds, $this->name, $onReplica);
            foreach ($this->listeners as $listener) {
                $listener($event);
            }
        }

        return $result;
    }

    /** @param list<mixed> $bindings */
    private function prepare(PDO $pdo, string $sql, array $bindings): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($bindings as $index => $value) {
            [$value, $type] = $this->bindingFor($value);
            $statement->bindValue($index + 1, $value, $type);
        }

        return $statement;
    }

    /** @return array{0: int|string|null, 1: int} */
    private function bindingFor(mixed $value): array
    {
        return match (true) {
            is_int($value) => [$value, PDO::PARAM_INT],
            is_bool($value) => $this->driver === 'pgsql'
                ? [$value ? 'true' : 'false', PDO::PARAM_STR]
                : [(int) $value, PDO::PARAM_INT],
            $value === null => [null, PDO::PARAM_NULL],
            is_string($value) => [$value, PDO::PARAM_STR],
            is_float($value) => [var_export($value, true), PDO::PARAM_STR],
            $value instanceof DateTimeInterface => [$value->format('Y-m-d H:i:s'), PDO::PARAM_STR],
            $value instanceof Stringable => [(string) $value, PDO::PARAM_STR],
            default => throw new DatabaseException(sprintf('Cannot bind a value of type %s.', get_debug_type($value))),
        };
    }

    private function savepoint(int $level): string
    {
        return 'zira_savepoint_' . $level;
    }

    private function assertInTransaction(string $action): void
    {
        if ($this->transactions === 0) {
            throw new DatabaseException(sprintf('Cannot %s: no transaction is open.', $action));
        }
    }
}
