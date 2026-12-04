<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Query;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Tests\Fixtures\Database;

final class BuilderTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Database::sqlite();
        Database::createBlogSchema($this->db);
        $this->db->table('users')->insert([
            ['name' => 'Ada', 'email' => 'ada@example.com', 'votes' => 10, 'active' => true],
            ['name' => 'Bob', 'email' => 'bob@example.com', 'votes' => 3, 'active' => false],
            ['name' => 'Cy', 'email' => 'cy@example.com', 'votes' => 7, 'active' => true],
        ]);
    }

    public function testGetFirstFindAndValue(): void
    {
        $users = $this->db->table('users')->select('name')->where('active', true)->orderBy('name')->get();

        self::assertSame([['name' => 'Ada'], ['name' => 'Cy']], $users);
        self::assertSame('Bob', $this->db->table('users')->where('votes', '<', 5)->value('name'));
        self::assertSame(['name' => 'Cy'], $this->db->table('users')->latest('votes')->offset(1)->first('name'));
        self::assertSame('bob@example.com', $this->db->table('users')->find(2)['email'] ?? null);
        self::assertNull($this->db->table('users')->find(99));
        self::assertNull($this->db->table('users')->where('id', 99)->value('name'));
    }

    public function testPluck(): void
    {
        $query = $this->db->table('users')->orderBy('id');

        self::assertSame(['Ada', 'Bob', 'Cy'], (clone $query)->pluck('name'));
        self::assertSame([1 => 'Ada', 2 => 'Bob', 3 => 'Cy'], (clone $query)->pluck('name', 'id'));
        self::assertSame(
            ['ada@example.com' => 'Ada', 'bob@example.com' => 'Bob', 'cy@example.com' => 'Cy'],
            (clone $query)->pluck('users.name', 'users.email'),
        );
    }

    public function testAggregates(): void
    {
        $users = $this->db->table('users');

        self::assertSame(3, (clone $users)->count());
        self::assertSame(2, (clone $users)->where('active', true)->count());
        self::assertSame(20, (clone $users)->sum('votes'));
        self::assertEqualsWithDelta(6.67, (clone $users)->avg('votes') ?? 0.0, 0.01);
        self::assertSame(3, (clone $users)->min('votes'));
        self::assertSame(10, (clone $users)->max('votes'));
        self::assertSame(2, (clone $users)->orderBy('id')->limit(2)->count());
        self::assertSame(13, (clone $users)->orderBy('id')->limit(2)->sum('votes'));
        self::assertSame(0, (clone $users)->where('id', 0)->sum('votes'));
        self::assertNull((clone $users)->where('id', 0)->avg('votes'));
        self::assertSame(2, (clone $users)->select('active')->groupBy('active')->count());
        self::assertSame(2, (clone $users)->distinct()->select('active')->count());
    }

    public function testExists(): void
    {
        self::assertTrue($this->db->table('users')->where('name', 'Ada')->exists());
        self::assertTrue($this->db->table('users')->where('name', 'Zed')->doesntExist());
    }

    public function testPaginate(): void
    {
        $page = $this->db->table('users')->orderBy('id')->paginate(2, 2);

        self::assertSame(3, $page->total);
        self::assertSame(2, $page->lastPage());
        self::assertFalse($page->hasMorePages());
        self::assertSame(['Cy'], array_column($page->items, 'name'));
        self::assertSame(2, $page->jsonSerialize()['last_page']);

        $empty = $this->db->table('users')->where('id', 0)->paginate();
        self::assertSame([], $empty->items);
        self::assertSame(1, $empty->lastPage());
        self::assertSame([], $empty->map(static fn (array $row): mixed => $row['name'])->items);
    }

    public function testChunk(): void
    {
        $seen = [];
        $collect = static function (array $rows, int $page) use (&$seen): void {
            $seen[$page] = array_column($rows, 'name');
        };
        $completed = $this->db->table('users')->orderBy('id')->chunk(2, $collect);

        self::assertTrue($completed);
        self::assertSame([1 => ['Ada', 'Bob'], 2 => ['Cy']], $seen);

        $calls = 0;
        $stopped = $this->db->table('users')->orderBy('id')->chunk(1, static function () use (&$calls): bool {
            ++$calls;

            return false;
        });
        self::assertFalse($stopped);
        self::assertSame(1, $calls);

        self::assertTrue($this->db->table('users')->where('id', 0)->chunk(5, static fn (): bool => false));
    }

    public function testInsertGetIdUpdateAndDelete(): void
    {
        $id = $this->db->table('users')->insertGetId(['name' => 'Dee', 'email' => 'dee@example.com']);
        self::assertSame(4, $id);

        self::assertSame(2, $this->db->table('users')->where('votes', '>', 5)->update(['active' => false]));
        self::assertSame(0, $this->db->table('users')->where('votes', '>', 5)->where('active', true)->count());
        self::assertSame(0, $this->db->table('users')->update([]));

        self::assertSame(1, $this->db->table('users')->delete(4));
        self::assertSame(1, $this->db->table('users')->where('name', 'Bob')->delete());
        self::assertSame(2, $this->db->table('users')->count());
        self::assertTrue($this->db->table('users')->insert([]));
    }

    public function testIncrementAndDecrement(): void
    {
        $this->db->table('users')->where('name', 'Ada')->increment('votes', 5, ['active' => false]);
        $this->db->table('users')->where('name', 'Bob')->decrement('votes');

        self::assertSame(
            [['votes' => 15, 'active' => 0], ['votes' => 2, 'active' => 0]],
            $this->db->table('users')->select('votes', 'active')->whereIn('name', ['Ada', 'Bob'])->orderBy('id')->get(),
        );
    }

    public function testUpdateOrInsert(): void
    {
        $this->db->table('users')->updateOrInsert(['email' => 'ada@example.com'], ['votes' => 1]);
        $this->db->table('users')->updateOrInsert(['email' => 'eve@example.com'], ['name' => 'Eve']);
        $this->db->table('users')->updateOrInsert(['email' => 'eve@example.com']);

        self::assertSame(1, $this->db->table('users')->where('email', 'ada@example.com')->value('votes'));
        self::assertSame('Eve', $this->db->table('users')->where('email', 'eve@example.com')->value('name'));
        self::assertSame(4, $this->db->table('users')->count());
    }

    public function testTruncateResetsIds(): void
    {
        $this->db->table('users')->truncate();
        self::assertSame(0, $this->db->table('users')->count());

        $id = $this->db->table('users')->insertGetId(['name' => 'New', 'email' => 'new@example.com']);
        self::assertSame(1, $id);
    }

    public function testTruncateWithoutSequenceTable(): void
    {
        $db = Database::sqlite();
        $db->statement('create table plain (id integer primary key, name text)');
        $db->table('plain')->insert(['id' => 5, 'name' => 'x']);

        $db->table('plain')->truncate();

        self::assertSame(0, $db->table('plain')->count());
    }

    public function testJoinsReturnRows(): void
    {
        $this->db->table('posts')->insert([
            ['user_id' => 1, 'title' => 'First'],
            ['user_id' => 1, 'title' => 'Second'],
            ['user_id' => 3, 'title' => 'Third'],
        ]);

        $rows = $this->db->table('users')
            ->select('users.name')
            ->selectRaw('count(posts.id) as posts')
            ->leftJoin('posts', 'posts.user_id', '=', 'users.id')
            ->groupBy('users.id', 'users.name')
            ->having('posts', '>', 0)
            ->orderBy('users.id')
            ->get();

        self::assertSame([['name' => 'Ada', 'posts' => 2], ['name' => 'Cy', 'posts' => 1]], $rows);
    }

    public function testNestedAndOrConditions(): void
    {
        $names = $this->db->table('users')
            ->where('active', true)
            ->where(static function (Builder $q): void {
                $q->where('votes', '>', 8)->orWhere('name', 'Cy');
            })
            ->orderBy('id')
            ->pluck('name');

        self::assertSame(['Ada', 'Cy'], $names);

        $empty = $this->db->table('users')->where(static function (Builder $q): void {
        })->count();
        self::assertSame(3, $empty);
    }

    public function testGetWithColumnsDoesNotChangeTheQuery(): void
    {
        $query = $this->db->table('users')->where('id', 1);

        self::assertSame([['name' => 'Ada']], $query->get('name'));
        self::assertSame([], $query->columns);
    }

    public function testInsertRejectsMalformedRows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->db->table('users')->insert([['Ada', 'ada@example.com']]);
    }
}
