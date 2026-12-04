<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model\Relation;

use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Model\ModelQuery;

/**
 * This model holds a foreign key to the related one: a post belongs to a user.
 * $foreignKey is on this model; $localKey is the owner's key.
 *
 * @template TRelated of Model
 * @extends Relation<TRelated>
 */
final class BelongsTo extends Relation
{
    /**
     * @param TRelated $related
     * @param string $relationName The relation method's name, so associate() can cache the owner.
     */
    public function __construct(
        Model $parent,
        Model $related,
        string $foreignKey,
        string $ownerKey,
        private readonly string $relationName = '',
    ) {
        parent::__construct($parent, $related, $foreignKey, $ownerKey);
    }

    public function query(): ModelQuery
    {
        $query = $this->related->newQuery();
        $key = $this->parent->getRawAttribute($this->foreignKey);
        if ($key === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where($this->localKey, '=', $key);
        }

        return $query;
    }

    /** @return TRelated|null */
    public function getResults(): ?Model
    {
        return $this->parent->getRawAttribute($this->foreignKey) === null ? null : $this->query()->first();
    }

    /**
     * Point the parent at $owner (or at nothing). Save the parent afterwards.
     *
     * @param TRelated|null $owner
     */
    public function associate(?Model $owner): Model
    {
        $this->parent->setAttribute($this->foreignKey, $owner?->getRawAttribute($this->localKey));
        if ($this->relationName !== '') {
            $this->parent->setRelation($this->relationName, $owner);
        }

        return $this->parent;
    }

    public function eagerLoad(array $parents, string $name, array $nested): void
    {
        $owners = [];
        $keys = self::keys($parents, $this->foreignKey);
        if ($keys !== []) {
            $results = $this->related->newQuery()->with(...$nested)->whereIn($this->localKey, $keys)->get();
            foreach ($results as $model) {
                $key = self::key($model->getRawAttribute($this->localKey));
                if ($key !== null) {
                    $owners[$key] = $model;
                }
            }
        }

        foreach ($parents as $parent) {
            $key = self::key($parent->getRawAttribute($this->foreignKey));
            $parent->setRelation($name, $key === null ? null : ($owners[$key] ?? null));
        }
    }
}
