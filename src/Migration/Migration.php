<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Migration;

use ZiraPHP\Orm\Schema\Builder;

/**
 * A schema change. Migration files return an instance:
 *
 *     // database/migrations/2026_01_01_000000_create_posts_table.php
 *     return new class extends Migration {
 *         public function up(Builder $schema): void
 *         {
 *             $schema->create('posts', function (Blueprint $table): void {
 *                 $table->id();
 *                 $table->string('title');
 *             });
 *         }
 *
 *         public function down(Builder $schema): void
 *         {
 *             $schema->dropIfExists('posts');
 *         }
 *     };
 */
abstract class Migration
{
    /**
     * Run inside a transaction where the database can roll back DDL
     * (PostgreSQL and SQLite). MySQL commits DDL immediately either way.
     */
    public bool $withinTransaction = true;

    abstract public function up(Builder $schema): void;

    public function down(Builder $schema): void
    {
    }
}
