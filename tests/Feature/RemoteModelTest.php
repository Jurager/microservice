<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Jurager\Microservice\Client\RemoteModel;
use Jurager\Microservice\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RemoteModelTest extends TestCase
{
    protected function tearDown(): void
    {
        RemoteModel::map(['product' => RemoteModel::class]);
        Model::automaticallyEagerLoadRelationships(false);

        parent::tearDown();
    }

    /** A product with a type, two prices and a category whose parent is not included. */
    private static function document(): array
    {
        return [
            'data' => [[
                'id' => '42',
                'type' => 'product',
                'attributes' => ['code' => 'phone', 'created_at' => '2026-12-19T10:00:00.000000Z', 'tags' => ['new']],
                'relationships' => [
                    'type' => ['data' => ['id' => '1', 'type' => 'productType']],
                    'parent' => ['data' => null],
                    'prices' => ['data' => [['id' => '7', 'type' => 'productPrice'], ['id' => '8', 'type' => 'productPrice']]],
                    'offers' => ['data' => []],
                    'categories' => ['data' => [['id' => '5', 'type' => 'category']]],
                ],
            ]],
            'included' => [
                ['id' => '1', 'type' => 'productType', 'attributes' => ['code' => 'simple']],
                ['id' => '7', 'type' => 'productPrice', 'attributes' => ['price' => 10.5, 'price_type_id' => 1]],
                ['id' => '8', 'type' => 'productPrice', 'attributes' => ['price' => 9, 'price_type_id' => 2]],
                ['id' => '5', 'type' => 'category', 'attributes' => ['name' => 'Phones'], 'relationships' => ['parent' => ['data' => ['id' => '3', 'type' => 'category']]]],
            ],
        ];
    }

    private static function product(): RemoteModel
    {
        return RemoteModel::fromDocument(self::document(), 'pim')->first();
    }

    public function test_records_are_models_with_attributes_and_relations(): void
    {
        $product = self::product();

        $this->assertSame(42, $product->getKey());
        $this->assertSame(42, $product->id);
        $this->assertSame('product', $product->getMorphClass());
        $this->assertSame('pim', $product->getConnectionName());
        $this->assertSame('phone', $product->code);
        $this->assertSame('2026-12-19T10:00:00.000000Z', $product->created_at);
        $this->assertSame(['new'], $product->tags);
        $this->assertNull($product->missing);

        $this->assertSame('simple', $product->type->code);
        $this->assertNull($product->parent);
        $this->assertTrue($product->relationLoaded('parent'));
        $this->assertSame(10.5, $product->prices->firstWhere('price_type_id', 1)->price);
        $this->assertSame([7, 8], $product->prices->modelKeys());
        $this->assertTrue($product->offers->isEmpty());
        $this->assertSame('Phones', $product->categories->first()->name);
    }

    public function test_a_related_record_that_is_not_included_has_only_its_key(): void
    {
        $parent = self::product()->categories->first()->parent;

        $this->assertSame(3, $parent->getKey());
        $this->assertSame([], $parent->getAttributes());
    }

    public function test_a_record_is_one_model_however_many_times_it_is_linked(): void
    {
        $products = RemoteModel::fromDocument([
            'data' => [
                ['id' => '1', 'type' => 'product', 'relationships' => ['parent' => ['data' => ['id' => '2', 'type' => 'product']]]],
                ['id' => '2', 'type' => 'product', 'relationships' => ['offers' => ['data' => [['id' => '1', 'type' => 'product']]]]],
            ],
        ]);

        $this->assertSame($products[1], $products[0]->parent);
        $this->assertSame($products[0], $products[1]->offers->first());
    }

    public function test_copies_of_a_record_are_merged(): void
    {
        $value = ['id' => '1', 'type' => 'value'];
        $copy = static fn (array $attributes, array $relationships): array => ['id' => '9', 'type' => 'attribute', 'attributes' => $attributes, 'relationships' => $relationships];

        $attribute = RemoteModel::fromDocument([
            'data' => [[...$value, 'relationships' => ['attribute' => ['data' => ['id' => '9', 'type' => 'attribute']]]]],
            'included' => [
                $copy(['code' => 'color'], ['enums' => ['data' => [['id' => '1', 'type' => 'enum'], ['id' => '2', 'type' => 'enum']]], 'group' => ['data' => null]]),
                $copy(['code' => 'other', 'sort' => 3], ['enums' => ['data' => [['id' => '2', 'type' => 'enum'], ['id' => '3', 'type' => 'enum']]], 'group' => ['data' => ['id' => '4', 'type' => 'group']], 'type' => ['data' => null]]),
            ],
        ])->first()->attribute;

        $this->assertSame(['code' => 'color', 'sort' => 3], $attribute->getAttributes());
        $this->assertSame([1, 2, 3], $attribute->enums->modelKeys());
        $this->assertSame(4, $attribute->group->getKey());
        $this->assertTrue($attribute->relationLoaded('type'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function emptyDocuments(): array
    {
        return ['no data' => [[]], 'null data' => [['data' => null]], 'empty list' => [['data' => []]]];
    }

    #[DataProvider('emptyDocuments')]
    public function test_an_empty_document_has_no_models(array $document): void
    {
        $this->assertTrue(RemoteModel::fromDocument($document)->isEmpty());
    }

    public function test_only_numeric_ids_become_integers(): void
    {
        $ids = ['42' => 42, '0042' => '0042', 'pim:42' => 'pim:42', '0198c0de-0000-7000-8000-000000000000' => '0198c0de-0000-7000-8000-000000000000'];

        foreach ($ids as $id => $expected) {
            $this->assertSame($expected, RemoteModel::fromRecord(['type' => 'record', 'id' => (string) $id])->getKey());
        }
    }

    public function test_the_application_sets_classes_for_records_by_type(): void
    {
        RemoteModel::map(['product' => RemoteModelTestProduct::class]);

        $product = self::product();

        $this->assertInstanceOf(RemoteModelTestProduct::class, $product);
        $this->assertSame('Phones', $product->categoryName());
        $this->assertSame(['created_at', 'tags'], array_keys($product->attributesToArray()));
        $this->assertSame(RemoteModel::class, $product->type::class);
        $this->assertNull($product->categoryName);
    }

    public function test_a_record_is_not_queried_or_saved(): void
    {
        $product = self::product();
        $product->code = 'changed';

        foreach ([
            fn () => $product->save(),
            fn () => $product->update(['code' => 'other']),
            fn () => $product->delete(),
            fn () => $product->refresh(),
            fn () => RemoteModel::query()->first(),
        ] as $query) {
            try {
                $query();
                $this->fail('A record of another service must not reach a database.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('with a request to that service', $exception->getMessage());
            }
        }
    }

    public function test_cached_records_keep_what_the_service_has_sent(): void
    {
        RemoteModel::map(['product' => RemoteModelTestProduct::class]);
        Model::automaticallyEagerLoadRelationships();

        $product = unserialize(serialize(new Collection([self::product()])))->first();

        $this->assertInstanceOf(RemoteModelTestProduct::class, $product);
        $this->assertSame(42, $product->getKey());
        $this->assertSame('product', $product->getMorphClass());
        $this->assertSame('pim', $product->getConnectionName());
        $this->assertSame('phone', $product->code);
        $this->assertTrue($product->is_new);
        $this->assertSame([7, 8], $product->prices->modelKeys());
        $this->assertSame(3, $product->categories->first()->parent->id);
    }

    public function test_laravel_resources_render_the_records(): void
    {
        $request = Request::create('/products', 'GET', ['include' => 'prices,type']);
        $this->app->instance('request', $request);

        $document = RemoteModelTestProductResource::collection(RemoteModel::fromDocument(self::document()))->toResponse($request)->getData(true);

        $this->assertSame('42', $document['data'][0]['id']);
        $this->assertSame(['code' => 'phone'], $document['data'][0]['attributes']);
        $this->assertSame(['7', '8'], array_column($document['data'][0]['relationships']['prices']['data'], 'id'));
        $this->assertSame(['7', '8', '1'], array_column($document['included'], 'id'));
    }
}

class RemoteModelTestProduct extends RemoteModel
{
    protected $hidden = ['code'];

    protected function casts(): array
    {
        return ['is_new' => 'boolean'];
    }

    public function getIsNewAttribute(): bool
    {
        return in_array('new', $this->tags, true);
    }

    public function categoryName(): string
    {
        return $this->categories->first()->name;
    }
}

class RemoteModelTestProductResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'product';
    }

    public function toAttributes(Request $request): array
    {
        return ['code' => $this->code];
    }

    public function toRelationships(Request $request): array
    {
        return ['prices' => RemoteModelTestPriceResource::class, 'type' => RemoteModelTestPriceResource::class];
    }
}

class RemoteModelTestPriceResource extends JsonApiResource
{
    public function toAttributes(Request $request): array
    {
        return ['price' => $this->price];
    }
}
