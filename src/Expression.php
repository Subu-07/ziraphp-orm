<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

/**
 * Raw SQL that is inserted as written, never quoted or escaped.
 *
 * Use "?" placeholders and $bindings for values:
 *
 *     $db->table('posts')->where('views', '>', new Expression('likes * ?', [2]));
 *
 * Never build the SQL from user input.
 */
final class Expression
{
    /** @param list<mixed> $bindings */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings = [],
    ) {
    }
}
