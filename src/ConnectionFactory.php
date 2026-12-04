<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

use PDO;
use ZiraPHP\Orm\Exception\ConfigurationException;

/**
 * Builds connections from configuration arrays:
 *
 *     'sqlite' => ['driver' => 'sqlite', 'database' => 'var/app.sqlite'],
 *     'mysql'  => [
 *         'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
 *         'database' => 'app', 'username' => 'app', 'password' => 'secret',
 *         'read' => ['host' => 'replica.internal'],   // optional replica
 *     ],
 *     'pgsql'  => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'app', 'schema' => 'public', ...],
 *
 * "dsn" replaces the generated DSN, and "options" adds PDO attributes.
 * "read" holds keys that differ for the replica; the rest is inherited.
 */
final class ConnectionFactory
{
    /** @var array<int, mixed> */
    private const DEFAULT_OPTIONS = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ];

    /** @param array<string, mixed> $config */
    public function make(array $config, string $name = 'default'): Connection
    {
        $driver = self::string($config, 'driver', $name);
        if (!in_array($driver, Connection::DRIVERS, true)) {
            throw new ConfigurationException(sprintf(
                'Connection "%s" uses unsupported driver "%s". Use one of: %s.',
                $name,
                $driver,
                implode(', ', Connection::DRIVERS),
            ));
        }

        $read = $config['read'] ?? null;
        if ($read !== null && !is_array($read)) {
            throw new ConfigurationException(sprintf('Connection "%s": "read" must be an array.', $name));
        }
        $readConfig = null;
        if ($read !== null) {
            $readConfig = array_replace($config, $read);
            unset($readConfig['read']);
        }

        return new Connection(
            fn (): PDO => $this->connect($config, $name),
            $driver,
            $readConfig === null ? null : fn (): PDO => $this->connect($readConfig, $name . ' (read)'),
            $name,
        );
    }

    /** @param array<array-key, mixed> $config */
    public function connect(array $config, string $name = 'default'): PDO
    {
        $driver = self::string($config, 'driver', $name);
        $options = $config['options'] ?? [];
        if (!is_array($options)) {
            throw new ConfigurationException(sprintf('Connection "%s": "options" must be an array.', $name));
        }

        $pdo = new PDO(
            $this->dsn($config, $name),
            self::optionalString($config, 'username', $name),
            self::optionalString($config, 'password', $name),
            array_replace(self::DEFAULT_OPTIONS, $options),
        );

        match ($driver) {
            'sqlite' => ($config['foreign_keys'] ?? true) === false ? null : $pdo->exec('PRAGMA foreign_keys = ON'),
            'mysql' => $this->configureMySql($pdo, $config, $name),
            'pgsql' => $this->configurePostgres($pdo, $config, $name),
            default => null,
        };

        return $pdo;
    }

    /**
     * The PDO DSN for a connection's configuration.
     *
     * @param array<array-key, mixed> $config
     */
    public function dsn(array $config, string $name = 'default'): string
    {
        $driver = self::string($config, 'driver', $name);
        $dsn = self::optionalString($config, 'dsn', $name);
        if ($dsn !== null) {
            return $dsn;
        }

        if ($driver === 'sqlite') {
            return 'sqlite:' . (self::optionalString($config, 'database', $name) ?? ':memory:');
        }

        $socket = self::optionalString($config, 'unix_socket', $name);
        $parts = $socket !== null && $driver === 'mysql'
            ? ['unix_socket' => $socket]
            : [
                'host' => self::optionalString($config, 'host', $name) ?? '127.0.0.1',
                'port' => (string) self::port($config, $driver, $name),
            ];
        $parts['dbname'] = self::string($config, 'database', $name);
        if ($driver === 'pgsql' && ($sslmode = self::optionalString($config, 'sslmode', $name)) !== null) {
            $parts['sslmode'] = $sslmode;
        }

        $pairs = [];
        foreach ($parts as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return $driver . ':' . implode(';', $pairs);
    }

    /** @param array<array-key, mixed> $config */
    private function configureMySql(PDO $pdo, array $config, string $name): void
    {
        $charset = self::optionalString($config, 'charset', $name) ?? 'utf8mb4';
        $collation = self::optionalString($config, 'collation', $name);
        self::assertWord($charset, 'charset', $name);
        $sql = 'SET NAMES ' . $charset;
        if ($collation !== null) {
            self::assertWord($collation, 'collation', $name);
            $sql .= ' COLLATE ' . $collation;
        }
        $pdo->exec($sql);
    }

    /** @param array<array-key, mixed> $config */
    private function configurePostgres(PDO $pdo, array $config, string $name): void
    {
        $charset = self::optionalString($config, 'charset', $name) ?? 'utf8';
        self::assertWord($charset, 'charset', $name);
        $pdo->exec("SET client_encoding TO '" . $charset . "'");

        $schema = self::optionalString($config, 'schema', $name);
        if ($schema !== null) {
            self::assertWord($schema, 'schema', $name);
            $pdo->exec('SET search_path TO "' . $schema . '"');
        }
    }

    /** @param array<array-key, mixed> $config */
    private static function port(array $config, string $driver, string $name): int
    {
        $port = $config['port'] ?? ($driver === 'pgsql' ? 5432 : 3306);
        if (is_string($port) && ctype_digit($port)) {
            $port = (int) $port;
        }
        if (!is_int($port)) {
            throw new ConfigurationException(sprintf('Connection "%s": "port" must be an integer.', $name));
        }

        return $port;
    }

    /** @param array<array-key, mixed> $config */
    private static function string(array $config, string $key, string $name): string
    {
        $value = self::optionalString($config, $key, $name);
        if ($value === null || $value === '') {
            throw new ConfigurationException(sprintf('Connection "%s" needs a "%s".', $name, $key));
        }

        return $value;
    }

    /** @param array<array-key, mixed> $config */
    private static function optionalString(array $config, string $key, string $name): ?string
    {
        $value = $config[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new ConfigurationException(sprintf('Connection "%s": "%s" must be a string.', $name, $key));
        }

        return $value;
    }

    private static function assertWord(string $value, string $key, string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $value) !== 1) {
            throw new ConfigurationException(sprintf('Connection "%s": invalid %s "%s".', $name, $key, $value));
        }
    }
}
