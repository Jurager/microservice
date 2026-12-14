<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Unit;

use DateTimeImmutable;
use Jurager\Microservice\Logs\LogQuery;
use Jurager\Microservice\Logs\LogStore;
use Jurager\Microservice\Logs\LogType;
use Jurager\Microservice\Tests\Fakes\ArrayRedis;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

class LogStoreTest extends TestCase
{
    private ArrayRedis $redis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redis = new ArrayRedis();
    }

    protected function tearDown(): void
    {
        putenv('SERVICE_LOGS_COMPONENT');
        unset($_ENV['SERVICE_LOGS_COMPONENT'], $_SERVER['SERVICE_LOGS_COMPONENT']);

        parent::tearDown();
    }

    private function store(int $maxRecords = 1000): LogStore
    {
        return new LogStore($this->redis, 'default', $maxRecords, ['queue:work' => 'worker', 'schedule:run' => 'scheduler']);
    }

    /** @param  array<string, mixed>  $extra */
    private function record(string $message, string $time, Level $level = Level::Info, array $extra = []): string
    {
        return (string) json_encode([
            'message' => $message,
            'context' => [],
            'level' => $level->value,
            'level_name' => $level->getName(),
            'channel' => 'testing',
            'datetime' => $time,
            'extra' => ['host' => 'pim-worker-1', 'component' => 'worker', ...$extra],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> */
    private function messages(LogQuery $query, ?LogStore $store = null): array
    {
        return array_column(($store ?? $this->store())->read($query)['entries'], 'message');
    }

    public function test_the_newest_records_of_a_type_are_kept_up_to_the_limit(): void
    {
        $store = $this->store(maxRecords: 2);

        foreach (['a', 'b', 'c'] as $second => $message) {
            $store->push(LogType::Queue, $this->record($message, "2026-12-04T10:00:0{$second}+00:00"));
        }

        $this->assertSame(['c', 'b'], $this->messages(new LogQuery(LogType::Queue), $store));
        $this->assertSame([], $this->messages(new LogQuery(LogType::Laravel), $store));
    }

    public function test_an_entry_carries_its_host_and_component_apart_from_the_context(): void
    {
        $this->store()->push(LogType::Laravel, $this->record('Payment declined', '2026-12-04T10:00:00+00:00', Level::Error, ['request_id' => 'r-1']));

        $entry = $this->store()->read(new LogQuery())['entries'][0];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $entry['id']);
        $this->assertSame('error', $entry['level']);
        $this->assertSame('pim-worker-1', $entry['host']);
        $this->assertSame('worker', $entry['component']);
        $this->assertSame(['request_id' => 'r-1'], $entry['extra']);
    }

    public function test_records_are_narrowed_by_level_text_request_and_component(): void
    {
        $store = $this->store();
        $store->push(LogType::Queue, $this->record('Processed App\Jobs\SyncPrices', '2026-12-04T10:00:00+00:00', extra: ['request_id' => 'a1']));
        $store->push(LogType::Queue, $this->record('Заказ оформлен', '2026-12-04T10:00:01+00:00', Level::Warning, ['request_id' => 'b2']));
        $store->push(LogType::Queue, $this->record('Failed App\Jobs\SyncPrices', '2026-12-04T10:00:02+00:00', Level::Error, ['component' => 'listener']));

        $this->assertSame(['Failed App\Jobs\SyncPrices', 'Заказ оформлен'], $this->messages(new LogQuery(LogType::Queue, level: Level::Warning)));
        $this->assertSame(['Failed App\Jobs\SyncPrices', 'Processed App\Jobs\SyncPrices'], $this->messages(new LogQuery(LogType::Queue, search: 'app\jobs\syncprices')));
        $this->assertSame(['Заказ оформлен'], $this->messages(new LogQuery(LogType::Queue, search: 'заказ')));
        $this->assertSame(['Processed App\Jobs\SyncPrices'], $this->messages(new LogQuery(LogType::Queue, requestId: 'a1')));
        $this->assertSame(['Failed App\Jobs\SyncPrices'], $this->messages(new LogQuery(LogType::Queue, component: 'listener')));
    }

    public function test_records_are_read_within_the_time_range_up_to_the_limit(): void
    {
        $store = $this->store();

        foreach (['09', '10', '11', '12'] as $hour) {
            $store->push(LogType::Laravel, $this->record("$hour:00", "2026-12-04T$hour:00:00+00:00"));
        }

        $range = new LogQuery(from: new DateTimeImmutable('2026-12-04T10:00:00+00:00'), to: new DateTimeImmutable('2026-12-04T11:30:00+00:00'));

        $this->assertSame(['11:00', '10:00'], $this->messages($range));
        $this->assertSame(['12:00', '11:00'], $this->messages(new LogQuery(limit: 2)));
        $this->assertTrue($store->read(new LogQuery(limit: 2))['more']);
        $this->assertFalse($store->read(new LogQuery(limit: 4))['more']);
    }

    public function test_reading_on_from_the_last_record_of_another_service_loses_nothing(): void
    {
        $store = $this->store();

        foreach (['a' => '481100', 'b' => '481500', 'c' => '481920'] as $message => $microseconds) {
            $store->push(LogType::Laravel, $this->record($message, "2026-12-04T10:00:00.{$microseconds}+00:00"));
        }

        $last = $store->read(new LogQuery(limit: 1))['entries'][0];
        $older = LogQuery::fromArray(LogQuery::fromArray(['to' => $last['datetime']])->toArray());

        $this->assertSame(['c', 'b', 'a'], $this->messages($older));
    }

    public function test_a_store_that_cannot_be_reached_is_skipped_quietly_when_writing(): void
    {
        $this->redis->down = true;

        $this->store()->push(LogType::Laravel, $this->record('Lost', '2026-12-04T10:00:00+00:00'));

        $this->assertSame([], $this->redis->lists);
    }

    public function test_the_component_is_named_after_the_first_command_of_the_process(): void
    {
        $store = $this->store();

        $this->assertSame('app', $store->origin()['component']);
        $this->assertSame(gethostname(), $store->origin()['host']);

        $store->runs('queue:work');
        $store->runs('scout:import');

        $this->assertSame('worker', $store->origin()['component']);
    }

    public function test_commands_started_by_a_process_keep_its_component(): void
    {
        $this->store()->runs('schedule:run');

        $task = $this->store();
        $task->runs('payments:sync');

        $this->assertSame('scheduler', $task->origin()['component']);
    }

    public function test_a_command_started_on_its_own_is_named_as_it_is(): void
    {
        $store = $this->store();
        $store->runs('migrate');

        $this->assertSame('migrate', $store->origin()['component']);
    }

    public function test_a_query_survives_the_way_through_a_request(): void
    {
        $query = LogQuery::fromArray([
            'type' => 'query',
            'level' => 'WARNING',
            'from' => '2026-12-04T10:00:00+00:00',
            'search' => 'orders',
            'request_id' => 'r-1',
            'component' => 'app',
            'limit' => '5000',
        ]);

        $this->assertSame(LogType::Query, $query->type);
        $this->assertSame(Level::Warning, $query->level);
        $this->assertSame(500, $query->limit);
        $this->assertEquals($query, LogQuery::fromArray($query->toArray()));
        $this->assertEquals(new LogQuery(), LogQuery::fromArray(['type' => 'unknown', 'level' => 'loud', 'from' => 'yesterday-ish']));
    }
}
