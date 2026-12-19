<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jurager\Microservice\Bus\Contracts\MessageHandler;
use Jurager\Microservice\Bus\HandlerDiscovery;
use Jurager\Microservice\Bus\Listener;
use Jurager\Microservice\Tests\TestCase;
use Mockery;

/**
 * Test message handling independently of the AMQP transport.
 */
class ListenerTest extends TestCase
{
    public function test_sync_handler_is_invoked_inline_for_valid_envelope(): void
    {
        FakeSyncHandler::$invocations = [];

        $envelope = $this->envelope('test-service.sync', ['x' => 1]);
        $result = app(Listener::class)->handle(FakeSyncHandler::class, $envelope);

        $this->assertTrue($result);
        $this->assertCount(1, FakeSyncHandler::$invocations);
        $this->assertSame(['x' => 1], FakeSyncHandler::$invocations[0]);
    }

    public function test_should_queue_handler_is_dispatched_to_queue_not_executed_inline(): void
    {
        Bus::fake([FakeQueuedHandler::class]);
        FakeQueuedHandler::$invocations = [];

        $envelope = $this->envelope('test-service.queued', ['site_id' => 7]);
        $result = app(Listener::class)->handle(FakeQueuedHandler::class, $envelope);

        $this->assertTrue($result);
        Bus::assertDispatched(FakeQueuedHandler::class, fn (FakeQueuedHandler $job) => $job->siteId === 7);
        $this->assertCount(0, FakeQueuedHandler::$invocations, 'ShouldQueue handler must not run inline');
    }

    public function test_the_handler_runs_with_the_message_in_the_context(): void
    {
        app(Listener::class)->handle(FakeSyncHandler::class, [
            'id' => '0b5c9f6e-7a2b-4c1d-9e3f-2a1b0c9d8e7f',
            'type' => 'test-service.sync',
            'service' => 'oms',
            'occurred_at' => '2026-11-09T14:30:05+03:00',
            'request_id' => 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8',
            'payload' => [],
        ]);

        $this->assertSame([
            'message_id' => '0b5c9f6e-7a2b-4c1d-9e3f-2a1b0c9d8e7f',
            'message_type' => 'test-service.sync',
            'message_publisher' => 'oms',
            'request_id' => 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8',
            'message_occurred_at' => '2026-11-09T14:30:05+03:00',
        ], Context::all());
    }

    public function test_the_handler_reads_the_time_of_the_fact_from_the_context(): void
    {
        OccurredAtHandler::$received = null;

        $envelope = $this->envelope('test-service.occurred', [], '2026-11-09T14:30:05+03:00');

        $this->assertTrue(app(Listener::class)->handle(OccurredAtHandler::class, $envelope));
        $this->assertSame('2026-11-09T14:30:05+03:00', OccurredAtHandler::$received);
    }

    public function test_rejects_non_messagehandler_class(): void
    {
        Log::shouldReceive('error')->once()->with('Listener: not a MessageHandler', Mockery::any());

        $result = app(Listener::class)->handle(\stdClass::class, ['payload' => []]);

        $this->assertFalse($result);
    }

    public function test_logs_and_returns_false_when_handler_throws(): void
    {
        Log::shouldReceive('error')
            ->once()
            ->with('Listener: handler threw', Mockery::on(
                fn (array $ctx): bool => $ctx['class'] === ThrowingHandler::class && $ctx['error'] === 'boom'
            ));

        $envelope = $this->envelope('test-service.throws', []);
        $result = app(Listener::class)->handle(ThrowingHandler::class, $envelope);

        $this->assertFalse($result);
    }

    public function test_sync_handler_gets_its_dependencies_injected(): void
    {
        InjectedHandler::$received = null;

        $result = app(Listener::class)->handle(InjectedHandler::class, $this->envelope('test-service.injected', []));

        $this->assertTrue($result);
        $this->assertInstanceOf(HandlerDiscovery::class, InjectedHandler::$received);
    }

    private function envelope(string $type, array $payload, ?string $occurredAt = null): array
    {
        return [
            'id' => (string) Str::uuid(),
            'type' => $type,
            'service' => 'test-service',
            'occurred_at' => $occurredAt ?? now()->toIso8601String(),
            'request_id' => null,
            'payload' => $payload,
        ];
    }
}

class FakeSyncHandler implements MessageHandler
{
    /** @var list<array> */
    public static array $invocations = [];

    public function __construct(public readonly array $payload)
    {
    }

    public static function type(): string
    {
        return 'test-service.sync';
    }

    public static function from(array $payload, string $type = ''): static
    {
        return new static($payload);
    }

    public function handle(): void
    {
        self::$invocations[] = $this->payload;
    }
}

class FakeQueuedHandler implements MessageHandler, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var list<int> */
    public static array $invocations = [];

    public function __construct(public readonly int $siteId)
    {
    }

    public static function type(): string
    {
        return 'test-service.queued';
    }

    public static function from(array $payload, string $type = ''): static
    {
        return new static((int) ($payload['site_id'] ?? 0));
    }

    public function handle(): void
    {
        self::$invocations[] = $this->siteId;
    }
}

class ThrowingHandler implements MessageHandler
{
    public function __construct(public readonly array $payload)
    {
    }

    public static function type(): string
    {
        return 'test-service.throws';
    }

    public static function from(array $payload, string $type = ''): static
    {
        return new static($payload);
    }

    public function handle(): void
    {
        throw new \RuntimeException('boom');
    }
}

class InjectedHandler implements MessageHandler
{
    public static ?HandlerDiscovery $received = null;

    public static function type(): string
    {
        return 'test-service.injected';
    }

    public static function from(array $payload, string $type = ''): static
    {
        return new static();
    }

    public function handle(HandlerDiscovery $discovery): void
    {
        self::$received = $discovery;
    }
}

class OccurredAtHandler implements MessageHandler
{
    public static ?string $received = null;

    public static function type(): string
    {
        return 'test-service.occurred';
    }

    public static function from(array $payload, string $type = ''): static
    {
        return new static();
    }

    public function handle(): void
    {
        self::$received = Context::get('message_occurred_at');
    }
}
