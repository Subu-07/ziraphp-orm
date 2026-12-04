<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Schema;

/**
 * An index or column change recorded by a Blueprint.
 *
 * @internal Read by the schema grammars.
 */
final class TableCommand
{
    public const INDEX = 'index';
    public const UNIQUE = 'unique';
    public const PRIMARY = 'primary';
    public const DROP_COLUMN = 'dropColumn';
    public const RENAME_COLUMN = 'renameColumn';
    public const DROP_INDEX = 'dropIndex';
    public const DROP_FOREIGN = 'dropForeign';

    /**
     * @param self::* $type
     * @param list<string> $columns
     */
    public function __construct(
        public readonly string $type,
        public readonly array $columns = [],
        public readonly string $name = '',
        public readonly string $to = '',
    ) {
    }
}
