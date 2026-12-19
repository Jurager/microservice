<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Response as HttpResponse;

/**
 * The response of another service.
 */
class ServiceResponse extends Response
{
    /**
     * Upstream headers describing the connection rather than the response.
     */
    private const array HOP_BY_HOP = ['transfer-encoding', 'connection', 'keep-alive'];

    protected string $service = '';

    /**
     * Wrap a response of Laravel's HTTP client.
     */
    public static function from(Response $response, string $service = ''): static
    {
        $wrapped = new static($response->toPsrResponse());
        $wrapped->transferStats = $response->transferStats;
        $wrapped->service = $service;

        return $wrapped;
    }

    /**
     * The records of the body as models with their relations.
     *
     * @return Collection<int, RemoteModel>
     */
    public function models(): Collection
    {
        return RemoteModel::fromDocument((array) $this->json(), $this->service);
    }

    public function model(): ?RemoteModel
    {
        return $this->models()->first();
    }

    /**
     * The response as one of this application's, with its status, body and headers.
     */
    public function passthrough(): HttpResponse
    {
        $headers = [];

        foreach ($this->headers() as $name => $values) {
            if (! in_array(strtolower($name), self::HOP_BY_HOP, true)) {
                $headers[$name] = implode(', ', $values);
            }
        }

        $headers['Content-Type'] ??= 'application/json';

        return response($this->body(), $this->status(), $headers);
    }
}
