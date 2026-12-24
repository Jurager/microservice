---
title: Sending service requests
weight: 20
---

You can send a request using the `Microservice` facade:

```php
use Jurager\Microservice\Facades\Microservice;

$response = Microservice::service('catalog')
    ->get('/v1/products/42')
    ->withQueryParameters(['include' => 'categories'])
    ->timeout(5)
    ->send();
```

The client builds the service URL from [its configuration](installation.md#service-urls). A request is sent when you call `send()`, `models()`, `model()`, or `paginate()`.

## Sending requests

Use `get()`, `post()`, `put()`, `patch()`, or `delete()` to choose the method and path. `post()`, `put()`, and `patch()` accept a JSON body:

```php
$response = Microservice::service('orders')
    ->post('/v1/orders', ['product_id' => 42, 'quantity' => 2])
    ->send();
```

Writes receive an `X-Request-Id` for [idempotency](security.md#idempotency).

Encode a value before putting it into the path:

```php
Microservice::service('catalog')->get('/v1/products/'.rawurlencode($code));
```

A path with a `#` or a `.` or `..` segment answers 404 without being sent: an unencoded value could address another resource of the service. A path may carry its own query string, which is sent as it is, but then it takes no query parameters: together they answer 404 as well.

### Query parameters and headers

```php
$response = Microservice::service('catalog')
    ->get('/v1/products')
    ->withQueryParameters(['sort' => 'name'])
    ->mergeQueryParameters(['sort' => 'price'])
    ->withHeaders(['Accept-Language' => 'en'])
    ->send();
```

`withQueryParameters()` overwrites duplicate keys. `mergeQueryParameters()` combines arrays and comma-separated values, producing `sort=name,price` here. Both omit null values.

A request with more than 1000 query parameters answers 400 without being sent. PHP reads that many by default (`max_input_vars`) and silently drops the rest, so the parameters added last, such as the ones restricting what the caller may see, would not reach the service.

### Request bodies

You can set the JSON body with `withJson()` or merge fields with `mergeJson()`. Merging omits null fields:

```php
$response = Microservice::service('orders')->post('/v1/customers')
    ->mergeJson(['name' => $name, 'external_id' => $externalId])
    ->send();
```

To send raw content, use `withBody($content, $contentType)`.

### Uploading files

```php
$response = Microservice::service('catalog')->post('/v1/products/42/images')
    ->withMultipart([
        ['name' => 'alt_text', 'contents' => 'Front view'],
        ['name' => 'image', 'contents' => fopen($path, 'r'), 'filename' => 'front.jpg'],
    ])
    ->send();
```

Multipart replaces the JSON body.

## Working with responses

`send()` returns a `ServiceResponse` with Laravel HTTP response methods:

```php
$response->status();
$response->json('data.id');
$response->successful();
```

To read the records of the response as Eloquent models, use `models()`, `model()`, or `paginate()`:

```php
$products = Microservice::service('catalog')->get('/v1/products')->models();
```

See [reading responses](responses.md) for models, pages, and forwarding responses.

## Parallel requests

Use `Microservice::parallel()` to send requests concurrently. See [fetching in batches](batching.md).

## Fetching in bulk

Use `chunk()` for batches of values or `missing()` to check existence. See [bulk lookups](batching.md#fetching-in-bulk).

## Repeating a write

The client sends every request once. Mark a write `idempotent()` when the receiving service deduplicates it, as the [idempotency middleware](security.md#idempotency) does. Pass a key to give an operation the same `X-Request-Id` whenever it is sent — the receiving service then answers a later repeat, such as a checkout submitted again after a timeout, with the first response:

```php
Microservice::service('orders')
    ->post('/v1/orders', $order)
    ->idempotent("checkout:{$cartId}")
    ->send();
```

## Connections

A process keeps its connections open for up to 30 seconds and reuses them, so the new pods of a service soon get their share of requests. This covers reads and writes marked `idempotent()`. Any other write opens a connection of its own: cURL repeats a request by itself when the connection it reused breaks.

## Distributed tracing

The client propagates W3C trace headers. Set `SERVICE_TRACING_ENABLED=false` to disable this. Register [LogContext](installation.md#middleware) to include request and trace IDs in logs, queued jobs, and events.

A request without a `traceparent` header starts a trace of its own, and so does a scheduled task: its command continues it. Every service it reaches logs the same `trace_id`, so you can [read what each of them logged](logs.md#reading-records).

## Error handling

Non-2xx responses throw `ServiceRequestException`. Transport failures throw `ServiceUnavailableException`.

Use `withoutThrowing()` to inspect an HTTP error response yourself:

```php
$response = Microservice::service('catalog')
    ->get('/v1/products/42')
    ->withoutThrowing()
    ->send();

if ($response->status() === 404) {
    // Handle the missing product.
}
```

`ServiceRequestException` exposes `status`, `service`, and `body` — the decoded answer of the service:

```php
use Jurager\Microservice\Exceptions\ServiceRequestException;

try {
    $order = Microservice::service('orders')->post('/v1/orders', $data)->model();
} catch (ServiceRequestException $e) {
    if (isset($e->body['errors']['coupon_code'])) {
        // The coupon was refused.
    }

    throw $e;
}
```

When you let the exception through, your client gets the same status and body for a `4xx` answer, except `401` and `407`. Those statuses and `5xx` answers become `502` with the answer of the service hidden. Transport failures also become `502`.

Laravel does not log HTTP exceptions, so neither failure gets into the log by default. Log server failures, and leave out refusals, in `bootstrap/app.php`:

```php
use Symfony\Component\HttpKernel\Exception\HttpException;

->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->stopIgnoring(HttpException::class);
    $exceptions->dontReportWhen(fn (Throwable $e): bool => $e instanceof HttpException && $e->getStatusCode() < 500);
})
```

The log context then names the service and its status: `upstream_service`, `upstream_status`.

### Error format

Laravel renders the exceptions of your application, the package does not change their format. An API has no pages to show, so let Laravel answer every request with JSON in `bootstrap/app.php`:

```php
->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->shouldRenderJsonWhen(fn (): bool => true);
})
```

To answer your clients in another format, change the finished response with `$exceptions->respond()`. It sees your own errors and the answers of other services alike. The [gateway](gateway.md) passes `4xx` answers of a service through as they are, so add a middleware to its routes for them.

## Testing

Use [service fakes](testing.md) to test requests without making network calls.
