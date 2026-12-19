<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\ResponseFactory as LaravelResponseFactory;
use Illuminate\Support\Facades\Http;
use Jurager\Microservice\Facades\Microservice;
use Jurager\Microservice\Http\BridgeResponse;
use Jurager\Microservice\Http\Middleware\Idempotency;
use Jurager\Microservice\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('bridge')]
class BridgeTest extends TestCase
{
    private const string BOTH = 'application/json, '.BridgeResponse::FRAME;

    private const string FRAME = BridgeResponse::FRAME.'; type="application/vnd.api+json"';

    private const array DOCUMENT = ['data' => ['type' => 'product', 'id' => '1', 'attributes' => ['name' => 'Товар', 'price' => 10.5]]];

    protected function defineRoutes($router): void
    {
        $answer = static fn () => response()->json(self::DOCUMENT, 201, ['Content-Type' => 'application/vnd.api+json']);

        $router->get('/products', $answer);
        $router->post('/products', $answer)->middleware(Idempotency::class);
    }

    protected function withoutBridge($app): void
    {
        $app['config']->set('microservice.bridge', false);
    }

    public function test_a_client_that_accepts_frames_is_answered_with_a_frame(): void
    {
        $response = $this->get('/products', ['Accept' => self::BOTH]);

        $response->assertCreated()->assertHeader('Content-Type', self::FRAME);
        $this->assertSame(self::DOCUMENT, \Bridge\decode($response->getContent()));
    }

    public function test_everyone_else_is_answered_with_json(): void
    {
        $response = $this->get('/products', ['Accept' => 'application/json']);

        $response->assertCreated()->assertHeader('Content-Type', 'application/vnd.api+json')->assertExactJson(self::DOCUMENT);
        $this->assertStringContainsString('Товар', $response->getContent());
    }

    public function test_a_repeated_request_is_answered_with_the_same_frame(): void
    {
        $headers = ['Accept' => self::BOTH, 'X-Request-Id' => '8f14e45f-ceea-467f-9f0e-0a1b2c3d4e5f'];
        $first = $this->post('/products', [], $headers);

        $this->post('/products', [], $headers)
            ->assertCreated()
            ->assertHeader('X-Idempotency-Cache-Hit', 'true')
            ->assertHeader('Content-Type', self::FRAME)
            ->assertContent($first->getContent());
    }

    public function test_a_frame_is_read_as_the_json_it_stands_for(): void
    {
        $document = [...self::DOCUMENT, 'meta' => ['total' => 1, 'facets' => (object) []]];
        $frame = \Bridge\encode($document);
        $fake = Microservice::fake(['catalog' => ['GET /v1/products/1' => Http::response($frame, headers: ['Content-Type' => self::FRAME, 'Content-Length' => (string) strlen($frame)])]]);

        $response = Microservice::service('catalog')->get('/v1/products/1')->send();

        $fake->assertSent(fn (Request $request): bool => $request->header('Accept') === [self::BOTH]);
        $this->assertSame('Товар', $response->model()->name);
        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('application/vnd.api+json', $response->header('Content-Type'));
        $this->assertSame(json_encode($document, JSON_UNESCAPED_UNICODE), $response->body());
        $this->assertSame($response->body(), $response->passthrough()->getContent());
        $this->assertSame('application/vnd.api+json', $response->passthrough()->headers->get('Content-Type'));
        $this->assertFalse($response->passthrough()->headers->has('Content-Length'));
    }

    #[DefineEnvironment('withoutBridge')]
    public function test_the_extension_can_be_left_unused(): void
    {
        $fake = Microservice::fake(['catalog' => ['GET /v1/products/1' => self::DOCUMENT]]);
        Microservice::service('catalog')->get('/v1/products/1')->model();

        $this->assertSame(LaravelResponseFactory::class, $this->app->make(ResponseFactory::class)::class);
        $fake->assertSent(fn (Request $request): bool => $request->header('Accept') === ['application/json']);
    }
}
