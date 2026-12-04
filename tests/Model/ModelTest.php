<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Model;

use BadMethodCallException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\ConnectionManager;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Exception\MassAssignmentException;
use ZiraPHP\Orm\Exception\ModelNotFoundException;
use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\QueryExecuted;
use ZiraPHP\Orm\Tests\Fixtures\Database;
use ZiraPHP\Orm\Tests\Fixtures\Models\Comment;
use ZiraPHP\Orm\Tests\Fixtures\Models\Post;
use ZiraPHP\Orm\Tests\Fixtures\Models\Profile;
use ZiraPHP\Orm\Tests\Fixtures\Models\Setting;
use ZiraPHP\Orm\Tests\Fixtures\Models\User;

final class ModelTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Database::sqlite();
        Database::createBlogSchema($this->db);
        Model::setConnectionResolver(Database::resolver($this->db));
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver(null);
    }

    public function testTableNamesAndKeys(): void
    {
        $user = new User();

        self::assertSame('users', $user->getTable());
        self::assertSame('comments', (new Comment())->getTable());
        self::assertSame('app_settings', (new Setting())->getTable());
        self::assertSame('id', $user->getKeyName());
        self::assertSame('user_id', $user->getForeignKey());
        self::assertNull($user->getKey());
        self::assertNull($user->getConnectionName());
    }

    public function testCreateFindUpdateAndDelete(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);

        self::assertTrue($user->isPersisted());
        self::assertSame(1, $user->getKey());
        self::assertIsString($user->created_at);
        self::assertSame($user->created_at, $user->updated_at);

        $found = User::findOrFail(1);
        self::assertSame('Ada', $found->name);
        self::assertTrue($found->isPersisted());
        self::assertFalse($found->isDirty());

        $found->name = 'Ada L.';
        self::assertTrue($found->isDirty('name'));
        self::assertFalse($found->isDirty('email'));
        self::assertSame('Ada', $found->getOriginal('name'));
        self::assertTrue($found->save());
        self::assertFalse($found->isDirty());
        self::assertSame('Ada L.', $this->db->table('users')->value('name'));

        self::assertTrue($found->update(['email' => 'ada@lovelace.dev']));
        self::assertSame('ada@lovelace.dev', User::find(1)?->email);

        self::assertTrue($found->delete());
        self::assertFalse($found->isPersisted());
        self::assertFalse($found->delete());
        self::assertNull(User::find(1));
    }

    public function testSavingAnUnchangedModelWritesNothing(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $statements = 0;
        $this->db->listen(static function (QueryExecuted $event) use (&$statements): void {
            ++$statements;
        });

        $user->save();

        self::assertSame(0, $statements);
    }

    public function testUpdatedAtChangesOnSave(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $this->db->table('users')->update(['updated_at' => '2000-01-01 00:00:00']);
        $user->refresh();

        $user->name = 'Changed';
        $user->save();

        self::assertNotSame('2000-01-01 00:00:00', $this->db->table('users')->value('updated_at'));
    }

    public function testFindOrFailThrows(): void
    {
        try {
            User::findOrFail(42);
            self::fail('Expected ModelNotFoundException.');
        } catch (ModelNotFoundException $e) {
            self::assertSame(User::class, $e->getModel());
            self::assertSame(42, $e->getId());
            self::assertStringContainsString('with id "42"', $e->getMessage());
        }

        $this->expectException(ModelNotFoundException::class);
        User::where('name', 'Nobody')->firstOrFail();
    }

    public function testMassAssignmentProtection(): void
    {
        $user = new User(['name' => 'Ada']);
        self::assertTrue($user->isFillable('email'));
        self::assertFalse($user->isFillable('password'));

        $user->forceFill(['password' => 'secret']);
        self::assertSame('secret', $user->password);

        self::assertTrue((new Post())->isFillable('title'));
        self::assertFalse((new Post())->isFillable('id'));
        self::assertFalse((new Profile())->isFillable('user_id'));

        $this->expectException(MassAssignmentException::class);
        $this->expectExceptionMessage('Cannot mass-assign "password"');

        new User(['password' => 'secret']);
    }

    public function testCasts(): void
    {
        $user = User::create([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'settings' => ['theme' => 'dark', 'tags' => ['a']],
            'active' => 0,
        ]);
        $fresh = User::findOrFail((int) $user->getKey());

        self::assertSame(['theme' => 'dark', 'tags' => ['a']], $fresh->settings);
        self::assertFalse($fresh->active);
        self::assertSame('{"theme":"dark","tags":["a"]}', $fresh->getRawAttribute('settings'));

        $post = $fresh->posts()->create([
            'title' => 'Hello',
            'published' => 1,
            'published_at' => new DateTimeImmutable('2026-03-04 05:06:07'),
            'rating' => '4.5',
        ]);
        $post = Post::findOrFail((int) $post->getKey());

        self::assertTrue($post->published);
        self::assertInstanceOf(DateTimeImmutable::class, $post->published_at);
        self::assertSame('2026-03-04 05:06:07', $post->published_at->format('Y-m-d H:i:s'));
        self::assertSame(4.5, $post->rating);
        self::assertSame('2026-03-04 05:06:07', $post->getRawAttribute('published_at'));
    }

    public function testUnknownCastsAreRejected(): void
    {
        $model = new class () extends Model {
            protected array $casts = ['price' => 'money'];

            protected array $guarded = [];
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Unknown cast "money"');

        $model->fill(['price' => 1]);
    }

    public function testInvalidJsonInAnArrayCast(): void
    {
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'a@example.com', 'settings' => '{bad']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('holds invalid JSON');

        $settings = User::findOrFail(1)->settings;
        self::assertNull($settings);
    }

    public function testToArrayAndJson(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com', 'settings' => ['a' => 1]]);
        $user->forceFill(['password' => 'secret'])->save();
        $user->posts()->create(['title' => 'One', 'published_at' => '2026-01-01 00:00:00']);
        $user->load('posts');

        $array = $user->toArray();

        self::assertArrayNotHasKey('password', $array);
        self::assertSame(['a' => 1], $array['settings']);
        self::assertSame(1, $array['id']);
        self::assertIsArray($array['posts']);
        self::assertCount(1, $array['posts']);
        $json = json_encode($user, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"published_at":"2026-01-01T00:00:00+', $json);
        self::assertStringNotContainsString('secret', $json);
    }

    public function testMagicAccessors(): void
    {
        $user = new User(['name' => 'Ada']);

        self::assertTrue(isset($user->name));
        self::assertFalse(isset($user->email));
        self::assertNull($user->getAttribute('missing'));
        self::assertSame('Hello Ada', $user->greeting());
        self::assertNull($user->getAttribute('greeting'), 'Methods without a Relation return type are not relations.');

        unset($user->name);
        self::assertSame([], $user->getAttributes());
    }

    public function testStringPrimaryKeys(): void
    {
        $setting = Setting::create(['key' => 'theme', 'value' => 'dark']);

        self::assertSame('theme', $setting->getKey());
        self::assertSame('dark', Setting::findOrFail('theme')->value);

        $setting->value = 'light';
        $setting->save();
        self::assertSame('light', Setting::findOrFail('theme')->value);
    }

    public function testQueries(): void
    {
        foreach (['Ada' => 10, 'Bob' => 3, 'Cy' => 7] as $name => $votes) {
            User::create(['name' => $name, 'email' => strtolower($name) . '@example.com'])
                ->forceFill(['votes' => $votes])->save();
        }

        $names = array_map(
            static fn (User $user): string => $user->name,
            User::where('votes', '>', 5)->orderBy('name')->get(),
        );
        self::assertSame(['Ada', 'Cy'], $names);
        self::assertSame('Bob', User::query()->orderBy('votes')->first()?->name);
        self::assertSame(3, User::query()->count());
        self::assertCount(3, User::all());
        self::assertSame(2, User::where('name', 'Ada')->orWhere('name', 'Bob')->count());
        self::assertSame(['Bob', 'Cy'], array_map(
            static fn (User $user): mixed => $user->name,
            User::query()->findMany([2, 3]),
        ));
        self::assertSame([], User::query()->findMany([]));
        self::assertSame(20, User::query()->sum('votes'));
        self::assertSame(['Ada', 'Bob', 'Cy'], User::query()->orderBy('id')->pluck('name'));
        self::assertSame('select * from "users" where "votes" > ?', User::where('votes', '>', 1)->toSql());

        $page = User::query()->orderBy('id')->paginate(2, 1);
        self::assertSame(3, $page->total);
        self::assertContainsOnlyInstancesOf(User::class, $page->items);

        $chunks = [];
        User::query()->orderBy('id')->chunk(2, static function (array $users) use (&$chunks): void {
            $chunks[] = count($users);
        });
        self::assertSame([2, 1], $chunks);

        $active = User::query()->when(true, static fn ($q) => $q->where('name', 'Cy'))->get();
        self::assertCount(1, $active);

        self::assertSame(1, User::where('name', 'Bob')->delete());
        self::assertSame(2, User::query()->update(['active' => false]));
        self::assertSame('users', User::query()->getModel()->getTable());
    }

    public function testUnknownQueryMethods(): void
    {
        $this->expectException(BadMethodCallException::class);

        User::query()->__call('explode', []);
    }

    public function testHasManyAndBelongsTo(): void
    {
        $ada = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $first = $ada->posts()->create(['title' => 'First']);
        $ada->posts()->create(['title' => 'Second']);

        self::assertSame(['First', 'Second'], array_map(static fn (Post $p): mixed => $p->title, $ada->posts));
        self::assertTrue($ada->relationLoaded('posts'));
        self::assertSame(1, $ada->posts()->where('title', 'Second')->count());
        self::assertSame('Ada', $first->author?->name);

        $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
        $first->author()->associate($bob);
        self::assertSame($bob, $first->author);
        $first->save();
        self::assertSame('Bob', Post::findOrFail(1)->author?->name);

        self::assertSame([], (new User())->posts);
        self::assertNull((new Post())->author);
    }

    public function testHasOne(): void
    {
        $ada = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        self::assertNull($ada->profile);

        $ada->profile()->create(['bio' => 'Mathematician']);
        $reloaded = User::findOrFail(1);

        self::assertInstanceOf(Profile::class, $reloaded->profile);
        self::assertSame('Mathematician', $reloaded->profile->bio);
        self::assertNull($ada->refresh()->getRelations()['profile'] ?? null);
        self::assertNull((new User())->profile);
    }

    public function testEagerLoadingUsesOneQueryPerRelation(): void
    {
        foreach (['Ada', 'Bob'] as $name) {
            $user = User::create(['name' => $name, 'email' => strtolower($name) . '@example.com']);
            foreach ([1, 2] as $n) {
                $post = $user->posts()->create(['title' => $name . ' ' . $n]);
                (new Comment(['body' => 'c', 'post_id' => $post->getKey()]))->save();
            }
        }
        User::create(['name' => 'Cy', 'email' => 'cy@example.com']);
        $queries = new \ArrayObject();
        $this->db->listen(static function () use ($queries): void {
            $queries->append(true);
        });

        $users = User::with('posts.comments', 'profile')->orderBy('id')->get();

        self::assertCount(4, $queries);
        self::assertCount(2, $users[0]->posts);
        self::assertSame([], $users[2]->posts);
        self::assertNull($users[0]->profile);
        self::assertCount(1, $users[1]->posts[0]->comments);

        $posts = Post::with('author')->get();
        self::assertSame('Bob', $posts[3]->author?->name);
        self::assertCount(4 + 2, $queries);
    }

    public function testEagerLoadingUnknownRelations(): void
    {
        User::create(['name' => 'Ada', 'email' => 'ada@example.com']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('greeting() is not a relation');

        User::with('greeting')->get();
    }

    public function testRefreshFailsForDeletedRows(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $this->db->table('users')->delete();

        $this->expectException(ModelNotFoundException::class);

        $user->refresh();
    }

    public function testSavingRequiresAKeyForUpdates(): void
    {
        $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        unset($user->id);
        $user->name = 'X';

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('has no primary key value');

        $user->save();
    }

    public function testNeedsAResolver(): void
    {
        Model::setConnectionResolver(null);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Models have no database connection');

        User::find(1);
    }

    public function testResolvesThroughAConnectionManager(): void
    {
        $manager = new ConnectionManager();
        $manager->addConnection('default', $this->db);
        Model::setConnectionResolver($manager);

        self::assertSame($this->db, (new User())->getConnection());
    }
}
