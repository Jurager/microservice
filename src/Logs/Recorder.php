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
 * Keeps queries, jobs, scheduled tasks and calls between services in the log store.
 */
class Recorder
{
    /**
     * When each running job started, by job object.
     *
     * @var array<int, int>
     */
    private array $started = [];

    /**
     * @param  int  $slowQuery  Milliseconds from which a query is written as a warning.
     */
    public function __construct(
        private readonly LogChannels $channels,
        #[Config('microservice.logs.slow_query', 100)] private readonly int $slowQuery = 100,
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->query(...));
        $events->listen(JobProcessing::class, $this->jobStarted(...));
        $events->listen(JobProcessed::class, $this->jobProcessed(...));
        $events->listen(JobReleasedAfterException::class, $this->jobReleased(...));
        $events->listen(JobFailed::class, $this->jobFailed(...));
        $events->listen(ScheduledTaskFinished::class, $this->taskFinished(...));
        $events->listen(ScheduledTaskFailed::class, $this->taskFailed(...));
        $events->listen(ResponseReceived::class, $this->response(...));
        $events->listen(ConnectionFailed::class, $this->connectionFailed(...));
        $events->listen(MessagePublished::class, $this->published(...));
        $events->listen(MessageHandled::class, $this->handled(...));
    }

    private function query(QueryExecuted $event): void
    {
        $level = $event->time >= $this->slowQuery ? Level::Warning : Level::Debug;

        if (! $this->channels->accepts($level)) {
            return;
        }

        try {
            $sql = $event->toRawSql();
            $context = [];
        } catch (Throwable) {
            $sql = $event->sql;
            $context = ['bindings' => $event->bindings];
        }

        $this->channels->channel(LogType::Query)->log($level, Str::limit($sql, 4000), [
            ...$context,
            'time' => $event->time,
            'connection' => $event->connectionName,
        ]);
    }

    private function jobStarted(JobProcessing $event): void
    {
        if (count($this->started) > 1000) {
            $this->started = [];
        }

        $this->started[spl_object_id($event->job)] = hrtime(true);
    }

    private function jobProcessed(JobProcessed $event): void
    {
        $this->channels->channel(LogType::Queue)->info('Processed '.$event->job->resolveName(), $this->job($event->connectionName, $event->job));
    }

    private function jobReleased(JobReleasedAfterException $event): void
    {
        $this->channels->channel(LogType::Queue)->warning('Released '.$event->job->resolveName(), $this->job($event->connectionName, $event->job));
    }

    private function jobFailed(JobFailed $event): void
    {
        $this->channels->channel(LogType::Queue)->error('Failed '.$event->job->resolveName(), [
            ...$this->job($event->connectionName, $event->job),
            'exception' => $event->exception,
        ]);
    }

    /** @return array<string, mixed> */
    private function job(string $connection, Job $job): array
    {
        $started = $this->started[$id = spl_object_id($job)] ?? null;

        unset($this->started[$id]);

        return [
            'queue' => $job->getQueue(),
            'connection' => $connection,
            'attempts' => $job->attempts(),
            'time' => $started === null ? null : round((hrtime(true) - $started) / 1e6, 2),
        ];
    }

    private function taskFinished(ScheduledTaskFinished $event): void
    {
        $failed = ! in_array($event->task->exitCode, [null, 0], true);

        $this->channels->channel(LogType::Schedule)->log($failed ? Level::Error : Level::Info, 'Finished '.$event->task->getSummaryForDisplay(), [
            'expression' => $event->task->expression,
            'exit_code' => $event->task->exitCode,
            'time' => round($event->runtime * 1000, 2),
        ]);
    }

    private function taskFailed(ScheduledTaskFailed $event): void
    {
        $this->channels->channel(LogType::Schedule)->error('Failed '.$event->task->getSummaryForDisplay(), [
            'expression' => $event->task->expression,
            'exception' => $event->exception,
        ]);
    }

    private function response(ResponseReceived $event): void
    {
        if (($service = self::service($event->request)) === null) {
            return;
        }

        $status = $event->response->status();
        $seconds = $event->response->transferStats?->getTransferTime();

        $this->channels->channel(LogType::Microservice)->log($status >= 500 ? Level::Error : Level::Debug, sprintf('%s %s %s %d', $event->request->method(), $service, self::target($event->request->url()), $status), [
            'service' => $service,
            'status' => $status,
            'time' => $seconds === null ? null : round($seconds * 1000, 2),
        ]);
    }

    private function connectionFailed(ConnectionFailed $event): void
    {
        if (($service = self::service($event->request)) === null) {
            return;
        }

        $this->channels->channel(LogType::Microservice)->error(sprintf('%s %s %s failed', $event->request->method(), $service, self::target($event->request->url())), [
            'service' => $service,
            'error' => $event->exception->getMessage(),
        ]);
    }

    private function published(MessagePublished $event): void
    {
        $this->channels->channel(LogType::Microservice)->info('Published '.$event->type, ['id' => $event->id]);
    }

    private function handled(MessageHandled $event): void
    {
        $this->channels->channel(LogType::Microservice)->log($event->handled ? Level::Info : Level::Error, ($event->handled ? 'Handled ' : 'Failed ').$event->type.' → '.$event->handler, [
            'handler' => $event->handler,
            'queued' => $event->queued,
            'time' => $event->milliseconds,
        ]);
    }

    /**
     * The service a request was sent to by the service client, if it was.
     */
    private static function service(Request $request): ?string
    {
        $service = $request->attributes()[ServiceClient::SERVICE_ATTRIBUTE] ?? null;

        return is_string($service) ? $service : null;
    }

    /**
     * The path and query of a URL.
     */
    private static function target(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return ($path === '' ? '/' : $path).($query === '' ? '' : '?'.urldecode($query));
    }
}
