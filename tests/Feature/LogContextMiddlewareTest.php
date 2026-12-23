<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Facades\Microservice;
use Jurager\Microservice\Http\Middleware\LogContext;
use Jurager\Microservice\Tests\TestCase;
use Jurager\Microservice\Tracing\RequestTiming;

class LogContextMiddlewareTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('/test/endpoint', fn () => response()->json(Context::all()))->middleware(LogContext::class);

        $router->get('/test/queues', function () {
            ContextProbe::dispatch();

            return response()->json(['ok' => true]);
        })->middleware(LogContext::class);
        $router->get('/test/calls', function (ServiceClient $client) {
            $client->service('oms')->get('/orders')->send();
            $client->service('mms')->get('/discounts')->send();

            return response()->json(Context::all());
        })->middleware(LogContext::class);
        $router->get('/test/timed', function (RequestTiming $timing) {
            $timing->add('report', 12.5);

            return response()->json(['ok' => true]);
        })->middleware(LogContext::class);
    }

    /** Hit the route with the given headers and read the Context it ran with. */
    private function captureLoggedContext(array $headers = []): array
    {
        return $this->getJson('/test/endpoint', $headers)->assertOk()->json();
    }

    public function test_the_context_travels_with_the_jobs_the_request_queues(): void
    {
        Queue::fake();

        $this->getJson('/test/queues', ['X-Request-Id' => 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8'])->assertOk();

        Queue::assertPushed(ContextProbe::class);
        $this->assertSame('a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8', Context::get('request_id'));
    }

    public function test_nothing_of_the_context_outlives_the_request(): void
    {
        $this->getJson('/test/endpoint', ['X-Request-Id' => 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8']);

        // What Octane and the queue worker do between requests and jobs.
        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstances();

        $this->assertNull(Context::get('request_id'));
    }

    public function test_uses_incoming_request_id(): void
    {
        $context = $this->captureLoggedContext(['X-Request-Id' => 'a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8']);

        $this->assertSame('a1a2a3a4-b1b2-c1c2-d1d2-d3d4d5d6d7d8', $context['request_id']);
    }

    public function test_logs_the_http_method_and_route_without_the_query_string(): void
    {
        $context = $this->getJson('/test/endpoint?token=private')->assertOk()->json();

        $this->assertSame('GET', $context['http_method']);
        $this->assertSame('test/endpoint', $context['http_route']);
        $this->assertStringNotContainsString('private', json_encode($context));
    }

    public function test_generates_request_id_when_missing(): void
    {
        $context = $this->captureLoggedContext();

        $this->assertTrue(Str::isUuid($context['request_id']));
    }

    public function test_replaces_a_malformed_request_id(): void
    {
        $injected = "not-a-uuid\n[2026-01-01] production.ERROR: forged line";

        $context = $this->captureLoggedContext(['X-Request-Id' => $injected]);

        $this->assertNotSame($injected, $context['request_id']);
        $this->assertTrue(Str::isUuid($context['request_id']));
    }

    public function test_extracts_trace_id_from_traceparent(): void
    {
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $traceparent = "00-$traceId-00f067aa0ba902b7-01";

        $context = $this->captureLoggedContext(['traceparent' => $traceparent]);

        $this->assertSame($traceId, $context['trace_id']);
    }

    public function test_starts_a_trace_without_traceparent(): void
    {
        $context = $this->captureLoggedContext();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $context['trace_id']);
    }

    public function test_replaces_a_malformed_traceparent(): void
    {
        $context = $this->captureLoggedContext(['traceparent' => '00-not-a-trace-id-01']);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $context['trace_id']);
    }

    public function test_every_service_the_request_calls_gets_the_trace_it_logs(): void
    {
        Microservice::fake(['oms' => ['GET /orders' => []], 'mms' => ['GET /discounts' => []]]);

        $traceId = $this->getJson('/test/calls')->assertOk()->json('trace_id');

        $this->assertSame([$traceId, $traceId], $this->calledTraces());
    }

    public function test_calls_outside_a_request_share_a_trace(): void
    {
        Microservice::fake(['oms' => ['GET /orders' => []], 'mms' => ['GET /discounts' => []]]);

        $client = $this->app->make(ServiceClient::class);
        $client->service('oms')->get('/orders')->send();
        $client->service('mms')->get('/discounts')->send();

        $this->assertSame([Context::get('trace_id'), Context::get('trace_id')], $this->calledTraces());
    }

    /** @return list<string> The trace ID each called service received. */
    private function calledTraces(): array
    {
        return Http::recorded()->map(static fn (array $call): string => explode('-', $call[0]->header('traceparent')[0])[1])->all();
    }

    public function test_timings_reach_the_response_and_do_not_leak_into_another_request(): void
    {
        $response = $this->getJson('/test/timed')->assertOk();
        $header = $response->headers->get('Server-Timing');
        $this->assertStringContainsString('report;dur=12.500', $header);
        $this->assertStringContainsString('app_total;dur=', $header);

        $next = $this->getJson('/test/endpoint')->assertOk();
        $this->assertStringNotContainsString('report', $next->headers->get('Server-Timing'));
    }

    public function test_response_timings_can_be_disabled(): void
    {
        config(['microservice.tracing.timings' => false]);

        $this->getJson('/test/timed')->assertOk()->assertHeaderMissing('Server-Timing');
    }
}

class ContextProbe implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
    }
}
