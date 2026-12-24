<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Closure;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Events\MessageHandled;
use Jurager\Microservice\Events\MessagePublished;
use Jurager\Microservice\Tracing\TraceContext;
use Monolog\Level;
use PDO;
use Throwable;

/**
 * Record database queries, queue jobs, scheduled tasks and microservice activity.
 */
class Recorder
{
    /**
     * How the scheduler reports a command that exited with an error.
     */
    public const string EXIT_CODE_FAILURE = 'Scheduled command [';

    private const int MAX_QUERY_LENGTH = 4000;

    private const int MAX_TRACKED_JOBS = 1000;

    /**
     * Job start times in nanoseconds, indexed by object ID.
     *
     * @var array<int, int|float>
     */
    private array $jobStartTimes = [];

    /**
     * When the latest database connection was opened, in nanoseconds.
     */
    private int|float $connectedAt = 0;

    /**
     * How long it took to open, in milliseconds.
     */
    private float $connectTime = 0.0;

    /**
     * @param  int  $slowQuery  Query duration in milliseconds that triggers a warning.
     * @param  bool  $queryBindings  Whether queries are logged with their values.
     */
    public function __construct(
        private readonly LogChannels $channels,
        #[Config('microservice.logs.slow_query', 100)]
        private readonly int $slowQuery = 100,
        #[Config('microservice.logs.query_bindings', true)]
        private readonly bool $queryBindings = true,
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(ConnectionEstablished::class, $this->connectionEstablished(...));
        $events->listen(QueryExecuted::class, $this->queryExecuted(...));

        $events->listen(JobProcessing::class, $this->jobStarted(...));
        $events->listen(JobProcessed::class, $this->jobProcessed(...));
        $events->listen(JobReleasedAfterException::class, $this->jobReleased(...));
        $events->listen(JobFailed::class, $this->jobFailed(...));

        $events->listen(ScheduledTaskStarting::class, $this->taskStarting(...));
        $events->listen(ScheduledTaskFinished::class, $this->taskFinished(...));
        $events->listen(ScheduledTaskFailed::class, $this->taskFailed(...));

        $events->listen(ResponseReceived::class, $this->responseReceived(...));
        $events->listen(ConnectionFailed::class, $this->connectionFailed(...));

        $events->listen(MessagePublished::class, $this->messagePublished(...));
        $events->listen(MessageHandled::class, $this->messageHandled(...));
    }

    /**
     * Time the connection separately: Laravel opens it inside the first query.
     */
    private function connectionEstablished(ConnectionEstablished $event): void
    {
        $connection = $event->connection;

        $connection->setPdo($this->timeConnecting($connection->getRawPdo()));
        $connection->setReadPdo($this->timeConnecting($connection->getRawReadPdo()));
    }

    /**
     * Record when a connection opens and how long it takes.
     */
    private function timeConnecting(PDO|Closure|null $connect): PDO|Closure|null
    {
        if (! $connect instanceof Closure) {
            return $connect;
        }

        return function () use ($connect): PDO {
            $startedAt = hrtime(true);
            $pdo = $connect();

            $this->connectedAt = hrtime(true);
            $this->connectTime = round(($this->connectedAt - $startedAt) / 1_000_000, 2);

            return $pdo;
        };
    }

    private function queryExecuted(QueryExecuted $event): void
    {
        $connectTime = $this->connectTimeWithin($event);
        $time = max(0.0, round($event->time - $connectTime, 2));

        $slow = $time >= $this->slowQuery;
        $level = $slow ? Level::Warning : Level::Debug;

        if (! $this->channels->accepts($level)) {
            return;
        }

        $context = [];
        $sql = $event->sql;

        if ($this->queryBindings) {
            try {
                $sql = $event->toRawSql();
            } catch (Throwable) {
                // Keep the original bindings if SQL interpolation fails.
                $context['bindings'] = $event->bindings;
            }
        }

        if ($connectTime > 0) {
            $context['connect_time'] = $connectTime;
        }

        $message = Str::limit($sql, self::MAX_QUERY_LENGTH);

        if ($slow) {
            $message = sprintf('Slow query, %d ms: %s', $time, $message);
        }

        $this->channels->channel(LogType::Query)->log($level, $message, [
            ...$context,
            'time' => $time,
            'connection' => $event->connectionName,
        ]);
    }

    /**
     * Get the milliseconds the query spent opening its connection.
     */
    private function connectTimeWithin(QueryExecuted $event): float
    {
        $queryStartedAt = hrtime(true) - $event->time * 1_000_000;

        return $this->connectedAt > $queryStartedAt ? $this->connectTime : 0.0;
    }

    private function jobStarted(JobProcessing $event): void
    {
        // Limit stale timestamps in long-running workers.
        if (count($this->jobStartTimes) > self::MAX_TRACKED_JOBS) {
            $this->jobStartTimes = [];
        }

        $id = spl_object_id($event->job);

        $this->jobStartTimes[$id] = hrtime(true);
    }

    private function jobProcessed(JobProcessed $event): void
    {
        $context = $this->jobContext($event->connectionName, $event->job);

        $this->channels->channel(LogType::Queue)->info(
            self::withTime('Processed '.$event->job->resolveName(), $context['time']),
            $context,
        );
    }

    private function jobReleased(JobReleasedAfterException $event): void
    {
        $this->channels->channel(LogType::Queue)->warning(
            'Released '.$event->job->resolveName(),
            $this->jobContext($event->connectionName, $event->job),
        );
    }

    private function jobFailed(JobFailed $event): void
    {
        $this->channels->channel(LogType::Queue)->error(
            'Failed '.$event->job->resolveName(),
            [
                ...$this->jobContext($event->connectionName, $event->job),
                'exception' => $event->exception,
            ],
        );
    }

    /**
     * Collect job details and release the recorded start time.
     *
     * @return array<string, mixed>
     */
    private function jobContext(string $connection, Job $job): array
    {
        $id = spl_object_id($job);
        $startedAt = $this->jobStartTimes[$id] ?? null;

        unset($this->jobStartTimes[$id]);

        $duration = $startedAt === null
            ? null
            : round((hrtime(true) - $startedAt) / 1_000_000, 2);

        return [
            'queue' => $job->getQueue(),
            'connection' => $connection,
            'attempts' => $job->attempts(),
            'time' => $duration,
        ];
    }

    private function taskStarting(): void
    {
        TraceContext::start();
    }

    /**
     * Record a finished task. The scheduler reports a failed one with an event of its own.
     */
    private function taskFinished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;

        if (! in_array($task->exitCode, [null, 0], true) && ! $task->runInBackground) {
            return;
        }

        $this->recordTask(Level::Info, 'Finished', $task, $event->runtime);
    }

    private function taskFailed(ScheduledTaskFailed $event): void
    {
        $exception = $event->exception;

        $context = str_starts_with($exception->getMessage(), self::EXIT_CODE_FAILURE)
            ? []
            : ['exception' => $exception];

        $this->recordTask(Level::Error, 'Failed', $event->task, $event->runtime ?? null, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordTask(Level $level, string $outcome, ScheduledTask $task, ?float $seconds, array $context = []): void
    {
        $time = $seconds === null ? null : round($seconds * 1000, 2);

        $this->channels->channel(LogType::Schedule)->log($level, self::withTime($outcome.' '.self::taskName($task), $time), [
            'expression' => $task->expression,
            'exit_code' => $task->exitCode,
            'time' => $time,
            ...$context,
        ]);

        Context::forget('trace_id');
    }

    /**
     * Name a command without the PHP binary, and any other task by its description.
     */
    private static function taskName(ScheduledTask $task): string
    {
        return $task->command === null
            ? $task->getSummaryForDisplay()
            : Str::after(ScheduledTask::normalizeCommand($task->command), 'artisan ');
    }

    private function responseReceived(ResponseReceived $event): void
    {
        $service = self::serviceName($event->request);

        if ($service === null) {
            return;
        }

        if ($event->response->successful() && self::requestPath($event->request) === '/microservice/manifest') {
            return;
        }

        $status = $event->response->status();
        $seconds = $event->response->transferStats?->getTransferTime();
        $time = $seconds === null ? null : round($seconds * 1000, 2);

        $level = $status >= 500 ? Level::Error : Level::Debug;
        $message = self::withTime(self::requestSummary($event->request, $service).' '.$status, $time);

        $this->channels->channel(LogType::Microservice)->log($level, $message, [
            'service' => $service,
            'status' => $status,
            'time' => $time,
            ...self::requestQuery($event->request),
        ]);
    }

    private function connectionFailed(ConnectionFailed $event): void
    {
        $service = self::serviceName($event->request);

        if ($service === null) {
            return;
        }

        $message = self::requestSummary($event->request, $service).' failed';

        $this->channels->channel(LogType::Microservice)->error($message, [
            'service' => $service,
            'error' => $event->exception->getMessage(),
            ...self::requestQuery($event->request),
        ]);
    }

    private function messagePublished(MessagePublished $event): void
    {
        $this->channels->channel(LogType::Microservice)->info('Published '.$event->type, [
            'id' => $event->id,
        ]);
    }

    private function messageHandled(MessageHandled $event): void
    {
        $level = $event->handled ? Level::Info : Level::Error;
        $action = $event->handled ? 'Handled' : 'Failed';

        $message = sprintf('%s %s → %s', $action, $event->type, $event->handler);

        $this->channels->channel(LogType::Microservice)->log($level, $message, [
            'handler' => $event->handler,
            'queued' => $event->queued,
            'time' => $event->milliseconds,
        ]);
    }

    /**
     * Identify requests originating from the service client, except the ones reading logs.
     */
    private static function serviceName(Request $request): ?string
    {
        if (self::requestPath($request) === '/microservice/logs') {
            return null;
        }

        $service = $request->attributes()[ServiceClient::SERVICE_ATTRIBUTE] ?? null;

        return is_string($service) ? $service : null;
    }

    /**
     * Format the HTTP method, service name and request path.
     */
    private static function requestSummary(Request $request, string $service): string
    {
        return sprintf('%s %s %s', $request->method(), $service, self::requestPath($request));
    }

    private static function requestPath(Request $request): string
    {
        return (string) parse_url($request->url(), PHP_URL_PATH) ?: '/';
    }

    /** @return array{query?: string} */
    private static function requestQuery(Request $request): array
    {
        $query = (string) parse_url($request->url(), PHP_URL_QUERY);

        return $query === '' ? [] : ['query' => urldecode($query)];
    }

    /**
     * Add how long the work took to a message.
     */
    private static function withTime(string $message, int|float|null $milliseconds): string
    {
        return $milliseconds === null ? $message : sprintf('%s, %d ms', $message, $milliseconds);
    }
}
