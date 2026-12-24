<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http\Middleware;

use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Jurager\Microservice\Exceptions\DuplicateRequestException;
use Jurager\Microservice\Exceptions\InvalidCacheStateException;
use Jurager\Microservice\Exceptions\InvalidRequestIdException;
use Jurager\Microservice\Tracing\RequestId;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Prevent duplicate requests by replaying previously successful responses.
 */
class Idempotency
{
    /**
     * Headers that should never be replayed.
     */
    private const array VOLATILE_HEADERS = ['date', 'set-cookie'];

    /**
     * @param  int  $ttl  Response cache lifetime in seconds.
     * @param  int  $lockTimeout  Lock lifetime in seconds.
     * @param  int  $maxBodySize  Maximum response size in bytes, or zero for unlimited.
     */
    public function __construct(
        private readonly Cache $cache,
        #[Config('microservice.idempotency.ttl', 86400)]
        private readonly int $ttl = 86400,
        #[Config('microservice.idempotency.lock_timeout', 10)]
        private readonly int $lockTimeout = 10,
        #[Config('microservice.idempotency.max_body_size', 1048576)]
        private readonly int $maxBodySize = 1048576,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $request->hasHeader('X-Request-Id')) {
            return $next($request);
        }

        $requestId = (string) $request->header('X-Request-Id');

        if (! Str::isUuid($requestId)) {
            throw new InvalidRequestIdException($requestId);
        }

        $key = $this->key($request, $requestId);
        $cached = $this->cachedResponse($key);

        if ($cached !== null) {
            return $cached;
        }

        $lock = $this->lock($key);

        if (! $lock->get()) {
            // The concurrent request may have already completed.
            return $this->cachedResponse($key) ?? throw new DuplicateRequestException();
        }

        try {
            // Another request may have populated the cache before we acquired the lock.
            return $this->cachedResponse($key) ?? $this->process($request, $next, $key);
        } finally {
            $lock->release();
        }
    }

    /**
     * Process the request and cache successful responses.
     */
    protected function process(Request $request, Closure $next, string $key): Response
    {
        $response = $next($request);

        if ($response->isSuccessful()) {
            $this->store($key, $response);
        }

        return $response;
    }

    /**
     * Scope the cache key to the request method, path, original ID and the authenticated user.
     */
    protected function key(Request $request, string $requestId): string
    {
        $signature = sprintf(
            '%s /%s %s',
            $request->method(),
            ltrim($request->path(), '/'),
            RequestId::original($requestId),
        );

        $user = $request->user()?->getAuthIdentifier();

        // A response is never replayed to another user who learned the request ID.
        if ($user !== null) {
            $signature .= ' user:'.$user;
        }

        return 'microservice:idempotency:'.sha1($signature);
    }

    /**
     * Create a lock for the given request.
     */
    protected function lock(string $key): Lock
    {
        if ($this->lockTimeout <= 0) {
            throw new InvalidCacheStateException(
                'Idempotency lock_timeout must be greater than 0.'
            );
        }

        return $this->cache->lock($key.':lock', $this->lockTimeout);
    }

    /**
     * Restore a cached response if available.
     */
    protected function cachedResponse(string $key): ?Response
    {
        $data = $this->cache->get($key);

        return $data !== null ? $this->replay($data) : null;
    }

    /**
     * Store the response for subsequent requests.
     */
    protected function store(string $key, Response $response): void
    {
        if ($response instanceof StreamedResponse) {
            return;
        }

        $content = $response->getContent();

        if (! is_string($content)) {
            return;
        }

        if ($this->maxBodySize > 0 && strlen($content) > $this->maxBodySize) {
            return;
        }

        $headers = array_diff_key(
            $response->headers->all(),
            array_flip(self::VOLATILE_HEADERS),
        );

        $this->cache->put($key, [
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'content' => $content,
        ], $this->ttl);
    }

    /**
     * Rebuild the original response from cached data.
     */
    protected function replay(mixed $data): Response
    {
        if (
            ! is_array($data)
            || ! isset($data['status'])
            || ! is_string($data['content'] ?? null)
        ) {
            throw new InvalidCacheStateException();
        }

        return response($data['content'], $data['status'])
            ->withHeaders($data['headers'] ?? [])
            ->header('X-Idempotency-Cache-Hit', 'true');
    }
}
