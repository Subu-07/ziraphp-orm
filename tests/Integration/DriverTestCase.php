<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Integration;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\ConnectionFactory;
use ZiraPHP\Orm\Migration\Migrator;
use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Schema\Blueprint;
use ZiraPHP\Orm\Tests\Fixtures\Database;
use ZiraPHP\Orm\Tests\Fixtures\Models\Comment;
use ZiraPHP\Orm\Tests\Fixtures\Models\Post;
use ZiraPHP\Orm\Tests\Fixtures\Models\Setting;
use ZiraPHP\Orm\Tests\Fixtures\Models\User;
use ZiraPHP\Orm\Tests\Fixtures\TempDirectory;

/**
 * The same scenarios on each driver. MySQL and PostgreSQL run when
 * ZIRA_TEST_MYSQL / ZIRA_TEST_PGSQL hold a DSN, e.g.
 * "pgsql:host=127.0.0.1;dbname=zira_test;user=zira;password=zira".
 * The tests drop every table in that database.
 */
abstract class DriverTestCase extends TestCase
{
    protected Connection $db;

    /** The DSN to test against, or null to skip. */
    abstract protected static function dsn(): ?string;

    protected function setUp(): void
    {
        $dsn = static::dsn();
        if ($dsn === null) {
            self::markTestSkipped('No DSN configured for ' . static::class . '.');
        }

        $this->db = (new ConnectionFactory())->make(self::config($dsn), 'integration');
        $this->db->getSchemaBuilder()->dropAllTables();
        Database::createBlogSchema($this->db);
        Model::setConnectionResolver(Database::resolver($this->db));
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver(null);
        if (isset($this->db)) {
            $this->db->getSchemaBuilder()->dropAllTables();
            $this->db->disconnect();
        }
    }

    public function testQueryBuilder(): void
    {
        $users = $this->db->table('users');
        $id = (clone $users)->insertGetId(['name' => 'Ada', 'email' => 'ada@example.com', 'votes' => 10]);
        (clone $users)->insert([
            ['name' => 'Bob', 'email' => 'bob@example.com', 'votes' => 3],
            ['name' => 'Cy', 'email' => 'cy@example.com', 'votes' => 7],
        ]);

        self::assertSame(1, $id);
        self::assertSame(3, (clone $users)->count());
        self::assertSame(20, (int) (clone $users)->sum('votes'));
        self::assertSame(['Ada', 'Cy'], (clone $users)->where('votes', '>', 5)->orderBy('name')->pluck('name'));
        self::assertTrue((clone $users)->where('email', 'bob@example.com')->exists());
        self::assertSame(1, (clone $users)->where('name', 'Bob')->increment('votes', 2));
        self::assertEquals(5, (clone $users)->where('name', 'Bob')->value('votes'));
        self::assertSame(2, (clone $users)->orderBy('id')->offset(1)->count());
        self::assertSame(['Cy'], (clone $users)->orderBy('id')->offset(2)->pluck('name'));
        self::assertTrue((bool) (clone $users)->where('name', 'Ada')->value('active'));

        $this->db->table('posts')->insert(['user_id' => $id, 'title' => 'Hello']);
        $rows = (clone $users)
            ->select('users.name')
            ->selectRaw('count(posts.id) as total')
            ->leftJoin('posts', 'posts.user_id', '=', 'users.id')
            ->groupBy('users.id', 'users.name')
            ->orderBy('users.id')
            ->get();
        self::assertSame(['Ada', 'Bob', 'Cy'], array_column($rows, 'name'));
        self::assertEquals([1, 0, 0], array_column($rows, 'total'));

        self::assertSame(1, $this->db->table('posts')->delete());
        $this->db->table('comments')->truncate();
        self::assertSame(0, $this->db->table('comments')->count());
    }

    public function testTransactionsAndSavepoints(): void
    {
        $this->db->transaction(function (Connection $db): void {
            $db->table('users')->insert(['name' => 'Kept', 'email' => 'kept@example.com']);
            try {
                $db->transaction(static function (Connection $db): void {
                    $db->table('users')->insert(['name' => 'Lost', 'email' => 'lost@example.com']);

                    throw new RuntimeException('roll back the savepoint');
                });
            } catch (RuntimeException) {
            }
        });

        self::assertSame(['Kept'], $this->db->table('users')->pluck('name'));
    }

    public function testModelsAndRelations(): void
    {
        $ada = User::create(['name' => 'Ada', 'email' => 'ada@example.com', 'settings' => ['theme' => 'dark']]);
        $post = $ada->posts()->create(['title' => 'First', 'published' => true]);
        (new Comment(['body' => 'Nice', 'post_id' => $post->getKey()]))->save();
        Setting::create(['key' => 'mode', 'value' => 'test']);

        $loaded = User::with('posts.comments')->findOrFail(1);
        self::assertSame(['theme' => 'dark'], $loaded->settings);
        self::assertTrue($loaded->posts[0]->published);
        self::assertSame('Nice', $loaded->posts[0]->comments[0]->body);
        self::assertSame('Ada', Post::findOrFail(1)->author?->name);
        self::assertSame('test', Setting::findOrFail('mode')->value);

        $ada->delete();
        self::assertSame(0, Post::query()->count(), 'Posts cascade with their author.');
    }

    public function testSchemaInspectionAndChanges(): void
    {
        $schema = $this->db->getSchemaBuilder();
        self::assertTrue($schema->hasTable('users'));
        self::assertTrue($schema->hasColumn('users', 'email'));
        self::assertContains('posts', $schema->getTables());

        $schema->table('posts', static function (Blueprint $table): void {
            $table->string('slug')->nullable()->unique();
            $table->renameColumn('rating', 'score');
        });
        self::assertTrue($schema->hasColumn('posts', 'slug'));
        self::assertTrue($schema->hasColumn('posts', 'score'));

        $schema->table('posts', static function (Blueprint $table): void {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
        self::assertFalse($schema->hasColumn('posts', 'slug'));

        if ($this->db->getDriverName() !== 'sqlite') {
            $schema->table('posts', static function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
            });
            $this->db->table('posts')->insert(['user_id' => 999, 'title' => 'No longer constrained']);
            self::assertSame(1, $this->db->table('posts')->count());
        }
    }

    public function testMigrations(): void
    {
        $directory = TempDirectory::create();
        try {
            TempDirectory::migration($directory, '2026_01_01_000000_create_flights_table', 'flights');
            $migrator = new Migrator($this->db, [$directory]);

            self::assertSame(['2026_01_01_000000_create_flights_table'], $migrator->run());
            self::assertTrue($this->db->getSchemaBuilder()->hasTable('flights'));
            self::assertSame(['2026_01_01_000000_create_flights_table'], $migrator->rollback());
            self::assertFalse($this->db->getSchemaBuilder()->hasTable('flights'));
        } finally {
            TempDirectory::remove($directory);
        }
    }

    /** @return array<string, mixed> */
    private static function config(string $dsn): array
    {
        $driver = strstr($dsn, ':', true);
        $parts = [];
        $credentials = ['username' => null, 'password' => null];
        foreach (explode(';', substr($dsn, strlen((string) $driver) + 1)) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            match ($key) {
                'user' => $credentials['username'] = $value,
                'password' => $credentials['password'] = $value,
                default => $parts[] = $pair,
            };
        }

        return [
            'driver' => $driver,
            'dsn' => $driver . ':' . implode(';', $parts),
            ...$credentials,
        ];
    }
}
