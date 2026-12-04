<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests;

use PHPUnit\Framework\TestCase;
use ZiraPHP\Core\Application;
use ZiraPHP\Interfaces\Persistence\DataStoreInterface;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\ConnectionManager;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Migration\MigrationRepository;
use ZiraPHP\Orm\Migration\Migrator;
use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\OrmServiceProvider;
use ZiraPHP\Orm\PdoDataStore;
use ZiraPHP\Orm\Tests\Fixtures\Models\Setting;
use ZiraPHP\ServiceProvider\Config\ConfigInterface;
use ZiraPHP\ServiceProvider\Config\Repository;

final class OrmServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::setConnectionResolver(null);
    }

    public function testBindsTheDatabaseServices(): void
    {
        $application = new Application('/srv/app');
        $application->register(new OrmServiceProvider([
            'default' => 'main',
            'connections' => ['main' => ['driver' => 'sqlite'], 'other' => ['driver' => 'sqlite']],
        ]));
        $application->boot();
        $container = $application->getContainer();

        $manager = $container->get(ConnectionManager::class);
        self::assertInstanceOf(ConnectionManager::class, $manager);
        $connection = $container->get(Connection::class);
        self::assertSame($manager->connection(), $connection);
        self::assertSame('main', $manager->getDefaultConnection());

        $store = $container->get(DataStoreInterface::class);
        self::assertInstanceOf(PdoDataStore::class, $store);
        self::assertSame($store, $container->get(PdoDataStore::class));

        $migrator = $container->get(Migrator::class);
        self::assertInstanceOf(Migrator::class, $migrator);
        self::assertSame([$application->basePath('database/migrations')], $migrator->paths());
        self::assertSame($container->get(MigrationRepository::class), $migrator->getRepository());
        self::assertSame('migrations', $migrator->getRepository()->getTable());

        self::assertSame($connection, (new Setting())->getConnection());
    }

    public function testRelativeSqliteFilesAreInsideTheBasePath(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zira-orm-' . bin2hex(random_bytes(6));
        mkdir($base . DIRECTORY_SEPARATOR . 'var', 0o777, true);
        $file = $base . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'app.sqlite';
        $application = new Application($base);
        $application->register(new OrmServiceProvider([
            'default' => 'file',
            'connections' => [
                'file' => ['driver' => 'sqlite', 'database' => 'var/app.sqlite'],
                'memory' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ]));
        $manager = $application->getContainer()->get(ConnectionManager::class);
        self::assertInstanceOf(ConnectionManager::class, $manager);

        try {
            $manager->connection()->statement('create table notes (id integer primary key)');
            $manager->connection('memory')->statement('create table notes (id integer primary key)');
            $manager->disconnect();

            self::assertFileExists($file);
            self::assertFileDoesNotExist($base . DIRECTORY_SEPARATOR . ':memory:');
        } finally {
            @unlink($file);
            @rmdir($base . DIRECTORY_SEPARATOR . 'var');
            @rmdir($base);
        }
    }

    public function testReadsTheDatabaseConfiguration(): void
    {
        $absolute = DIRECTORY_SEPARATOR === '\\' ? 'C:\\migrations' : '/opt/migrations';
        $application = new Application('/srv/app');
        $application->getContainer()->set(ConfigInterface::class, new Repository([
            'database' => [
                'connections' => ['primary' => ['driver' => 'sqlite']],
                'migrations' => ['table' => 'schema_log', 'paths' => ['db/migrations', $absolute]],
            ],
        ]));
        $application->register(new OrmServiceProvider());
        $container = $application->getContainer();

        $manager = $container->get(ConnectionManager::class);
        self::assertInstanceOf(ConnectionManager::class, $manager);
        self::assertSame('primary', $manager->getDefaultConnection());

        $migrator = $container->get(Migrator::class);
        self::assertInstanceOf(Migrator::class, $migrator);
        self::assertSame([$application->basePath('db/migrations'), $absolute], $migrator->paths());
        self::assertSame('schema_log', $migrator->getRepository()->getTable());
    }

    public function testRejectsInvalidMigrationSettings(): void
    {
        foreach ([['table' => ''], ['paths' => 'db'], ['paths' => [1]]] as $migrations) {
            $application = new Application('/srv/app');
            $application->register(new OrmServiceProvider(['migrations' => $migrations]));

            try {
                $application->getContainer()->get(Migrator::class);
                self::fail('Expected a ConfigurationException.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsANonArrayDatabaseConfiguration(): void
    {
        $application = new Application('/srv/app');
        $application->getContainer()->set(ConfigInterface::class, new Repository(['database' => 'sqlite']));
        $application->register(new OrmServiceProvider());

        $this->expectException(ConfigurationException::class);

        $application->getContainer()->get(ConnectionManager::class);
    }

    public function testAddsCommandsWhenTheConsoleIsInstalled(): void
    {
        $collection = new class () {
            /** @var list<string> */
            public array $added = [];

            public function add(string ...$commands): void
            {
                array_push($this->added, ...$commands);
            }
        };
        $application = new Application('/srv/app');
        $application->getContainer()->set('ZiraPHP\\Console\\CommandCollection', $collection);
        $application->register(new OrmServiceProvider(['connections' => ['main' => ['driver' => 'sqlite']]]));

        $application->boot();

        self::assertSame(OrmServiceProvider::COMMANDS, $collection->added);
    }

    public function testIsDiscoverable(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        self::assertIsArray($composer);
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $ziraphp = $extra['ziraphp'] ?? null;
        self::assertIsArray($ziraphp);
        self::assertSame([OrmServiceProvider::class], $ziraphp['providers'] ?? null);
    }
}
