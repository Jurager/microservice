<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Response as HttpResponse;
use Jurager\Microservice\Http\BridgeResponse;
use Override;

/**
 * Wrap an upstream HTTP response and expose Bridge frames as JSON.
 */
class ServiceResponse extends Response
{
    private const array HOP_BY_HOP = ['transfer-encoding', 'connection', 'keep-alive'];

    protected string $service = '';

    private ?string $frame = null;

    private ?string $jsonBody = null;

    public static function from(Response $response, string $service = ''): static
    {
        $psr = $response->toPsrResponse();
        $contentType = BridgeResponse::typeOfFrame($psr->getHeaderLine('Content-Type'));
        $frame = null;

        if ($contentType !== null) {
            $frame = (string) $psr->getBody();

            // The original length describes the binary frame, not the JSON body.
            $psr = $psr
                ->withHeader('Content-Type', $contentType)
                ->withoutHeader('Content-Length');
        }

        $wrapped = new static($psr);
        $wrapped->transferStats = $response->transferStats;
        $wrapped->service = $service;
        $wrapped->frame = $frame;

        return $wrapped;
    }

    /**
     * Transcode the frame only when the JSON string is requested.
     */
    #[Override]
    public function body(): string
    {
        if ($this->frame === null) {
            return parent::body();
        }

        return $this->jsonBody ??= \Bridge\transcode($this->frame);
    }

    /**
     * Decode frames directly without building an intermediate JSON string.
     */
    #[Override]
    public function json($key = null, $default = null, $flags = null): mixed
    {
        if ($this->frame === null) {
            return parent::json($key, $default, $flags);
        }

        $this->decoded ??= \Bridge\decode($this->frame);

        if ($key === null) {
            return $this->decoded;
        }

        return data_get($this->decoded, $key, $default);
    }

    /** @return Collection<int, RemoteModel> */
    public function models(): Collection
    {
        return RemoteModel::fromDocument((array) $this->json(), $this->service);
    }

    public function model(): ?RemoteModel
    {
        return $this->models()->first();
    }

    public function passthrough(): HttpResponse
    {
        $headers = $this->passthroughHeaders();

        return response($this->body(), $this->status(), $headers);
    }

    /** @return array<string, string> */
    private function passthroughHeaders(): array
    {
        $headers = [];

        foreach ($this->headers() as $name => $values) {
            if (in_array(strtolower($name), self::HOP_BY_HOP, true)) {
                continue;
            }

            $headers[$name] = implode(', ', $values);
        }

        $headers['Content-Type'] ??= 'application/json';

        return $headers;
    }
}
