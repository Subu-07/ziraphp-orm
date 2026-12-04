<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Integration;

final class PostgresTest extends DriverTestCase
{
    protected static function dsn(): ?string
    {
        $dsn = getenv('ZIRA_TEST_PGSQL');

        return is_string($dsn) && $dsn !== '' ? $dsn : null;
    }
}
