<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures\Models;

use ZiraPHP\Orm\Model\Model;

/**
 * String primary key, custom table, no timestamps.
 *
 * @property string $key
 * @property string|null $value
 */
final class Setting extends Model
{
    protected ?string $table = 'app_settings';

    protected string $primaryKey = 'key';

    protected bool $incrementing = false;

    protected bool $timestamps = false;

    protected array $guarded = [];
}
