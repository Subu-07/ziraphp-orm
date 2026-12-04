<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model\Relation;

use ZiraPHP\Orm\Model\Model;

/**
 * The related table holds a foreign key to this model: a user has many posts.
 *
 * @template TRelated of Model
 * @extends HasOneOrMany<TRelated>
 */
final class HasMany extends HasOneOrMany
{
    /** @return list<TRelated> */
    public function getResults(): array
    {
        return $this->parent->getRawAttribute($this->localKey) === null ? [] : $this->query()->get();
    }

    protected function match(Model $parent, string $name, array $models): void
    {
        $parent->setRelation($name, $models);
    }
}
