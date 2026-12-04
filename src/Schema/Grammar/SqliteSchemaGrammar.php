<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema\Grammar;

use ZiraPHP\Orm\Exception\SchemaException;
use ZiraPHP\Orm\Schema\Blueprint;
use ZiraPHP\Orm\Schema\ColumnDefinition;
use ZiraPHP\Orm\Schema\ForeignKeyDefinition;
use ZiraPHP\Orm\Schema\TableCommand;

/**
 * SQLite 3.35+. Foreign keys can only be declared when a table is created,
 * and primary keys cannot be added later.
 */
final class SqliteSchemaGrammar extends SchemaGrammar
{
    public function supportsTransactionalDdl(): bool
    {
        return true;
    }

    public function compileTableExists(): string
    {
        return "select count(*) from sqlite_master where type = 'table' and name = ?";
    }

    public function compileColumnListing(): string
    {
        return 'select name from pragma_table_info(?) order by cid';
    }

    public function compileTableListing(): string
    {
        return "select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name";
    }

    public function compileAlter(Blueprint $blueprint): array
    {
        foreach ($blueprint->commands as $command) {
            if ($command->type === TableCommand::DROP_FOREIGN) {
                throw new SchemaException('SQLite cannot drop a foreign key; recreate the table instead.');
            }
        }

        return parent::compileAlter($blueprint);
    }

    public function compileDropAllTables(array $tables): array
    {
        return ['pragma foreign_keys = off', ...parent::compileDropAllTables($tables), 'pragma foreign_keys = on'];
    }

    protected function quote(string $segment): string
    {
        return '"' . $segment . '"';
    }

    protected function type(ColumnDefinition $column): string
    {
        return match ($column->type) {
            // AUTOINCREMENT needs exactly "integer"; SQLite integers are 64-bit anyway.
            'integer', 'bigInteger', 'smallInteger' => 'integer',
            'string' => 'varchar(' . $column->parameter('length', 255) . ')',
            'char' => 'char(' . $column->parameter('length', 255) . ')',
            'text', 'json' => 'text',
            'boolean' => 'tinyint(1)',
            'decimal' => 'numeric',
            'float' => 'float',
            'date' => 'date',
            'dateTime', 'timestamp' => 'datetime',
            'time' => 'time',
            'uuid' => 'varchar(36)',
            'binary' => 'blob',
            default => throw new SchemaException(sprintf('Unknown column type "%s".', $column->type)),
        };
    }

    protected function autoIncrementClause(): string
    {
        return 'primary key autoincrement';
    }

    protected function compileAddPrimary(string $table, TableCommand $command): string
    {
        throw new SchemaException('SQLite cannot add a primary key to an existing table.');
    }

    protected function compileAddForeignKey(string $table, ForeignKeyDefinition $key): string
    {
        throw new SchemaException(sprintf(
            'SQLite cannot add foreign key "%s" to an existing table; declare it in create().',
            $key->name,
        ));
    }
}
