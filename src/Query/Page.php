<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Query;

use JsonSerializable;

/**
 * One page of results.
 *
 * @template TItem
 */
final class Page implements JsonSerializable
{
    /** @param list<TItem> $items */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly int $perPage,
        public readonly int $currentPage,
    ) {
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }

    public function hasMorePages(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    /**
     * @template TNew
     * @param callable(TItem): TNew $callback
     * @return self<TNew>
     */
    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->items), $this->total, $this->perPage, $this->currentPage);
    }

    /** @return array{data: list<TItem>, total: int, per_page: int, current_page: int, last_page: int} */
    public function jsonSerialize(): array
    {
        return [
            'data' => $this->items,
            'total' => $this->total,
            'per_page' => $this->perPage,
            'current_page' => $this->currentPage,
            'last_page' => $this->lastPage(),
        ];
    }
}
