---
title: Access to services
weight: 30
---

The package doesn't authenticate services to each other. Keep strangers away from a service with the network it runs in.

## Who may call a service

A service answers everyone who can reach it, including its `/microservice/manifest` and `/microservice/logs`. In Kubernetes, allow traffic to its pods only from the pods of your services with a `NetworkPolicy`, and don't publish internal services through an ingress or a gateway.

> [!IMPORTANT]
> On a service that is open to the Internet, close `/microservice` and the routes meant for other services in the ingress or the gateway.

Your application still controls what a caller is allowed to do.

## Idempotency

Use `Idempotency` on write endpoints to replay responses for repeated `X-Request-Id` values:

```php
use Jurager\Microservice\Http\Middleware\Idempotency;

Route::middleware(Idempotency::class)->group(function () {
    Route::post('/v1/orders', OrderController::class);
});
```

Apply it to the service that handles the write. Gateways forward the request ID.

### How requests are matched

The middleware handles `POST`, `PUT`, `PATCH`, and `DELETE`. Requests without an ID pass through. An ID must be a UUID v4; invalid values return `400`.

A repeated ID with the same method and path returns the cached response with `X-Idempotency-Cache-Hit: true`. Responses are retained for `SERVICE_IDEMPOTENCY_TTL` seconds (default `86400`).

When the request is authenticated, the response is replayed only to the same user: put the middleware after authentication.

### Concurrent requests

Concurrent duplicates return the completed response or `409 Conflict`. Set `SERVICE_IDEMPOTENCY_LOCK_TIMEOUT` (default `10`) to cover the expected processing time, in seconds.

### Streamed responses

A `StreamedResponse` is delivered as it is and never cached: reading its body would mean sending it.

### Body size limits

Responses over `SERVICE_IDEMPOTENCY_MAX_BODY_SIZE` (default 1 MB) are not cached, so repeat requests run again. Set `0` to remove the size limit.

## Exception reference

Invalid request IDs return `400`; in-flight duplicates return `409`.

See [HTTP error handling](client.md#error-handling) for service request and transport exceptions.
