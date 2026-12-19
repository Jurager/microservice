<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Jurager\Microservice\Tracing\RequestTiming;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enrich the log context and expose request timings through Server-Timing.
 */
class LogContext
{
    /**
     * W3C Trace Context header format (version 00).
     */
    private const string TRACEPARENT_PATTERN =
        '/^00-(?<trace>[0-9a-f]{32})-(?<parent>[0-9a-f]{16})-[0-9a-f]{2}$/';

    public function __construct(private readonly RequestTiming $timing)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);

        $this->timing->flush();
        $this->addContext($request);

        $response = $next($request);

        if ($this->timing->enabled()) {
            $this->addServerTiming($response, $startedAt);
        }

        return $response;
    }

    /**
     * Share request identifiers and route information with the logger.
     */
    private function addContext(Request $request): void
    {
        Context::add(array_filter([
            'request_id' => $this->requestId($request),
            'trace_id' => $this->traceId($request),
            'http_method' => $request->method(),
            'http_route' => $request->route()?->uri(),
        ]));
    }

    /**
     * Append application timings without overwriting existing metrics.
     */
    private function addServerTiming(Response $response, int $startedAt): void
    {
        $duration = (hrtime(true) - $startedAt) / 1_000_000;

        $this->timing->add('app_total', $duration);

        $existing = $response->headers->get('Server-Timing');
        $metrics = $this->timing->header();

        $response->headers->set(
            'Server-Timing',
            $existing ? $existing.', '.$metrics : $metrics,
        );
    }

    /**
     * Reuse a valid request ID or generate a new one.
     */
    private function requestId(Request $request): string
    {
        $requestId = $request->header('X-Request-Id');

        if (is_string($requestId) && Str::isUuid($requestId)) {
            return $requestId;
        }

        return (string) Str::uuid();
    }

    /**
     * Extract the trace ID from a valid traceparent header.
     */
    private function traceId(Request $request): ?string
    {
        $traceparent = $request->header('traceparent');

        if (! is_string($traceparent)) {
            return null;
        }

        if (! preg_match(self::TRACEPARENT_PATTERN, $traceparent, $matches)) {
            return null;
        }

        // The specification forbids all-zero trace and parent IDs.
        if ($matches['trace'] === str_repeat('0', 32)) {
            return null;
        }

        if ($matches['parent'] === str_repeat('0', 16)) {
            return null;
        }

        return $matches['trace'];
    }
}
