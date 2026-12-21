<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Response as HttpResponse;

/**
 * Wrap an upstream HTTP response to read its documents as models or pass it on.
 */
class ServiceResponse extends Response
{
    private const array HOP_BY_HOP = ['transfer-encoding', 'connection', 'keep-alive'];

    protected string $service = '';

    public static function from(Response $response, string $service = ''): static
    {
        $wrapped = new static($response->toPsrResponse());
        $wrapped->transferStats = $response->transferStats;
        $wrapped->service = $service;

        return $wrapped;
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
