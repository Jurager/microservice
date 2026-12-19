<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

/**
 * Cache responses by service for the current request or job.
 */
class ResponseMemo
{
    /** @var array<string, array<string, ServiceResponse>> */
    private array $responses = [];

    public function get(PendingServiceRequest $request): ?ServiceResponse
    {
        $key = $this->key($request);

        if ($key === null) {
            return null;
        }

        return $this->responses[$request->getService()][$key] ?? null;
    }

    /**
     * Cache successful reads and invalidate a service's cached responses after a write.
     */
    public function remember(PendingServiceRequest $request, ServiceResponse $response): void
    {
        if (! $response->successful()) {
            return;
        }

        $service = $request->getService();

        if (! $request->isSafe()) {
            $this->forget($service);

            return;
        }

        $key = $this->key($request);

        if ($key !== null) {
            $this->responses[$service][$key] = $response;
        }
    }

    public function forget(?string $service = null): void
    {
        if ($service === null) {
            $this->responses = [];

            return;
        }

        unset($this->responses[$service]);
    }

    /**
     * Build a key within a service, or return null if the response cannot be reused.
     */
    private function key(PendingServiceRequest $request): ?string
    {
        if (! $request->shouldMemoize()) {
            return null;
        }

        // Header order and the casing of header names do not affect the key.
        $headers = array_change_key_case($request->getHeaders());
        ksort($headers);

        return md5(implode('|', [
            $request->getMethod(),
            $request->target(),
            json_encode($headers),
            $request->getBody() ?? '',
        ]));
    }
}
