<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema\Grammar;

use InvalidArgumentException;
use ZiraPHP\Orm\Exception\SchemaException;
use ZiraPHP\Orm\Expression;
use ZiraPHP\Orm\Schema\Blueprint;
use ZiraPHP\Orm\Schema\ColumnDefinition;
use ZiraPHP\Orm\Schema\ForeignKeyDefinition;
use ZiraPHP\Orm\Schema\TableCommand;

/** Compiles Blueprints to DDL statements. */
abstract class SchemaGrammar
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** Whether DDL can be rolled back, so migrations can run in transactions. */
    abstract public function supportsTransactionalDdl(): bool;

    /** SQL counting tables named "?" in the current database/schema. */
    abstract public function compileTableExists(): string;

    /** SQL listing the column names of table "?" in order, as a "name" column. */
    abstract public function compileColumnListing(): string;

    /** SQL listing the base tables of the current database/schema, as a "name" column. */
    abstract public function compileTableListing(): string;

    abstract protected function quote(string $segment): string;

    abstract protected function type(ColumnDefinition $column): string;

    /** Appended to an auto-increment column. */
    abstract protected function autoIncrementClause(): string;

    /** @return list<string> */
    public function compileCreate(Blueprint $blueprint): array
    {
        $table = $this->wrap($blueprint->table);
        $definitions = array_map(
            fn (ColumnDefinition $column): string => $this->compileColumn($column),
            $blueprint->columns,
        );

        $indexes = [];
        foreach ($blueprint->indexCommands() as $command) {
            if ($command->type === TableCommand::PRIMARY) {
                $definitions[] = 'primary key (' . $this->columnize($command->columns) . ')';
            } else {
                $indexes[] = $this->compileIndex($blueprint->table, $command);
            }
        }
        foreach ($blueprint->foreignKeys as $key) {
            $definitions[] = $this->compileForeignKey($key);
        }

        $sql = 'create table ' . $table . ' (' . implode(', ', $definitions) . ')' . $this->tableOptions($blueprint);

        return [$sql, ...$indexes];
    }

    /** @return list<string> */
    public function compileAlter(Blueprint $blueprint): array
    {
        $table = $this->wrap($blueprint->table);
        $statements = [];

        foreach ($blueprint->commands as $command) {
            if ($command->type === TableCommand::DROP_FOREIGN) {
                $statements[] = $this->compileDropForeign($blueprint->table, $command->name);
            }
        }
        foreach ($blueprint->commands as $command) {
            if ($command->type === TableCommand::DROP_INDEX) {
                $statements[] = $this->compileDropIndex($blueprint->table, $command->name);
            }
        }
        foreach ($blueprint->commands as $command) {
            if ($command->type === TableCommand::DROP_COLUMN) {
                foreach ($command->columns as $column) {
                    $statements[] = 'alter table ' . $table . ' drop column ' . $this->wrap($column);
                }
            } elseif ($command->type === TableCommand::RENAME_COLUMN) {
                $statements[] = sprintf(
                    'alter table %s rename column %s to %s',
                    $table,
                    $this->wrap($command->columns[0] ?? ''),
                    $this->wrap($command->to),
                );
            }
        }
        foreach ($blueprint->columns as $column) {
            $statements[] = 'alter table ' . $table . ' add column ' . $this->compileColumn($column);
        }
        foreach ($blueprint->indexCommands() as $command) {
            $statements[] = $command->type === TableCommand::PRIMARY
                ? $this->compileAddPrimary($blueprint->table, $command)
                : $this->compileIndex($blueprint->table, $command);
        }
        foreach ($blueprint->foreignKeys as $key) {
            $statements[] = $this->compileAddForeignKey($blueprint->table, $key);
        }

        return $statements;
    }

    public function compileDrop(string $table): string
    {
        return 'drop table ' . $this->wrap($table);
    }

    public function compileDropIfExists(string $table): string
    {
        return 'drop table if exists ' . $this->wrap($table);
    }

    public function compileRename(string $from, string $to): string
    {
        return 'alter table ' . $this->wrap($from) . ' rename to ' . $this->wrap($to);
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    public function compileDropAllTables(array $tables): array
    {
        return array_map(fn (string $table): string => $this->compileDropIfExists($table), $tables);
    }

    public function wrap(string $identifier): string
    {
        if (preg_match(self::IDENTIFIER, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid identifier "%s". Identifiers may contain letters, digits and underscores.',
                $identifier,
            ));
        }

        return $this->quote($identifier);
    }

    protected function compileColumn(ColumnDefinition $column): string
    {
        $sql = $this->wrap($column->name) . ' ' . $this->type($column);
        $sql .= $column->nullable ? ' null' : ' not null';
        if ($column->hasDefault) {
            $sql .= ' default ' . $this->compileDefault($column->default);
        }
        if ($column->autoIncrement) {
            $sql .= ' ' . $this->autoIncrementClause();
        }

        return $sql;
    }

    protected function compileDefault(mixed $value): string
    {
        return match (true) {
            $value instanceof Expression => $value->sql,
            $value === null => 'null',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) || is_float($value) => (string) $value,
            is_string($value) => "'" . str_replace("'", "''", $value) . "'",
            default => throw new SchemaException('Unsupported default value of type ' . get_debug_type($value) . '.'),
        };
    }

    protected function compileIndex(string $table, TableCommand $command): string
    {
        return sprintf(
            'create %sindex %s on %s (%s)',
            $command->type === TableCommand::UNIQUE ? 'unique ' : '',
            $this->wrap($command->name),
            $this->wrap($table),
            $this->columnize($command->columns),
        );
    }

    protected function compileAddPrimary(string $table, TableCommand $command): string
    {
        return 'alter table ' . $this->wrap($table) . ' add primary key (' . $this->columnize($command->columns) . ')';
    }

    protected function compileForeignKey(ForeignKeyDefinition $key): string
    {
        if ($key->on === null) {
            throw new SchemaException(sprintf('Foreign key "%s" needs a table: call on().', $key->name));
        }

        $sql = sprintf(
            'constraint %s foreign key (%s) references %s (%s)',
            $this->wrap($key->name),
            $this->columnize($key->columns),
            $this->wrap($key->on),
            $this->columnize($key->references),
        );
        if ($key->onDelete !== null) {
            $sql .= ' on delete ' . $key->onDelete;
        }
        if ($key->onUpdate !== null) {
            $sql .= ' on update ' . $key->onUpdate;
        }

        return $sql;
    }

    protected function compileAddForeignKey(string $table, ForeignKeyDefinition $key): string
    {
        return 'alter table ' . $this->wrap($table) . ' add ' . $this->compileForeignKey($key);
    }

    protected function compileDropIndex(string $table, string $name): string
    {
        return 'drop index ' . $this->wrap($name);
    }

    protected function compileDropForeign(string $table, string $name): string
    {
        return 'alter table ' . $this->wrap($table) . ' drop constraint ' . $this->wrap($name);
    }

    protected function tableOptions(Blueprint $blueprint): string
    {
        return '';
    }

    /** @param list<string> $columns */
    protected function columnize(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => $this->wrap($column), $columns));
    }
}
