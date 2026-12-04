<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures\Models;

use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Model\Relation\BelongsTo;
use ZiraPHP\Orm\Model\Relation\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property bool $published
 * @property \DateTimeImmutable|null $published_at
 * @property float|null $rating
 * @property User|null $author
 * @property list<Comment> $comments
 */
final class Post extends Model
{
    protected array $guarded = ['id'];

    protected array $casts = ['published' => 'bool', 'published_at' => 'datetime', 'rating' => 'float'];

    /** @return BelongsTo<User> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<Comment> */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
