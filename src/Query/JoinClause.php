<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query;

use ZiraPHP\Orm\Expression;

/**
 * The ON conditions of a join:
 *
 *     $query->join('posts', function (JoinClause $join): void {
 *         $join->on('posts.user_id', '=', 'users.id')->where('posts.published', true);
 *     });
 */
final class JoinClause
{
    /** @var list<Where> */
    public array $conditions = [];

    /** @param 'inner'|'left'|'right'|'cross' $type */
    public function __construct(
        public readonly string|Expression $table,
        public readonly string $type = 'inner',
    ) {
    }

    /** Compare two columns. */
    public function on(string $first, string $operator, string $second): self
    {
        $this->conditions[] = new Where(Where::COLUMN, 'and', $first, Builder::operator($operator), $second);

        return $this;
    }

    public function orOn(string $first, string $operator, string $second): self
    {
        $this->conditions[] = new Where(Where::COLUMN, 'or', $first, Builder::operator($operator), $second);

        return $this;
    }

    /** Compare a column with a bound value. */
    public function where(string $column, string $operator, mixed $value): self
    {
        $this->conditions[] = new Where(Where::BASIC, 'and', $column, Builder::operator($operator), $value);

        return $this;
    }

    public function orWhere(string $column, string $operator, mixed $value): self
    {
        $this->conditions[] = new Where(Where::BASIC, 'or', $column, Builder::operator($operator), $value);

        return $this;
    }
}
