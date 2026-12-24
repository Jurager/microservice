---
title: Reading service logs
weight: 60
---

The package keeps the latest log records of a service in Redis, next to stdout and stderr. Every process writes there, whether a web request, a queue worker, the listener or the scheduler. Any instance of the service returns the records through `/microservice/logs`, and a gateway reads them by service and type.

## Records

| Type | Records |
|---|---|
| `laravel` | The application log: the package puts its `microservice` channel first in the default stack channel |
| `query` | Database queries, as debug messages; queries taking `SERVICE_LOGS_SLOW_QUERY` milliseconds (default `100`) or more as warnings, such as `Slow query, 250 ms: select …`. Set `SERVICE_LOGS_QUERY_BINDINGS=false` to log statements with `?` in place of their values, for example in production |
| `microservice` | Requests to other services (debug, errors for 5xx and failed connections), published and handled events. Reads of logs and successful reads of manifests are left out |
| `queue` | Processed, released and failed jobs |
| `schedule` | Finished and failed scheduled tasks |

Only records at `LOG_LEVEL` or above are kept, so at `info` only slow queries and failed requests reach `query` and `microservice`. Writing never fails the request or job that logs.

Each type keeps its latest `SERVICE_LOGS_MAX_RECORDS` routine records (default `1000`) in the `SERVICE_LOGS_REDIS_CONNECTION` connection (default `default`), and as many warnings and errors next to them, so routine work never pushes problems out. The same problem is listed ten times an hour. Its `repeats` in the context tell how many times it happened within that hour and when last; further records of it are found by their request, trace or ID.

The `time` of a query does not include opening the database connection, which Laravel does inside the first query of a process: that is its `connect_time`.

A record carries the log context, such as `request_id` and `trace_id`, and the `host` and `component` of the process that wrote it. Web requests are `app`; commands are named in `microservice.logs.components`: `queue:work` is `worker`, `microservice:listen` is `listener`, `schedule:run` and `schedule:work` are `scheduler`. Other commands are named as they are.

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

A query may also narrow the records by `from` and `to` times, `requestId`, `traceIds`, `component` and `id`. Without a type, records of every type are read. To read older records, ask again with `to` set to the time of the last record.

Pass `null` instead of a name to read every service behind the gateway at once, such as the latest errors of the whole system. The `unavailable` key names the services that did not answer:

```php
$result = app(ServiceLogs::class)->read(null, new LogQuery(level: Level::Error));

$result['entries'][0]['service'];  // orders
$result['unavailable'];            // [] when every service answered
```

All the services a request reaches log the same [`trace_id`](client.md#distributed-tracing). Pass it in `traceIds` to read what each of them logged.

The record of a failed call comes with the exception the called service logged in the same trace, and the record of a failed scheduled task with the error its command logged. It is the `exception` of the record's context, or the `previous` of the exception the record already has, with the name of the service in `service`.
