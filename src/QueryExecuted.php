<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

/** Passed to Connection::listen() callbacks after each statement. */
final class QueryExecuted
{
    /** @param list<mixed> $bindings */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings,
        public readonly float $milliseconds,
        public readonly string $connectionName,
        public readonly bool $onReplica,
    ) {
    }
}
