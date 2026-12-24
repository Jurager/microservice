<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Events\MessageHandled;
use Jurager\Microservice\Events\MessagePublished;
use Jurager\Microservice\Exceptions\ServiceRequestException;
use Jurager\Microservice\Facades\Microservice;
use Jurager\Microservice\Logs\LogChannels;
use Jurager\Microservice\Logs\LogQuery;
use Jurager\Microservice\Logs\LogStore;
use Jurager\Microservice\Logs\LogType;
use Jurager\Microservice\Logs\Recorder;
use Jurager\Microservice\Logs\ServiceLogs;
use Jurager\Microservice\Tests\Fakes\ArrayRedis;
use Jurager\Microservice\Tests\TestCase;
use Jurager\Microservice\Tracing\TraceContext;
use Mockery;
use Monolog\Level;
use Pdo\Sqlite;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Keep the latest log records of the service in Redis, readable by type.
 */
class LogsTest extends TestCase
{
    private ArrayRedis $redis;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('microservice.logs.enabled', true);
        $app['config']->set('microservice.logs.level', 'debug');
        $app['config']->set('microservice.manifest.services', ['mms', 'oms']);
        $app['config']->set('logging.default', 'stack');
        $app['config']->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['null']]);

        $app->instance(Redis::class, $this->redis = new ArrayRedis());
    }

    protected function tearDown(): void
    {
        foreach (['SERVICE_LOGS_COMPONENT', 'SERVICE_TRACE_ID'] as $variable) {
            putenv($variable);
            unset($_ENV[$variable], $_SERVER[$variable]);
        }

        parent::tearDown();
    }

    /** @return list<array<string, mixed>> The records of the type, oldest first. */
    private function records(LogType $type): array
    {
        $key = 'microservice:logs:'.$type->value;
        $lines = [...($this->redis->lists[$key] ?? []), ...($this->redis->lists["$key:problems"] ?? [])];
        $records = array_map(static fn (string $line): array => json_decode($line, true), $lines);

        usort($records, static fn (array $a, array $b): int => $a['datetime'] <=> $b['datetime']);

        return $records;
    }

    private function job(): Job
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn('App\Jobs\SyncPrices');
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('attempts')->andReturn(1);
        $job->shouldReceive('payload')->andReturn([]);

        return $job;
    }

    /** A database that takes 120 ms to connect to, with pause() to slow a query down. */
    private function useSlowDatabase(): void
    {
        config(['database.connections.slow' => ['driver' => 'sqlite', 'database' => ':memory:', 'name' => 'slow'], 'database.default' => 'slow']);

        DB::extend('slow', static fn (array $config): SQLiteConnection => new SQLiteConnection(static function (): Sqlite {
            usleep(120_000);

            $pdo = new Sqlite('sqlite::memory:');
            $pdo->createFunction('pause', static fn (int $milliseconds) => usleep($milliseconds * 1000));

            return $pdo;
        }, ':memory:', '', $config));
    }

    /** Fail a call to mms and log its exception, with the answer mms gives about its own log. */
    private function failCall(mixed $logs): void
    {
        Context::add('trace_id', 'trace-1');

        Microservice::fake(['mms' => [
            'POST /v1/discounts/calculate' => Http::response([], 500),
            'GET /microservice/logs' => $logs,
        ]]);

        try {
            $this->app->make(ServiceClient::class)->service('mms')->post('/v1/discounts/calculate')->send();
        } catch (ServiceRequestException $e) {
            Log::error($e->getMessage(), [...$e->context(), 'exception' => $e]);
        }
    }

    /** @return array<string, mixed> The latest record of this service, as a gateway reads it. */
    private function readLatest(LogType $type): array
    {
        return $this->app->make(ServiceLogs::class)->read('test-service', new LogQuery($type))['entries'][0];
    }

    public function test_the_application_log_is_kept_with_its_context_and_origin(): void
    {
        Context::add('request_id', 'r-1');

        Log::error('Payment declined', ['order' => 5]);

        $records = $this->records(LogType::Laravel);

        $this->assertSame(['microservice', 'null'], config('logging.channels.stack.channels'));
        $this->assertCount(1, $records);
        $this->assertSame('Payment declined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
        $this->assertSame(['order' => 5], $records[0]['context']);
        $this->assertSame(['request_id' => 'r-1', 'host' => gethostname(), 'component' => 'app'], $records[0]['extra']);
    }

    public function test_queries_are_debug_messages_and_slow_ones_warnings(): void
    {
        Event::dispatch(new QueryExecuted('select * from orders', [], 250.0, DB::connection()));
        DB::select('select ? as answer', [42]);

        $records = $this->records(LogType::Query);

        $this->assertSame(['Slow query, 250 ms: select * from orders', 'select 42 as answer'], array_column($records, 'message'));
        $this->assertSame(['WARNING', 'DEBUG'], array_column($records, 'level_name'));
        $this->assertSame(250.0, $records[0]['context']['time']);
    }

    public function test_opening_the_connection_does_not_make_a_query_slow(): void
    {
        $this->useSlowDatabase();

        DB::select('select pause(10)');

        $record = $this->records(LogType::Query)[0];

        $this->assertSame('DEBUG', $record['level_name']);
        $this->assertGreaterThanOrEqual(10, $record['context']['time']);
        $this->assertLessThan(100, $record['context']['time']);
        $this->assertGreaterThanOrEqual(120, $record['context']['connect_time']);
    }

    public function test_a_connection_opened_before_the_query_is_not_deducted_from_it(): void
    {
        $this->useSlowDatabase();

        DB::transaction(static fn (): array => DB::select('select pause(110)'));

        $record = $this->records(LogType::Query)[0];

        $this->assertSame('WARNING', $record['level_name']);
        $this->assertGreaterThanOrEqual(110, $record['context']['time']);
        $this->assertArrayNotHasKey('connect_time', $record['context']);
    }

    public function test_above_debug_only_slow_queries_are_kept(): void
    {
        $channels = new LogChannels($this->app->make(LogStore::class), $this->app, enabled: true, level: 'info');
        (new Recorder($channels))->subscribe($events = new Dispatcher($this->app));

        $events->dispatch(new QueryExecuted('select 1', [], 3.0, DB::connection()));
        $events->dispatch(new QueryExecuted('select 2', [], 300.0, DB::connection()));

        $this->assertSame(['Slow query, 300 ms: select 2'], array_column($this->records(LogType::Query), 'message'));
    }

    public function test_queries_are_kept_without_their_values_when_asked(): void
    {
        $channels = new LogChannels($this->app->make(LogStore::class), $this->app, enabled: true, level: 'debug');
        (new Recorder($channels, queryBindings: false))->subscribe($events = new Dispatcher($this->app));

        $events->dispatch(new QueryExecuted('select * from users where phone = ?', ['+77011234567'], 3.0, DB::connection()));

        $record = $this->records(LogType::Query)[0];

        $this->assertSame('select * from users where phone = ?', $record['message']);
        $this->assertArrayNotHasKey('bindings', $record['context']);
    }

    public function test_jobs_are_kept_with_their_outcome(): void
    {
        $job = $this->job();

        Event::dispatch(new JobProcessing('redis', $job));
        Event::dispatch(new JobProcessed('redis', $job));
        Event::dispatch(new JobFailed('redis', $job, new RuntimeException('Price list is gone')));

        $records = $this->records(LogType::Queue);

        $this->assertMatchesRegularExpression('/^Processed App\\\\Jobs\\\\SyncPrices, \d+ ms$/', $records[0]['message']);
        $this->assertSame('Failed App\Jobs\SyncPrices', $records[1]['message']);
        $this->assertSame(['queue' => 'default', 'connection' => 'redis', 'attempts' => 1], array_slice($records[0]['context'], 0, 3));
        $this->assertIsFloat($records[0]['context']['time']);
        $this->assertSame('ERROR', $records[1]['level_name']);
        $this->assertStringContainsString('Price list is gone', json_encode($records[1]['context']['exception']));
    }

    public function test_scheduled_tasks_are_kept_with_their_outcome(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $command = $schedule->command('prices:sync --all')->everyFiveMinutes();
        $callback = $schedule->call(static fn () => null)->name('Clean up')->hourly();

        Event::dispatch(new ScheduledTaskFinished($command, 0.5));
        $this->failTask($command);
        Event::dispatch(new ScheduledTaskFailed($callback, new RuntimeException('Disk is full')));

        $records = $this->records(LogType::Schedule);

        $this->assertSame(['Finished prices:sync --all, 500 ms', 'Failed prices:sync --all, 250 ms', 'Failed Clean up'], array_column($records, 'message'));
        $this->assertSame(['INFO', 'ERROR', 'ERROR'], array_column($records, 'level_name'));
        $this->assertSame(['expression' => '*/5 * * * *', 'exit_code' => 1, 'time' => 250.0], $records[1]['context']);
        $this->assertSame('Disk is full', $records[2]['context']['exception']['message']);
    }

    public function test_a_failed_task_is_read_with_the_error_of_its_command(): void
    {
        $task = $this->app->make(Schedule::class)->command('prices:sync');

        Event::dispatch(new ScheduledTaskStarting($task));
        Context::flush();

        // What the package does when the command boots in a process of its own.
        TraceContext::inherit();
        Log::error('Price list is gone', ['exception' => new RuntimeException('Price list is gone')]);

        $this->failTask($task);
        Log::error('An unrelated failure');

        $this->assertSame(['Price list is gone', 'An unrelated failure'], array_column($this->records(LogType::Laravel), 'message'));

        $exception = $this->readLatest(LogType::Schedule)['context']['exception'];

        $this->assertSame(['test-service', RuntimeException::class, 'Price list is gone'], [$exception['service'], $exception['class'], $exception['message']]);
    }

    /** Report a command that exited with an error the way the scheduler does. */
    private function failTask(ScheduledTask $task): void
    {
        $task->exitCode = 1;
        $exception = new RuntimeException("Scheduled command [$task->command] failed with exit code [1].");

        Event::dispatch(new ScheduledTaskFinished($task, 0.25));
        Event::dispatch(new ScheduledTaskFailed($task, $exception, 0.25));
        Log::error($exception->getMessage(), ['exception' => $exception]);
    }

    public function test_calls_to_other_services_are_kept_and_other_requests_are_not(): void
    {
        config(['microservice.url' => 'http://{service}:8000']);

        Http::fake(['oms:8000/*' => Http::response(['data' => []]), 'example.com/*' => Http::response('ok')]);

        $client = $this->app->make(ServiceClient::class);
        $client->service('oms')->get('/api/orders')->withQueryParameters(['filter' => ['id' => 5]])->send();
        $client->service('oms')->get('/microservice/manifest')->send();
        Http::get('http://example.com/ping');

        $records = $this->records(LogType::Microservice);

        $this->assertCount(1, $records);
        $this->assertSame('GET oms /api/orders 200', $records[0]['message']);
        $this->assertSame('DEBUG', $records[0]['level_name']);
        $this->assertSame(['service' => 'oms', 'status' => 200, 'time' => null, 'query' => 'filter[id]=5'], $records[0]['context']);
    }

    public function test_published_and_handled_events_are_kept(): void
    {
        Event::dispatch(new MessagePublished('pim.product.updated', 'id-1'));
        Event::dispatch(new MessageHandled('sfm.site.updated', 'App\Jobs\ForgetStorefront', true, 3, true));
        Event::dispatch(new MessageHandled('sfm.site.updated', 'App\Handlers\SiteUpdated', false, 1, false));

        $records = $this->records(LogType::Microservice);

        $this->assertSame([
            'Published pim.product.updated',
            'Handled sfm.site.updated → App\Jobs\ForgetStorefront',
            'Failed sfm.site.updated → App\Handlers\SiteUpdated',
        ], array_column($records, 'message'));
        $this->assertSame(['INFO', 'INFO', 'ERROR'], array_column($records, 'level_name'));
        $this->assertSame(['handler' => 'App\Jobs\ForgetStorefront', 'queued' => true, 'time' => 3], $records[1]['context']);
    }

    public function test_the_command_of_a_process_names_its_component(): void
    {
        Event::dispatch(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput()));
        Event::dispatch(new CommandStarting('scout:import', new ArrayInput([]), new NullOutput()));

        Log::warning('Slow import');

        $this->assertSame('worker', $this->records(LogType::Laravel)[0]['extra']['component']);
    }

    public function test_peers_read_the_records_through_the_internal_route(): void
    {
        Log::warning('Stock is low');
        Log::error('Payment declined');

        $this->get('/microservice/logs?type=laravel&level=error')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.message', 'Payment declined')
            ->assertJsonPath('entries.0.component', 'app')
            ->assertJsonPath('more', false);
    }

    public function test_records_are_read_by_trace(): void
    {
        foreach (['trace-1', 'trace-2', 'trace-3'] as $traceId) {
            Context::add('trace_id', $traceId);
            Log::error("Failed in $traceId");
        }

        $this->get('/microservice/logs?trace_id=trace-1,trace-3')
            ->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0.message', 'Failed in trace-3')
            ->assertJsonPath('entries.1.message', 'Failed in trace-1');
    }

    public function test_a_failed_call_is_read_with_the_error_of_the_called_service(): void
    {
        $error = static fn (string $traceId, int $secondsAgo, string $message): array => [
            'id' => $message,
            'datetime' => now()->subSeconds($secondsAgo)->format('Y-m-d\TH:i:s.uP'),
            'level' => 'error',
            'message' => $message,
            'context' => ['exception' => ['class' => 'PDOException', 'message' => $message]],
            'extra' => ['trace_id' => $traceId],
        ];

        $this->failCall(['entries' => [
            $error('trace-2', 0, 'Another request'),
            $error('trace-1', 1, 'Too many connections'),
            $error('trace-1', 60, 'An earlier call'),
        ]]);

        $cause = ['service' => 'mms', 'class' => 'PDOException', 'message' => 'Too many connections'];

        $this->assertSame($cause, $this->readLatest(LogType::Microservice)['context']['exception']);

        $exception = $this->readLatest(LogType::Laravel)['context']['exception'];

        $this->assertSame(ServiceRequestException::class, $exception['class']);
        $this->assertSame($cause, $exception['previous']);

        Microservice::assertSent(static fn (Request $request): bool => $request->url() === 'http://mms.test/microservice/logs?level=error&trace_id=trace-1&limit=500');
    }

    public function test_every_service_is_read_at_once_without_the_unreachable_ones(): void
    {
        Log::error('Payment declined');

        Microservice::fake([
            'mms' => ['GET /microservice/logs' => new ConnectException('refused', new PsrRequest('GET', 'http://mms.test/microservice/logs'))],
            'oms' => ['GET /microservice/logs' => ['entries' => [
                ['id' => 'a1', 'datetime' => now()->addSecond()->toIso8601String(), 'message' => 'Order failed'],
                ['id' => 'a2', 'datetime' => now()->subMinute()->toIso8601String(), 'message' => 'Order is locked'],
            ], 'more' => false]],
        ]);

        $result = $this->app->make(ServiceLogs::class)->read(null, new LogQuery(level: Level::Error, limit: 2));

        $this->assertSame([['oms', 'Order failed'], ['test-service', 'Payment declined']], array_map(static fn (array $entry): array => [$entry['service'], $entry['message']], $result['entries']));
        $this->assertTrue($result['more']);
        $this->assertSame(['mms'], $result['unavailable']);
        $this->assertSame([], $this->records(LogType::Microservice));
    }

    public function test_a_failed_call_is_read_when_the_called_service_is_unreachable(): void
    {
        $this->failCall(new ConnectException('refused', new PsrRequest('GET', 'http://mms.test/microservice/logs')));

        $record = $this->readLatest(LogType::Microservice);

        $this->assertSame('POST mms /v1/discounts/calculate 500', $record['message']);
        $this->assertArrayNotHasKey('exception', $record['context']);
    }

    public function test_the_records_of_this_service_are_read_here_and_of_others_through_their_route(): void
    {
        Log::error('Payment declined');

        Microservice::fake(['oms' => ['GET /microservice/logs' => ['entries' => [['id' => 'a1', 'message' => 'Order failed']], 'more' => true]]]);

        $logs = $this->app->make(ServiceLogs::class);

        $this->assertSame('Payment declined', $logs->read('test-service', new LogQuery())['entries'][0]['message']);
        $this->assertSame(['entries' => [['service' => 'oms', 'id' => 'a1', 'message' => 'Order failed']], 'more' => true, 'unavailable' => []], $logs->read('oms', new LogQuery(LogType::Queue, Level::Error, traceIds: ['trace-1', 'trace-2'], limit: 20)));

        Microservice::assertSent(static fn (Request $request): bool => $request->url() === 'http://oms.test/microservice/logs?type=queue&level=error&trace_id=trace-1%2Ctrace-2&limit=20');
    }
}
