<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Integration;

/** The driver scenarios on in-memory SQLite, so they run everywhere. */
final class SqliteTest extends DriverTestCase
{
    protected static function dsn(): string
    {
        return 'sqlite::memory:';
    }
}
