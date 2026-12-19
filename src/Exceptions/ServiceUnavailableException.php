<?php

declare(strict_types=1);

namespace Jurager\Microservice\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ServiceUnavailableException extends HttpException
{
    public function __construct(public readonly string $service, ?Throwable $previous = null)
    {
        parent::__construct(502, "Service [$service] is unavailable.", $previous);
    }

    /** @return array{upstream_service: string, http_status: int} */
    public function context(): array
    {
        return [
            'upstream_service' => $this->service,
            'http_status' => $this->getStatusCode(),
        ];
    }
}
