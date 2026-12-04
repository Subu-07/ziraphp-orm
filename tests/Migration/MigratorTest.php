<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Migration;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Exception\MigrationException;
use ZiraPHP\Orm\Migration\MigrationCreator;
use ZiraPHP\Orm\Migration\MigrationRepository;
use ZiraPHP\Orm\Migration\Migrator;
use ZiraPHP\Orm\Schema\Builder;
use ZiraPHP\Orm\Tests\Fixtures\Database;
use ZiraPHP\Orm\Tests\Fixtures\TempDirectory;

final class MigratorTest extends TestCase
{
    private string $directory;

    private Connection $db;

    private Migrator $migrator;

    private Builder $schema;

    protected function setUp(): void
    {
        $this->directory = TempDirectory::create();
        $this->db = Database::sqlite();
        $this->schema = $this->db->getSchemaBuilder();
        $this->migrator = new Migrator($this->db, [$this->directory]);
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->directory);
    }

    public function testRunsPendingMigrationsInBatches(): void
    {
        TempDirectory::migration($this->directory, '2026_01_02_000000_create_b_table', 'b');
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        file_put_contents($this->directory . '/README.md', 'not a migration');

        $lines = [];
        $this->migrator->setOutput(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(
            ['2026_01_01_000000_create_a_table', '2026_01_02_000000_create_b_table'],
            $this->migrator->run(),
        );
        self::assertSame(
            ['Migrated: 2026_01_01_000000_create_a_table', 'Migrated: 2026_01_02_000000_create_b_table'],
            $lines,
        );
        self::assertTrue($this->schema->hasTable('a'));
        self::assertTrue($this->schema->hasTable('b'));
        self::assertSame([], $this->migrator->run());

        TempDirectory::migration($this->directory, '2026_01_03_000000_create_c_table', 'c');
        $this->migrator->run();

        self::assertSame(
            [
                ['migration' => '2026_01_01_000000_create_a_table', 'ran' => true, 'batch' => 1],
                ['migration' => '2026_01_02_000000_create_b_table', 'ran' => true, 'batch' => 1],
                ['migration' => '2026_01_03_000000_create_c_table', 'ran' => true, 'batch' => 2],
            ],
            $this->migrator->status(),
        );
    }

    public function testRollsBackBatches(): void
    {
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        $this->migrator->run();
        TempDirectory::migration($this->directory, '2026_01_02_000000_create_b_table', 'b');
        TempDirectory::migration($this->directory, '2026_01_03_000000_create_c_table', 'c');
        $this->migrator->run();

        self::assertSame(
            ['2026_01_03_000000_create_c_table', '2026_01_02_000000_create_b_table'],
            $this->migrator->rollback(),
        );
        self::assertFalse($this->schema->hasTable('b'));
        self::assertTrue($this->schema->hasTable('a'));

        $this->migrator->run();
        self::assertSame(
            [
                '2026_01_03_000000_create_c_table',
                '2026_01_02_000000_create_b_table',
                '2026_01_01_000000_create_a_table',
            ],
            $this->migrator->rollback(5),
        );
        self::assertSame([], $this->migrator->rollback());
        self::assertSame([false, false, false], array_column($this->migrator->status(), 'ran'));
    }

    public function testResetRollsBackEverything(): void
    {
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        $this->migrator->run();
        TempDirectory::migration($this->directory, '2026_01_02_000000_create_b_table', 'b');
        $this->migrator->run();

        self::assertSame(
            ['2026_01_02_000000_create_b_table', '2026_01_01_000000_create_a_table'],
            $this->migrator->reset(),
        );
        self::assertSame(['migrations'], $this->schema->getTables());
    }

    public function testFailedMigrationsRollBackAndAreNotRecorded(): void
    {
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        TempDirectory::migration($this->directory, '2026_01_02_000000_create_bad_table', 'bad', true);

        try {
            $this->migrator->run();
            self::fail('Expected a MigrationException.');
        } catch (MigrationException $e) {
            self::assertStringContainsString(
                '2026_01_02_000000_create_bad_table" (up) failed: migration failed',
                $e->getMessage(),
            );
        }

        self::assertTrue($this->schema->hasTable('a'));
        self::assertFalse($this->schema->hasTable('bad'), 'SQLite DDL is rolled back with the transaction.');
        self::assertSame(['2026_01_01_000000_create_a_table' => 1], $this->migrator->getRepository()->ran());
    }

    public function testRejectsFilesThatReturnNoMigration(): void
    {
        file_put_contents($this->directory . '/2026_01_01_000000_broken.php', '<?php return 42;');

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('must return an instance of');

        $this->migrator->run();
    }

    public function testRollbackNeedsTheFile(): void
    {
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        $this->migrator->run();
        unlink($this->directory . '/2026_01_01_000000_create_a_table.php');

        self::assertSame(
            [['migration' => '2026_01_01_000000_create_a_table', 'ran' => true, 'batch' => 1]],
            $this->migrator->status(),
        );
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('its file is missing');

        $this->migrator->rollback();
    }

    public function testCombinesPathsAndRejectsDuplicates(): void
    {
        $second = TempDirectory::create();
        try {
            $this->migrator->addPath($second);
            $this->migrator->addPath($second);
            $this->migrator->addPath($this->directory . '/missing');
            TempDirectory::migration($second, '2026_01_01_000000_create_a_table', 'a');
            TempDirectory::migration($this->directory, '2026_01_02_000000_create_b_table', 'b');

            self::assertCount(3, $this->migrator->paths());
            self::assertSame(
                ['2026_01_01_000000_create_a_table', '2026_01_02_000000_create_b_table'],
                array_keys($this->migrator->files()),
            );

            TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
            $this->expectException(MigrationException::class);
            $this->expectExceptionMessage('exists in more than one path');
            $this->migrator->files();
        } finally {
            TempDirectory::remove($second);
        }
    }

    public function testRepositoryUsesItsTable(): void
    {
        $repository = new MigrationRepository($this->db, 'schema_versions');
        $migrator = new Migrator($this->db, [$this->directory], $repository);
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');

        $migrator->run();

        self::assertSame('schema_versions', $repository->getTable());
        self::assertTrue($this->schema->hasTable('schema_versions'));
        self::assertSame($this->db, $migrator->getConnection());
        self::assertSame(2, $repository->nextBatch());
        self::assertSame([], (new MigrationRepository($this->db, 'other'))->ran());
        self::assertSame([], (new MigrationRepository($this->db, 'other'))->lastBatches());
    }

    public function testCreatorWritesRunnableMigrations(): void
    {
        $creator = new MigrationCreator();
        $now = new DateTimeImmutable('2026-05-06 07:08:09');

        $create = $creator->create('CreateFlightsTable', $this->directory, now: $now);
        $change = $creator->create('add_gate_to_flights_table', $this->directory, now: $now->modify('+1 second'));
        $blank = $creator->create('seed_data', $this->directory, now: $now->modify('+2 seconds'));
        $explicit = $creator->create('make_airports', $this->directory, 'airports', true, $now->modify('+3 seconds'));

        $expected = $this->directory . DIRECTORY_SEPARATOR . '2026_05_06_070809_create_flights_table.php';
        self::assertSame($expected, $create);
        self::assertStringContainsString("\$schema->create('flights'", (string) file_get_contents($create));
        self::assertStringContainsString("\$schema->dropIfExists('flights')", (string) file_get_contents($create));
        self::assertStringContainsString("\$schema->table('flights'", (string) file_get_contents($change));
        self::assertStringNotContainsString('$schema->', (string) file_get_contents($blank));
        self::assertStringContainsString("\$schema->create('airports'", (string) file_get_contents($explicit));

        self::assertCount(4, $this->migrator->run());
        self::assertTrue($this->schema->hasTable('flights'));
        self::assertTrue($this->schema->hasTable('airports'));
        self::assertCount(4, $this->migrator->reset());
    }

    public function testCreatorRejectsBadNamesAndDuplicates(): void
    {
        $creator = new MigrationCreator();
        $creator->create('create_users_table', $this->directory . '/nested');

        foreach (['bad name!', 'create_users_table'] as $name) {
            try {
                $creator->create($name, $this->directory . '/nested');
                self::fail('Expected a MigrationException for ' . $name);
            } catch (MigrationException) {
            }
        }

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('Invalid table name');
        $creator->create('change', $this->directory, 'bad-table');
    }
}
