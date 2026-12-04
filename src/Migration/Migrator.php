<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Migration;

use Closure;
use Throwable;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Exception\MigrationException;

/**
 * Runs and rolls back migration files.
 *
 * Files are named "YYYY_MM_DD_HHMMSS_description.php" and return a
 * Migration. They run in name order across all paths.
 */
final class Migrator
{
    public const FILE_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/';

    private readonly MigrationRepository $repository;

    /** @var (Closure(string): void)|null */
    private ?Closure $output = null;

    /** @param list<string> $paths Directories holding migration files. */
    public function __construct(
        private readonly Connection $connection,
        private array $paths = [],
        ?MigrationRepository $repository = null,
    ) {
        $this->repository = $repository ?? new MigrationRepository($connection);
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getRepository(): MigrationRepository
    {
        return $this->repository;
    }

    /** @return list<string> */
    public function paths(): array
    {
        return $this->paths;
    }

    public function addPath(string $path): void
    {
        if (!in_array($path, $this->paths, true)) {
            $this->paths[] = $path;
        }
    }

    /** @param (Closure(string): void)|null $output Receives a line per migration. */
    public function setOutput(?Closure $output): void
    {
        $this->output = $output;
    }

    /** @return array<string, string> Migration name => file path, in run order. */
    public function files(): array
    {
        $files = [];
        foreach ($this->paths as $path) {
            if (!is_dir($path)) {
                continue;
            }
            $entries = scandir($path);
            foreach ($entries === false ? [] : $entries as $file) {
                if (preg_match(self::FILE_PATTERN, $file) === 1) {
                    $name = substr($file, 0, -4);
                    if (isset($files[$name])) {
                        throw new MigrationException(sprintf('Migration "%s" exists in more than one path.', $name));
                    }
                    $files[$name] = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . $file;
                }
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Run every pending migration as one new batch.
     *
     * @return list<string> The migrations that ran.
     */
    public function run(): array
    {
        $this->repository->createIfMissing();
        $ran = $this->repository->ran();
        $pending = array_diff_key($this->files(), $ran);
        if ($pending === []) {
            return [];
        }

        $batch = $this->repository->nextBatch();
        $done = [];
        foreach ($pending as $name => $path) {
            $this->runMigration($name, $path, 'up');
            $this->repository->log($name, $batch);
            $this->note('Migrated: ' . $name);
            $done[] = $name;
        }

        return $done;
    }

    /**
     * Roll back the last $steps batches.
     *
     * @return list<string> The migrations rolled back.
     */
    public function rollback(int $steps = 1): array
    {
        return $this->down($this->repository->lastBatches($steps));
    }

    /**
     * Roll back every migration.
     *
     * @return list<string>
     */
    public function reset(): array
    {
        return $this->down(array_reverse(array_keys($this->repository->ran())));
    }

    /** @return list<array{migration: string, ran: bool, batch: int|null}> */
    public function status(): array
    {
        $ran = $this->repository->ran();
        $names = array_unique([...array_keys($this->files()), ...array_keys($ran)]);
        sort($names, SORT_STRING);

        $status = [];
        foreach ($names as $name) {
            $status[] = ['migration' => $name, 'ran' => isset($ran[$name]), 'batch' => $ran[$name] ?? null];
        }

        return $status;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function down(array $names): array
    {
        $files = $this->files();
        $done = [];
        foreach ($names as $name) {
            if (!isset($files[$name])) {
                throw new MigrationException(sprintf('Cannot roll back "%s": its file is missing.', $name));
            }
            $this->runMigration($name, $files[$name], 'down');
            $this->repository->delete($name);
            $this->note('Rolled back: ' . $name);
            $done[] = $name;
        }

        return $done;
    }

    /** @param 'up'|'down' $direction */
    private function runMigration(string $name, string $path, string $direction): void
    {
        $migration = self::load($path);
        if (!$migration instanceof Migration) {
            throw new MigrationException(sprintf(
                'Migration file "%s" must return an instance of %s.',
                $path,
                Migration::class,
            ));
        }

        $schema = $this->connection->getSchemaBuilder();
        $apply = static function () use ($migration, $schema, $direction): void {
            $migration->{$direction}($schema);
        };

        try {
            if ($migration->withinTransaction && $this->connection->getSchemaGrammar()->supportsTransactionalDdl()) {
                $this->connection->transaction($apply);
            } else {
                $apply();
            }
        } catch (Throwable $e) {
            throw new MigrationException(
                sprintf('Migration "%s" (%s) failed: %s', $name, $direction, $e->getMessage()),
                0,
                $e,
            );
        }
    }

    private static function load(string $path): mixed
    {
        return (static fn (): mixed => require $path)();
    }

    private function note(string $line): void
    {
        if ($this->output !== null) {
            ($this->output)($line);
        }
    }
}
