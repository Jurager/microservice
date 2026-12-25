<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Jurager\Microservice\Exceptions\SelfRequestException;
use Jurager\Microservice\Exceptions\ServiceUnavailableException;
use Jurager\Microservice\Tracing\RequestTiming;
use Jurager\Microservice\Tracing\TraceContext;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Send requests to other services through Laravel's HTTP client.
 */
class ServiceClient
{
    /**
     * Request attribute naming the service a request was sent to.
     */
    public const string SERVICE_ATTRIBUTE = 'microservice.service';

    /**
     * Keeps connections open between requests of the process.
     *
     * @var (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null
     */
    private static mixed $handler = null;

    /**
     * @param  string  $name  This service's name: it sends no requests to itself.
     * @param  string  $url  URL of a service, with a `{service}` placeholder for its name.
     * @param  array<string, string|null>  $peers  URLs of services that do not follow the pattern, by name.
     * @param  int  $timeout  Most seconds a request may take, unless it sets its own limit.
     * @param  int  $connectTimeout  Most seconds to wait for a TCP connection.
     * @param  bool  $tracing  Propagate W3C trace context and collect Server-Timing durations.
     */
    public function __construct(
        protected readonly Http $http,
        protected readonly Container $container,
        #[Config('microservice.name', 'app')] protected readonly string $name = 'app',
        #[Config('microservice.url', 'http://{service}')] protected readonly string $url = 'http://{service}',
        #[Config('microservice.peers', [])] protected array $peers = [],
        #[Config('microservice.timeout', 30)] protected readonly int $timeout = 30,
        #[Config('microservice.connect_timeout', 5)] protected readonly int $connectTimeout = 5,
        #[Config('microservice.tracing.enabled', true)] protected readonly bool $tracing = true,
    ) {
    }

    /**
     * Start building a request to the given service.
     */
    public function service(string $name): PendingServiceRequest
    {
        return new PendingServiceRequest($this, $name);
    }

    /**
     * @throws ServiceUnavailableException
     * @throws SelfRequestException
     */
    public function send(PendingServiceRequest $request): ServiceResponse
    {
        $this->assertRemote($request);

        if ($memoized = $this->memo()->get($request)) {
            return $memoized;
        }

        try {
            $response = $this->configure($this->http->createPendingRequest(), $request)
                ->send($request->getMethod(), $this->url($request), $this->options($request));
        } catch (ConnectionException|TransferException $e) {
            throw new ServiceUnavailableException($request->getService(), previous: $e);
        }

        return $this->answered($request, $response);
    }

    /**
     * Send requests concurrently, returning HTTP errors and throwing transport failures.
     *
     * @param  array<string|int, PendingServiceRequest>  $requests
     * @param  int  $concurrency  Most requests in flight at once; zero sends them all at once.
     * @return array<string|int, ServiceResponse>
     *
     * @throws ServiceUnavailableException
     * @throws SelfRequestException
     */
    public function parallel(array $requests, int $concurrency = 0): array
    {
        $responses = [];
        $pending = [];

        foreach ($requests as $key => $request) {
            $this->assertRemote($request);

            if ($memoized = $this->memo()->get($request)) {
                $responses[$key] = $memoized;

                continue;
            }

            $pending[$key] = $request;
        }

        $results = $pending === [] ? [] : $this->http->pool(function (Pool $pool) use ($pending): void {
            foreach ($pending as $key => $request) {
                $this->configure($pool->as((string) $key), $request)
                    ->send($request->getMethod(), $this->url($request), $this->options($request));
            }
        }, max(0, $concurrency));

        $failure = null;

        foreach ($pending as $key => $request) {
            $result = $results[$key] ?? null;

            if (! $result instanceof Response) {
                $failure ??= new ServiceUnavailableException($request->getService(), previous: $result instanceof Throwable ? $result : null);

                continue;
            }

            $responses[$key] = $this->answered($request, $result);
        }

        if ($failure !== null) {
            throw $failure;
        }

        // Keep the order the requests were given in, whichever were memoized.
        return array_replace(array_intersect_key($requests, $responses), $responses);
    }

    /**
     * Forget memoized responses of one service, or of every service.
     */
    public function forgetMemo(?string $service = null): void
    {
        $this->memo()->forget($service);
    }

    /**
     * Reach a service at its own URL from now on, such as a faked service in tests.
     */
    public function usePeer(string $service, string $url): void
    {
        $this->peers[$service] = $url;
    }

    protected function memo(): ResponseMemo
    {
        return $this->container->make(ResponseMemo::class);
    }

    private function assertRemote(PendingServiceRequest $request): void
    {
        if ($request->getService() === $this->name) {
            throw new SelfRequestException($this->name);
        }
    }

    /**
     * Set up Laravel's request for a service request: the connection, timeouts, headers and the body.
     */
    protected function configure(PendingRequest $http, PendingServiceRequest $request): PendingRequest
    {
        $http->setHandler(self::$handler ??= self::handler())
            ->withOptions(['curl' => [
                CURLOPT_MAXLIFETIME_CONN => 30,
                CURLOPT_FRESH_CONNECT => ! $request->isRepeatable(),
            ]])
            ->timeout($request->getTimeout() ?? $this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withHeaders($this->headers($request))
            ->withAttributes([self::SERVICE_ATTRIBUTE => $request->getService()]);

        if (($timing = $this->timing()) !== null) {
            $http->withMiddleware($this->measure($request->getService(), $timing));
        }

        if ($request->getMultipart() !== null) {
            $http->asMultipart();
        } elseif (($body = $request->getBody()) !== null) {
            $http->withBody($body, $request->getContentType());
        }

        return $http;
    }

    /** @return array<string, mixed> */
    protected function options(PendingServiceRequest $request): array
    {
        return $request->getMultipart() !== null ? ['multipart' => $request->getMultipart()] : [];
    }

    protected function url(PendingServiceRequest $request): string
    {
        $service = $request->getService();
        $url = ($this->peers[$service] ?? null) ?: str_replace('{service}', $service, $this->url);

        return rtrim($url, '/').'/'.ltrim($request->target(), '/');
    }

    /** @return array<string, string> */
    protected function headers(PendingServiceRequest $request): array
    {
        $headers = ['Accept' => 'application/json', ...$request->getHeaders()];

        return $this->tracing ? [...TraceContext::headers($this->incoming()), ...$headers] : $headers;
    }

    /**
     * Read the response of an answered request and memoize it.
     */
    private function answered(PendingServiceRequest $request, Response $answer): ServiceResponse
    {
        $response = ServiceResponse::from($answer, $request->getService());

        $this->memo()->remember($request, $response);

        return $response;
    }

    /**
     * Guzzle's handler, where a response cut off mid-body fails like a lost connection.
     */
    private static function handler(): Closure
    {
        $handler = Utils::chooseHandler();

        return static fn (RequestInterface $request, array $options): PromiseInterface => $handler($request, $options)->otherwise(
            static function (mixed $reason): PromiseInterface {
                if ($reason instanceof RequestException && $reason->hasResponse()) {
                    $reason = new ConnectException($reason->getMessage(), $reason->getRequest(), $reason, $reason->getHandlerContext());
                }

                return Create::rejectionFor($reason);
            },
        );
    }

    /**
     * Record the request duration and upstream Server-Timing values.
     */
    private function measure(string $service, RequestTiming $timing): Closure
    {
        return static fn (callable $handler): Closure => static function (RequestInterface $psr, array $options) use ($handler, $service, $timing): PromiseInterface {
            $started = hrtime(true);

            return $handler($psr, $options)->then(
                static function (ResponseInterface $response) use ($timing, $service, $started): ResponseInterface {
                    $timing->add('http_'.$service, (hrtime(true) - $started) / 1e6);
                    $timing->upstream($service, $response->getHeaderLine('Server-Timing'));

                    return $response;
                },
                static function (mixed $reason) use ($timing, $service, $started): PromiseInterface {
                    $timing->add('http_'.$service, (hrtime(true) - $started) / 1e6);

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function timing(): ?RequestTiming
    {
        $timing = $this->container->make(RequestTiming::class);

        return $timing->enabled() ? $timing : null;
    }

    /**
     * The request being served, when there is one.
     */
    private function incoming(): ?Request
    {
        return $this->container->bound('request') ? $this->container->make('request') : null;
    }
}
