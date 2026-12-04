<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Exception;

use Throwable;

/** A statement failed. Carries the SQL and its bindings. */
final class QueryException extends DatabaseException
{
    /** @param list<mixed> $bindings */
    public function __construct(
        private readonly string $sql,
        private readonly array $bindings,
        Throwable $previous,
    ) {
        parent::__construct(sprintf('%s (SQL: %s)', $previous->getMessage(), $sql), 0, $previous);
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    /** @return list<mixed> */
    public function getBindings(): array
    {
        return $this->bindings;
    }
}
