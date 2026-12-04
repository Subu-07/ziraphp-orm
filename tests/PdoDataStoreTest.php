<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests;

use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\PdoDataStore;
use ZiraPHP\Orm\Tests\Fixtures\Database;

final class PdoDataStoreTest extends TestCase
{
    private Connection $db;

    private PdoDataStore $store;

    protected function setUp(): void
    {
        $this->db = Database::sqlite();
        Database::createBlogSchema($this->db);
        $this->store = new PdoDataStore($this->db);
    }

    public function testInsertFindAndFindBy(): void
    {
        $ada = $this->store->insert('users', ['name' => 'Ada', 'email' => 'ada@example.com', 'id' => null]);
        $bob = $this->store->insert('users', ['name' => 'Bob', 'email' => 'bob@example.com', 'active' => false]);

        self::assertSame(1, $ada);
        self::assertSame(2, $bob);
        self::assertSame('Ada', $this->store->find('users', 1)['name'] ?? null);
        self::assertNull($this->store->find('users', 3));

        self::assertSame(['Ada', 'Bob'], array_column($this->store->findBy('users'), 'name'));
        self::assertSame(['Bob'], array_column($this->store->findBy('users', ['active' => false]), 'name'));
        self::assertSame(['Bob'], array_column($this->store->findBy('users', [], 1, 1), 'name'));
    }

    public function testInsertKeepsExplicitIds(): void
    {
        self::assertSame(10, $this->store->insert('users', ['id' => 10, 'name' => 'A', 'email' => 'a@example.com']));
        self::assertSame('theme', (new PdoDataStore($this->db, 'key'))->insert('app_settings', ['key' => 'theme']));
    }

    public function testUpdateAndDelete(): void
    {
        $id = $this->store->insert('users', ['name' => 'Ada', 'email' => 'ada@example.com']);

        self::assertTrue($this->store->update('users', $id, ['name' => 'Ada L.']));
        self::assertTrue($this->store->update('users', $id, ['name' => 'Ada L.']));
        self::assertTrue($this->store->update('users', $id, []));
        self::assertFalse($this->store->update('users', 99, ['name' => 'X']));
        self::assertFalse($this->store->update('users', 99, []));
        self::assertSame('Ada L.', $this->store->find('users', $id)['name'] ?? null);

        self::assertTrue($this->store->delete('users', $id));
        self::assertFalse($this->store->delete('users', $id));
    }
}
