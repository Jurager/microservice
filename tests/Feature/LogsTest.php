<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Database\Events\QueryExecuted;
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
use Illuminate\Testing\TestResponse;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Events\MessageHandled;
use Jurager\Microservice\Events\MessagePublished;
use Jurager\Microservice\Facades\Microservice;
use Jurager\Microservice\Logs\LogChannels;
use Jurager\Microservice\Logs\LogQuery;
use Jurager\Microservice\Logs\LogStore;
use Jurager\Microservice\Logs\LogType;
use Jurager\Microservice\Logs\Recorder;
use Jurager\Microservice\Logs\ServiceLogs;
use Jurager\Microservice\Signing\Signer;
use Jurager\Microservice\Tests\Fakes\ArrayRedis;
use Jurager\Microservice\Tests\TestCase;
use Mockery;
use Monolog\Level;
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
        $app['config']->set('logging.default', 'stack');
        $app['config']->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['null']]);

        $app->instance(Redis::class, $this->redis = new ArrayRedis());
    }

    protected function tearDown(): void
    {
        putenv('SERVICE_LOGS_COMPONENT');
        unset($_ENV['SERVICE_LOGS_COMPONENT'], $_SERVER['SERVICE_LOGS_COMPONENT']);

        parent::tearDown();
    }

    /** @return list<array<string, mixed>> The records of the type, oldest first. */
    private function records(LogType $type): array
    {
        return array_reverse(array_map(static fn (string $line): array => json_decode($line, true), $this->redis->lists['microservice:logs:'.$type->value] ?? []));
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

    private function signedGet(string $target): TestResponse
    {
        $signer = $this->app->make(Signer::class);
        $timestamp = (string) time();

        return $this->get($target, [
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signer->sign('GET', $target, $timestamp),
            'X-Service-Name' => 'test-service',
            'X-Service-Cert' => $signer->certificate(),
        ]);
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
        DB::select('select ? as answer', [42]);
        Event::dispatch(new QueryExecuted('select * from orders', [], 250.0, DB::connection()));

        $records = $this->records(LogType::Query);

        $this->assertSame(['select 42 as answer', 'select * from orders'], array_column($records, 'message'));
        $this->assertSame(['DEBUG', 'WARNING'], array_column($records, 'level_name'));
        $this->assertSame(250.0, $records[1]['context']['time']);
    }

    public function test_above_debug_only_slow_queries_are_kept(): void
    {
        $channels = new LogChannels($this->app->make(LogStore::class), $this->app, enabled: true, level: 'info');
        (new Recorder($channels))->subscribe($events = new Dispatcher($this->app));

        $events->dispatch(new QueryExecuted('select 1', [], 3.0, DB::connection()));
        $events->dispatch(new QueryExecuted('select 2', [], 300.0, DB::connection()));

        $this->assertSame(['select 2'], array_column($this->records(LogType::Query), 'message'));
    }

    public function test_jobs_are_kept_with_their_outcome(): void
    {
        $job = $this->job();

        Event::dispatch(new JobProcessing('redis', $job));
        Event::dispatch(new JobProcessed('redis', $job));
        Event::dispatch(new JobFailed('redis', $job, new RuntimeException('Price list is gone')));

        $records = $this->records(LogType::Queue);

        $this->assertSame(['Processed App\Jobs\SyncPrices', 'Failed App\Jobs\SyncPrices'], array_column($records, 'message'));
        $this->assertSame(['queue' => 'default', 'connection' => 'redis', 'attempts' => 1], array_slice($records[0]['context'], 0, 3));
        $this->assertIsFloat($records[0]['context']['time']);
        $this->assertSame('ERROR', $records[1]['level_name']);
        $this->assertStringContainsString('Price list is gone', json_encode($records[1]['context']['exception']));
    }

    public function test_scheduled_tasks_are_kept_with_their_outcome(): void
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyFiveMinutes();

        Event::dispatch(new ScheduledTaskFinished($task, 0.5));
        $task->exitCode = 1;
        Event::dispatch(new ScheduledTaskFinished($task, 0.25));
        Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('Boom')));

        $records = $this->records(LogType::Schedule);

        $this->assertSame(['INFO', 'ERROR', 'ERROR'], array_column($records, 'level_name'));
        $this->assertStringStartsWith('Finished ', $records[0]['message']);
        $this->assertSame(['expression' => '*/5 * * * *', 'exit_code' => null, 'time' => 500.0], $records[0]['context']);
        $this->assertStringStartsWith('Failed ', $records[2]['message']);
    }

    public function test_calls_to_other_services_are_kept_and_other_requests_are_not(): void
    {
        config(['microservice.discovery.pattern' => 'http://{service}:8000']);

        Http::fake(['oms:8000/*' => Http::response(['data' => []]), 'example.com/*' => Http::response('ok')]);

        $this->app->make(ServiceClient::class)->service('oms')->get('/api/orders')->withQueryParameters(['filter' => ['id' => 5]])->send();
        Http::get('http://example.com/ping');

        $records = $this->records(LogType::Microservice);

        $this->assertCount(1, $records);
        $this->assertSame('GET oms /api/orders?filter[id]=5 200', $records[0]['message']);
        $this->assertSame('DEBUG', $records[0]['level_name']);
        $this->assertSame(['service' => 'oms', 'status' => 200], array_slice($records[0]['context'], 0, 2));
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

        $this->signedGet('/microservice/logs?type=laravel&level=error')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.message', 'Payment declined')
            ->assertJsonPath('entries.0.component', 'app')
            ->assertJsonPath('more', false);

        $this->app['config']->set('microservice.signing.enabled', true);

        $this->get('/microservice/logs')->assertStatus(401);
    }

    public function test_the_records_of_this_service_are_read_here_and_of_others_through_their_route(): void
    {
        Log::error('Payment declined');

        Microservice::fake(['oms' => ['GET /microservice/logs' => ['entries' => [['id' => 'a1', 'message' => 'Order failed']], 'more' => true]]]);

        $logs = $this->app->make(ServiceLogs::class);

        $this->assertSame('Payment declined', $logs->read('test-service', new LogQuery())['entries'][0]['message']);
        $this->assertSame(['entries' => [['id' => 'a1', 'message' => 'Order failed']], 'more' => true], $logs->read('oms', new LogQuery(LogType::Queue, Level::Error, limit: 20)));

        Microservice::assertSent(static fn (Request $request): bool => $request->url() === 'http://oms.test/microservice/logs?type=queue&level=error&limit=20');
    }
}
