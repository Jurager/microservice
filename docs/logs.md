---
title: Reading service logs
weight: 60
---

The package keeps the latest log records of a service in Redis, next to stdout and stderr. Every process writes there, whether a web request, a queue worker, the listener or the scheduler. Any instance of the service returns the records through `/microservice/logs`, and a gateway reads them by service and type.

## Records

| Type | Records |
|---|---|
| `laravel` | The application log: the package puts its `microservice` channel first in the default stack channel |
| `query` | Database queries, as debug messages; queries taking `SERVICE_LOGS_SLOW_QUERY` milliseconds (default `100`) or more as warnings |
| `microservice` | Requests to other services (debug, errors for 5xx and failed connections), published and handled events |
| `queue` | Processed, released and failed jobs |
| `schedule` | Finished and failed scheduled tasks |

Only records at `LOG_LEVEL` or above are kept, so at `info` only slow queries and failed requests reach `query` and `microservice`. Each type keeps its latest `SERVICE_LOGS_MAX_RECORDS` records (default `1000`) in the `SERVICE_LOGS_REDIS_CONNECTION` connection (default `default`). Writing never fails the request or job that logs.

A record carries the log context, such as `request_id`, and the `host` and `component` of the process that wrote it. Web requests are `app`; commands are named in `microservice.logs.components`: `queue:work` is `worker`, `microservice:listen` is `listener`, `schedule:run` and `schedule:work` are `scheduler`. Other commands are named as they are.

Logs are on unless `APP_ENV` is `testing`. Set `SERVICE_LOGS_ENABLED=false` to turn them off. The default channel must be a `stack`; otherwise add the `microservice` channel to your stack yourself.

## Reading records

Read the records of any service with `ServiceLogs`. Records of this service come from its store, others through their `/microservice/logs`, which [only services should reach](security.md#who-may-call-a-service):

```php
use Jurager\Microservice\Logs\LogQuery;
use Jurager\Microservice\Logs\LogType;
use Jurager\Microservice\Logs\ServiceLogs;
use Monolog\Level;

$result = app(ServiceLogs::class)->read('orders', new LogQuery(
    type: LogType::Queue,
    level: Level::Warning,
    search: 'SyncPrices',
    limit: 100,
));

$result['entries'];  // newest first
$result['more'];     // whether older records were left out
```

A query may also narrow the records by `from` and `to` times, `requestId` and `component`. To read older records, ask again with `to` set to the time of the last record.
