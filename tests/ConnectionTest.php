<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests;

use DateTimeImmutable;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Stringable;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Exception\ConnectionException;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Exception\QueryException;
use ZiraPHP\Orm\QueryExecuted;
use ZiraPHP\Orm\Tests\Fixtures\Database;

final class ConnectionTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Database::sqlite();
        $this->db->statement(
            'create table items (id integer primary key autoincrement, name text, flag integer, at text)',
        );
    }

    public function testSelectReturnsAssociativeRows(): void
    {
        $this->db->insert('insert into items (name) values (?), (?)', ['a', 'b']);

        self::assertSame(
            [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']],
            $this->db->select('select id, name from items order by id'),
        );
        $row = $this->db->selectOne('select id, name from items where id = ?', [2]);
        self::assertSame(['id' => 2, 'name' => 'b'], $row);
        self::assertNull($this->db->selectOne('select * from items where id = ?', [99]));
        self::assertSame(2, $this->db->scalar('select count(*) from items'));
    }

    public function testBindsCommonTypes(): void
    {
        $stringable = new class () implements Stringable {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        };

        $this->db->insert('insert into items (name, flag, at) values (?, ?, ?)', [
            $stringable,
            true,
            new DateTimeImmutable('2026-01-02 03:04:05'),
        ]);
        $this->db->insert('insert into items (name, flag, at) values (?, ?, ?)', [null, false, 1.5]);

        self::assertSame(
            [
                ['name' => 'from-stringable', 'flag' => 1, 'at' => '2026-01-02 03:04:05'],
                ['name' => null, 'flag' => 0, 'at' => '1.5'],
            ],
            $this->db->select('select name, flag, at from items order by id'),
        );
    }

    public function testRejectsUnbindableValues(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Cannot bind a value of type stdClass');

        $this->db->select('select ?', [new stdClass()]);
    }

    public function testAffectingStatementReturnsRowCount(): void
    {
        $this->db->insert('insert into items (name) values (?), (?), (?)', ['a', 'b', 'c']);

        self::assertSame(2, $this->db->update('update items set name = ? where id > ?', ['x', 1]));
        self::assertSame(1, $this->db->delete('delete from items where id = ?', [1]));
    }

    public function testLastInsertIdIsAnInteger(): void
    {
        $this->db->insert('insert into items (name) values (?)', ['a']);

        self::assertSame(1, $this->db->lastInsertId());
    }

    public function testFailedStatementsThrowQueryException(): void
    {
        try {
            $this->db->select('select * from missing where id = ?', [5]);
            self::fail('Expected a QueryException.');
        } catch (QueryException $e) {
            self::assertSame('select * from missing where id = ?', $e->getSql());
            self::assertSame([5], $e->getBindings());
            self::assertStringContainsString('no such table', $e->getMessage());
            self::assertInstanceOf(PDOException::class, $e->getPrevious());
        }
    }

    public function testTransactionCommitsAndReturnsTheResult(): void
    {
        $result = $this->db->transaction(static function (Connection $db): mixed {
            $db->insert('insert into items (name) values (?)', ['a']);

            return $db->scalar('select count(*) from items');
        });

        self::assertSame(1, $result);
        self::assertSame(1, $this->db->scalar('select count(*) from items'));
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testTransactionRollsBackOnException(): void
    {
        try {
            $this->db->transaction(static function (Connection $db): void {
                $db->insert('insert into items (name) values (?)', ['a']);

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(0, $this->db->scalar('select count(*) from items'));
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testNestedTransactionsUseSavepoints(): void
    {
        $this->db->transaction(function (Connection $db): void {
            $db->insert('insert into items (name) values (?)', ['outer']);
            try {
                $db->transaction(static function (Connection $db): void {
                    $db->insert('insert into items (name) values (?)', ['inner']);
                    self::assertSame(2, $db->transactionLevel());

                    throw new RuntimeException('inner failed');
                });
            } catch (RuntimeException) {
            }
            $db->transaction(static function (Connection $db): void {
                $db->insert('insert into items (name) values (?)', ['kept']);
            });
        });

        self::assertSame(
            [['name' => 'outer'], ['name' => 'kept']],
            $this->db->select('select name from items order by id'),
        );
    }

    public function testCommitWithoutTransactionFails(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('no transaction is open');

        $this->db->commit();
    }

    public function testListenersReceiveEachStatement(): void
    {
        /** @var list<QueryExecuted> $events */
        $events = [];
        $this->db->listen(static function (QueryExecuted $event) use (&$events): void {
            $events[] = $event;
        });

        $this->db->select('select ? as value', [1]);

        self::assertCount(1, $events);
        self::assertSame('select ? as value', $events[0]->sql);
        self::assertSame([1], $events[0]->bindings);
        self::assertSame('sqlite', $events[0]->connectionName);
        self::assertFalse($events[0]->onReplica);
        self::assertGreaterThanOrEqual(0.0, $events[0]->milliseconds);
    }

    public function testUnsupportedDriver(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Unsupported database driver "oci"');

        new Connection(static fn (): PDO => new PDO('sqlite::memory:'), 'oci');
    }

    public function testFromPdoReadsTheDriver(): void
    {
        $connection = Connection::fromPdo(new PDO('sqlite::memory:'), 'wrapped');

        self::assertSame('sqlite', $connection->getDriverName());
        self::assertSame('wrapped', $connection->getName());
        self::assertSame(1, $connection->scalar('select 1'));
    }

    public function testReadsUseTheReplicaUntilAWrite(): void
    {
        [$primary, $replica] = [self::pdo('primary'), self::pdo('replica')];
        $connection = Connection::fromPdo($primary, 'main', $replica);

        self::assertTrue($connection->usesReplica());
        self::assertSame('replica', $connection->scalar('select source from origin'));

        $connection->statement('update origin set source = source');

        self::assertFalse($connection->usesReplica());
        self::assertSame('primary', $connection->scalar('select source from origin'));
        self::assertTrue($connection->status()['sticky']);

        $connection->resetStickiness();
        self::assertSame('replica', $connection->scalar('select source from origin'));
    }

    public function testReadsCanBeForcedToThePrimary(): void
    {
        $connection = Connection::fromPdo(self::pdo('primary'), 'main', self::pdo('replica'));

        self::assertSame('primary', $connection->scalar('select source from origin', [], false));

        $connection->stickToPrimary();
        self::assertSame('primary', $connection->scalar('select source from origin'));
    }

    public function testTransactionsReadFromThePrimary(): void
    {
        $connection = Connection::fromPdo(self::pdo('primary'), 'main', self::pdo('replica'));

        $source = $connection->transaction(
            static fn (Connection $db): mixed => $db->scalar('select source from origin'),
        );

        self::assertSame('primary', $source);
    }

    public function testFallsBackToThePrimaryWhenTheReplicaIsDown(): void
    {
        $primary = self::pdo('primary');
        $connection = new Connection(
            static fn (): PDO => $primary,
            'sqlite',
            static fn (): PDO => throw new PDOException('replica down'),
        );

        self::assertSame('primary', $connection->scalar('select source from origin'));
        self::assertTrue($connection->status()['replica_failed']);
        self::assertFalse($connection->usesReplica());
    }

    public function testConnectionFailuresAreWrapped(): void
    {
        $connection = new Connection(
            static fn (): PDO => throw new PDOException('primary down'),
            'sqlite',
            static fn (): PDO => throw new PDOException('replica down'),
            'main',
        );

        try {
            $connection->select('select 1');
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertSame('Cannot connect to database "main": primary down', $e->getMessage());
        }

        $this->expectException(ConnectionException::class);
        $connection->statement('select 1');
    }

    public function testRecordsWhetherAQueryRanOnTheReplica(): void
    {
        $connection = Connection::fromPdo(self::pdo('primary'), 'main', self::pdo('replica'));
        /** @var list<bool> $onReplica */
        $onReplica = [];
        $connection->listen(static function (QueryExecuted $event) use (&$onReplica): void {
            $onReplica[] = $event->onReplica;
        });

        $connection->select('select 1');
        $connection->statement('select 1');
        $connection->select('select 1');

        self::assertSame([true, false, false], $onReplica);
    }

    public function testDisconnectReopensLazily(): void
    {
        $opened = new \ArrayObject();
        $connection = new Connection(static function () use ($opened): PDO {
            $opened->append(true);

            return new PDO('sqlite::memory:');
        }, 'sqlite');

        self::assertCount(0, $opened);
        $connection->scalar('select 1');
        $connection->scalar('select 1');
        $connection->disconnect();
        $connection->scalar('select 1');

        self::assertCount(2, $opened);
    }

    public function testRawCreatesExpressions(): void
    {
        $expression = $this->db->raw('count(*) > ?', [1]);

        self::assertSame('count(*) > ?', $expression->sql);
        self::assertSame([1], $expression->bindings);
    }

    private static function pdo(string $source): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('create table origin (source text)');
        $pdo->exec("insert into origin values ('" . $source . "')");

        return $pdo;
    }
}
