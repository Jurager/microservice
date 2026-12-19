---
title: Microservice
weight: 1
---

This package lets Laravel services communicate over HTTP and RabbitMQ. You can send requests, expose service routes through a gateway, and publish events.

```php
use Jurager\Microservice\Facades\Microservice;

$response = Microservice::service('catalog')->get('/v1/products')->send();
```

## Getting started

You need PHP 8.4, Laravel 13.37 or higher, and a shared cache with atomic locks. RabbitMQ is needed only for events.

Start with [installation](installation.md). The package leaves access to services, their addresses, restarts and health checks to the platform they run on, such as Kubernetes: read [who may call a service](security.md) first.

## HTTP requests

- [Sending requests](client.md)
- [Reading service responses](responses.md)
- [Fetching in batches](batching.md)
- [Testing service requests](testing.md)
- [Exchanging data without JSON](bridge.md)

## Serving requests

- [Restricting access and preventing duplicates](security.md)
- [Setting up a gateway](gateway.md)

## Events

- [Publishing events](message-bus.md)
- [Handling events](handling-events.md)
- [Running the listener](running-listener.md)

## Logs

- [Reading service logs](logs.md)

Moving from 1.x? See the [upgrade guide](upgrade.md).
