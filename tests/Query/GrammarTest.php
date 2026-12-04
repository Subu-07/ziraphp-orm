<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Query;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Expression;
use ZiraPHP\Orm\Query\Builder;
use ZiraPHP\Orm\Query\JoinClause;
use ZiraPHP\Orm\Tests\Fixtures\Database;

final class GrammarTest extends TestCase
{
    public function testSelectWithEveryClause(): void
    {
        $query = self::query('mysql')
            ->distinct()
            ->select('users.id', 'users.name as author', new Expression('count(*) as total'))
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->where('users.active', true)
            ->where('users.votes', '>', 10)
            ->orWhere(static function (Builder $q): void {
                $q->whereNull('users.deleted_at')->whereIn('users.role', ['admin', 'editor']);
            })
            ->groupBy('users.id', 'users.name')
            ->having('total', '>=', 2)
            ->orderBy('users.name')
            ->orderByDesc('total')
            ->limit(10)
            ->offset(20);

        self::assertSame(
            'select distinct `users`.`id`, `users`.`name` as `author`, count(*) as total from `users` '
            . 'inner join `posts` on `posts`.`user_id` = `users`.`id` '
            . 'where `users`.`active` = ? and `users`.`votes` > ? '
            . 'or (`users`.`deleted_at` is null and `users`.`role` in (?, ?)) '
            . 'group by `users`.`id`, `users`.`name` having `total` >= ? '
            . 'order by `users`.`name` asc, `total` desc limit 10 offset 20',
            $query->toSql(),
        );
        self::assertSame([true, 10, 'admin', 'editor', 2], $query->getBindings());
    }

    /** @return iterable<string, array{string, string}> */
    public static function drivers(): iterable
    {
        yield 'mysql' => ['mysql', '`'];
        yield 'pgsql' => ['pgsql', '"'];
        yield 'sqlite' => ['sqlite', '"'];
    }

    #[DataProvider('drivers')]
    public function testQuotesIdentifiersPerDriver(string $driver, string $quote): void
    {
        $sql = self::query($driver)->select('id', 'users.*')->toSql();

        self::assertSame(sprintf('select %1$sid%1$s, %1$susers%1$s.* from %1$susers%1$s', $quote), $sql);
    }

    public function testWhereVariants(): void
    {
        $query = self::query('pgsql')
            ->where(['status' => 'open', 'type' => 2])
            ->whereNotIn('id', [1, 2])
            ->whereBetween('age', 18, 65)
            ->whereNotBetween('score', 1, 2)
            ->whereNotNull('email')
            ->whereColumn('updated_at', '>', 'created_at')
            ->whereColumn('a', 'b')
            ->whereRaw('lower(name) = ?', ['bob'])
            ->orWhereRaw('1 = 1')
            ->where('name', 'LIKE', 'a%')
            ->where('deleted_at', null)
            ->where('parent_id', '!=', null);

        self::assertSame(
            'select * from "users" where ("status" = ? and "type" = ?) and "id" not in (?, ?) '
            . 'and "age" between ? and ? and "score" not between ? and ? and "email" is not null '
            . 'and "updated_at" > "created_at" and "a" = "b" and lower(name) = ? or 1 = 1 '
            . 'and "name" like ? and "deleted_at" is null and "parent_id" is not null',
            $query->toSql(),
        );
        self::assertSame(['open', 2, 1, 2, 18, 65, 1, 2, 'bob', 'a%'], $query->getBindings());
    }

    public function testEmptyInListsMatchNothingOrEverything(): void
    {
        self::assertSame('select * from "users" where 1 = 0', self::query('sqlite')->whereIn('id', [])->toSql());
        self::assertSame('select * from "users" where 1 = 1', self::query('sqlite')->whereNotIn('id', [])->toSql());
    }

    public function testSubqueries(): void
    {
        $query = self::query('sqlite')
            ->whereIn('id', static function (Builder $q): void {
                $q->from('posts')->select('user_id')->where('published', true);
            })
            ->whereExists(static function (Builder $q): void {
                $q->from('logins')->whereColumn('logins.user_id', 'users.id');
            })
            ->whereNotExists(static function (Builder $q): void {
                $q->from('bans')->whereColumn('bans.user_id', 'users.id');
            })
            ->where('votes', '>', static function (Builder $q): void {
                $q->from('stats')->selectRaw('avg(votes)')->where('year', 2026);
            });

        self::assertSame(
            'select * from "users" where "id" in (select "user_id" from "posts" where "published" = ?) '
            . 'and exists (select * from "logins" where "logins"."user_id" = "users"."id") '
            . 'and not exists (select * from "bans" where "bans"."user_id" = "users"."id") '
            . 'and "votes" > (select avg(votes) from "stats" where "year" = ?)',
            $query->toSql(),
        );
        self::assertSame([true, 2026], $query->getBindings());
    }

    public function testJoins(): void
    {
        $query = self::query('pgsql')
            ->leftJoin('posts', static function (JoinClause $join): void {
                $join->on('posts.user_id', '=', 'users.id')->orOn('posts.editor_id', '=', 'users.id')
                    ->where('posts.published', '=', true)->orWhere('posts.pinned', '=', true);
            })
            ->rightJoin('teams', 'teams.id', 'users.team_id')
            ->crossJoin('sizes');

        self::assertSame(
            'select * from "users" left join "posts" on "posts"."user_id" = "users"."id" '
            . 'or "posts"."editor_id" = "users"."id" and "posts"."published" = ? or "posts"."pinned" = ? '
            . 'right join "teams" on "teams"."id" = "users"."team_id" cross join "sizes"',
            $query->toSql(),
        );
        self::assertSame([true, true], $query->getBindings());
    }

    public function testJoinNeedsAnOperator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::query('sqlite')->join('posts', 'posts.user_id');
    }

    public function testJoinNeedsAConditionWhenCompiled(): void
    {
        $this->expectException(DatabaseException::class);

        self::query('sqlite')->join('posts', static function (JoinClause $join): void {
        })->toSql();
    }

    public function testExpressionsCarryBindingsInOrder(): void
    {
        $query = self::query('sqlite')
            ->selectRaw('price * ? as total', [3])
            ->where('a', 1)
            ->orderByRaw('field(id, ?, ?)', [5, 6]);

        self::assertSame(
            'select price * ? as total from "users" where "a" = ? order by field(id, ?, ?)',
            $query->toSql(),
        );
        self::assertSame([3, 1, 5, 6], $query->getBindings());
    }

    /** @return iterable<string, array{string, ?int, ?int, non-empty-string}> */
    public static function limits(): iterable
    {
        yield 'mysql offset only' => ['mysql', null, 5, ' limit 18446744073709551615 offset 5'];
        yield 'sqlite offset only' => ['sqlite', null, 5, ' limit -1 offset 5'];
        yield 'pgsql offset only' => ['pgsql', null, 5, ' offset 5'];
        yield 'limit only' => ['pgsql', 3, null, ' limit 3'];
        yield 'zero offset' => ['mysql', 3, 0, ' limit 3'];
    }

    /** @param non-empty-string $suffix */
    #[DataProvider('limits')]
    public function testLimitsAndOffsets(string $driver, ?int $limit, ?int $offset, string $suffix): void
    {
        $query = self::query($driver)->select('id')->limit($limit)->offset($offset);

        self::assertStringEndsWith($suffix, $query->toSql());
    }

    public function testForPage(): void
    {
        $query = self::query('pgsql')->forPage(3, 10);

        self::assertSame(10, $query->limit);
        self::assertSame(20, $query->offset);
    }

    /** @return iterable<string, array{string, string, non-empty-string}> */
    public static function locks(): iterable
    {
        yield 'mysql update' => ['mysql', 'update', ' for update'];
        yield 'mysql shared' => ['mysql', 'shared', ' lock in share mode'];
        yield 'pgsql shared' => ['pgsql', 'shared', ' for share'];
        yield 'sqlite ignored' => ['sqlite', 'update', 'from "users"'];
    }

    /** @param non-empty-string $suffix */
    #[DataProvider('locks')]
    public function testLocks(string $driver, string $lock, string $suffix): void
    {
        $query = self::query($driver);
        $lock === 'update' ? $query->lockForUpdate() : $query->sharedLock();

        self::assertStringEndsWith($suffix, $query->toSql());
    }

    public function testInsertUpdateDelete(): void
    {
        $connection = Database::offline('pgsql');
        $grammar = $connection->getQueryGrammar();
        $query = $connection->table('users')->where('id', 5);

        self::assertSame(
            ['insert into "users" ("a", "b") values (?, ?), (?, now())', [1, 2, 3]],
            $grammar->compileInsert($query, [['b' => 2, 'a' => 1], ['a' => 3, 'b' => new Expression('now()')]]),
        );
        self::assertSame(
            ['insert into "users" ("name") values (?) returning "id"', ['x']],
            $grammar->compileInsertGetId($query, ['name' => 'x'], 'id'),
        );
        self::assertSame(
            ['insert into "users" default values returning "uid"', []],
            $grammar->compileInsertGetId($query, [], 'uid'),
        );
        self::assertSame(
            ['update "users" set "name" = ?, "votes" = "votes" + ? where "id" = ?', ['y', 1, 5]],
            $grammar->compileUpdate($query, ['name' => 'y', 'votes' => new Expression('"votes" + ?', [1])]),
        );
        self::assertSame(['delete from "users" where "id" = ?', [5]], $grammar->compileDelete($query));
        self::assertSame(['truncate table "users" restart identity' => []], $grammar->compileTruncate($query));
    }

    public function testMySqlInsertDefaults(): void
    {
        $connection = Database::offline('mysql');

        self::assertSame(
            ['insert into `users` () values ()', []],
            $connection->getQueryGrammar()->compileInsertGetId($connection->table('users'), [], 'id'),
        );
        self::assertSame(
            ['truncate table `users`' => []],
            $connection->getQueryGrammar()->compileTruncate($connection->table('users')),
        );
    }

    public function testInsertRowsMustMatch(): void
    {
        $connection = Database::offline('sqlite');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('same columns');

        $connection->getQueryGrammar()->compileInsert($connection->table('users'), [['a' => 1], ['b' => 2]]);
    }

    public function testAggregates(): void
    {
        $grammar = Database::offline('sqlite')->getQueryGrammar();

        $count = self::query('sqlite')->where('active', true)->orderBy('id');
        $count->aggregate = ['function' => 'count', 'column' => '*'];
        self::assertSame(
            ['select count(*) as "aggregate" from "users" where "active" = ? order by "id" asc', [true]],
            $grammar->compileSelect($count),
        );

        $grouped = self::query('sqlite')->select('team_id')->groupBy('team_id');
        $grouped->aggregate = ['function' => 'count', 'column' => '*'];
        self::assertSame(
            'select count(*) as "aggregate" from '
            . '(select "team_id" from "users" group by "team_id") as "aggregate_table"',
            $grammar->compileSelect($grouped)[0],
        );

        $limited = self::query('sqlite')->limit(5);
        $limited->aggregate = ['function' => 'sum', 'column' => 'users.votes'];
        self::assertSame(
            'select sum("votes") as "aggregate" from '
            . '(select "users"."votes" from "users" limit 5) as "aggregate_table"',
            $grammar->compileSelect($limited)[0],
        );

        $exists = self::query('sqlite')->where('id', 1);
        self::assertSame(
            ['select exists(select * from "users" where "id" = ?) as "exists"', [1]],
            $grammar->compileExists($exists),
        );
    }

    public function testUnknownAggregate(): void
    {
        $query = self::query('sqlite');
        $query->aggregate = ['function' => 'median', 'column' => 'x'];

        $this->expectException(InvalidArgumentException::class);

        $query->toSql();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'injection' => ['id; drop table users'];
        yield 'quote' => ['na`me'];
        yield 'space' => ['first name'];
        yield 'empty segment' => ['users.'];
        yield 'star in the middle' => ['*.id'];
    }

    #[DataProvider('invalidIdentifiers')]
    public function testRejectsInvalidIdentifiers(string $identifier): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid identifier');

        self::query('mysql')->select($identifier)->toSql();
    }

    public function testRejectsInvalidOperators(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid operator "= 1 or 1 ="');

        self::query('mysql')->where('id', '= 1 or 1 =', 2);
    }

    public function testRejectsNullComparisonsWithOtherOperators(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::query('mysql')->where('id', '>', null);
    }

    public function testRejectsInvalidOrderDirections(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::query('mysql')->orderBy('id', 'sideways');
    }

    public function testRejectsInvalidBooleans(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::query('mysql')->where('id', '=', 1, 'xor');
    }

    public function testRequiresATable(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('no table');

        Database::offline('mysql')->query()->toSql();
    }

    public function testWhenAppliesCallbacksConditionally(): void
    {
        $query = self::query('sqlite')
            ->when('bob', static fn (Builder $q, mixed $name) => $q->where('name', $name))
            ->when(
                0,
                static fn (Builder $q) => $q->where('never', 1),
                static fn (Builder $q) => $q->where('fallback', 1),
            );

        self::assertSame('select * from "users" where "name" = ? and "fallback" = ?', $query->toSql());
    }

    public function testFromAcceptsExpressions(): void
    {
        $query = Database::offline('sqlite')->table(new Expression('(select 1 as id) as t'))->select('t.id');

        self::assertSame('select "t"."id" from (select 1 as id) as t', $query->toSql());
    }

    private static function query(string $driver): Builder
    {
        return Database::offline($driver)->table('users');
    }
}
