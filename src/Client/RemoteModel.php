<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;

/**
 * A record of another service as an Eloquent model: its connection is the service, its table is the type of the record.
 */
class RemoteModel extends Model
{
    /** @var array<string, class-string<self>> */
    private static array $classes = [];

    /** @var array<string, self> Models without a record by type: copying one is faster than creating it. */
    private static array $blank = [];

    public $incrementing = false;

    public $timestamps = false;

    public $exists = true;

    protected $guarded = [];

    private int|string|null $recordKey = null;

    /**
     * Set the application's classes for records by type.
     *
     * @param  array<string, class-string<self>>  $classes
     */
    public static function map(array $classes): void
    {
        self::$classes = [...self::$classes, ...$classes];
        self::$blank = [];
    }

    /**
     * Read the records of an answer rendered by Laravel's JSON:API resources, each as one model with its relations.
     *
     * @param  array<string, mixed>  $document
     * @return Collection<int, self>
     */
    public static function fromDocument(array $document, string $service = ''): Collection
    {
        $data = $document['data'] ?? [];
        $roots = array_is_list($data) ? $data : [$data];
        $records = [...$roots, ...$document['included'] ?? []];
        $models = [];

        $find = static function (array $record) use (&$models, $service): self {
            return $models[($record['type'] ?? '').':'.($record['id'] ?? '')] ??= self::fromRecord($record, $service);
        };

        // Laravel repeats a record on every path to it, each copy with the relations of that path.
        foreach ($records as $record) {
            $find($record)->attributes += $record['attributes'] ?? [];
        }

        foreach ($records as $record) {
            $model = $find($record);

            foreach ($record['relationships'] ?? [] as $name => $relationship) {
                $related = $relationship['data'] ?? null;

                if ($related === null || ! array_is_list($related)) {
                    $model->relations[$name] ??= $related === null ? null : $find($related);

                    continue;
                }

                $known = isset($model->relations[$name]) ? $model->relations[$name]->all() : [];
                $added = array_map($find, $related);

                $model->relations[$name] = new Collection($known === [] ? $added : [
                    ...$known,
                    ...array_filter($added, static fn (self $record): bool => ! in_array($record, $known, true)),
                ]);
            }
        }

        return new Collection(array_map($find, $roots));
    }

    /**
     * @param  array{type?: string, id?: int|string, attributes?: array<string, mixed>}  $record
     */
    public static function fromRecord(array $record, string $service = ''): self
    {
        $type = $record['type'] ?? '';
        $id = $record['id'] ?? null;

        $model = clone self::$blank[$type] ??= new (self::$classes[$type] ?? self::class)();
        $model->connection = $service;
        $model->table = $type;
        $model->recordKey = is_string($id) && (string) (int) $id === $id ? (int) $id : $id;
        $model->attributes = $record['attributes'] ?? [];

        return $model;
    }

    #[Override]
    public function getKey(): int|string|null
    {
        return $this->recordKey;
    }

    /** The identifier of a record is not always one of its fields. */
    #[Override]
    public function getAttribute($key): mixed
    {
        return $key === 'id' ? $this->attributes['id'] ?? $this->recordKey : parent::getAttribute($key);
    }

    #[Override]
    public function getMorphClass(): string
    {
        return $this->getTable();
    }

    /** A method of the application's class is not a relation, even when a field the service has not sent has its name. */
    #[Override]
    public function isRelation($key): bool
    {
        return $this->relationLoaded($key);
    }

    /** Laravel's resources build queries for relations even when all of them are loaded, so only running a query fails. */
    #[Override]
    public function getConnection(): Connection
    {
        return new Connection(static fn (): never => throw new LogicException('A record of another service is read and changed with a request to that service.'));
    }

    /** Laravel's resources ask a model for a relation by its method. */
    #[Override]
    public function __call($method, $parameters): mixed
    {
        return $this->relationLoaded($method) ? $this->relations[$method] : parent::__call($method, $parameters);
    }

    /** Only what the service has sent: the whole model takes ten times longer to read from a cache. */
    public function __serialize(): array
    {
        return [$this->connection, $this->table, $this->recordKey, $this->attributes, $this->relations];
    }

    public function __unserialize(array $data): void
    {
        [$this->connection, $this->table, $this->recordKey, $this->attributes, $this->relations] = $data;

        $this->bootIfNotBooted();

        if (static::class !== self::class) {
            $this->initializeTraits();
        }
    }
}
