<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query\Grammar;

use ZiraPHP\Orm\Query\Builder;

/** PostgreSQL. */
final class PostgresGrammar extends Grammar
{
    public function compileInsertGetId(Builder $query, array $values, string $keyName): array
    {
        [$sql, $bindings] = parent::compileInsertGetId($query, $values, $keyName);

        return [$sql . ' returning ' . $this->wrap($keyName), $bindings];
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function compileTruncate(Builder $query): array
    {
        $bindings = [];
        $table = $this->wrapTable($query->requireTable(), $bindings);

        return ['truncate table ' . $table . ' restart identity' => $bindings];
    }

    protected function quote(string $segment): string
    {
        return '"' . $segment . '"';
    }
}
