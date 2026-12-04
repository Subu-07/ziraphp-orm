<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

use ZiraPHP\Interfaces\ApplicationInterface;
use ZiraPHP\Interfaces\Container\ContainerInterface;
use ZiraPHP\Interfaces\Container\ServiceProviderInterface;
use ZiraPHP\Interfaces\Persistence\DataStoreInterface;
use ZiraPHP\Orm\Console\MakeMigrationCommand;
use ZiraPHP\Orm\Console\MigrateCommand;
use ZiraPHP\Orm\Console\MigrateFreshCommand;
use ZiraPHP\Orm\Console\MigrateResetCommand;
use ZiraPHP\Orm\Console\MigrateRollbackCommand;
use ZiraPHP\Orm\Console\MigrateStatusCommand;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Migration\MigrationRepository;
use ZiraPHP\Orm\Migration\Migrator;
use ZiraPHP\Orm\Model\Model;
use ZiraPHP\ServiceProvider\Config\ConfigInterface;

/**
 * Registers the database layer in a ZiraPHP application.
 *
 * Configuration comes from the constructor, or from the "database" key of
 * ziraphp/service-provider's configuration (config/database.php):
 *
 *     return [
 *         'default' => 'mysql',
 *         'connections' => ['mysql' => [...]],
 *         'migrations' => ['table' => 'migrations', 'paths' => ['database/migrations']],
 *     ];
 *
 * Binds ConnectionManager, the default Connection, Migrator and
 * DataStoreInterface (as PdoDataStore); connects models; and adds the
 * migrate commands when ziraphp/console is installed.
 */
final class OrmServiceProvider implements ServiceProviderInterface
{
    public const COMMANDS = [
        MigrateCommand::class,
        MigrateRollbackCommand::class,
        MigrateResetCommand::class,
        MigrateFreshCommand::class,
        MigrateStatusCommand::class,
        MakeMigrationCommand::class,
    ];

    public const DEFAULT_MIGRATIONS_PATH = 'database/migrations';

    /** ziraphp/console's command registry, referenced by name so the package stays optional. */
    private const COMMAND_COLLECTION = 'ZiraPHP\\Console\\CommandCollection';

    /** @param array<string, mixed>|null $config Overrides the "database" configuration. */
    public function __construct(private readonly ?array $config = null)
    {
    }

    public function register(ContainerInterface $container): void
    {
        $container->singleton(
            ConnectionManager::class,
            fn (ContainerInterface $c): ConnectionManager => new ConnectionManager(
                self::withSqlitePaths($c, $this->config($c)),
            ),
        );
        $container->singleton(
            Connection::class,
            static fn (ContainerInterface $c): Connection => self::manager($c)->connection(),
        );
        $container->singleton(
            MigrationRepository::class,
            fn (ContainerInterface $c): MigrationRepository => new MigrationRepository(
                self::connection($c),
                $this->migrationsTable($c),
            ),
        );
        $container->singleton(
            Migrator::class,
            fn (ContainerInterface $c): Migrator => new Migrator(
                self::connection($c),
                $this->migrationPaths($c),
                self::repository($c),
            ),
        );
        $container->singleton(
            PdoDataStore::class,
            static fn (ContainerInterface $c): PdoDataStore => new PdoDataStore(self::connection($c)),
        );
        $container->singleton(DataStoreInterface::class, PdoDataStore::class);
    }

    public function boot(ApplicationInterface $application): void
    {
        $container = $application->getContainer();
        Model::setConnectionResolver(
            static fn (?string $name): Connection => self::manager($container)->connection($name),
        );

        if ($container->bound(self::COMMAND_COLLECTION)) {
            $add = [$container->get(self::COMMAND_COLLECTION), 'add'];
            if (is_callable($add)) {
                $add(...self::COMMANDS);
            }
        }
    }

    /** @return array<string, mixed> */
    private function config(ContainerInterface $container): array
    {
        if ($this->config !== null) {
            return $this->config;
        }
        if ($container->has(ConfigInterface::class)) {
            $config = $container->get(ConfigInterface::class);
            if ($config instanceof ConfigInterface) {
                $database = $config->get('database', []);
                if (!is_array($database)) {
                    throw new ConfigurationException('The "database" configuration must be an array.');
                }
                /** @var array<string, mixed> $database */
                return $database;
            }
        }

        return [];
    }

    private function migrationsTable(ContainerInterface $container): string
    {
        $migrations = $this->config($container)['migrations'] ?? [];
        $table = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : 'migrations';
        if (!is_string($table) || $table === '') {
            throw new ConfigurationException('"database.migrations.table" must be a table name.');
        }

        return $table;
    }

    /** @return list<string> */
    private function migrationPaths(ContainerInterface $container): array
    {
        $migrations = $this->config($container)['migrations'] ?? [];
        $paths = is_array($migrations) ? ($migrations['paths'] ?? [self::DEFAULT_MIGRATIONS_PATH]) : [];
        if (!is_array($paths)) {
            throw new ConfigurationException('"database.migrations.paths" must be a list of directories.');
        }

        $resolved = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                throw new ConfigurationException('"database.migrations.paths" must be a list of directories.');
            }
            $resolved[] = self::basePath($container, $path);
        }

        return $resolved;
    }

    /**
     * Resolve relative SQLite database files against the application's base
     * path, so the web server (running in public/) and the console use the
     * same file.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function withSqlitePaths(ContainerInterface $container, array $config): array
    {
        $connections = $config['connections'] ?? null;
        if (!is_array($connections)) {
            return $config;
        }
        foreach ($connections as $name => $connection) {
            if (!is_array($connection) || ($connection['driver'] ?? null) !== 'sqlite') {
                continue;
            }
            $database = $connection['database'] ?? null;
            if (!is_string($database) || $database === '' || $database === ':memory:') {
                continue;
            }
            if (str_starts_with($database, 'file:') || isset($connection['dsn'])) {
                continue;
            }
            $connection['database'] = self::basePath($container, $database);
            $connections[$name] = $connection;
        }
        $config['connections'] = $connections;

        return $config;
    }

    /** $path itself when it is absolute, otherwise inside the application's base path. */
    private static function basePath(ContainerInterface $container, string $path): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
        if ($absolute || !$container->has(ApplicationInterface::class)) {
            return $path;
        }
        $application = $container->get(ApplicationInterface::class);

        return $application instanceof ApplicationInterface ? $application->basePath($path) : $path;
    }

    private static function manager(ContainerInterface $container): ConnectionManager
    {
        return self::typed($container, ConnectionManager::class);
    }

    private static function connection(ContainerInterface $container): Connection
    {
        return self::typed($container, Connection::class);
    }

    private static function repository(ContainerInterface $container): MigrationRepository
    {
        return self::typed($container, MigrationRepository::class);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function typed(ContainerInterface $container, string $id): object
    {
        $service = $container->get($id);
        if (!$service instanceof $id) {
            throw new ConfigurationException(sprintf('Container entry "%s" is not a %s.', $id, $id));
        }

        return $service;
    }
}
