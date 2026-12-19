---
title: JSON:API pagination and errors
weight: 25
---

Resources are returned with [Laravel's JSON:API resources](https://laravel.com/docs/eloquent-resources#jsonapi-resources), the package adds nothing to them. It provides pagination and error documents. To read documents from other services, see [reading responses](responses.md).

## Pagination

Use `JsonApiPagination` for `page[number]` parameters, matching pagination links, and `meta.total`:

```php
use Illuminate\Support\Facades\Route;
use Jurager\Microservice\Http\Middleware\JsonApiPagination;

Route::middleware(JsonApiPagination::class)->get('/v1/products', [ProductController::class, 'index']);
```

Pagination links keep the rest of the request query — `filter`, `sort`, `page[size]` and your own parameters — so every page continues the same result.

Gateway links use the original client URL only when `TrustPeer` has verified the request.

## Error documents

Exceptions of API requests — the `api` middleware group, or any request expecting JSON — are rendered as JSON:API error documents. Validation errors carry an RFC 6901 pointer per field; the message of an unexpected exception is replaced with a generic text outside `APP_DEBUG`.

To give the client more than a message, throw `JsonApiException` with `meta`. It is rendered as the error's `meta` member:

```php
use Jurager\Microservice\Exceptions\JsonApiException;

throw new JsonApiException(409, 'Review already exists.', meta: ['review_id' => $review->id]);
```

```json
{"errors": [{"status": "409", "title": "Conflict", "detail": "Review already exists.", "meta": {"review_id": 42}}]}
```

Errors of another service that are passed through to the client keep their `meta` as well.

To keep your application's own rendering, turn this off:

```env
SERVICE_RENDER_EXCEPTIONS=false
```

To render the error document differently, register a renderer of your own:

```php
use Jurager\Microservice\JsonApi\ResponseError;

ResponseError::renderUsing(
    fn (array $errors, int $status, array $headers) =>
        response()->json(['problems' => $errors], $status, $headers)
);
```
