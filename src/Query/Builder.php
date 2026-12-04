<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query;

use Closure;
use InvalidArgumentException;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Expression;

/**
 * Fluent SQL query builder. Values are always bound, never interpolated;
 * identifiers are validated and quoted.
 *
 *     $posts = $db->table('posts')
 *         ->select('id', 'title')
 *         ->where('published', true)
 *         ->whereIn('category_id', [1, 2])
 *         ->latest()
 *         ->limit(10)
 *         ->get();
 *
 * The public properties hold the query's parts for the grammars; change them
 * through the methods.
 */
final class Builder
{
    public const OPERATORS = [
        '=', '<', '>', '<=', '>=', '<>', '!=',
        'like', 'not like', 'ilike', 'not ilike',
    ];

    public string|Expression|null $from = null;

    /** @var list<string|Expression> */
    public array $columns = [];

    public bool $distinct = false;

    /** @var list<JoinClause> */
    public array $joins = [];

    /** @var list<Where> */
    public array $wheres = [];

    /** @var list<string|Expression> */
    public array $groups = [];

    /** @var list<Where> */
    public array $havings = [];

    /** @var list<array{column: string|Expression, direction: 'asc'|'desc'}> */
    public array $orders = [];

    public ?int $limit = null;

    public ?int $offset = null;

    /** @var 'update'|'shared'|null */
    public ?string $lock = null;

    /** @var array{function: string, column: string}|null */
    public ?array $aggregate = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /** A fresh query on the same connection. */
    public function newQuery(): self
    {
        return new self($this->connection);
    }

    /** Validate and normalise a comparison operator. */
    public static function operator(string $operator): string
    {
        $normalised = strtolower(trim($operator));
        if (!in_array($normalised, self::OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid operator "%s". Use one of: %s.',
                $operator,
                implode(', ', self::OPERATORS),
            ));
        }

        return $normalised;
    }

    public function from(string|Expression $table): self
    {
        $this->from = $table;

        return $this;
    }

    public function table(string|Expression $table): self
    {
        return $this->from($table);
    }

    public function select(string|Expression ...$columns): self
    {
        $this->columns = array_values($columns);

        return $this;
    }

    public function addSelect(string|Expression ...$columns): self
    {
        array_push($this->columns, ...array_values($columns));

        return $this;
    }

    /** @param list<mixed> $bindings */
    public function selectRaw(string $sql, array $bindings = []): self
    {
        $this->columns[] = new Expression($sql, $bindings);

        return $this;
    }

    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;

        return $this;
    }

    /**
     * @param string|Closure(JoinClause): void $first A column, or a callback that adds ON conditions.
     * @param 'inner'|'left'|'right' $type
     */
    public function join(
        string|Expression $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null,
        string $type = 'inner',
    ): self {
        $join = new JoinClause($table, $type);
        if ($first instanceof Closure) {
            $first($join);
        } else {
            if ($operator === null) {
                throw new InvalidArgumentException('join() needs an operator and a second column.');
            }
            if ($second === null) {
                [$operator, $second] = ['=', $operator];
            }
            $join->on($first, $operator, $second);
        }
        $this->joins[] = $join;

        return $this;
    }

    /** @param string|Closure(JoinClause): void $first */
    public function leftJoin(
        string|Expression $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null,
    ): self {
        return $this->join($table, $first, $operator, $second, 'left');
    }

    /** @param string|Closure(JoinClause): void $first */
    public function rightJoin(
        string|Expression $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null,
    ): self {
        return $this->join($table, $first, $operator, $second, 'right');
    }

    public function crossJoin(string|Expression $table): self
    {
        $this->joins[] = new JoinClause($table, 'cross');

        return $this;
    }

    /**
     * Add a condition:
     *
     *     where('status', 'active')            // status = ?
     *     where('votes', '>', 100)              // votes > ?
     *     where(['status' => 'active', 'type' => 2])
     *     where(fn (Builder $q) => $q->where('a', 1)->orWhere('b', 2))   // ( ... )
     *
     * @param string|Expression|array<string, mixed>|Closure(self): mixed $column
     */
    public function where(
        string|Expression|array|Closure $column,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): self {
        return $this->addWhere($column, $operator, $value, self::boolean($boolean), func_num_args());
    }

    /** @param string|Expression|array<string, mixed>|Closure(self): mixed $column */
    public function orWhere(string|Expression|array|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addWhere($column, $operator, $value, 'or', func_num_args());
    }

    /** Compare two columns. */
    public function whereColumn(string $first, string $operator, ?string $second = null, string $boolean = 'and'): self
    {
        if ($second === null) {
            [$operator, $second] = ['=', $operator];
        }
        $this->wheres[] = new Where(Where::COLUMN, self::boolean($boolean), $first, self::operator($operator), $second);

        return $this;
    }

    public function orWhereColumn(string $first, string $operator, ?string $second = null): self
    {
        return $this->whereColumn($first, $operator, $second, 'or');
    }

    /**
     * @param iterable<mixed>|self|Closure(self): mixed $values A list, or a subquery.
     */
    public function whereIn(
        string|Expression $column,
        iterable|self|Closure $values,
        string $boolean = 'and',
        bool $not = false,
    ): self {
        if ($values instanceof Closure) {
            $values = $this->subQuery($values);
        } elseif (!$values instanceof self) {
            $list = [];
            foreach ($values as $value) {
                $list[] = $value;
            }
            $values = $list;
        }
        $this->wheres[] = new Where(Where::IN, self::boolean($boolean), $column, '=', $values, $not);

        return $this;
    }

    /** @param iterable<mixed>|self|Closure(self): mixed $values */
    public function orWhereIn(string|Expression $column, iterable|self|Closure $values): self
    {
        return $this->whereIn($column, $values, 'or');
    }

    /** @param iterable<mixed>|self|Closure(self): mixed $values */
    public function whereNotIn(string|Expression $column, iterable|self|Closure $values, string $boolean = 'and'): self
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /** @param iterable<mixed>|self|Closure(self): mixed $values */
    public function orWhereNotIn(string|Expression $column, iterable|self|Closure $values): self
    {
        return $this->whereIn($column, $values, 'or', true);
    }

    public function whereNull(string|Expression $column, string $boolean = 'and', bool $not = false): self
    {
        $this->wheres[] = new Where(Where::NULL, self::boolean($boolean), $column, '=', null, $not);

        return $this;
    }

    public function orWhereNull(string|Expression $column): self
    {
        return $this->whereNull($column, 'or');
    }

    public function whereNotNull(string|Expression $column, string $boolean = 'and'): self
    {
        return $this->whereNull($column, $boolean, true);
    }

    public function orWhereNotNull(string|Expression $column): self
    {
        return $this->whereNull($column, 'or', true);
    }

    public function whereBetween(
        string|Expression $column,
        mixed $low,
        mixed $high,
        string $boolean = 'and',
        bool $not = false,
    ): self {
        $this->wheres[] = new Where(Where::BETWEEN, self::boolean($boolean), $column, '=', [$low, $high], $not);

        return $this;
    }

    public function orWhereBetween(string|Expression $column, mixed $low, mixed $high): self
    {
        return $this->whereBetween($column, $low, $high, 'or');
    }

    public function whereNotBetween(string|Expression $column, mixed $low, mixed $high, string $boolean = 'and'): self
    {
        return $this->whereBetween($column, $low, $high, $boolean, true);
    }

    /** @param list<mixed> $bindings */
    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'and'): self
    {
        $this->wheres[] = new Where(Where::RAW, self::boolean($boolean), new Expression($sql, $bindings));

        return $this;
    }

    /** @param list<mixed> $bindings */
    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        return $this->whereRaw($sql, $bindings, 'or');
    }

    /** @param self|Closure(self): mixed $query */
    public function whereExists(self|Closure $query, string $boolean = 'and', bool $not = false): self
    {
        $query = $query instanceof Closure ? $this->subQuery($query) : $query;
        $this->wheres[] = new Where(Where::EXISTS, self::boolean($boolean), null, '=', $query, $not);

        return $this;
    }

    /** @param self|Closure(self): mixed $query */
    public function orWhereExists(self|Closure $query): self
    {
        return $this->whereExists($query, 'or');
    }

    /** @param self|Closure(self): mixed $query */
    public function whereNotExists(self|Closure $query, string $boolean = 'and'): self
    {
        return $this->whereExists($query, $boolean, true);
    }

    public function groupBy(string|Expression ...$columns): self
    {
        array_push($this->groups, ...array_values($columns));

        return $this;
    }

    public function having(string|Expression $column, string $operator, mixed $value, string $boolean = 'and'): self
    {
        $this->havings[] = new Where(Where::BASIC, self::boolean($boolean), $column, self::operator($operator), $value);

        return $this;
    }

    public function orHaving(string|Expression $column, string $operator, mixed $value): self
    {
        return $this->having($column, $operator, $value, 'or');
    }

    /** @param list<mixed> $bindings */
    public function havingRaw(string $sql, array $bindings = [], string $boolean = 'and'): self
    {
        $this->havings[] = new Where(Where::RAW, self::boolean($boolean), new Expression($sql, $bindings));

        return $this;
    }

    public function orderBy(string|Expression $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);
        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new InvalidArgumentException('Order direction must be "asc" or "desc".');
        }
        $this->orders[] = ['column' => $column, 'direction' => $direction];

        return $this;
    }

    public function orderByDesc(string|Expression $column): self
    {
        return $this->orderBy($column, 'desc');
    }

    /** @param list<mixed> $bindings */
    public function orderByRaw(string $sql, array $bindings = []): self
    {
        return $this->orderBy(new Expression($sql, $bindings));
    }

    public function latest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'desc');
    }

    public function oldest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'asc');
    }

    /** Remove all orderings. */
    public function reorder(): self
    {
        $this->orders = [];

        return $this;
    }

    public function limit(?int $limit): self
    {
        $this->limit = $limit === null ? null : max(0, $limit);

        return $this;
    }

    public function take(?int $limit): self
    {
        return $this->limit($limit);
    }

    public function offset(?int $offset): self
    {
        $this->offset = $offset === null ? null : max(0, $offset);

        return $this;
    }

    public function skip(?int $offset): self
    {
        return $this->offset($offset);
    }

    public function forPage(int $page, int $perPage = 15): self
    {
        return $this->offset((max(1, $page) - 1) * $perPage)->limit($perPage);
    }

    /** Lock the selected rows until the transaction ends (SELECT ... FOR UPDATE). Ignored by SQLite. */
    public function lockForUpdate(): self
    {
        $this->lock = 'update';

        return $this;
    }

    /** Shared lock (FOR SHARE / LOCK IN SHARE MODE). Ignored by SQLite. */
    public function sharedLock(): self
    {
        $this->lock = 'shared';

        return $this;
    }

    /**
     * Apply $callback when $condition is truthy, else $default if given.
     *
     * @param callable(self, mixed): mixed $callback
     * @param (callable(self, mixed): mixed)|null $default
     */
    public function when(mixed $condition, callable $callback, ?callable $default = null): self
    {
        if ($condition) {
            $callback($this, $condition);
        } elseif ($default !== null) {
            $default($this, $condition);
        }

        return $this;
    }

    public function toSql(): string
    {
        return $this->connection->getQueryGrammar()->compileSelect($this)[0];
    }

    /** @return list<mixed> */
    public function getBindings(): array
    {
        return $this->connection->getQueryGrammar()->compileSelect($this)[1];
    }

    /** @return list<array<string, mixed>> */
    public function get(string|Expression ...$columns): array
    {
        $query = $columns === [] ? $this : (clone $this)->select(...$columns);
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileSelect($query);

        return $this->connection->select($sql, $bindings, $this->lock === null);
    }

    /** @return array<string, mixed>|null */
    public function first(string|Expression ...$columns): ?array
    {
        return (clone $this)->limit(1)->get(...$columns)[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function find(int|string $id, string $column = 'id'): ?array
    {
        return (clone $this)->where($column, '=', $id)->first();
    }

    /** The value of one column of the first row. */
    public function value(string $column): mixed
    {
        $row = $this->first($column);

        return $row === null ? null : (array_values($row)[0] ?? null);
    }

    /**
     * One column's values, optionally keyed by another column.
     *
     * @return array<array-key, mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $rows = $this->get(...($key === null ? [$column] : [$column, $key]));
        $valueKey = self::lastSegment($column);
        $keyKey = $key === null ? null : self::lastSegment($key);

        $result = [];
        foreach ($rows as $row) {
            $value = $row[$valueKey] ?? null;
            if ($keyKey === null) {
                $result[] = $value;
                continue;
            }
            $rowKey = $row[$keyKey] ?? null;
            $result[is_int($rowKey) ? $rowKey : (is_scalar($rowKey) ? (string) $rowKey : '')] = $value;
        }

        return $result;
    }

    public function count(string $column = '*'): int
    {
        $count = $this->aggregate('count', $column);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function sum(string $column): int|float
    {
        $value = $this->aggregate('sum', $column);

        return self::number($value) ?? 0;
    }

    public function avg(string $column): ?float
    {
        $value = self::number($this->aggregate('avg', $column));

        return $value === null ? null : (float) $value;
    }

    public function min(string $column): mixed
    {
        return $this->aggregate('min', $column);
    }

    public function max(string $column): mixed
    {
        return $this->aggregate('max', $column);
    }

    public function exists(): bool
    {
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileExists($this);
        $value = $this->connection->scalar($sql, $bindings);

        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    /** @return Page<array<string, mixed>> */
    public function paginate(int $perPage = 15, int $page = 1): Page
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $total = (clone $this)->reorder()->count();
        $items = $total === 0 ? [] : (clone $this)->forPage($page, $perPage)->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * Run $callback on each chunk of rows. Return false from it to stop.
     * Order the query, or rows may repeat or be skipped between chunks.
     *
     * @param callable(list<array<string, mixed>>, int): mixed $callback
     */
    public function chunk(int $size, callable $callback): bool
    {
        $size = max(1, $size);
        for ($page = 1;; ++$page) {
            $rows = (clone $this)->forPage($page, $size)->get();
            if ($rows === []) {
                return true;
            }
            if ($callback($rows, $page) === false) {
                return false;
            }
            if (count($rows) < $size) {
                return true;
            }
        }
    }

    /**
     * Insert one row (an associative array) or many (a list of them).
     *
     * @param array<string, mixed>|list<array<string, mixed>> $values
     */
    public function insert(array $values): bool
    {
        $rows = self::rows($values);
        if ($rows === []) {
            return true;
        }
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileInsert($this, $rows);

        return $this->connection->insert($sql, $bindings);
    }

    /**
     * Insert one row and return its generated id.
     *
     * @param array<string, mixed> $values
     */
    public function insertGetId(array $values, string $keyName = 'id'): int|string
    {
        $grammar = $this->connection->getQueryGrammar();
        [$sql, $bindings] = $grammar->compileInsertGetId($this, $values, $keyName);

        if (!$grammar->supportsReturning()) {
            $this->connection->insert($sql, $bindings);

            return $this->connection->lastInsertId();
        }

        $row = $this->connection->returning($sql, $bindings)[0] ?? [];
        $id = $row[$keyName] ?? null;
        if (is_int($id)) {
            return $id;
        }
        if (!is_string($id)) {
            throw new DatabaseException(sprintf('The insert did not return a "%s" value.', $keyName));
        }

        return ctype_digit($id) && strlen($id) < 19 ? (int) $id : $id;
    }

    /**
     * @param array<string, mixed> $values
     * @return int Affected rows.
     */
    public function update(array $values): int
    {
        if ($values === []) {
            return 0;
        }
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileUpdate($this, $values);

        return $this->connection->update($sql, $bindings);
    }

    /**
     * Insert a row, or update the first row matching $attributes.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public function updateOrInsert(array $attributes, array $values = []): bool
    {
        $query = (clone $this)->where($attributes);
        if (!$query->exists()) {
            return $this->insert([...$attributes, ...$values]);
        }
        if ($values !== []) {
            $query->update($values);
        }

        return true;
    }

    /** @param array<string, mixed> $extra Other columns to set. */
    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        $wrapped = $this->connection->getQueryGrammar()->wrap($column);

        return $this->update([$column => new Expression($wrapped . ' + ?', [$amount]), ...$extra]);
    }

    /** @param array<string, mixed> $extra */
    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        $wrapped = $this->connection->getQueryGrammar()->wrap($column);

        return $this->update([$column => new Expression($wrapped . ' - ?', [$amount]), ...$extra]);
    }

    /** @return int Deleted rows. */
    public function delete(int|string|null $id = null, string $column = 'id'): int
    {
        $query = $id === null ? $this : (clone $this)->where($column, '=', $id);
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileDelete($query);

        return $this->connection->delete($sql, $bindings);
    }

    /** Delete every row and reset the auto-increment counter. */
    public function truncate(): void
    {
        foreach ($this->connection->getQueryGrammar()->compileTruncate($this) as $sql => $bindings) {
            $this->connection->statement($sql, $bindings);
        }

        // SQLite keeps AUTOINCREMENT counters in sqlite_sequence, which exists
        // only once some table uses AUTOINCREMENT.
        if ($this->connection->getDriverName() === 'sqlite' && is_string($this->from)) {
            $sequences = $this->connection->scalar(
                "select count(*) from sqlite_master where type = 'table' and name = 'sqlite_sequence'",
                [],
                false,
            );
            if ($sequences !== 0 && $sequences !== '0' && $sequences !== null) {
                $this->connection->statement('delete from sqlite_sequence where name = ?', [$this->from]);
            }
        }
    }

    /** @internal Used by the grammars. */
    public function requireTable(): string|Expression
    {
        if ($this->from === null) {
            throw new DatabaseException('The query has no table; call from() or table() first.');
        }

        return $this->from;
    }

    private function aggregate(string $function, string $column): mixed
    {
        $query = clone $this;
        if ($query->limit === null && $query->offset === null) {
            $query->orders = [];
        }
        $query->aggregate = ['function' => $function, 'column' => $column];
        [$sql, $bindings] = $this->connection->getQueryGrammar()->compileSelect($query);

        return $this->connection->scalar($sql, $bindings);
    }

    /**
     * @param string|Expression|array<string, mixed>|Closure(self): mixed $column
     * @param 'and'|'or' $boolean
     */
    private function addWhere(
        string|Expression|array|Closure $column,
        mixed $operator,
        mixed $value,
        string $boolean,
        int $argumentCount,
    ): self {
        if ($column instanceof Closure) {
            $nested = $this->newQuery();
            $column($nested);
            if ($nested->wheres !== []) {
                $this->wheres[] = new Where(Where::NESTED, $boolean, null, '=', $nested);
            }

            return $this;
        }

        if (is_array($column)) {
            return $this->addWhere(function (self $query) use ($column): void {
                foreach ($column as $key => $item) {
                    $query->where($key, '=', $item);
                }
            }, null, null, $boolean, 1);
        }

        if ($argumentCount === 2) {
            [$operator, $value] = ['=', $operator];
        }
        if (!is_string($operator)) {
            throw new InvalidArgumentException('The where() operator must be a string.');
        }
        $operator = self::operator($operator);

        if ($value === null) {
            return match ($operator) {
                '=' => $this->whereNull($column, $boolean),
                '!=', '<>' => $this->whereNotNull($column, $boolean),
                default => throw new InvalidArgumentException(
                    sprintf('Cannot compare with NULL using "%s".', $operator),
                ),
            };
        }
        if ($value instanceof Closure) {
            $subQuery = $this->newQuery();
            $value($subQuery);
            $value = $subQuery;
        }

        $this->wheres[] = new Where(Where::BASIC, $boolean, $column, $operator, $value);

        return $this;
    }

    /** @param Closure(self): mixed $callback */
    private function subQuery(Closure $callback): self
    {
        $query = $this->newQuery();
        $callback($query);

        return $query;
    }

    /** @return 'and'|'or' */
    private static function boolean(string $boolean): string
    {
        $boolean = strtolower($boolean);
        if ($boolean !== 'and' && $boolean !== 'or') {
            throw new InvalidArgumentException('The boolean must be "and" or "or".');
        }

        return $boolean;
    }

    /**
     * @param array<string, mixed>|list<array<string, mixed>> $values
     * @return list<array<string, mixed>>
     */
    private static function rows(array $values): array
    {
        if ($values === []) {
            return [];
        }
        if (!array_is_list($values)) {
            /** @var array<string, mixed> $values */
            return [$values];
        }

        $rows = [];
        foreach ($values as $row) {
            if (!is_array($row) || $row === [] || array_is_list($row)) {
                throw new InvalidArgumentException('insert() takes a row or a list of rows keyed by column name.');
            }
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    private static function lastSegment(string $column): string
    {
        if (preg_match('/\s+as\s+(\S+)$/i', $column, $match) === 1) {
            return $match[1];
        }
        $position = strrpos($column, '.');

        return $position === false ? $column : substr($column, $position + 1);
    }

    private static function number(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') || stripos($value, 'e') !== false ? (float) $value : (int) $value;
        }

        return null;
    }
}
