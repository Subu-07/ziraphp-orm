<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Model;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use JsonSerializable;
use ReflectionMethod;
use ReflectionNamedType;
use ZiraPHP\Orm\Connection;
use ZiraPHP\Orm\ConnectionManager;
use ZiraPHP\Orm\Exception\ConfigurationException;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Exception\MassAssignmentException;
use ZiraPHP\Orm\Exception\ModelNotFoundException;
use ZiraPHP\Orm\Expression;
use ZiraPHP\Orm\Model\Relation\BelongsTo;
use ZiraPHP\Orm\Model\Relation\HasMany;
use ZiraPHP\Orm\Model\Relation\HasOne;
use ZiraPHP\Orm\Model\Relation\Relation;
use ZiraPHP\Orm\Support\Inflector;

/**
 * Active Record model: one instance per table row.
 *
 *     final class Post extends Model
 *     {
 *         protected array $fillable = ['title', 'body', 'published'];
 *         protected array $casts = ['published' => 'bool', 'meta' => 'array'];
 *
 *         public function author(): BelongsTo
 *         {
 *             return $this->belongsTo(User::class, 'user_id');
 *         }
 *     }
 *
 *     $post = Post::create(['title' => 'Hello']);
 *     $posts = Post::where('published', true)->with('author')->latest()->get();
 *
 * The table defaults to the plural snake case of the class name ("posts").
 * Relation methods must declare their return type (HasMany, HasOne or
 * BelongsTo); reading $post->author then loads the relation once.
 */
abstract class Model implements JsonSerializable
{
    private const CASTS = [
        'int', 'integer', 'float', 'double', 'bool', 'boolean', 'string', 'array', 'json', 'datetime',
    ];

    protected ?string $table = null;

    protected string $primaryKey = 'id';

    /** Whether the database generates the primary key. */
    protected bool $incrementing = true;

    /** Whether save() maintains the created and updated timestamps. */
    protected bool $timestamps = true;

    protected string $createdAtColumn = 'created_at';

    protected string $updatedAtColumn = 'updated_at';

    /** Connection name; null uses the default connection. */
    protected ?string $connection = null;

    /** @var list<string> Attributes fill() and create() may set. When empty, $guarded applies. */
    protected array $fillable = [];

    /** @var list<string> Attributes fill() may not set; "*" blocks all. */
    protected array $guarded = ['*'];

    /** @var array<string, string> Attribute => int|float|bool|string|array|json|datetime */
    protected array $casts = [];

    /** @var list<string> Attributes left out of toArray() and JSON. */
    protected array $hidden = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /** @var array<string, mixed> */
    private array $original = [];

    private bool $exists = false;

    /** @var array<string, Model|list<Model>|null> */
    private array $relations = [];

    /** @var (Closure(?string): Connection)|null */
    private static ?Closure $resolver = null;

    /** @param array<string, mixed> $attributes Mass-assigned through fill(). */
    final public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    /**
     * Tell models where their connections come from.
     *
     * @param ConnectionManager|(Closure(?string): Connection)|null $resolver
     */
    public static function setConnectionResolver(ConnectionManager|Closure|null $resolver): void
    {
        self::$resolver = $resolver instanceof ConnectionManager
            ? static fn (?string $name): Connection => $resolver->connection($name)
            : $resolver;
    }

    /** @return ModelQuery<static> */
    public static function query(): ModelQuery
    {
        return (new static())->newQuery();
    }

    /** @return static|null */
    public static function find(int|string $id): ?self
    {
        return static::query()->find($id);
    }

    /**
     * @return static
     * @throws ModelNotFoundException
     */
    public static function findOrFail(int|string $id): self
    {
        return static::query()->findOrFail($id);
    }

    /** @return list<static> */
    public static function all(): array
    {
        return static::query()->get();
    }

    /**
     * Fill a new model and save it.
     *
     * @param array<string, mixed> $attributes
     * @return static
     */
    public static function create(array $attributes = []): self
    {
        $model = new static($attributes);
        $model->save();

        return $model;
    }

    /**
     * Start a query with a condition; same arguments as Builder::where().
     *
     * @param string|Expression|array<string, mixed>|Closure $column
     * @return ModelQuery<static>
     */
    public static function where(
        string|Expression|array|Closure $column,
        mixed $operator = null,
        mixed $value = null,
    ): ModelQuery {
        $query = static::query();
        if (func_num_args() === 2) {
            $query->where($column, $operator);
        } else {
            $query->where($column, $operator, $value);
        }

        return $query;
    }

    /**
     * Start a query that eager-loads relations ("posts", "posts.comments").
     *
     * @return ModelQuery<static>
     */
    public static function with(string ...$relations): ModelQuery
    {
        return static::query()->with(...$relations);
    }

    /** @return ModelQuery<$this> */
    public function newQuery(): ModelQuery
    {
        return new ModelQuery($this, $this->getConnection()->table($this->getTable()));
    }

    /**
     * A new, unsaved instance of this model.
     *
     * @param array<string, mixed> $attributes
     * @return static
     */
    public function newInstance(array $attributes = []): self
    {
        return new static($attributes);
    }

    /**
     * A model for a row read from the database.
     *
     * @internal
     * @param array<string, mixed> $row
     * @return static
     */
    public function newFromRow(array $row): self
    {
        $model = new static();
        $model->attributes = $row;
        $model->original = $row;
        $model->exists = true;

        return $model;
    }

    public function getTable(): string
    {
        return $this->table ??= Inflector::plural(Inflector::snake(Inflector::classBasename(static::class)));
    }

    public function getKeyName(): string
    {
        return $this->primaryKey;
    }

    public function getKey(): int|string|null
    {
        $key = $this->attributes[$this->primaryKey] ?? null;

        return is_int($key) || is_string($key) ? $key : null;
    }

    /** The foreign key other tables use for this model, e.g. "blog_post_id". */
    public function getForeignKey(): string
    {
        return Inflector::snake(Inflector::classBasename(static::class)) . '_' . $this->primaryKey;
    }

    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    public function getConnection(): Connection
    {
        if (self::$resolver === null) {
            throw new ConfigurationException(
                'Models have no database connection. Call Model::setConnectionResolver(), '
                . 'or register OrmServiceProvider.',
            );
        }

        return (self::$resolver)($this->connection);
    }

    /** Whether the model was loaded from or saved to the database. */
    public function isPersisted(): bool
    {
        return $this->exists;
    }

    /**
     * Set attributes allowed by $fillable and $guarded.
     *
     * @param array<string, mixed> $attributes
     * @throws MassAssignmentException For any other attribute.
     */
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            if (!$this->isFillable($key)) {
                throw new MassAssignmentException(sprintf(
                    'Cannot mass-assign "%s" on %s. Add it to $fillable, or use forceFill().',
                    $key,
                    static::class,
                ));
            }
            $this->setAttribute($key, $value);
        }

        return $this;
    }

    /**
     * Set attributes without the mass-assignment check.
     *
     * @param array<string, mixed> $attributes
     */
    public function forceFill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }

        return $this;
    }

    public function isFillable(string $key): bool
    {
        if ($this->fillable !== []) {
            return in_array($key, $this->fillable, true);
        }

        return !in_array('*', $this->guarded, true) && !in_array($key, $this->guarded, true);
    }

    /** An attribute with its cast applied, or a relation. */
    public function getAttribute(string $key): mixed
    {
        if (array_key_exists($key, $this->attributes)) {
            return $this->castGet($key, $this->attributes[$key]);
        }
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }
        if ($this->isRelationMethod($key)) {
            $results = $this->relation($key)->getResults();
            $this->relations[$key] = $results;

            return $results;
        }

        return null;
    }

    /** The stored value, without casting. */
    public function getRawAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function setAttribute(string $key, mixed $value): static
    {
        $this->attributes[$key] = $this->castSet($key, $value);

        return $this;
    }

    /** @return array<string, mixed> Stored values, without casting. */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /** @return mixed The value when last loaded or saved, or all of them. */
    public function getOriginal(?string $key = null): mixed
    {
        return $key === null ? $this->original : ($this->original[$key] ?? null);
    }

    /** @return array<string, mixed> Attributes changed since the model was loaded or saved. */
    public function getDirty(): array
    {
        $dirty = [];
        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || $this->original[$key] !== $value) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    public function isDirty(string ...$keys): bool
    {
        $dirty = $this->getDirty();
        if ($keys === []) {
            return $dirty !== [];
        }
        foreach ($keys as $key) {
            if (array_key_exists($key, $dirty)) {
                return true;
            }
        }

        return false;
    }

    /** Insert or update the row. Unchanged models are not written. */
    public function save(): bool
    {
        $query = $this->getConnection()->table($this->getTable());

        if ($this->exists) {
            if (!$this->isDirty()) {
                return true;
            }
            if ($this->timestamps && !$this->isDirty($this->updatedAtColumn)) {
                $this->attributes[$this->updatedAtColumn] = $this->freshTimestamp();
            }
            $query->where($this->primaryKey, '=', $this->requireKey())->update($this->getDirty());
        } else {
            if ($this->timestamps) {
                $now = $this->freshTimestamp();
                $this->attributes[$this->createdAtColumn] ??= $now;
                $this->attributes[$this->updatedAtColumn] ??= $now;
            }
            $attributes = $this->attributes;
            if ($this->incrementing && $this->getKey() === null) {
                unset($attributes[$this->primaryKey]);
                $this->attributes[$this->primaryKey] = $query->insertGetId($attributes, $this->primaryKey);
            } else {
                $query->insert($attributes);
            }
            $this->exists = true;
        }

        $this->original = $this->attributes;

        return true;
    }

    /**
     * Fill and save.
     *
     * @param array<string, mixed> $attributes
     */
    public function update(array $attributes): bool
    {
        return $this->fill($attributes)->save();
    }

    /** Delete the row. Returns false when the model was never saved. */
    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }
        $this->getConnection()->table($this->getTable())->delete($this->requireKey(), $this->primaryKey);
        $this->exists = false;

        return true;
    }

    /**
     * Reload attributes from the database and forget loaded relations.
     *
     * @throws ModelNotFoundException
     */
    public function refresh(): static
    {
        $key = $this->requireKey();
        $row = $this->getConnection()->table($this->getTable())->where($this->primaryKey, '=', $key)->first();
        if ($row === null) {
            throw ModelNotFoundException::for(static::class, $key);
        }
        $this->attributes = $row;
        $this->original = $row;
        $this->relations = [];

        return $this;
    }

    /** Eager-load relations on this model. */
    public function load(string ...$relations): static
    {
        $this->newQuery()->with(...$relations)->eagerLoadOn([$this]);

        return $this;
    }

    /**
     * @internal
     * @return Relation<Model>
     */
    public function relation(string $name): Relation
    {
        if (!$this->isRelationMethod($name)) {
            throw new DatabaseException(sprintf(
                '%s::%s() is not a relation. Relation methods must declare a Relation return type.',
                static::class,
                $name,
            ));
        }
        $relation = $this->{$name}();
        if (!$relation instanceof Relation) {
            throw new DatabaseException(sprintf('%s::%s() did not return a relation.', static::class, $name));
        }

        return $relation;
    }

    /** @param Model|list<Model>|null $value */
    public function setRelation(string $name, Model|array|null $value): static
    {
        $this->relations[$name] = $value;

        return $this;
    }

    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    /** @return array<string, Model|list<Model>|null> */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /** @return array<string, mixed> Cast attributes and loaded relations, without $hidden. */
    public function toArray(): array
    {
        $array = [];
        foreach ($this->attributes as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }
            $value = $this->castGet($key, $value);
            $array[$key] = $value instanceof DateTimeInterface ? $value->format(DateTimeInterface::ATOM) : $value;
        }
        foreach ($this->relations as $name => $related) {
            if (in_array($name, $this->hidden, true)) {
                continue;
            }
            $array[$name] = match (true) {
                $related instanceof Model => $related->toArray(),
                is_array($related) => array_map(static fn (Model $model): array => $model->toArray(), $related),
                default => null,
            };
        }

        return $array;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __get(string $key): mixed
    {
        return $this->getAttribute($key);
    }

    public function __set(string $key, mixed $value): void
    {
        $this->setAttribute($key, $value);
    }

    public function __isset(string $key): bool
    {
        return $this->getAttribute($key) !== null;
    }

    public function __unset(string $key): void
    {
        unset($this->attributes[$key], $this->relations[$key]);
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @param string|null $foreignKey Column on the related table; defaults to this model's foreign key.
     * @param string|null $localKey Column on this table; defaults to the primary key.
     * @return HasMany<TRelated>
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $foreignKey ??= $this->getForeignKey();

        return new HasMany($this, new $related(), $foreignKey, $localKey ?? $this->primaryKey);
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @return HasOne<TRelated>
     */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $foreignKey ??= $this->getForeignKey();

        return new HasOne($this, new $related(), $foreignKey, $localKey ?? $this->primaryKey);
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @param string|null $foreignKey Column on this table; defaults to the related model's foreign key.
     * @param string|null $ownerKey Column on the related table; defaults to its primary key.
     * @return BelongsTo<TRelated>
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): BelongsTo
    {
        $instance = new $related();
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';

        return new BelongsTo(
            $this,
            $instance,
            $foreignKey ?? $instance->getForeignKey(),
            $ownerKey ?? $instance->getKeyName(),
            $caller,
        );
    }

    protected function freshTimestamp(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    private function requireKey(): int|string
    {
        $key = $this->getKey();
        if ($key === null) {
            throw new DatabaseException(sprintf('%s has no primary key value.', static::class));
        }

        return $key;
    }

    private function isRelationMethod(string $name): bool
    {
        if (!method_exists($this, $name)) {
            return false;
        }
        $method = new ReflectionMethod($this, $name);
        $declaredHere = $method->getDeclaringClass()->getName() === self::class;
        if ($declaredHere || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return false;
        }
        $type = $method->getReturnType();

        return $type instanceof ReflectionNamedType && is_a($type->getName(), Relation::class, true);
    }

    private function cast(string $key): ?string
    {
        $cast = $this->casts[$key] ?? null;
        if ($cast !== null && !in_array($cast, self::CASTS, true)) {
            throw new ConfigurationException(sprintf(
                'Unknown cast "%s" for %s::$%s. Use one of: %s.',
                $cast,
                static::class,
                $key,
                implode(', ', self::CASTS),
            ));
        }

        return $cast;
    }

    private function castGet(string $key, mixed $value): mixed
    {
        $cast = $this->cast($key);
        if ($cast === null || $value === null) {
            return $value;
        }

        return match ($cast) {
            'int', 'integer' => is_scalar($value) ? (int) $value : $value,
            'float', 'double' => is_scalar($value) ? (float) $value : $value,
            'bool', 'boolean' => is_string($value)
                ? in_array(strtolower($value), ['1', 't', 'true'], true)
                : (bool) $value,
            'string' => is_scalar($value) ? (string) $value : $value,
            'array', 'json' => is_string($value) ? self::decode($value, static::class, $key) : $value,
            'datetime' => is_string($value) ? new DateTimeImmutable($value) : $value,
            default => $value,
        };
    }

    private function castSet(string $key, mixed $value): mixed
    {
        $cast = $this->cast($key);
        if ($cast === null || $value === null) {
            return $value;
        }

        return match ($cast) {
            'array', 'json' => is_string($value) ? $value : self::encode($value),
            'datetime' => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value,
            'bool', 'boolean' => is_bool($value) ? $value : (bool) $value,
            'int', 'integer' => is_numeric($value) ? (int) $value : $value,
            'float', 'double' => is_numeric($value) ? (float) $value : $value,
            default => $value,
        };
    }

    private static function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new DatabaseException('Cannot encode attribute as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function decode(string $value, string $class, string $key): mixed
    {
        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $message = sprintf('%s::$%s holds invalid JSON: %s', $class, $key, $e->getMessage());

            throw new DatabaseException($message, 0, $e);
        }
    }
}
