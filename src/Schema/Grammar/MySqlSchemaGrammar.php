<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema\Grammar;

use ZiraPHP\Orm\Exception\SchemaException;
use ZiraPHP\Orm\Schema\Blueprint;
use ZiraPHP\Orm\Schema\ColumnDefinition;

/** MySQL 8 and MariaDB 10.5+. */
final class MySqlSchemaGrammar extends SchemaGrammar
{
    private const NUMERIC = ['integer', 'bigInteger', 'smallInteger', 'decimal', 'float'];

    public function supportsTransactionalDdl(): bool
    {
        return false;
    }

    public function compileTableExists(): string
    {
        return 'select count(*) from information_schema.tables '
            . "where table_schema = database() and table_name = ? and table_type = 'BASE TABLE'";
    }

    public function compileColumnListing(): string
    {
        return 'select column_name as name from information_schema.columns '
            . 'where table_schema = database() and table_name = ? order by ordinal_position';
    }

    public function compileTableListing(): string
    {
        return 'select table_name as name from information_schema.tables '
            . "where table_schema = database() and table_type = 'BASE TABLE' order by table_name";
    }

    public function compileRename(string $from, string $to): string
    {
        return 'rename table ' . $this->wrap($from) . ' to ' . $this->wrap($to);
    }

    public function compileDropAllTables(array $tables): array
    {
        return ['set foreign_key_checks = 0', ...parent::compileDropAllTables($tables), 'set foreign_key_checks = 1'];
    }

    protected function quote(string $segment): string
    {
        return '`' . $segment . '`';
    }

    protected function type(ColumnDefinition $column): string
    {
        $type = match ($column->type) {
            'integer' => 'int',
            'bigInteger' => 'bigint',
            'smallInteger' => 'smallint',
            'string' => 'varchar(' . $column->parameter('length', 255) . ')',
            'char' => 'char(' . $column->parameter('length', 255) . ')',
            'text' => 'text',
            'boolean' => 'tinyint(1)',
            'decimal' => sprintf('decimal(%d, %d)', $column->parameter('precision', 8), $column->parameter('scale', 2)),
            'float' => 'double',
            'date' => 'date',
            'dateTime' => 'datetime',
            'timestamp' => 'timestamp',
            'time' => 'time',
            'json' => 'json',
            'uuid' => 'char(36)',
            'binary' => 'blob',
            default => throw new SchemaException(sprintf('Unknown column type "%s".', $column->type)),
        };

        return $column->unsigned && in_array($column->type, self::NUMERIC, true) ? $type . ' unsigned' : $type;
    }

    protected function autoIncrementClause(): string
    {
        return 'auto_increment primary key';
    }

    protected function compileDropIndex(string $table, string $name): string
    {
        return 'drop index ' . $this->wrap($name) . ' on ' . $this->wrap($table);
    }

    protected function compileDropForeign(string $table, string $name): string
    {
        return 'alter table ' . $this->wrap($table) . ' drop foreign key ' . $this->wrap($name);
    }

    protected function tableOptions(Blueprint $blueprint): string
    {
        foreach ([$blueprint->engine, $blueprint->charset, $blueprint->collation] as $option) {
            if (preg_match('/^[A-Za-z0-9_]+$/', $option) !== 1) {
                throw new SchemaException(sprintf('Invalid table option "%s".', $option));
            }
        }

        return sprintf(
            ' engine = %s default character set %s collate %s',
            $blueprint->engine,
            $blueprint->charset,
            $blueprint->collation,
        );
    }
}
