<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

use ZiraPHP\Orm\Expression;

/** A column being added; its modifiers chain. */
class ColumnDefinition
{
    public bool $nullable = false;

    public bool $hasDefault = false;

    public mixed $default = null;

    public bool $unsigned = false;

    public bool $autoIncrement = false;

    public bool $primary = false;

    public bool|string $unique = false;

    public bool|string $index = false;

    /** @param array<string, int> $parameters e.g. length, precision, scale. */
    public function __construct(
        public readonly Blueprint $blueprint,
        public readonly string $type,
        public readonly string $name,
        public readonly array $parameters = [],
    ) {
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    /** A literal default; use an Expression for SQL such as CURRENT_TIMESTAMP. */
    public function default(string|int|float|bool|Expression|null $value): static
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    /** Default to the current time. */
    public function useCurrent(): static
    {
        return $this->default(new Expression('CURRENT_TIMESTAMP'));
    }

    /** MySQL only; other drivers ignore it. */
    public function unsigned(): static
    {
        $this->unsigned = true;

        return $this;
    }

    /** Auto-increment primary key; set by id(), increments() and bigIncrements(). */
    public function autoIncrementing(): static
    {
        $this->autoIncrement = true;
        $this->primary = true;

        return $this;
    }

    public function primary(): static
    {
        $this->primary = true;

        return $this;
    }

    public function unique(?string $indexName = null): static
    {
        $this->unique = $indexName ?? true;

        return $this;
    }

    public function index(?string $indexName = null): static
    {
        $this->index = $indexName ?? true;

        return $this;
    }

    public function parameter(string $name, int $default): int
    {
        return $this->parameters[$name] ?? $default;
    }
}
