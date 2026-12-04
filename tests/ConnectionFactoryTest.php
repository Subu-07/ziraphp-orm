<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\ConnectionFactory;
use ZiraPHP\Orm\ConnectionManager;
use ZiraPHP\Orm\Exception\ConfigurationException;

final class ConnectionFactoryTest extends TestCase
{
    /** @param array<string, mixed> $config */
    #[DataProvider('dsnCases')]
    public function testBuildsDsns(array $config, string $expected): void
    {
        self::assertSame($expected, (new ConnectionFactory())->dsn($config));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function dsnCases(): iterable
    {
        yield 'sqlite file' => [['driver' => 'sqlite', 'database' => '/tmp/app.sqlite'], 'sqlite:/tmp/app.sqlite'];
        yield 'sqlite default' => [['driver' => 'sqlite'], 'sqlite::memory:'];
        yield 'mysql' => [
            ['driver' => 'mysql', 'host' => 'db', 'port' => 3307, 'database' => 'app'],
            'mysql:host=db;port=3307;dbname=app',
        ];
        yield 'mysql defaults' => [
            ['driver' => 'mysql', 'database' => 'app'],
            'mysql:host=127.0.0.1;port=3306;dbname=app',
        ];
        yield 'mysql socket' => [
            ['driver' => 'mysql', 'unix_socket' => '/run/mysqld.sock', 'database' => 'app'],
            'mysql:unix_socket=/run/mysqld.sock;dbname=app',
        ];
        yield 'pgsql' => [
            ['driver' => 'pgsql', 'host' => 'pg', 'port' => '5433', 'database' => 'app', 'sslmode' => 'require'],
            'pgsql:host=pg;port=5433;dbname=app;sslmode=require',
        ];
        yield 'explicit dsn' => [['driver' => 'pgsql', 'dsn' => 'pgsql:service=app'], 'pgsql:service=app'];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidConfigs')]
    public function testRejectsInvalidConfiguration(array $config, string $message): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);

        $connection = (new ConnectionFactory())->make($config, 'main');
        $connection->getPdo();
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfigs(): iterable
    {
        yield 'no driver' => [[], 'Connection "main" needs a "driver"'];
        yield 'unknown driver' => [['driver' => 'sqlsrv'], 'unsupported driver "sqlsrv"'];
        yield 'read not array' => [['driver' => 'sqlite', 'read' => 'replica'], '"read" must be an array'];
        yield 'bad port' => [['driver' => 'mysql', 'database' => 'app', 'port' => 'x'], '"port" must be an integer'];
        yield 'no database' => [['driver' => 'mysql'], 'needs a "database"'];
        yield 'non-string host' => [['driver' => 'mysql', 'database' => 'a', 'host' => 1], '"host" must be a string'];
        yield 'options not array' => [['driver' => 'sqlite', 'options' => 1], '"options" must be an array'];
    }

    public function testSqliteConnectionsEnforceForeignKeys(): void
    {
        $connection = (new ConnectionFactory())->make(['driver' => 'sqlite']);

        self::assertSame(1, $connection->scalar('pragma foreign_keys'));
        self::assertSame(PDO::ERRMODE_EXCEPTION, $connection->getPdo()->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function testForeignKeysCanBeDisabled(): void
    {
        $connection = (new ConnectionFactory())->make(['driver' => 'sqlite', 'foreign_keys' => false]);

        self::assertSame(0, $connection->scalar('pragma foreign_keys'));
    }

    public function testReadConfigurationInheritsTheRest(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zira-orm-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $primary = $directory . DIRECTORY_SEPARATOR . 'primary.sqlite';
        $replica = $directory . DIRECTORY_SEPARATOR . 'replica.sqlite';
        foreach (['primary' => $primary, 'replica' => $replica] as $name => $file) {
            $pdo = new PDO('sqlite:' . $file);
            $pdo->exec('create table origin (source text)');
            $pdo->exec("insert into origin values ('" . $name . "')");
            unset($pdo);
        }

        try {
            $connection = (new ConnectionFactory())->make([
                'driver' => 'sqlite',
                'database' => $primary,
                'read' => ['database' => $replica],
            ]);

            self::assertSame('replica', $connection->scalar('select source from origin'));
            self::assertSame('primary', $connection->scalar('select source from origin', [], false));
            $connection->disconnect();
        } finally {
            gc_collect_cycles();
            @unlink($primary);
            @unlink($replica);
            @rmdir($directory);
        }
    }

    public function testManagerOpensNamedConnectionsOnce(): void
    {
        $manager = new ConnectionManager([
            'default' => 'one',
            'connections' => [
                'one' => ['driver' => 'sqlite'],
                'two' => ['driver' => 'sqlite'],
            ],
        ]);

        self::assertSame('one', $manager->getDefaultConnection());
        self::assertSame($manager->connection(), $manager->connection('one'));
        self::assertNotSame($manager->connection('one'), $manager->connection('two'));
        self::assertSame('two', $manager->connection('two')->getName());
        self::assertSame(['one', 'two'], $manager->names());

        $manager->setDefaultConnection('two');
        self::assertSame($manager->connection('two'), $manager->connection());
    }

    public function testManagerDefaultsToTheFirstConnection(): void
    {
        $manager = new ConnectionManager(['connections' => ['only' => ['driver' => 'sqlite']]]);

        self::assertSame('only', $manager->getDefaultConnection());
    }

    public function testManagerRejectsUnknownConnections(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Database connection "missing" is not configured');

        (new ConnectionManager())->connection('missing');
    }

    public function testManagerAcceptsReadyConnectionsAndNewConfig(): void
    {
        $manager = new ConnectionManager();
        $ready = (new ConnectionFactory())->make(['driver' => 'sqlite'], 'ready');
        $manager->addConnection('ready', $ready);
        $manager->addConfig('later', ['driver' => 'sqlite']);

        self::assertSame($ready, $manager->connection('ready'));
        self::assertSame('later', $manager->connection('later')->getName());
    }

    public function testManagerResetsStickinessAndDisconnects(): void
    {
        $manager = new ConnectionManager(['connections' => ['main' => ['driver' => 'sqlite']]]);
        $connection = $manager->connection();
        $connection->stickToPrimary();

        $manager->resetStickiness();
        self::assertFalse($connection->status()['sticky']);

        $connection->scalar('select 1');
        $manager->disconnect('main');
        $manager->disconnect();
        self::assertSame(1, $connection->scalar('select 1'));
    }

    public function testManagerValidatesItsConfiguration(): void
    {
        $this->expectException(ConfigurationException::class);

        new ConnectionManager(['connections' => ['bad' => 'sqlite']]);
    }
}
