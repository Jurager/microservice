<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tracing;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * W3C Trace Context of a request: every service it reaches logs the same trace ID.
 */
final class TraceContext
{
    private const string TRACE_ENV = 'SERVICE_TRACE_ID';

    /**
     * W3C Trace Context header format (version 00).
     */
    private const string TRACEPARENT_PATTERN =
        '/^00-(?<trace>[0-9a-f]{32})-(?<parent>[0-9a-f]{16})-(?<flags>[0-9a-f]{2})$/';

    /**
     * Continue the trace in the called service, starting one when there is none.
     *
     * @return array<string, string>
     */
    public static function headers(?Request $incoming): array
    {
        $traceId = Context::remember('trace_id', static fn (): string => self::traceId($incoming));
        $spanId = bin2hex(random_bytes(8));
        $flags = self::parse($incoming)['flags'] ?? '00';

        $headers = ['traceparent' => "00-$traceId-$spanId-$flags"];

        $tracestate = $incoming?->header('tracestate');

        if (is_string($tracestate) && $tracestate !== '') {
            $headers['tracestate'] = $tracestate;
        }

        return $headers;
    }

    /**
     * Start a trace that the processes launched from here continue.
     */
    public static function start(): void
    {
        $traceId = self::traceId(null);

        Context::add('trace_id', $traceId);
        putenv(self::TRACE_ENV.'='.$traceId);

        $_ENV[self::TRACE_ENV] = $traceId;
        $_SERVER[self::TRACE_ENV] = $traceId;
    }

    /**
     * Continue the trace of the process that launched this one.
     */
    public static function inherit(): void
    {
        $traceId = getenv(self::TRACE_ENV);

        if (is_string($traceId) && $traceId !== '') {
            Context::add('trace_id', $traceId);
        }
    }

    /**
     * Get the trace ID of the incoming request or generate a new one.
     */
    public static function traceId(?Request $incoming): string
    {
        return self::parse($incoming)['trace'] ?? bin2hex(random_bytes(16));
    }

    /**
     * Read a valid traceparent header.
     *
     * @return array{trace: string, flags: string}|null
     */
    private static function parse(?Request $incoming): ?array
    {
        $traceparent = $incoming?->header('traceparent');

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

        return ['trace' => $matches['trace'], 'flags' => $matches['flags']];
    }
}
