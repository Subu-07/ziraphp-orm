<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures\Models;

use ZiraPHP\Orm\Model\Model;
use ZiraPHP\Orm\Model\Relation\HasMany;
use ZiraPHP\Orm\Model\Relation\HasOne;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $password
 * @property array<string, mixed>|null $settings
 * @property bool $active
 * @property int $votes
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property list<Post> $posts
 * @property Profile|null $profile
 */
final class User extends Model
{
    protected array $fillable = ['name', 'email', 'settings', 'active'];

    protected array $casts = ['settings' => 'array', 'active' => 'bool', 'id' => 'int'];

    protected array $hidden = ['password'];

    /** @return HasMany<Post> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /** @return HasOne<Profile> */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    /** Not a relation: no Relation return type. */
    public function greeting(): string
    {
        return 'Hello ' . $this->name;
    }
}
