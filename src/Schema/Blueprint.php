<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

use ZiraPHP\Orm\Support\Inflector;

/**
 * The columns, indexes and keys of a table being created or changed.
 *
 *     $schema->create('posts', function (Blueprint $table): void {
 *         $table->id();
 *         $table->foreignId('user_id')->constrained()->cascadeOnDelete();
 *         $table->string('title');
 *         $table->text('body')->nullable();
 *         $table->boolean('published')->default(false)->index();
 *         $table->timestamps();
 *     });
 */
final class Blueprint
{
    /** @var list<ColumnDefinition> */
    public array $columns = [];

    /** @var list<TableCommand> */
    public array $commands = [];

    /** @var list<ForeignKeyDefinition> */
    public array $foreignKeys = [];

    /** MySQL table options. */
    public string $engine = 'InnoDB';

    public string $charset = 'utf8mb4';

    public string $collation = 'utf8mb4_unicode_ci';

    public function __construct(
        public readonly string $table,
        public readonly bool $creating = false,
    ) {
    }

    /** Auto-incrementing big integer primary key. */
    public function id(string $column = 'id'): ColumnDefinition
    {
        return $this->bigIncrements($column);
    }

    public function bigIncrements(string $column): ColumnDefinition
    {
        return $this->addColumn('bigInteger', $column)->unsigned()->autoIncrementing();
    }

    /** Auto-incrementing integer primary key. */
    public function increments(string $column): ColumnDefinition
    {
        return $this->addColumn('integer', $column)->unsigned()->autoIncrementing();
    }

    public function string(string $column, int $length = 255): ColumnDefinition
    {
        return $this->addColumn('string', $column, ['length' => $length]);
    }

    public function char(string $column, int $length = 255): ColumnDefinition
    {
        return $this->addColumn('char', $column, ['length' => $length]);
    }

    public function text(string $column): ColumnDefinition
    {
        return $this->addColumn('text', $column);
    }

    public function integer(string $column): ColumnDefinition
    {
        return $this->addColumn('integer', $column);
    }

    public function bigInteger(string $column): ColumnDefinition
    {
        return $this->addColumn('bigInteger', $column);
    }

    public function smallInteger(string $column): ColumnDefinition
    {
        return $this->addColumn('smallInteger', $column);
    }

    public function unsignedInteger(string $column): ColumnDefinition
    {
        return $this->integer($column)->unsigned();
    }

    public function unsignedBigInteger(string $column): ColumnDefinition
    {
        return $this->bigInteger($column)->unsigned();
    }

    public function boolean(string $column): ColumnDefinition
    {
        return $this->addColumn('boolean', $column);
    }

    public function decimal(string $column, int $precision = 8, int $scale = 2): ColumnDefinition
    {
        return $this->addColumn('decimal', $column, ['precision' => $precision, 'scale' => $scale]);
    }

    /** Double-precision floating point. */
    public function float(string $column): ColumnDefinition
    {
        return $this->addColumn('float', $column);
    }

    public function date(string $column): ColumnDefinition
    {
        return $this->addColumn('date', $column);
    }

    public function dateTime(string $column): ColumnDefinition
    {
        return $this->addColumn('dateTime', $column);
    }

    public function timestamp(string $column): ColumnDefinition
    {
        return $this->addColumn('timestamp', $column);
    }

    public function time(string $column): ColumnDefinition
    {
        return $this->addColumn('time', $column);
    }

    /** JSON (jsonb on PostgreSQL, text on SQLite). */
    public function json(string $column): ColumnDefinition
    {
        return $this->addColumn('json', $column);
    }

    public function uuid(string $column = 'uuid'): ColumnDefinition
    {
        return $this->addColumn('uuid', $column);
    }

    public function binary(string $column): ColumnDefinition
    {
        return $this->addColumn('binary', $column);
    }

    /** An unsigned big integer for a foreign key; call constrained() to add the key. */
    public function foreignId(string $column): ForeignIdColumnDefinition
    {
        $definition = new ForeignIdColumnDefinition($this, 'bigInteger', $column);
        $definition->unsigned();
        $this->columns[] = $definition;

        return $definition;
    }

    /** Nullable created_at and updated_at timestamps. */
    public function timestamps(): void
    {
        $this->timestamp('created_at')->nullable();
        $this->timestamp('updated_at')->nullable();
    }

    /** @param string|list<string> $columns */
    public function index(string|array $columns, ?string $name = null): void
    {
        $this->addIndex(TableCommand::INDEX, (array) $columns, $name);
    }

    /** @param string|list<string> $columns */
    public function unique(string|array $columns, ?string $name = null): void
    {
        $this->addIndex(TableCommand::UNIQUE, (array) $columns, $name);
    }

    /** @param string|list<string> $columns */
    public function primary(string|array $columns, ?string $name = null): void
    {
        $this->addIndex(TableCommand::PRIMARY, (array) $columns, $name);
    }

    /** @param string|list<string> $columns */
    public function foreign(string|array $columns, ?string $name = null): ForeignKeyDefinition
    {
        $columns = is_array($columns) ? $columns : [$columns];
        $key = new ForeignKeyDefinition($columns, $name ?? $this->indexName('foreign', $columns));
        $this->foreignKeys[] = $key;

        return $key;
    }

    public function dropColumn(string ...$columns): void
    {
        $this->commands[] = new TableCommand(TableCommand::DROP_COLUMN, array_values($columns));
    }

    public function renameColumn(string $from, string $to): void
    {
        $this->commands[] = new TableCommand(TableCommand::RENAME_COLUMN, [$from], '', $to);
    }

    /**
     * Drop an index by name, or by its columns when given a list.
     *
     * @param string|list<string> $index
     */
    public function dropIndex(string|array $index): void
    {
        $name = is_array($index) ? $this->indexName('index', $index) : $index;
        $this->commands[] = new TableCommand(TableCommand::DROP_INDEX, [], $name);
    }

    /** @param string|list<string> $index */
    public function dropUnique(string|array $index): void
    {
        $name = is_array($index) ? $this->indexName('unique', $index) : $index;
        $this->commands[] = new TableCommand(TableCommand::DROP_INDEX, [], $name);
    }

    /** @param string|list<string> $key A constraint name, or its columns. */
    public function dropForeign(string|array $key): void
    {
        $name = is_array($key) ? $this->indexName('foreign', $key) : $key;
        $this->commands[] = new TableCommand(TableCommand::DROP_FOREIGN, [], $name);
    }

    /** Drop a foreignId() column together with its key. */
    public function dropConstrainedForeignId(string $column): void
    {
        $this->dropForeign([$column]);
        $this->dropColumn($column);
    }

    /**
     * Index commands, including those from column modifiers such as ->unique().
     *
     * @return list<TableCommand>
     */
    public function indexCommands(): array
    {
        $commands = [];
        foreach ($this->columns as $column) {
            if ($column->primary && !$column->autoIncrement) {
                $name = $this->indexName('primary', [$column->name]);
                $commands[] = new TableCommand(TableCommand::PRIMARY, [$column->name], $name);
            }
            if ($column->unique !== false) {
                $name = is_string($column->unique) ? $column->unique : $this->indexName('unique', [$column->name]);
                $commands[] = new TableCommand(TableCommand::UNIQUE, [$column->name], $name);
            }
            if ($column->index !== false) {
                $name = is_string($column->index) ? $column->index : $this->indexName('index', [$column->name]);
                $commands[] = new TableCommand(TableCommand::INDEX, [$column->name], $name);
            }
        }
        foreach ($this->commands as $command) {
            if (in_array($command->type, [TableCommand::INDEX, TableCommand::UNIQUE, TableCommand::PRIMARY], true)) {
                $commands[] = $command;
            }
        }

        return $commands;
    }

    /** "user_id" → "users", "category_id" → "categories". */
    public static function guessTable(string $column): string
    {
        $base = str_ends_with($column, '_id') ? substr($column, 0, -3) : $column;

        return Inflector::plural($base);
    }

    /** @param list<string> $columns */
    public function indexName(string $type, array $columns): string
    {
        $name = strtolower($this->table . '_' . implode('_', $columns) . '_' . $type);

        return (string) preg_replace('/[^a-z0-9_]+/', '_', $name);
    }

    /** @param array<string, int> $parameters */
    private function addColumn(string $type, string $name, array $parameters = []): ColumnDefinition
    {
        $definition = new ColumnDefinition($this, $type, $name, $parameters);
        $this->columns[] = $definition;

        return $definition;
    }

    /** @param list<string> $columns */
    private function addIndex(string $type, array $columns, ?string $name): void
    {
        /** @var TableCommand::INDEX|TableCommand::UNIQUE|TableCommand::PRIMARY $type */
        $this->commands[] = new TableCommand($type, $columns, $name ?? $this->indexName($type, $columns));
    }
}
