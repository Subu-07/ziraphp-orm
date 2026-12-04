<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query\Grammar;

use InvalidArgumentException;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Expression;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Query\JoinClause;
use ZiraPHP\Orm\Query\Where;

/**
 * Compiles a Builder to SQL and its bindings, in placeholder order.
 * Each compile method returns [sql, bindings].
 */
abstract class Grammar
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** Quote one identifier segment (no dots). */
    abstract protected function quote(string $segment): string;

    /** @return array{0: string, 1: list<mixed>} */
    public function compileSelect(Builder $query): array
    {
        $bindings = [];

        if ($query->aggregate !== null && $this->aggregateNeedsSubquery($query)) {
            return $this->compileAggregateSubquery($query);
        }

        $sql = $query->aggregate !== null
            ? 'select ' . $this->compileAggregateColumn($query->aggregate['function'], $query->aggregate['column'])
            : 'select ' . ($query->distinct ? 'distinct ' : '') . $this->columnList($query->columns, $bindings);

        $sql .= ' from ' . $this->wrapTable($query->requireTable(), $bindings);
        $sql .= $this->compileJoins($query->joins, $bindings);
        $sql .= $this->clause(' where ', $query->wheres, $bindings);

        if ($query->groups !== []) {
            $groups = [];
            foreach ($query->groups as $group) {
                $groups[] = $this->wrapValue($group, $bindings);
            }
            $sql .= ' group by ' . implode(', ', $groups);
        }
        $sql .= $this->clause(' having ', $query->havings, $bindings);

        if ($query->orders !== []) {
            $orders = [];
            foreach ($query->orders as $order) {
                $orders[] = $order['column'] instanceof Expression
                    ? $this->expression($order['column'], $bindings)
                    : $this->wrap($order['column']) . ' ' . $order['direction'];
            }
            $sql .= ' order by ' . implode(', ', $orders);
        }

        $sql .= $this->compileLimit($query->limit, $query->offset);
        if ($query->lock !== null) {
            $sql .= $this->compileLock($query->lock);
        }

        return [$sql, $bindings];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function compileExists(Builder $query): array
    {
        $inner = clone $query;
        $inner->aggregate = null;
        [$sql, $bindings] = $this->compileSelect($inner);

        return ['select exists(' . $sql . ') as ' . $this->quote('exists'), $bindings];
    }

    /**
     * @param list<array<string, mixed>> $rows Rows with the same columns.
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileInsert(Builder $query, array $rows): array
    {
        $bindings = [];
        $table = $this->wrapTable($query->requireTable(), $bindings);
        $columns = array_keys($rows[0]);
        sort($columns);

        $values = [];
        foreach ($rows as $row) {
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== $columns) {
                throw new InvalidArgumentException('Every inserted row must have the same columns.');
            }
            $placeholders = [];
            foreach ($columns as $column) {
                $placeholders[] = $this->parameter($row[$column], $bindings);
            }
            $values[] = '(' . implode(', ', $placeholders) . ')';
        }

        $wrapped = array_map(fn (string $column): string => $this->wrap($column), $columns);

        return [
            sprintf('insert into %s (%s) values %s', $table, implode(', ', $wrapped), implode(', ', $values)),
            $bindings,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileInsertGetId(Builder $query, array $values, string $keyName): array
    {
        if ($values === []) {
            $bindings = [];

            return [$this->compileInsertDefaults($this->wrapTable($query->requireTable(), $bindings)), $bindings];
        }

        return $this->compileInsert($query, [$values]);
    }

    /** Whether insertGetId() reads the id from a RETURNING clause. */
    public function supportsReturning(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $values
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileUpdate(Builder $query, array $values): array
    {
        $bindings = [];
        $table = $this->wrapTable($query->requireTable(), $bindings);
        $sets = [];
        foreach ($values as $column => $value) {
            $sets[] = $this->wrap($column) . ' = ' . $this->parameter($value, $bindings);
        }

        $sql = 'update ' . $table . ' set ' . implode(', ', $sets);
        $sql .= $this->clause(' where ', $query->wheres, $bindings);

        return [$sql, $bindings];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function compileDelete(Builder $query): array
    {
        $bindings = [];
        $sql = 'delete from ' . $this->wrapTable($query->requireTable(), $bindings);
        $sql .= $this->clause(' where ', $query->wheres, $bindings);

        return [$sql, $bindings];
    }

    /** @return array<string, list<mixed>> Statements to run, with their bindings. */
    public function compileTruncate(Builder $query): array
    {
        $bindings = [];

        return ['truncate table ' . $this->wrapTable($query->requireTable(), $bindings) => $bindings];
    }

    /**
     * Quote an identifier: "column", "table.column", "column as alias" or "table.*".
     * Each segment must be a plain identifier; use an Expression for anything else.
     */
    public function wrap(string $value): string
    {
        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', trim($value), $match) === 1) {
            return $this->wrap($match[1]) . ' as ' . $this->wrapSegment($match[2]);
        }

        $segments = explode('.', trim($value));
        $last = count($segments) - 1;
        $wrapped = [];
        foreach ($segments as $index => $segment) {
            $wrapped[] = $segment === '*' && $index === $last ? '*' : $this->wrapSegment($segment);
        }

        return implode('.', $wrapped);
    }

    public function wrapSegment(string $segment): string
    {
        if (preg_match(self::IDENTIFIER, $segment) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid identifier "%s". Identifiers may contain letters, digits and underscores; '
                . 'use an Expression for anything else.',
                $segment,
            ));
        }

        return $this->quote($segment);
    }

    /**
     * Quote a table name, or inline an Expression.
     *
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    public function wrapTable(string|Expression $table, array &$bindings): string
    {
        return $this->wrapValue($table, $bindings);
    }

    protected function compileInsertDefaults(string $table): string
    {
        return 'insert into ' . $table . ' default values';
    }

    protected function compileLimit(?int $limit, ?int $offset): string
    {
        $sql = $limit === null ? '' : ' limit ' . $limit;
        if ($offset !== null && $offset > 0) {
            $sql .= ' offset ' . $offset;
        }

        return $sql;
    }

    /** @param 'update'|'shared' $lock */
    protected function compileLock(string $lock): string
    {
        return $lock === 'update' ? ' for update' : ' for share';
    }

    /**
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    protected function wrapValue(string|Expression $value, array &$bindings): string
    {
        return $value instanceof Expression ? $this->expression($value, $bindings) : $this->wrap($value);
    }

    /**
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    protected function expression(Expression $expression, array &$bindings): string
    {
        array_push($bindings, ...$expression->bindings);

        return $expression->sql;
    }

    /**
     * A placeholder for $value, or an inlined Expression or subquery.
     *
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    protected function parameter(mixed $value, array &$bindings): string
    {
        if ($value instanceof Expression) {
            return $this->expression($value, $bindings);
        }
        if ($value instanceof Builder) {
            [$sql, $subBindings] = $this->compileSelect($value);
            array_push($bindings, ...$subBindings);

            return '(' . $sql . ')';
        }
        $bindings[] = $value;

        return '?';
    }

    /**
     * @param list<string|Expression> $columns
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    private function columnList(array $columns, array &$bindings): string
    {
        if ($columns === []) {
            return '*';
        }
        $wrapped = [];
        foreach ($columns as $column) {
            $wrapped[] = $this->wrapValue($column, $bindings);
        }

        return implode(', ', $wrapped);
    }

    /**
     * @param list<JoinClause> $joins
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    private function compileJoins(array $joins, array &$bindings): string
    {
        $sql = '';
        foreach ($joins as $join) {
            $sql .= ' ' . $join->type . ' join ' . $this->wrapTable($join->table, $bindings);
            if ($join->type !== 'cross') {
                if ($join->conditions === []) {
                    throw new DatabaseException('A join needs at least one ON condition.');
                }
                $sql .= ' on ' . $this->compileConditions($join->conditions, $bindings);
            }
        }

        return $sql;
    }

    /**
     * @param list<Where> $conditions
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    private function clause(string $keyword, array $conditions, array &$bindings): string
    {
        return $conditions === [] ? '' : $keyword . $this->compileConditions($conditions, $bindings);
    }

    /**
     * @param list<Where> $conditions
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    private function compileConditions(array $conditions, array &$bindings): string
    {
        $sql = '';
        foreach ($conditions as $index => $condition) {
            $sql .= $index === 0 ? '' : ' ' . $condition->boolean . ' ';
            $sql .= $this->compileCondition($condition, $bindings);
        }

        return $sql;
    }

    /**
     * @param list<mixed> $bindings
     * @param-out list<mixed> $bindings
     */
    private function compileCondition(Where $where, array &$bindings): string
    {
        $not = $where->not ? 'not ' : '';

        switch ($where->type) {
            case Where::RAW:
                return $where->column instanceof Expression ? $this->expression($where->column, $bindings) : '';

            case Where::NESTED:
                $nested = $this->builder($where->value);

                return '(' . $this->compileConditions($nested->wheres, $bindings) . ')';

            case Where::EXISTS:
                [$sql, $subBindings] = $this->compileSelect($this->builder($where->value));
                array_push($bindings, ...$subBindings);

                return $not . 'exists (' . $sql . ')';
        }

        $column = $this->wrapValue($this->column($where), $bindings);

        switch ($where->type) {
            case Where::NULL:
                return $column . ' is ' . $not . 'null';

            case Where::COLUMN:
                $second = is_string($where->value) ? $where->value : '';

                return $column . ' ' . $where->operator . ' ' . $this->wrap($second);

            case Where::BETWEEN:
                $range = is_array($where->value) ? array_values($where->value) : [];

                return $column . ' ' . $not . 'between ' . $this->parameter($range[0] ?? null, $bindings)
                    . ' and ' . $this->parameter($range[1] ?? null, $bindings);

            case Where::IN:
                if ($where->value instanceof Builder) {
                    return $column . ' ' . $not . 'in ' . $this->parameter($where->value, $bindings);
                }
                $values = is_array($where->value) ? $where->value : [];
                if ($values === []) {
                    // Nothing is IN an empty list; everything is NOT IN it.
                    return $where->not ? '1 = 1' : '1 = 0';
                }
                $placeholders = [];
                foreach ($values as $value) {
                    $placeholders[] = $this->parameter($value, $bindings);
                }

                return $column . ' ' . $not . 'in (' . implode(', ', $placeholders) . ')';

            default:
                return $column . ' ' . $where->operator . ' ' . $this->parameter($where->value, $bindings);
        }
    }

    private function column(Where $where): string|Expression
    {
        if ($where->column === null) {
            throw new DatabaseException('The condition has no column.');
        }

        return $where->column;
    }

    private function builder(mixed $value): Builder
    {
        if (!$value instanceof Builder) {
            throw new DatabaseException('Expected a subquery.');
        }

        return $value;
    }

    private function aggregateNeedsSubquery(Builder $query): bool
    {
        return $query->groups !== [] || $query->distinct || $query->limit !== null || $query->offset !== null;
    }

    private function compileAggregateColumn(string $function, string $column): string
    {
        $function = strtolower($function);
        if (!in_array($function, ['count', 'sum', 'avg', 'min', 'max'], true)) {
            throw new InvalidArgumentException(sprintf('Unknown aggregate "%s".', $function));
        }
        $wrapped = $column === '*' ? '*' : $this->wrap($column);

        return $function . '(' . $wrapped . ') as ' . $this->quote('aggregate');
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function compileAggregateSubquery(Builder $query): array
    {
        $aggregate = $query->aggregate ?? ['function' => 'count', 'column' => '*'];
        $inner = clone $query;
        $inner->aggregate = null;
        $column = $aggregate['column'];
        if ($column !== '*' && ($inner->columns === [] || $aggregate['function'] !== 'count')) {
            $inner->columns = [$column];
        }
        [$sql, $bindings] = $this->compileSelect($inner);

        $outer = $column === '*' ? '*' : $this->wrapSegment(self::lastSegment($column));
        if ($aggregate['function'] === 'count' && $column !== '*') {
            $outer = '*';
        }

        return [
            sprintf(
                'select %s(%s) as %s from (%s) as %s',
                strtolower($aggregate['function']),
                $outer,
                $this->quote('aggregate'),
                $sql,
                $this->quote('aggregate_table'),
            ),
            $bindings,
        ];
    }

    private static function lastSegment(string $column): string
    {
        $position = strrpos($column, '.');

        return $position === false ? $column : substr($column, $position + 1);
    }
}
