<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures\Models;

use ZiraPHP\Orm\Model\Model;

/** @property string $bio */
final class Profile extends Model
{
    protected array $fillable = ['bio'];

    protected bool $timestamps = false;
}
