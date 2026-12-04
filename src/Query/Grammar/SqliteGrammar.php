<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query\Grammar;

use ZiraPHP\Orm\Query\Builder;

/** SQLite 3.35 or later. */
final class SqliteGrammar extends Grammar
{
    public function compileTruncate(Builder $query): array
    {
        $bindings = [];

        return ['delete from ' . $this->wrapTable($query->requireTable(), $bindings) => $bindings];
    }

    protected function quote(string $segment): string
    {
        return '"' . $segment . '"';
    }

    protected function compileLimit(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset !== null && $offset > 0) {
            return ' limit -1 offset ' . $offset;
        }

        return parent::compileLimit($limit, $offset);
    }

    protected function compileLock(string $lock): string
    {
        // SQLite locks the whole database; row locks do not exist.
        return '';
    }
}
