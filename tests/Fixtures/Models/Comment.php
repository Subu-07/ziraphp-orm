<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures\Models;

use ZiraPHP\Orm\Model\Model;

/**
 * @property string $body
 * @property int $post_id
 */
final class Comment extends Model
{
    protected array $fillable = ['body', 'post_id'];

    protected bool $timestamps = false;
}
