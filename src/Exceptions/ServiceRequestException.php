<?php

declare(strict_types=1);

namespace Jurager\Microservice\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A non-successful response received from another service.
 */
class ServiceRequestException extends HttpException
{
    /**
     * Upstream statuses that say nothing about the client's own request.
     */
    private const array NOT_THE_CLIENTS = [401, 407];

    /**
     * @param  int  $status  The status the service answered with.
     * @param  array<string, mixed>  $body  The decoded answer of the service.
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $body = [],
        public readonly ?string $service = null,
    ) {
        parent::__construct(
            self::statusFor($status),
            $message ?: ($service !== null ? "Service [$service] request failed with status $status." : "Service request failed with status $status."),
        );
    }

    /**
     * The status the client is answered with for an upstream status.
     */
    public static function statusFor(int $status): int
    {
        return $status >= 500 || in_array($status, self::NOT_THE_CLIENTS, true) ? 502 : $status;
    }

    /**
     * Answer the client as the service did, unless the failure is not the client's to see.
     */
    public function render(): ?JsonResponse
    {
        return $this->body !== [] && $this->getStatusCode() === $this->status ? new JsonResponse($this->body, $this->status) : null;
    }

    /** @return array{upstream_service: string|null, upstream_status: int, http_status: int} */
    public function context(): array
    {
        return [
            'upstream_service' => $this->service,
            'upstream_status' => $this->status,
            'http_status' => $this->getStatusCode(),
        ];
    }
}
