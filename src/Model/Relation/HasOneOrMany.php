<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model\Relation;

use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Model\ModelQuery;

/**
 * The related table holds a foreign key to this model.
 *
 * @template TRelated of Model
 * @extends Relation<TRelated>
 */
abstract class HasOneOrMany extends Relation
{
    public function query(): ModelQuery
    {
        $query = $this->related->newQuery();
        $key = $this->parent->getRawAttribute($this->localKey);
        if ($key === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where($this->foreignKey, '=', $key);
        }

        return $query;
    }

    /**
     * Create a related model linked to the parent.
     *
     * @param array<string, mixed> $attributes
     * @return TRelated
     */
    public function create(array $attributes = []): Model
    {
        $model = $this->related->newInstance($attributes);
        $model->setAttribute($this->foreignKey, $this->parent->getRawAttribute($this->localKey));
        $model->save();

        return $model;
    }

    public function eagerLoad(array $parents, string $name, array $nested): void
    {
        $grouped = [];
        $keys = self::keys($parents, $this->localKey);
        if ($keys !== []) {
            $results = $this->related->newQuery()->with(...$nested)->whereIn($this->foreignKey, $keys)->get();
            foreach ($results as $model) {
                $key = self::key($model->getRawAttribute($this->foreignKey));
                if ($key !== null) {
                    $grouped[$key][] = $model;
                }
            }
        }

        foreach ($parents as $parent) {
            $key = self::key($parent->getRawAttribute($this->localKey));
            $this->match($parent, $name, $key === null ? [] : ($grouped[$key] ?? []));
        }
    }

    /** @param list<TRelated> $models The parent's related models. */
    abstract protected function match(Model $parent, string $name, array $models): void;
}
