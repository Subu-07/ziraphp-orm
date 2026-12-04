<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model\Relation;

use BadMethodCallException;
use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Model\ModelQuery;

/**
 * A relation between two models. Other method calls start a constrained
 * query: $user->posts()->where('published', true)->get().
 *
 * @template TRelated of Model
 * @mixin ModelQuery<TRelated>
 */
abstract class Relation
{
    /** @param TRelated $related An instance of the related model. */
    public function __construct(
        protected readonly Model $parent,
        protected readonly Model $related,
        protected readonly string $foreignKey,
        protected readonly string $localKey,
    ) {
    }

    /**
     * The related models' query, constrained to this parent.
     *
     * @return ModelQuery<TRelated>
     */
    abstract public function query(): ModelQuery;

    /** @return TRelated|list<TRelated>|null */
    abstract public function getResults(): Model|array|null;

    /**
     * Load this relation onto many parents with one query.
     *
     * @param list<Model> $parents
     * @param list<string> $nested Relations to load on the related models.
     */
    abstract public function eagerLoad(array $parents, string $name, array $nested): void;

    /** @param list<mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        $query = $this->query();
        if (!method_exists($query, $method) && !method_exists($query->toBase(), $method)) {
            throw new BadMethodCallException(sprintf('Call to undefined method %s::%s().', static::class, $method));
        }

        return $query->{$method}(...$arguments);
    }

    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    public function getLocalKey(): string
    {
        return $this->localKey;
    }

    /** @return TRelated */
    public function getRelated(): Model
    {
        return $this->related;
    }

    /** A value usable as an array key, or null. */
    protected static function key(mixed $value): ?string
    {
        return is_int($value) || is_string($value) ? (string) $value : null;
    }

    /**
     * Distinct non-null values of an attribute across models.
     *
     * @param list<Model> $models
     * @return list<int|string>
     */
    protected static function keys(array $models, string $attribute): array
    {
        $keys = [];
        foreach ($models as $model) {
            $value = $model->getRawAttribute($attribute);
            if (is_int($value) || is_string($value)) {
                $keys[(string) $value] = $value;
            }
        }

        return array_values($keys);
    }
}
