<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query\Grammar;

/** MySQL and MariaDB. */
final class MySqlGrammar extends Grammar
{
    protected function quote(string $segment): string
    {
        return '`' . $segment . '`';
    }

    protected function compileInsertDefaults(string $table): string
    {
        return 'insert into ' . $table . ' () values ()';
    }

    protected function compileLimit(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset !== null && $offset > 0) {
            // MySQL has no OFFSET without LIMIT; this is its documented "no limit".
            return ' limit 18446744073709551615 offset ' . $offset;
        }

        return parent::compileLimit($limit, $offset);
    }

    protected function compileLock(string $lock): string
    {
        return $lock === 'update' ? ' for update' : ' lock in share mode';
    }
}
