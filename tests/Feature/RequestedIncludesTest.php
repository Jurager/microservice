<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jurager\Microservice\Exceptions\UnknownIncludeException;
use Jurager\Microservice\JsonApi\Concerns\WithEagerIncludes;
use Jurager\Microservice\JsonApi\Contracts\DefinesEagerRelations;
use Jurager\Microservice\JsonApi\Contracts\ProvidesEagerLoads;
use Jurager\Microservice\Tests\TestCase;

class RequestedIncludesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('include_entities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
        });
        Schema::create('include_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('code');
        });
        Schema::create('include_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entity_id');
            $table->unsignedBigInteger('definition_id')->nullable();
            $table->string('code');
        });

        $parent = IncludeEntity::query()->create(['name' => 'Parent']);
        IncludeValue::query()->create(['entity_id' => $parent->id, 'code' => 'name']);
        IncludeValue::query()->create(['entity_id' => $parent->id, 'code' => 'unused']);
        IncludeEntity::query()->create(['name' => 'Child', 'parent_id' => $parent->id]);
    }

    protected function tearDown(): void
    {
        IncludeEntity::$expanded = false;
        IncludeEntity::$expandDefinitions = false;
        IncludeEntity::$recursive = false;
        parent::tearDown();
    }

    private function response(string $query): array
    {
        $request = Request::create('/entities?'.$query);
        app()->instance('request', $request);

        return IncludeEntityResource::collection(IncludeEntity::query()->whereNotNull('parent_id')->get())
            ->toResponse($request)->getData(true);
    }

    public function test_internal_eager_loads_do_not_expand_the_included_document(): void
    {
        $body = $this->response('include=parent');

        $this->assertSame(['includeEntity'], array_column($body['included'], 'type'));
        $this->assertArrayNotHasKey('relationships', $body['included'][0]);
    }

    public function test_explicit_nested_include_is_still_returned(): void
    {
        $body = $this->response('include=parent.values');

        $this->assertCount(3, $body['included']);
        $this->assertCount(2, $body['included'][0]['relationships']['values']['data']);
    }

    public function test_declared_eager_relation_expansions_are_still_public(): void
    {
        IncludeEntity::$expanded = true;
        $body = $this->response('include=parent');

        $this->assertCount(3, $body['included']);
        $this->assertCount(2, $body['included'][0]['relationships']['values']['data']);
    }

    public function test_undeclared_eager_relation_expansions_are_loaded_but_not_included(): void
    {
        IncludeEntity::$expanded = true;
        $request = Request::create('/entities?include=parent');
        app()->instance('request', $request);
        $models = IncludeEntity::query()->whereNotNull('parent_id')->get();

        $body = ParentOnlyEntityResource::collection($models)->toResponse($request)->getData(true);

        $this->assertSame(['includeEntity'], array_column($body['included'], 'type'));
        $this->assertArrayNotHasKey('relationships', $body['included'][0]);
        $this->assertTrue($models->first()->parent->relationLoaded('values'));
    }

    public function test_nested_models_keep_declared_include_expansions_without_serialization_queries(): void
    {
        IncludeEntity::$expandDefinitions = true;
        foreach (IncludeValue::query()->get() as $value) {
            $definition = IncludeDefinition::query()->create(['code' => $value->code]);
            $value->update(['definition_id' => $definition->id]);
        }
        $request = Request::create('/entities?include=parent.values');
        app()->instance('request', $request);
        $resource = IncludeEntityResource::collection(IncludeEntity::query()->whereNotNull('parent_id')->get());

        DB::enableQueryLog();
        $body = $resource->toResponse($request)->getData(true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $values = array_values(array_filter($body['included'], fn ($item) => $item['type'] === 'includeValue'));
        $definitions = array_values(array_filter($body['included'], fn ($item) => $item['type'] === 'includeDefinition'));
        $this->assertCount(2, $definitions);
        $this->assertSame(['name', 'unused'], array_column(array_column($definitions, 'attributes'), 'code'));
        foreach ($values as $value) {
            $this->assertSame('includeDefinition', $value['relationships']['definition']['data']['type']);
        }
        $this->assertSame([], $queries, 'Declared nested includes must be prepared before serialization.');
    }

    public function test_nested_declarations_apply_even_when_the_root_model_has_none(): void
    {
        IncludeEntity::$expandDefinitions = true;
        foreach (IncludeValue::query()->get() as $value) {
            $definition = IncludeDefinition::query()->create(['code' => $value->code]);
            $value->update(['definition_id' => $definition->id]);
        }
        $request = Request::create('/values?include=owner.values');
        app()->instance('request', $request);

        $body = IncludeValueResource::collection(IncludeValue::query()->get())->toResponse($request)->getData(true);
        $definitions = array_filter($body['included'], fn ($item) => $item['type'] === 'includeDefinition');

        $this->assertCount(2, $definitions);
    }

    public function test_declarations_do_not_recursively_expand_their_own_defaults(): void
    {
        IncludeEntity::$recursive = true;
        $grandparent = IncludeEntity::query()->create(['name' => 'Grandparent']);
        IncludeEntity::query()->findOrFail(1)->update(['parent_id' => $grandparent->id]);
        $request = Request::create('/entities?include=parent');
        app()->instance('request', $request);
        $child = IncludeEntity::query()->where('name', 'Child')->get();

        $body = IncludeEntityResource::collection($child)->toResponse($request)->getData(true);

        $this->assertCount(2, $body['included']);
        $this->assertSame(['includeEntity', 'includeEntity'], array_column($body['included'], 'type'));
        $this->assertArrayNotHasKey('relationships', $body['included'][1]);
    }

    public function test_resolved_relationships_prepare_inherited_rows_before_serialization(): void
    {
        foreach (IncludeValue::query()->get() as $value) {
            $definition = IncludeDefinition::query()->create(['code' => $value->code]);
            $value->update(['definition_id' => $definition->id]);
        }
        // Distinct parents make per-row lazy loads visible instead of sharing one object.
        foreach (range(1, 3) as $i) {
            $parent = IncludeEntity::query()->create(['name' => 'Parent '.$i]);
            $definition = IncludeDefinition::query()->create(['code' => 'name']);
            IncludeValue::query()->create(['entity_id' => $parent->id, 'code' => 'name', 'definition_id' => $definition->id]);
            IncludeEntity::query()->create(['name' => 'Child '.$i, 'parent_id' => $parent->id]);
        }
        // Preparing the sibling parent applies a field constraint and replaces parent.values.
        foreach (['values.definition', 'values.definition,parent', 'parent,values.definition'] as $include) {
            $request = Request::create('/entities', 'GET', [
                'include' => $include, 'fields' => ['includeEntity' => 'name'],
            ]);
            app()->instance('request', $request);
            $models = IncludeEntity::query()->whereNotNull('parent_id')->with('parent.values')->get();
            $resource = InheritedEntityResource::collection($models);

            DB::enableQueryLog();
            DB::flushQueryLog();
            $body = $resource->toResponse($request)->getData(true);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $definitions = array_filter($body['included'], fn ($item) => $item['type'] === 'includeDefinition');
            $this->assertCount(str_contains($include, 'parent') ? 4 : 5, $definitions, $include);
            $this->assertSame([], $queries, $include.' must batch-load the rows returned by the resource resolver.');
        }
    }

    public function test_partially_preloaded_relationships_are_completed_for_the_whole_batch(): void
    {
        IncludeEntity::query()->create(['name' => 'Second child', 'parent_id' => 1]);
        $models = IncludeEntity::query()->whereNotNull('parent_id')->get();
        $models->first()->load('parent');
        $this->assertFalse($models->last()->relationLoaded('parent'));
        app()->instance('request', Request::create('/entities?include=parent'));

        IncludeEntityResource::collection($models);

        $this->assertTrue($models->last()->relationLoaded('parent'));
        $this->assertSame(1, (int) $models->last()->parent->id);
    }

    public function test_a_method_the_resource_does_not_declare_is_never_called(): void
    {
        foreach (['purge', 'parent.purge', 'save'] as $include) {
            try {
                $this->response('include='.$include);
                $this->fail('The include was accepted: '.$include);
            } catch (UnknownIncludeException) {
            }
        }

        $this->assertSame(2, IncludeEntity::query()->count());
    }

    public function test_a_relation_the_resource_does_not_declare_is_rejected(): void
    {
        app()->instance('request', Request::create('/entities?include=values'));

        $this->expectException(UnknownIncludeException::class);

        ParentOnlyEntityResource::collection(IncludeEntity::query()->get());
    }

    public function test_different_related_resource_types_receive_different_fieldsets(): void
    {
        $this->response('include=parent.values&fields[includeEntity]=name&fields[includeValue]=code');

        $this->assertSame(['name'], IncludeEntity::$lastFields);
        $this->assertSame(['code'], IncludeValue::$lastFields);
    }

    public function test_nested_model_receives_its_own_sparse_fieldset(): void
    {
        $body = $this->response('include=parent.values&fields[includeEntity]=name');

        $this->assertSame(['name'], IncludeEntity::$lastFields);
        $values = array_values(array_filter($body['included'], fn ($item) => $item['type'] === 'includeValue'));
        $this->assertSame(['name'], array_column(array_column($values, 'attributes'), 'code'));
    }
}

class IncludeEntity extends Model implements DefinesEagerRelations, ProvidesEagerLoads
{
    public $timestamps = false;

    protected $table = 'include_entities';

    protected $guarded = [];

    public static ?array $lastFields = null;

    public static bool $expanded = false;

    public static bool $expandDefinitions = false;

    public static bool $recursive = false;

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(IncludeValue::class, 'entity_id');
    }

    public function purge(): void
    {
        self::query()->delete();
    }

    public static function eagerRelations(): array
    {
        return [
            ...(self::$recursive ? ['parent' => ['parent.parent']] : (self::$expanded ? ['parent' => ['parent.values']] : [])),
            ...(self::$expandDefinitions ? ['values' => ['values.definition']] : []),
        ];
    }

    public function eagerLoads(array $included, ?array $fields = null): array
    {
        self::$lastFields = $fields;

        return $fields === null ? ['values'] : ['values' => fn ($query) => $query->whereIn('code', $fields)];
    }
}

class IncludeValue extends Model implements ProvidesEagerLoads
{
    public static ?array $lastFields = null;

    public function eagerLoads(array $included, ?array $fields = null): array
    {
        self::$lastFields = $fields;

        return [];
    }

    public $timestamps = false;

    public function owner(): BelongsTo
    {
        return $this->belongsTo(IncludeEntity::class, 'entity_id');
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(IncludeDefinition::class, 'definition_id');
    }

    protected $table = 'include_values';

    protected $guarded = [];
}

class IncludeDefinition extends Model
{
    public $timestamps = false;

    protected $table = 'include_definitions';

    protected $guarded = [];
}

class IncludeDefinitionResource extends JsonApiResource
{
    use WithEagerIncludes;

    public function toType(Request $request): string
    {
        return 'includeDefinition';
    }

    public function toAttributes(Request $request): array
    {
        return ['code' => $this->code];
    }
}

class IncludeEntityResource extends JsonApiResource
{
    use WithEagerIncludes;

    public function toType(Request $request): string
    {
        return 'includeEntity';
    }

    public function toAttributes(Request $request): array
    {
        return ['name' => $this->name];
    }

    public function toRelationships(Request $request): array
    {
        return ['parent' => self::class, 'values' => IncludeValueResource::class];
    }
}

class IncludeValueResource extends JsonApiResource
{
    use WithEagerIncludes;

    public function toRelationships(Request $request): array
    {
        return ['definition' => IncludeDefinitionResource::class, 'owner' => IncludeEntityResource::class];
    }

    public function toType(Request $request): string
    {
        return 'includeValue';
    }

    public function toAttributes(Request $request): array
    {
        return ['code' => $this->code];
    }
}

class ParentOnlyEntityResource extends IncludeEntityResource
{
    public function toRelationships(Request $request): array
    {
        return ['parent' => self::class];
    }
}

class InheritedEntityResource extends IncludeEntityResource
{
    public function toRelationships(Request $request): array
    {
        return [
            'parent' => IncludeEntityResource::class,
            'values' => fn () => new AnonymousResourceCollection(
                $this->values->merge($this->parent?->values ?? []),
                IncludeValueResource::class,
            ),
        ];
    }
}
