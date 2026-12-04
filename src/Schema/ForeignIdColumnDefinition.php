<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

/** A foreignId() column, which can add its own foreign key. */
final class ForeignIdColumnDefinition extends ColumnDefinition
{
    /**
     * Reference $table.$column. The table defaults to the column name without
     * "_id", pluralised: "user_id" references "users".
     */
    public function constrained(?string $table = null, string $column = 'id'): ForeignKeyDefinition
    {
        $table ??= Blueprint::guessTable($this->name);

        return $this->blueprint->foreign($this->name)->references($column)->on($table);
    }
}
