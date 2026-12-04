<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures;

use Closure;
use PDO;
use RuntimeException;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\ConnectionFactory;
use ZiraPHP\Orm\Schema\Blueprint;

final class Database
{
    public static function sqlite(): Connection
    {
        return (new ConnectionFactory())->make(['driver' => 'sqlite', 'database' => ':memory:'], 'sqlite');
    }

    /** A connection for compiling SQL only; it fails if it ever connects. */
    public static function offline(string $driver): Connection
    {
        return new Connection(static fn (): PDO => throw new RuntimeException('offline'), $driver);
    }

    /** Users, posts, comments, profiles and app_settings. */
    public static function createBlogSchema(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        $schema->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->text('settings')->nullable();
            $table->boolean('active')->default(true);
            $table->integer('votes')->default(0);
            $table->timestamps();
        });
        $schema->create('posts', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->boolean('published')->default(false);
            $table->dateTime('published_at')->nullable();
            $table->float('rating')->nullable();
            $table->timestamps();
        });
        $schema->create('comments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->text('body');
        });
        $schema->create('profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('bio');
        });
        $schema->create('app_settings', static function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
    }

    /** @return Closure(?string): Connection */
    public static function resolver(Connection $connection): Closure
    {
        return static fn (?string $name): Connection => $connection;
    }
}
