<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Exception;

/** findOrFail(), firstOrFail() or refresh() found no row. */
final class ModelNotFoundException extends DatabaseException
{
    private string $model = '';

    private int|string|null $id = null;

    /** @param class-string $model */
    public static function for(string $model, int|string|null $id = null): self
    {
        $exception = new self($id === null
            ? sprintf('No %s matches the query.', $model)
            : sprintf('No %s found with id "%s".', $model, $id));
        $exception->model = $model;
        $exception->id = $id;

        return $exception;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getId(): int|string|null
    {
        return $this->id;
    }
}
