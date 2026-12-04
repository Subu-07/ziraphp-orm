<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

use ZiraPHP\Interfaces\Persistence\DataStoreInterface;

/**
 * ZiraPHP's DataStoreInterface on a SQL connection. A "collection" is a
 * table, and every table's primary key is $primaryKey.
 */
final class PdoDataStore implements DataStoreInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $primaryKey = 'id',
    ) {
    }

    public function find(string $collection, int|string $id): ?array
    {
        return $this->connection->table($collection)->find($id, $this->primaryKey);
    }

    public function findBy(string $collection, array $criteria = [], ?int $limit = null, int $offset = 0): array
    {
        $query = $this->connection->table($collection)->orderBy($this->primaryKey);
        if ($criteria !== []) {
            $query->where($criteria);
        }

        return $query->limit($limit)->offset($offset)->get();
    }

    public function insert(string $collection, array $record): int|string
    {
        if (array_key_exists($this->primaryKey, $record) && $record[$this->primaryKey] !== null) {
            $this->connection->table($collection)->insert($record);
            $id = $record[$this->primaryKey];

            return is_int($id) || is_string($id) ? $id : (string) json_encode($id);
        }
        unset($record[$this->primaryKey]);

        return $this->connection->table($collection)->insertGetId($record, $this->primaryKey);
    }

    public function update(string $collection, int|string $id, array $changes): bool
    {
        $query = $this->connection->table($collection)->where($this->primaryKey, '=', $id);
        if ($changes === []) {
            return $query->exists();
        }
        // MySQL reports 0 affected rows when the values did not change, so check existence.
        return $query->update($changes) > 0 || $query->exists();
    }

    public function delete(string $collection, int|string $id): bool
    {
        return $this->connection->table($collection)->delete($id, $this->primaryKey) > 0;
    }
}
