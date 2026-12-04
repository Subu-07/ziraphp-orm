<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Integration;

final class MySqlTest extends DriverTestCase
{
    protected static function dsn(): ?string
    {
        $dsn = getenv('ZIRA_TEST_MYSQL');

        return is_string($dsn) && $dsn !== '' ? $dsn : null;
    }
}
