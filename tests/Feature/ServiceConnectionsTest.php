<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Jurager\Microservice\Client\PendingServiceRequest;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Exceptions\ServiceUnavailableException;
use Jurager\Microservice\Tests\TestCase;

class ServiceConnectionsTest extends TestCase
{
    /** @var resource */
    private mixed $server;

    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = proc_open([PHP_BINARY, __DIR__.'/../Fakes/keep-alive-server.php'], [1 => ['pipe', 'w']], $this->pipes);

        config(['microservice.url' => 'http://'.trim((string) fgets($this->pipes[1]))]);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);

        parent::tearDown();
    }

    private function request(string $method, string $path): PendingServiceRequest
    {
        return $this->app->make(ServiceClient::class)->service('oms')->{$method}($path);
    }

    private function connection(string $method, string $path): int
    {
        return $this->request($method, $path)->send()->json('connection');
    }

    public function test_requests_share_a_connection_even_across_clients(): void
    {
        $first = $this->connection('get', '/orders');
        $this->app->forgetInstance(ServiceClient::class);

        $this->assertSame($first, $this->connection('get', '/payments'));
        $this->assertSame($first, $this->request('post', '/totals')->idempotent()->send()->json('connection'));
    }

    public function test_parallel_requests_share_the_connections_of_earlier_ones(): void
    {
        $run = fn (string $suffix): array => array_map(
            static fn ($response): int => $response->json('connection'),
            $this->app->make(ServiceClient::class)->parallel([
                $this->request('get', "/orders/{$suffix}"),
                $this->request('get', "/payments/{$suffix}"),
            ]),
        );

        $first = $run('1');

        $this->assertCount(2, array_unique($first));
        $this->assertEqualsCanonicalizing($first, $run('2'));
    }

    public function test_a_write_opens_a_connection_of_its_own_so_curl_never_repeats_it(): void
    {
        $this->connection('get', '/orders');

        try {
            $this->request('post', '/break')->send();
            $this->fail('The broken write was answered.');
        } catch (ServiceUnavailableException) {
            $this->assertSame(['GET /orders', 'POST /break'], $this->request('get', '/log')->send()->json());
        }
    }

    public function test_a_response_cut_off_mid_body_is_a_transport_failure_whatever_its_status(): void
    {
        foreach ([200, 404, 500] as $status) {
            try {
                $this->request('get', "/cut/{$status}")->withoutThrowing()->send();
                $this->fail("The response cut off with status {$status} was returned.");
            } catch (ServiceUnavailableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_parallel_requests_fail_on_a_response_cut_off_mid_body(): void
    {
        $this->expectException(ServiceUnavailableException::class);

        $this->app->make(ServiceClient::class)->parallel([
            $this->request('get', '/orders'),
            $this->request('get', '/cut/200'),
        ]);
    }

    public function test_chunked_reads_fail_on_a_response_cut_off_mid_body(): void
    {
        $this->expectException(ServiceUnavailableException::class);

        $this->request('get', '/cut/200')->chunk([1], static fn (PendingServiceRequest $request): PendingServiceRequest => $request);
    }
}
