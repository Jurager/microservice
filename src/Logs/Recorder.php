<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Str;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Events\MessageHandled;
use Jurager\Microservice\Events\MessagePublished;
use Monolog\Level;
use Throwable;

/**
 * Record database queries, queue jobs, scheduled tasks and microservice activity.
 */
class Recorder
{
    private const int MAX_QUERY_LENGTH = 4000;

    private const int MAX_TRACKED_JOBS = 1000;

    /**
     * Job start times in nanoseconds, indexed by object ID.
     *
     * @var array<int, int|float>
     */
    private array $jobStartTimes = [];

    /**
     * @param  int  $slowQuery  Query duration in milliseconds that triggers a warning.
     */
    public function __construct(
        private readonly LogChannels $channels,
        #[Config('microservice.logs.slow_query', 100)]
        private readonly int $slowQuery = 100,
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->queryExecuted(...));

        $events->listen(JobProcessing::class, $this->jobStarted(...));
        $events->listen(JobProcessed::class, $this->jobProcessed(...));
        $events->listen(JobReleasedAfterException::class, $this->jobReleased(...));
        $events->listen(JobFailed::class, $this->jobFailed(...));

        $events->listen(ScheduledTaskFinished::class, $this->taskFinished(...));
        $events->listen(ScheduledTaskFailed::class, $this->taskFailed(...));

        $events->listen(ResponseReceived::class, $this->responseReceived(...));
        $events->listen(ConnectionFailed::class, $this->connectionFailed(...));

        $events->listen(MessagePublished::class, $this->messagePublished(...));
        $events->listen(MessageHandled::class, $this->messageHandled(...));
    }

    private function queryExecuted(QueryExecuted $event): void
    {
        $level = $event->time >= $this->slowQuery ? Level::Warning : Level::Debug;

        if (! $this->channels->accepts($level)) {
            return;
        }

        $context = [];

        try {
            $sql = $event->toRawSql();
        } catch (Throwable) {
            // Keep the original bindings if SQL interpolation fails.
            $sql = $event->sql;
            $context['bindings'] = $event->bindings;
        }

        $message = Str::limit($sql, self::MAX_QUERY_LENGTH);

        $this->channels->channel(LogType::Query)->log($level, $message, [
            ...$context,
            'time' => $event->time,
            'connection' => $event->connectionName,
        ]);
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
        $this->channels->channel(LogType::Queue)->info(
            'Processed '.$event->job->resolveName(),
            $this->jobContext($event->connectionName, $event->job),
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

    private function taskFinished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;

        $level = in_array($task->exitCode, [null, 0], true)
            ? Level::Info
            : Level::Error;

        $message = 'Finished '.$task->getSummaryForDisplay();

        $this->channels->channel(LogType::Schedule)->log($level, $message, [
            'expression' => $task->expression,
            'exit_code' => $task->exitCode,
            'time' => round($event->runtime * 1000, 2),
        ]);
    }

    private function taskFailed(ScheduledTaskFailed $event): void
    {
        $task = $event->task;
        $message = 'Failed '.$task->getSummaryForDisplay();

        $this->channels->channel(LogType::Schedule)->error($message, [
            'expression' => $task->expression,
            'exception' => $event->exception,
        ]);
    }

    private function responseReceived(ResponseReceived $event): void
    {
        $service = self::serviceName($event->request);

        if ($service === null) {
            return;
        }

        $status = $event->response->status();
        $seconds = $event->response->transferStats?->getTransferTime();

        $level = $status >= 500 ? Level::Error : Level::Debug;
        $message = self::requestSummary($event->request, $service).' '.$status;

        $this->channels->channel(LogType::Microservice)->log($level, $message, [
            'service' => $service,
            'status' => $status,
            'time' => $seconds === null ? null : round($seconds * 1000, 2),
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
     * Identify requests originating from the service client.
     */
    private static function serviceName(Request $request): ?string
    {
        $service = $request->attributes()[ServiceClient::SERVICE_ATTRIBUTE] ?? null;

        return is_string($service) ? $service : null;
    }

    /**
     * Format the HTTP method, service name and request target.
     */
    private static function requestSummary(Request $request, string $service): string
    {
        return sprintf(
            '%s %s %s',
            $request->method(),
            $service,
            self::requestTarget($request->url()),
        );
    }

    /**
     * Extract the request path and decoded query string.
     */
    private static function requestTarget(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        if ($path === '') {
            $path = '/';
        }

        return $query === '' ? $path : $path.'?'.urldecode($query);
    }
}
