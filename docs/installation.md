---
title: Installation and setup
weight: 10
---

You can install the package using Composer:

```bash
composer require jurager/microservice
```

## Publishing the configuration

```bash
php artisan vendor:publish --tag=microservice-config
```

The available options are explained in [config/microservice.php](https://github.com/Jurager/microservice/blob/main/config/microservice.php). You can configure most settings through environment variables.

### Cache requirements

Choose a cache store shared by all service instances with support for atomic locks. Redis, Memcached, DynamoDB, and database stores are supported:

```env
SERVICE_CACHE_STORE=redis
```

Leave this unset to use Laravel's default store. Local stores such as `file` are not supported; `array` is allowed in tests.

## Environment configuration

### Required variables

Give every service a unique, stable name:

```env
SERVICE_NAME=catalog
```

### Service URLs

Services are reached at a URL with their name in it, `http://{service}` by default:

```env
SERVICE_DISCOVERY_PATTERN=http://{service}:8000
```

In Kubernetes this is the DNS name of the service, such as `http://{service}.shop.svc.cluster.local`. Add a service with a URL of its own to the [peers](gateway.md#peers).

`SERVICE_TIMEOUT` (default `30`) and `SERVICE_CONNECT_TIMEOUT` (default `5`) limit a request, in seconds.

### Middleware

To add request IDs, trace IDs, and timings, register `LogContext` in `bootstrap/app.php`:

```php
use Illuminate\Foundation\Configuration\Middleware;
use Jurager\Microservice\Http\Middleware\LogContext;

->withMiddleware(function (Middleware $middleware) {
    $middleware->api(prepend: [LogContext::class]);
})
```

Behind a proxy, configure Laravel's `trustProxies()` with your proxy addresses.

### Gateway configuration

A gateway also needs the names of the services behind it:

```env
SERVICE_MANIFEST_SERVICES=catalog,orders
```

Continue with [registering gateway routes](gateway.md#registering-routes).

## Checking your setup

```bash
php artisan about
```

The Microservice section reports service URL, cache, and message bus configuration.

## Configuration reference

Settings and defaults live in the [configuration file](https://github.com/Jurager/microservice/blob/main/config/microservice.php). These guides show how to use them:

- [Gateway and manifests](gateway.md)
- [Idempotency](security.md#idempotency)
- [Message bus](message-bus.md#configuration)
