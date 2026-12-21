---
title: Upgrade guide
weight: 95
---

## Upgrading to 2.1 from 2.0

Services exchange JSON again. Remove the `bridge` extension from your images and `SERVICE_BRIDGE` from the environment. The `Http\BridgeResponse` and `Http\ResponseFactory` classes are gone, and `response()->json()` is Laravel's own.

A service with the extension and one without it understand each other, so the services may be released in any order.

## Upgrading to 2.0 from 1.x

Version 2.0 only connects services. Access to them, their addresses, retries and health checks are left to the platform they run on, and the format of responses to the application.

Release all services together: a 1.x service refuses the requests and events of a 2.0 one, because they aren't signed. A 2.0 service accepts both, so start with the services that are called and finish with those that call them.

### Before you deploy

Signatures no longer keep strangers away. [Restrict access to your services](security.md#who-may-call-a-service) first, `/microservice` of public services included.

Stop the 1.x listeners. Events waiting in the queues are handled by 2.0.

### Trust between services

Remove the `TrustPeer` middleware from your routes, and `SERVICE_PRIVATE_KEY`, `SERVICE_CERTIFICATE`, `SERVICE_CA_PUBLIC_KEY` and `SERVICE_SIGNING_ENABLED` from the environment.

### Requests

| Before                                                      | After                                                              |
|-------------------------------------------------------------|--------------------------------------------------------------------|
| `microservice.discovery.pattern`                            | `microservice.url`, still set by `SERVICE_DISCOVERY_PATTERN`       |
| `microservice.manifest.timeout`                             | `microservice.timeout`, still set by `SERVICE_TIMEOUT`             |
| URL and timeout read from the manifest of a service         | `microservice.url` or `microservice.peers`                         |
| `SERVICE_RETRIES_*`, `SERVICE_CIRCUIT_BREAKER_*`, `withoutCircuitBreaker()` | Removed: a request is sent once                    |
| `SERVICE_HEALTH_*`, `/microservice/health`, `/microservice/metrics` | Removed: probe the web server                              |
| `X-Gateway-Base-Url`                                        | `X-Forwarded-*`, read by Laravel's `trustProxies()`                |
| `Rules\ServiceExists`                                       | `Rule::in()` or an enum with the services your application accepts |
| `withoutErrors()`                                           | Catch `ServiceRequestException` and leave out its `body`           |
| `Testing\FakesServiceClient`                                | `Microservice::fake()`                                             |
| `ManifestReceived`, `RoutesRegistered`, `IdempotentRequestDetected` | Removed                                                    |

### Responses

| Before                                                      | After                                                              |
|-------------------------------------------------------------|--------------------------------------------------------------------|
| `JsonApi\Concerns\WithEagerIncludes` and the contracts of `JsonApi` | [Laravel's JSON:API resources](https://laravel.com/docs/eloquent-resources#jsonapi-resources) |
| `collection()`, `item()` and `document()` of a response, `collect()`, `item()` and `mapBody()` of a request | [`models()`, `model()` and `paginate()`](responses.md), `json()` |
| `JsonApiException`, `UnknownIncludeException`, `SERVICE_RENDER_EXCEPTIONS` | Laravel's exceptions, rendered by the application       |
| `errors` of `ServiceRequestException`                       | `body`, the decoded answer of the service                          |
| `Http\Middleware\JsonApiPagination`                         | The same class of [jurager/filterable](https://github.com/jurager/filterable): `Jurager\Filterable\Http\Middleware\JsonApiPagination` |

### Error log

The package no longer decides which exceptions your application reports. [Log server failures](client.md#error-handling) yourself, or a failing service leaves no trace in the log.
