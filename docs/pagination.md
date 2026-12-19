---
title: JSON:API pagination
weight: 25
---

Use `JsonApiPagination` for `page[number]` parameters, matching pagination links, and `meta.total`:

```php
use Illuminate\Support\Facades\Route;
use Jurager\Microservice\Http\Middleware\JsonApiPagination;

Route::middleware(JsonApiPagination::class)->get('/v1/products', [ProductController::class, 'index']);
```

Pagination links keep the rest of the request query — `filter`, `sort`, `page[size]` and your own parameters — so every page continues the same result.

Gateway links use the original client URL only when `TrustPeer` has verified the request.

Resources are returned with [Laravel's JSON:API resources](https://laravel.com/docs/eloquent-resources#jsonapi-resources), the package adds nothing to them. To read the records of other services, see [reading responses](responses.md).
