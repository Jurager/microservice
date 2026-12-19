---
title: Reading service responses
weight: 21
---

`send()` returns a `ServiceResponse`, which supports Laravel's HTTP response methods:

```php
use Jurager\Microservice\Facades\Microservice;

$response = Microservice::service('catalog')->get('/v1/products/42')->send();

$response->status();
$response->successful();
$response->json('data.id');
$response->collect('data');
$response->body();
$response->header('Content-Type');
```

To forward the response from a controller, return `$response->passthrough()`. It preserves the status, body, and response headers, excluding connection headers.

## Reading records as models

When a service answers with [Laravel's JSON:API resources](https://laravel.com/docs/eloquent-resources#jsonapi-resources), read its records as Eloquent models with their relations already loaded:

```php
$products = Microservice::service('catalog')->get('/v1/products')
    ->withQueryParameters(['include' => 'prices,categories'])
    ->models(); // Illuminate\Database\Eloquent\Collection

foreach ($products as $product) {
    $product->getKey();          // 42
    $product->name;              // A field of the record.
    $product->prices->first();   // An included record.
    $product->brand?->name;      // Null when the relation is empty or was not sent.
}
```

| Method | Returns |
|---|---|
| `models()` | An Eloquent collection of the records |
| `model()` | The first record, or null |
| `paginate()` | A page of the records, see [pagination](#pagination) |

For an existing response, use `$response->models()` or `$response->model()`.

Every record is one model, even when the answer repeats it. A linked record the service has not included has only its key. Numeric identifiers are integers.

The connection of a model is its service and the table is the type of the record: `getConnectionName()` returns `catalog` and `getMorphClass()` returns `product`. A record belongs to its service, so saving it or querying the database for it throws an exception. Send a request to the service instead.

### Your own classes

Give the records of a type a class of your own to add methods, accessors or hidden fields:

```php
use Jurager\Microservice\Client\RemoteModel;

class Product extends RemoteModel
{
    protected $hidden = ['internal_note'];

    public function categoryIds(): array
    {
        return $this->categories?->modelKeys() ?? [];
    }
}
```

Register the classes in a service provider:

```php
RemoteModel::map(['product' => Product::class]);
```

### Pagination

`paginate()` returns Laravel's `LengthAwarePaginator`. It takes the number and the size of the page from the `page` query parameter and asks for 15 records when there is no size:

```php
$products = Microservice::service('catalog')->get('/v1/products')
    ->withQueryParameters($request->only(['filter', 'sort', 'page']))
    ->paginate();

$products->total(); // From meta.total.
$products->meta;    // The rest of the meta of the service, such as facets.
```

### Returning records

Records are models, so return them with any resource of yours:

```php
return ProductResource::collection($products);
```

The links of a page point at the request you answer, not at the service.

### Caching records

Put models and collections into the cache as they are. Only what the service has sent is stored.

## Skipping the request

`skipIf()` returns nothing when the condition is true, without sending the request:

```php
$orders = Microservice::service('orders')->get('/v1/orders')
    ->withQueryParameters(['customer_id' => $customerId])
    ->skipIf($customerId === null)
    ->models();
```

This works with `models()`, `model()` and `paginate()`. Calling `send()` on a skipped request throws `LogicException`.

## Changing the query

Use `mapQuery()` to change the query parameters right before sending:

```php
$products = Microservice::service('catalog')->get('/v1/products')
    ->mapQuery(fn (array $query) => [...$query, 'sort' => 'name'])
    ->models();
```
