<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query;

use ZiraPHP\Orm\Expression;

/**
 * One condition of a WHERE, HAVING or JOIN ... ON clause.
 *
 * @internal Built by Builder and JoinClause, read by the grammars.
 */
final class Where
{
    public const BASIC = 'basic';
    public const IN = 'in';
    public const NULL = 'null';
    public const BETWEEN = 'between';
    public const COLUMN = 'column';
    public const RAW = 'raw';
    public const NESTED = 'nested';
    public const EXISTS = 'exists';

    /**
     * @param self::* $type
     * @param 'and'|'or' $boolean
     * @param mixed $value BASIC: the value or an Expression. IN: a list or a Builder.
     *                     BETWEEN: [low, high]. COLUMN: the second column. RAW: bindings.
     *                     NESTED/EXISTS: a Builder.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $boolean,
        public readonly string|Expression|null $column = null,
        public readonly string $operator = '=',
        public readonly mixed $value = null,
        public readonly bool $not = false,
    ) {
    }
}
