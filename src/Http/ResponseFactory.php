<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\ResponseFactory as LaravelResponseFactory;
use Override;

/**
 * Make response()->json(), and so every resource, answer with the bridge extension: in frames to clients that accept them.
 */
class ResponseFactory extends LaravelResponseFactory
{
    #[Override]
    public function json($data = [], $status = 200, array $headers = [], $options = 0): JsonResponse
    {
        $framed = str_contains((string) request()->header('Accept'), BridgeResponse::FRAME);

        return new BridgeResponse($data, $status, $headers, $options, framed: $framed);
    }
}
