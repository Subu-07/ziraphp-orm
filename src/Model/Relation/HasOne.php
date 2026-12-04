<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model\Relation;

use ZiraPHP\Orm\Model\Model;

/**
 * The related table holds a foreign key to this model, with at most one
 * row per parent: a user has one profile.
 *
 * @template TRelated of Model
 * @extends HasOneOrMany<TRelated>
 */
final class HasOne extends HasOneOrMany
{
    /** @return TRelated|null */
    public function getResults(): ?Model
    {
        return $this->parent->getRawAttribute($this->localKey) === null ? null : $this->query()->first();
    }

    protected function match(Model $parent, string $name, array $models): void
    {
        $parent->setRelation($name, $models[0] ?? null);
    }
}
