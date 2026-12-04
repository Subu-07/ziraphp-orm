<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Console;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Console\MakeMigrationCommand;
use ZiraPHP\Orm\Console\MigrateCommand;
use ZiraPHP\Orm\Console\MigrateFreshCommand;
use ZiraPHP\Orm\Console\MigrateResetCommand;
use ZiraPHP\Orm\Console\MigrateRollbackCommand;
use ZiraPHP\Orm\Console\MigrateStatusCommand;
use ZiraPHP\Orm\Migration\Migrator;
use ZiraPHP\Orm\Tests\Fixtures\Database;
use ZiraPHP\Orm\Tests\Fixtures\TempDirectory;

final class CommandsTest extends TestCase
{
    private string $directory;

    private Connection $db;

    private Migrator $migrator;

    protected function setUp(): void
    {
        $this->directory = TempDirectory::create();
        $this->db = Database::sqlite();
        $this->migrator = new Migrator($this->db, [$this->directory]);
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->directory);
    }

    public function testMigrateStatusRollbackAndReset(): void
    {
        $status = $this->tester(new MigrateStatusCommand($this->migrator));
        $status->execute([]);
        self::assertStringContainsString('No migrations found.', $status->getDisplay());

        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');
        TempDirectory::migration($this->directory, '2026_01_02_000000_create_b_table', 'b');

        $migrate = $this->tester(new MigrateCommand($this->migrator));
        self::assertSame(Command::SUCCESS, $migrate->execute([]));
        self::assertStringContainsString('Migrated: 2026_01_01_000000_create_a_table', $migrate->getDisplay());
        self::assertStringContainsString('Ran 2 migration(s).', $migrate->getDisplay());

        $migrate->execute([]);
        self::assertStringContainsString('Nothing to migrate.', $migrate->getDisplay());

        $status->execute([]);
        self::assertMatchesRegularExpression(
            '/2026_01_02_000000_create_b_table\s+\|\s+Ran\s+\|\s+1/',
            $status->getDisplay(),
        );

        $rollback = $this->tester(new MigrateRollbackCommand($this->migrator));
        self::assertSame(Command::INVALID, $rollback->execute(['--step' => '0']));
        self::assertSame(Command::SUCCESS, $rollback->execute(['--step' => '1']));
        self::assertStringContainsString('Rolled back 2 migration(s).', $rollback->getDisplay());
        $rollback->execute([]);
        self::assertStringContainsString('Nothing to roll back.', $rollback->getDisplay());

        $this->migrator->run();
        $reset = $this->tester(new MigrateResetCommand($this->migrator));
        self::assertSame(Command::SUCCESS, $reset->execute([]));
        self::assertStringContainsString('Rolled back 2 migration(s).', $reset->getDisplay());
        $reset->execute([]);
        self::assertStringContainsString('Nothing to roll back.', $reset->getDisplay());

        $status->execute([]);
        self::assertMatchesRegularExpression('/create_a_table\s+\|\s+Pending/', $status->getDisplay());
    }

    public function testCommandsReportFailures(): void
    {
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_bad_table', 'bad', true);

        $migrate = $this->tester(new MigrateCommand($this->migrator));
        self::assertSame(Command::FAILURE, $migrate->execute([]));
        self::assertStringContainsString('migration failed', $migrate->getDisplay());

        $this->db->table('migrations')->insert(['migration' => '2026_01_01_000000_gone', 'batch' => 1]);
        foreach ([new MigrateRollbackCommand($this->migrator), new MigrateResetCommand($this->migrator)] as $command) {
            $tester = $this->tester($command);
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('its file is missing', $tester->getDisplay());
        }

        $offline = new Connection(static fn (): PDO => throw new PDOException('server down'), 'sqlite');
        $status = $this->tester(new MigrateStatusCommand(new Migrator($offline, [$this->directory])));
        self::assertSame(Command::FAILURE, $status->execute([]));
        self::assertStringContainsString('server down', $status->getDisplay());
    }

    public function testFreshDropsEverythingAfterConfirmation(): void
    {
        $this->db->statement('create table leftover (id integer)');
        TempDirectory::migration($this->directory, '2026_01_01_000000_create_a_table', 'a');

        $fresh = $this->tester(new MigrateFreshCommand($this->migrator));
        $fresh->setInputs(['no']);
        self::assertSame(Command::FAILURE, $fresh->execute([]));
        self::assertTrue($this->db->getSchemaBuilder()->hasTable('leftover'));

        $fresh->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $fresh->execute([]));
        self::assertFalse($this->db->getSchemaBuilder()->hasTable('leftover'));
        self::assertTrue($this->db->getSchemaBuilder()->hasTable('a'));

        self::assertSame(Command::SUCCESS, $fresh->execute(['--force' => true]));
        self::assertStringContainsString('Ran 1 migration(s).', $fresh->getDisplay());

        TempDirectory::migration($this->directory, '2026_01_02_000000_create_bad_table', 'bad', true);
        self::assertSame(Command::FAILURE, $fresh->execute(['--force' => true]));
    }

    public function testMakeMigration(): void
    {
        $make = $this->tester(new MakeMigrationCommand($this->migrator));

        self::assertSame(Command::SUCCESS, $make->execute(['name' => 'create_tags_table']));
        self::assertSame(Command::SUCCESS, $make->execute(['name' => 'tag_posts', '--create' => 'post_tag']));
        self::assertSame(Command::SUCCESS, $make->execute(['name' => 'add_color', '--table' => 'tags']));
        self::assertSame(Command::FAILURE, $make->execute(['name' => 'create_tags_table']));
        self::assertStringContainsString('already exists', $make->getDisplay());

        self::assertCount(3, $this->migrator->files());

        $elsewhere = TempDirectory::create();
        try {
            $make->execute(['name' => 'other', '--path' => $elsewhere]);
            $matches = glob($elsewhere . '/*_other.php');
            self::assertIsArray($matches);
            self::assertCount(1, $matches);
        } finally {
            TempDirectory::remove($elsewhere);
        }

        $noPath = $this->tester(new MakeMigrationCommand(new Migrator($this->db)));
        self::assertSame(Command::INVALID, $noPath->execute(['name' => 'x']));
    }

    private function tester(Command $command): CommandTester
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($command);

        return new CommandTester($command);
    }
}
