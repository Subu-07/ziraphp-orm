<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

use InvalidArgumentException;

/** A foreign key: foreign('user_id')->references('id')->on('users')->cascadeOnDelete(). */
final class ForeignKeyDefinition
{
    private const ACTIONS = ['cascade', 'restrict', 'set null', 'set default', 'no action'];

    /** @var list<string> */
    public array $references = ['id'];

    public ?string $on = null;

    public ?string $onDelete = null;

    public ?string $onUpdate = null;

    /** @param list<string> $columns */
    public function __construct(
        public readonly array $columns,
        public string $name,
    ) {
    }

    public function references(string ...$columns): self
    {
        $this->references = array_values($columns);

        return $this;
    }

    public function on(string $table): self
    {
        $this->on = $table;

        return $this;
    }

    public function onDelete(string $action): self
    {
        $this->onDelete = self::action($action);

        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = self::action($action);

        return $this;
    }

    public function cascadeOnDelete(): self
    {
        return $this->onDelete('cascade');
    }

    public function nullOnDelete(): self
    {
        return $this->onDelete('set null');
    }

    public function restrictOnDelete(): self
    {
        return $this->onDelete('restrict');
    }

    public function cascadeOnUpdate(): self
    {
        return $this->onUpdate('cascade');
    }

    private static function action(string $action): string
    {
        $action = strtolower(trim($action));
        if (!in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid foreign key action "%s". Use one of: %s.',
                $action,
                implode(', ', self::ACTIONS),
            ));
        }

        return $action;
    }
}
