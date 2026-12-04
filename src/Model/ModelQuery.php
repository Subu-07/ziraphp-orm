<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model;

use BadMethodCallException;
use Closure;
use ZiraPHP\Orm\Exception\ModelNotFoundException;
use ZiraPHP\Orm\Expression;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Query\Page;

/**
 * A query that returns models. Conditions, ordering and aggregates are
 * passed to the underlying Builder; nested where() closures receive that
 * Builder.
 *
 * @template TModel of Model
 *
 * @method $this where(string|Expression|array<mixed>|Closure $column, mixed $operator = null, mixed $value = null)
 * @method $this orWhere(string|Expression|array<mixed>|Closure $column, mixed $operator = null, mixed $value = null)
 * @method $this whereColumn(string $first, string $operator, ?string $second = null)
 * @method $this whereIn(string|Expression $column, iterable<mixed>|Builder|Closure $values)
 * @method $this orWhereIn(string|Expression $column, iterable<mixed>|Builder|Closure $values)
 * @method $this whereNotIn(string|Expression $column, iterable<mixed>|Builder|Closure $values)
 * @method $this whereNull(string|Expression $column)
 * @method $this orWhereNull(string|Expression $column)
 * @method $this whereNotNull(string|Expression $column)
 * @method $this whereBetween(string|Expression $column, mixed $low, mixed $high)
 * @method $this whereNotBetween(string|Expression $column, mixed $low, mixed $high)
 * @method $this whereRaw(string $sql, list<mixed> $bindings = [])
 * @method $this orWhereRaw(string $sql, list<mixed> $bindings = [])
 * @method $this whereExists(Builder|Closure $query)
 * @method $this whereNotExists(Builder|Closure $query)
 * @method $this select(string|Expression ...$columns)
 * @method $this addSelect(string|Expression ...$columns)
 * @method $this selectRaw(string $sql, list<mixed> $bindings = [])
 * @method $this distinct(bool $distinct = true)
 * @method $this join(string|Expression $table, string|Closure $first, ?string $operator = null, ?string $second = null)
 * @method $this leftJoin(string|Expression $table, string|Closure $first, ?string $op = null, ?string $second = null)
 * @method $this groupBy(string|Expression ...$columns)
 * @method $this having(string|Expression $column, string $operator, mixed $value)
 * @method $this orderBy(string|Expression $column, string $direction = 'asc')
 * @method $this orderByDesc(string|Expression $column)
 * @method $this orderByRaw(string $sql, list<mixed> $bindings = [])
 * @method $this latest(string $column = 'created_at')
 * @method $this oldest(string $column = 'created_at')
 * @method $this reorder()
 * @method $this limit(?int $limit)
 * @method $this take(?int $limit)
 * @method $this offset(?int $offset)
 * @method $this skip(?int $offset)
 * @method $this forPage(int $page, int $perPage = 15)
 * @method $this lockForUpdate()
 * @method $this sharedLock()
 * @method int count(string $column = '*')
 * @method int|float sum(string $column)
 * @method float|null avg(string $column)
 * @method mixed min(string $column)
 * @method mixed max(string $column)
 * @method bool exists()
 * @method bool doesntExist()
 * @method array<array-key, mixed> pluck(string $column, ?string $key = null)
 * @method mixed value(string $column)
 * @method int update(array<string, mixed> $values)
 * @method int increment(string $column, int|float $amount = 1, array<string, mixed> $extra = [])
 * @method int decrement(string $column, int|float $amount = 1, array<string, mixed> $extra = [])
 * @method int delete()
 * @method string toSql()
 * @method list<mixed> getBindings()
 */
final class ModelQuery
{
    /** @var list<string> */
    private array $eagerLoad = [];

    /** @param TModel $model */
    public function __construct(
        private readonly Model $model,
        private Builder $query,
    ) {
    }

    /** @param list<mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        if (!method_exists($this->query, $method) || str_starts_with($method, '__')) {
            throw new BadMethodCallException(sprintf('Call to undefined method %s::%s().', self::class, $method));
        }
        $result = $this->query->{$method}(...$arguments);

        return $result === $this->query ? $this : $result;
    }

    public function __clone()
    {
        $this->query = clone $this->query;
    }

    /** @return TModel */
    public function getModel(): Model
    {
        return $this->model;
    }

    /** The underlying query builder. */
    public function toBase(): Builder
    {
        return $this->query;
    }

    /**
     * Eager-load relations: "posts", or nested "posts.comments".
     *
     * @return $this
     */
    public function with(string ...$relations): self
    {
        foreach ($relations as $relation) {
            if (!in_array($relation, $this->eagerLoad, true)) {
                $this->eagerLoad[] = $relation;
            }
        }

        return $this;
    }

    /**
     * @param callable(self<TModel>, mixed): mixed $callback
     * @param (callable(self<TModel>, mixed): mixed)|null $default
     * @return $this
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

    /** @return list<TModel> */
    public function get(): array
    {
        $models = array_map(fn (array $row): Model => $this->model->newFromRow($row), $this->query->get());
        $this->eagerLoadOn($models);

        return $models;
    }

    /** @return TModel|null */
    public function first(): ?Model
    {
        $query = clone $this;
        $query->query->limit(1);

        return $query->get()[0] ?? null;
    }

    /**
     * @return TModel
     * @throws ModelNotFoundException
     */
    public function firstOrFail(): Model
    {
        return $this->first() ?? throw ModelNotFoundException::for($this->model::class);
    }

    /** @return TModel|null */
    public function find(int|string $id): ?Model
    {
        $query = clone $this;
        $query->query->where($this->qualifiedKey(), '=', $id);

        return $query->first();
    }

    /**
     * @return TModel
     * @throws ModelNotFoundException
     */
    public function findOrFail(int|string $id): Model
    {
        return $this->find($id) ?? throw ModelNotFoundException::for($this->model::class, $id);
    }

    /**
     * @param list<int|string> $ids
     * @return list<TModel>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $query = clone $this;
        $query->query->whereIn($this->qualifiedKey(), $ids);

        return $query->get();
    }

    /** @return Page<TModel> */
    public function paginate(int $perPage = 15, int $page = 1): Page
    {
        $rows = $this->query->paginate($perPage, $page);
        $models = array_map(fn (array $row): Model => $this->model->newFromRow($row), $rows->items);
        $this->eagerLoadOn($models);

        return new Page($models, $rows->total, $rows->perPage, $rows->currentPage);
    }

    /**
     * Run $callback on each chunk of models; return false from it to stop.
     *
     * @param callable(list<TModel>, int): mixed $callback
     */
    public function chunk(int $size, callable $callback): bool
    {
        return $this->query->chunk($size, function (array $rows, int $page) use ($callback): mixed {
            $models = array_map(fn (array $row): Model => $this->model->newFromRow($row), $rows);
            $this->eagerLoadOn($models);

            return $callback($models, $page);
        });
    }

    /**
     * @param array<string, mixed> $attributes
     * @return TModel
     */
    public function create(array $attributes = []): Model
    {
        $model = $this->model->newInstance($attributes);
        $model->save();

        return $model;
    }

    /**
     * Load the requested relations onto models from this query.
     *
     * @internal
     * @param list<Model> $models
     */
    public function eagerLoadOn(array $models): void
    {
        if ($models === [] || $this->eagerLoad === []) {
            return;
        }

        /** @var array<string, list<string>> $groups relation => nested relations */
        $groups = [];
        foreach ($this->eagerLoad as $path) {
            $parts = explode('.', $path, 2);
            $groups[$parts[0]] ??= [];
            if (isset($parts[1])) {
                $groups[$parts[0]][] = $parts[1];
            }
        }

        foreach ($groups as $name => $nested) {
            $this->model->relation($name)->eagerLoad($models, $name, $nested);
        }
    }

    private function qualifiedKey(): string
    {
        return $this->model->getTable() . '.' . $this->model->getKeyName();
    }
}
