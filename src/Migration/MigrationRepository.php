<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Migration;

use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Schema\Blueprint;

/** Records which migrations ran, in numbered batches. */
final class MigrationRepository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = 'migrations',
    ) {
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function exists(): bool
    {
        return $this->connection->getSchemaBuilder()->hasTable($this->table);
    }

    public function createIfMissing(): void
    {
        if ($this->exists()) {
            return;
        }
        $this->connection->getSchemaBuilder()->create($this->table, function (Blueprint $table): void {
            $table->increments('id');
            $table->string('migration')->unique();
            $table->integer('batch');
        });
    }

    /** @return array<string, int> Migration name => batch, in the order they ran. */
    public function ran(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $ran = [];
        foreach ($this->query()->orderBy('batch')->orderBy('migration')->get() as $row) {
            $name = $row['migration'] ?? null;
            $batch = $row['batch'] ?? null;
            if (is_string($name) && is_numeric($batch)) {
                $ran[$name] = (int) $batch;
            }
        }

        return $ran;
    }

    /**
     * Migrations of the last $steps batches, newest first.
     *
     * @return list<string>
     */
    public function lastBatches(int $steps = 1): array
    {
        $ran = $this->ran();
        if ($ran === []) {
            return [];
        }
        $batches = array_values(array_unique($ran));
        rsort($batches);
        $selected = array_slice($batches, 0, max(1, $steps));

        $names = array_keys(array_filter($ran, static fn (int $batch): bool => in_array($batch, $selected, true)));
        usort($names, static fn (string $a, string $b): int => [$ran[$b], $b] <=> [$ran[$a], $a]);

        return $names;
    }

    public function nextBatch(): int
    {
        $ran = $this->ran();

        return $ran === [] ? 1 : max($ran) + 1;
    }

    public function log(string $migration, int $batch): void
    {
        $this->query()->insert(['migration' => $migration, 'batch' => $batch]);
    }

    public function delete(string $migration): void
    {
        $this->query()->where('migration', '=', $migration)->delete();
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table);
    }
}
