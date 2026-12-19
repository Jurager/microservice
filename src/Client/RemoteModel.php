<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;

/**
 * Represent a remote resource as an Eloquent model.
 * The connection identifies the service and the table identifies the resource type.
 */
class RemoteModel extends Model
{
    /** @var array<string, class-string<self>> */
    private static array $modelClasses = [];

    /** @var array<string, self> Reusable blank models keyed by resource type. */
    private static array $prototypes = [];

    public $incrementing = false;

    public $timestamps = false;

    public $exists = true;

    protected $guarded = [];

    private int|string|null $recordKey = null;

    /**
     * Register model classes by resource type and discard outdated prototypes.
     *
     * @param  array<string, class-string<self>>  $classes
     */
    public static function map(array $classes): void
    {
        self::$modelClasses = [...self::$modelClasses, ...$classes];
        self::$prototypes = [];
    }

    /**
     * Return the primary resources with their included relationships loaded.
     *
     * @param  array<string, mixed>  $document
     * @return Collection<int, self>
     */
    public static function fromDocument(array $document, string $service = ''): Collection
    {
        $data = $document['data'] ?? [];
        $roots = array_is_list($data) ? $data : [$data];
        $records = [...$roots, ...($document['included'] ?? [])];

        // Every reference to the same resource shares one model within this document.
        $models = [];

        $resolve = static function (array $record) use (&$models, $service): self {
            $key = ($record['type'] ?? '').':'.($record['id'] ?? '');

            return $models[$key] ??= self::fromRecord($record, $service);
        };

        // Repeated resources can provide additional fields. Keep the first value for each field.
        foreach ($records as $record) {
            $model = $resolve($record);
            $model->attributes += $record['attributes'] ?? [];
        }

        // Link resources only after collecting their attributes, including cyclic references.
        foreach ($records as $record) {
            $model = $resolve($record);
            $model->mergeRelationships($record['relationships'] ?? [], $resolve);
        }

        return new Collection(array_map($resolve, $roots));
    }

    /**
     * @param  array{type?: string, id?: int|string, attributes?: array<string, mixed>}  $record
     */
    public static function fromRecord(array $record, string $service = ''): self
    {
        $type = $record['type'] ?? '';
        $class = self::$modelClasses[$type] ?? self::class;
        self::$prototypes[$type] ??= new $class();

        $model = clone self::$prototypes[$type];
        $model->connection = $service;
        $model->table = $type;
        $model->recordKey = self::normalizeKey($record['id'] ?? null);
        $model->attributes = $record['attributes'] ?? [];

        return $model;
    }

    /**
     * @param  array<string, mixed>  $relationships
     * @param  Closure(array): self  $resolve
     */
    private function mergeRelationships(array $relationships, Closure $resolve): void
    {
        foreach ($relationships as $name => $relationship) {
            $data = $relationship['data'] ?? null;

            if ($data === null) {
                $this->relations[$name] ??= null;

                continue;
            }

            if (! array_is_list($data)) {
                $this->relations[$name] ??= $resolve($data);

                continue;
            }

            $existing = $this->relations[$name] ?? null;
            $incoming = array_map($resolve, $data);

            $this->relations[$name] = self::mergeRelatedModels($existing, $incoming);
        }
    }

    /**
     * Keep the original order and skip models already linked through another path.
     *
     * @param  Collection<int, self>|null  $existing
     * @param  list<self>  $incoming
     * @return Collection<int, self>
     */
    private static function mergeRelatedModels(?Collection $existing, array $incoming): Collection
    {
        $known = $existing?->all() ?? [];

        if ($known === []) {
            return new Collection($incoming);
        }

        $additional = array_filter(
            $incoming,
            static fn (self $model): bool => ! in_array($model, $known, true),
        );

        return new Collection([...$known, ...$additional]);
    }

    /**
     * Convert integer strings only when the conversion preserves their exact spelling.
     */
    private static function normalizeKey(int|string|null $id): int|string|null
    {
        if (is_string($id) && (string) (int) $id === $id) {
            return (int) $id;
        }

        return $id;
    }

    #[Override]
    public function getKey(): int|string|null
    {
        return $this->recordKey;
    }

    #[Override]
    public function getAttribute($key): mixed
    {
        // JSON:API can provide the ID outside the attributes object.
        if ($key === 'id') {
            return $this->attributes['id'] ?? $this->recordKey;
        }

        return parent::getAttribute($key);
    }

    #[Override]
    public function getMorphClass(): string
    {
        return $this->getTable();
    }

    /**
     * Only explicitly loaded relationships are available on remote models.
     */
    #[Override]
    public function isRelation($key): bool
    {
        return $this->relationLoaded($key);
    }

    /**
     * Allow Laravel resources to build queries, but reject database access on execution.
     */
    #[Override]
    public function getConnection(): Connection
    {
        return new Connection(static function (): never {
            throw new LogicException(
                'A record of another service is read and changed with a request to that service.'
            );
        });
    }

    #[Override]
    public function __call($method, $parameters): mixed
    {
        if ($this->relationLoaded($method)) {
            return $this->relations[$method];
        }

        return parent::__call($method, $parameters);
    }

    /**
     * Keep the positional cache format in sync with __unserialize().
     */
    public function __serialize(): array
    {
        return [
            $this->connection,
            $this->table,
            $this->recordKey,
            $this->attributes,
            $this->relations,
        ];
    }

    public function __unserialize(array $data): void
    {
        [
            $this->connection,
            $this->table,
            $this->recordKey,
            $this->attributes,
            $this->relations,
        ] = $data;

        $this->bootIfNotBooted();

        if (static::class !== self::class) {
            $this->initializeTraits();
        }
    }
}
