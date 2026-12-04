<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

use Closure;
use ZiraPHP\Orm\Connection;

/**
 * Creates and changes tables.
 *
 *     $schema = $connection->getSchemaBuilder();
 *     $schema->create('users', function (Blueprint $table): void {
 *         $table->id();
 *         $table->string('email')->unique();
 *         $table->timestamps();
 *     });
 */
final class Builder
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /** @param Closure(Blueprint): mixed $callback */
    public function create(string $table, Closure $callback): void
    {
        $blueprint = new Blueprint($table, true);
        $callback($blueprint);
        $this->run($this->connection->getSchemaGrammar()->compileCreate($blueprint));
    }

    /** @param Closure(Blueprint): mixed $callback */
    public function table(string $table, Closure $callback): void
    {
        $blueprint = new Blueprint($table);
        $callback($blueprint);
        $this->run($this->connection->getSchemaGrammar()->compileAlter($blueprint));
    }

    public function drop(string $table): void
    {
        $this->run([$this->connection->getSchemaGrammar()->compileDrop($table)]);
    }

    public function dropIfExists(string $table): void
    {
        $this->run([$this->connection->getSchemaGrammar()->compileDropIfExists($table)]);
    }

    /** Drop every table in the current database or schema. */
    public function dropAllTables(): void
    {
        $tables = $this->getTables();
        if ($tables !== []) {
            $this->run($this->connection->getSchemaGrammar()->compileDropAllTables($tables));
        }
    }

    public function rename(string $from, string $to): void
    {
        $this->run([$this->connection->getSchemaGrammar()->compileRename($from, $to)]);
    }

    public function hasTable(string $table): bool
    {
        $sql = $this->connection->getSchemaGrammar()->compileTableExists();
        $count = $this->connection->scalar($sql, [$table], false);

        return (int) (is_scalar($count) ? $count : 0) > 0;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), array_map('strtolower', $this->getColumnListing($table)), true);
    }

    /** @return list<string> */
    public function getColumnListing(string $table): array
    {
        $sql = $this->connection->getSchemaGrammar()->compileColumnListing();

        return self::names($this->connection->select($sql, [$table], false));
    }

    /** @return list<string> */
    public function getTables(): array
    {
        $sql = $this->connection->getSchemaGrammar()->compileTableListing();

        return self::names($this->connection->select($sql, [], false));
    }

    /** @param list<string> $statements */
    private function run(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->statement($statement);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function names(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            // Drivers differ in the case of column aliases from information_schema.
            $name = $row['name'] ?? $row['NAME'] ?? null;
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
