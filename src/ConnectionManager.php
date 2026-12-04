<?php

declare(strict_types=1);

namespace ZiraPHP\Orm;

use ZiraPHP\Orm\Exception\ConfigurationException;

/**
 * Named connections, opened on first use.
 *
 *     $db = new ConnectionManager([
 *         'default' => 'mysql',
 *         'connections' => ['mysql' => [...], 'sqlite' => [...]],
 *     ]);
 *     $db->connection()->table('users')->get();
 */
final class ConnectionManager
{
    private string $default;

    /** @var array<string, array<string, mixed>> */
    private array $configs = [];

    /** @var array<string, Connection> */
    private array $connections = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        array $config = [],
        private readonly ConnectionFactory $factory = new ConnectionFactory(),
    ) {
        $connections = $config['connections'] ?? [];
        if (!is_array($connections)) {
            throw new ConfigurationException('Database "connections" must be an array.');
        }
        foreach ($connections as $name => $connection) {
            if (!is_array($connection)) {
                throw new ConfigurationException(sprintf('Database connection "%s" must be an array.', $name));
            }
            /** @var array<string, mixed> $connection */
            $this->configs[(string) $name] = $connection;
        }

        $default = $config['default'] ?? array_key_first($this->configs) ?? 'default';
        if (!is_string($default)) {
            throw new ConfigurationException('Database "default" must be a connection name.');
        }
        $this->default = $default;
    }

    public function connection(?string $name = null): Connection
    {
        $name ??= $this->default;
        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        }
        if (!isset($this->configs[$name])) {
            throw new ConfigurationException(sprintf('Database connection "%s" is not configured.', $name));
        }

        return $this->connections[$name] = $this->factory->make($this->configs[$name], $name);
    }

    /** Register a ready connection, replacing any configured one of that name. */
    public function addConnection(string $name, Connection $connection): void
    {
        $this->connections[$name] = $connection;
    }

    /** @param array<string, mixed> $config */
    public function addConfig(string $name, array $config): void
    {
        $this->configs[$name] = $config;
        unset($this->connections[$name]);
    }

    public function getDefaultConnection(): string
    {
        return $this->default;
    }

    public function setDefaultConnection(string $name): void
    {
        $this->default = $name;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_values(array_unique([...array_keys($this->configs), ...array_keys($this->connections)]));
    }

    /** Let every open connection read from its replica again (call between requests). */
    public function resetStickiness(): void
    {
        foreach ($this->connections as $connection) {
            $connection->resetStickiness();
        }
    }

    public function disconnect(?string $name = null): void
    {
        if ($name === null) {
            foreach ($this->connections as $connection) {
                $connection->disconnect();
            }

            return;
        }
        ($this->connections[$name] ?? null)?->disconnect();
    }
}
