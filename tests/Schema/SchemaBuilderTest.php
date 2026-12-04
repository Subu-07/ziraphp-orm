<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Schema;

use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Exception\QueryException;
use ZiraPHP\Orm\Schema\Blueprint;
use ZiraPHP\Orm\Schema\Builder;
use ZiraPHP\Orm\Tests\Fixtures\Database;

final class SchemaBuilderTest extends TestCase
{
    private Connection $db;

    private Builder $schema;

    protected function setUp(): void
    {
        $this->db = Database::sqlite();
        $this->schema = $this->db->getSchemaBuilder();
        Database::createBlogSchema($this->db);
    }

    public function testInspectsTables(): void
    {
        self::assertSame($this->db, $this->schema->getConnection());
        self::assertTrue($this->schema->hasTable('users'));
        self::assertFalse($this->schema->hasTable('nope'));
        self::assertTrue($this->schema->hasColumn('users', 'EMAIL'));
        self::assertFalse($this->schema->hasColumn('users', 'phone'));
        self::assertSame(['id', 'post_id', 'body'], $this->schema->getColumnListing('comments'));
        self::assertSame(['app_settings', 'comments', 'posts', 'profiles', 'users'], $this->schema->getTables());
    }

    public function testAltersTables(): void
    {
        $this->schema->table('users', static function (Blueprint $table): void {
            $table->string('phone')->nullable()->index();
            $table->renameColumn('votes', 'karma');
        });

        self::assertTrue($this->schema->hasColumn('users', 'phone'));
        self::assertTrue($this->schema->hasColumn('users', 'karma'));
        self::assertSame(
            1,
            $this->db->scalar("select count(*) from sqlite_master where type = 'index' and name = 'users_phone_index'"),
        );

        $this->schema->table('users', static function (Blueprint $table): void {
            $table->dropIndex(['phone']);
            $table->dropColumn('phone');
        });
        self::assertFalse($this->schema->hasColumn('users', 'phone'));
    }

    public function testUniqueIndexesAreEnforced(): void
    {
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'same@example.com']);

        $this->expectException(QueryException::class);

        $this->db->table('users')->insert(['name' => 'B', 'email' => 'same@example.com']);
    }

    public function testForeignKeysAreEnforcedAndCascade(): void
    {
        $userId = $this->db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.com']);
        $postId = $this->db->table('posts')->insertGetId(['user_id' => $userId, 'title' => 'T']);
        $this->db->table('comments')->insert(['post_id' => $postId, 'body' => 'Nice']);

        $this->db->table('users')->delete($userId);

        self::assertSame(0, $this->db->table('posts')->count());
        self::assertSame(0, $this->db->table('comments')->count());

        $this->expectException(QueryException::class);
        $this->db->table('posts')->insert(['user_id' => 999, 'title' => 'Orphan']);
    }

    public function testRenamesAndDropsTables(): void
    {
        $this->schema->create('temp', static function (Blueprint $table): void {
            $table->id();
        });
        $this->schema->rename('temp', 'scratch');
        self::assertTrue($this->schema->hasTable('scratch'));

        $this->schema->drop('scratch');
        $this->schema->dropIfExists('scratch');
        self::assertFalse($this->schema->hasTable('scratch'));
    }

    public function testDropsAllTables(): void
    {
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'a@example.com']);
        $this->db->table('posts')->insert(['user_id' => 1, 'title' => 'T']);

        $this->schema->dropAllTables();

        self::assertSame([], $this->schema->getTables());
        self::assertSame(1, $this->db->scalar('pragma foreign_keys'));
        $this->schema->dropAllTables();
    }

    public function testDefaultsApply(): void
    {
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'a@example.com']);

        self::assertSame(['active' => 1, 'votes' => 0], $this->db->table('users')->first('active', 'votes'));
    }
}
