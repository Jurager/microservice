<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Unit;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jurager\Microservice\Bus\Connection;
use Jurager\Microservice\Bus\MessageBus;
use Jurager\Microservice\Tests\TestCase;
use Mockery;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use Psr\Log\LoggerInterface;

class MessageBusTest extends TestCase
{
    public function test_publish_sends_the_envelope_to_the_topic_exchange(): void
    {
        config()->set('microservice.name', 'sfm');

        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('basic_publish')
            ->once()
            ->withArgs(function (AMQPMessage $msg, string $exchange, string $routingKey): bool {
                $envelope = json_decode($msg->getBody(), true);

                return $exchange === 'events'
                    && $routingKey === 'sfm.site.updated'
                    && $msg->get('content_type') === 'application/json'
                    && array_keys($envelope) === ['id', 'type', 'service', 'occurred_at', 'request_id', 'payload']
                    && $envelope['type'] === 'sfm.site.updated'
                    && $envelope['service'] === 'sfm'
                    && $envelope['payload'] === ['site_id' => 1];
            });

        $this->bindChannel($channel);

        app(MessageBus::class)->publish('sfm.site.updated', ['site_id' => 1]);
    }

    public function test_publish_is_noop_when_bus_disabled(): void
    {
        config()->set('microservice.bus.enabled', false);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldNotReceive('channel');
        $this->app->instance(Connection::class, $connection);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('debug')->once();
        $this->app->instance(LoggerInterface::class, $logger);

        app(MessageBus::class)->publish('test', ['x' => 1]);

        $this->addToAssertionCount(1);
    }

    public function test_publish_logs_error_on_exception(): void
    {
        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('basic_publish')->andThrow(new \RuntimeException('AMQP down'));

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('channel')->andReturn($channel);
        $connection->shouldReceive('exchange')->andReturn('events');
        $connection->shouldReceive('close')->once();
        $this->app->instance(Connection::class, $connection);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with('MessageBus: failed to publish', Mockery::on(
                fn (array $ctx): bool => $ctx['type'] === 'test-service.site.deleted' && $ctx['error'] === 'AMQP down'
            ));
        $this->app->instance(LoggerInterface::class, $logger);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AMQP down');

        app(MessageBus::class)->publish('test-service.site.deleted', []);
    }

    /** Publish one event and return the envelope that reached the broker. */
    private function published(string $type = 'test-service.site.updated', array $payload = ['site_id' => 1], ?callable $around = null, ?\DateTimeInterface $occurredAt = null): ?array
    {
        $captured = null;
        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('basic_publish')->andReturnUsing(function (AMQPMessage $msg) use (&$captured): void {
            $captured = [...json_decode($msg->getBody(), true), '_message_id' => $msg->get('message_id')];
        });
        $channel->shouldReceive('wait_for_pending_acks_returns');

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('channel')->andReturn($channel);
        $connection->shouldReceive('exchange')->andReturn('events');
        $this->app->instance(Connection::class, $connection);
        $this->app->forgetInstance(MessageBus::class);

        $publish = fn () => app(MessageBus::class)->publish($type, $payload, $occurredAt);
        $around !== null ? $around($publish) : $publish();

        return $captured;
    }

    public function test_every_envelope_carries_an_id_of_its_own(): void
    {
        $envelope = $this->published();

        $this->assertTrue(Str::isUuid($envelope['id']));
        $this->assertSame($envelope['id'], $envelope['_message_id']);
        $this->assertNotSame($envelope['id'], $this->published()['id']);
    }

    public function test_the_request_id_comes_from_the_context(): void
    {
        Context::add('request_id', 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8');

        $this->assertSame('a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8', $this->published()['request_id']);
    }

    public function test_the_envelope_carries_the_given_time_of_the_fact(): void
    {
        $envelope = $this->published(occurredAt: new \DateTimeImmutable('2026-11-09 14:30:05', new \DateTimeZone('Europe/Moscow')));

        $this->assertSame('2026-11-09T14:30:05+03:00', $envelope['occurred_at']);
    }

    public function test_without_a_given_time_the_envelope_carries_now(): void
    {
        $this->travelTo('2026-11-10 09:00:00');

        $this->assertSame(now()->toIso8601String(), $this->published()['occurred_at']);
    }

    public function test_inside_a_transaction_the_event_is_published_once_it_commits(): void
    {
        $this->assertNull($this->published(around: function (callable $publish): void {
            try {
                DB::transaction(function () use ($publish): void {
                    $publish();

                    throw new \RuntimeException('rolled back');
                });
            } catch (\RuntimeException) {
            }
        }), 'Work that was rolled back publishes nothing.');

        $this->assertNotNull($this->published(around: fn (callable $publish) => DB::transaction($publish)));
    }

    private function bindChannel(AMQPChannel $channel): void
    {
        // A publish is only complete once the broker has accounted for it.
        $channel->shouldReceive('wait_for_pending_acks_returns')->once();

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('channel')->andReturn($channel);
        $connection->shouldReceive('exchange')->andReturn('events');

        $this->app->instance(Connection::class, $connection);
    }
}
