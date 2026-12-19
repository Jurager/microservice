<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Response as HttpResponse;
use Jurager\Microservice\Http\BridgeResponse;
use Override;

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

    /** The frame of the bridge extension the body came in, if it did. */
    private ?string $frame = null;

    /** The body of a frame as JSON. */
    private ?string $text = null;

    /**
     * Wrap a response of Laravel's HTTP client.
     */
    public static function from(Response $response, string $service = ''): static
    {
        $psr = $response->toPsrResponse();
        $type = BridgeResponse::typeOfFrame($psr->getHeaderLine('Content-Type'));

        // The headers are those of the JSON the frame stands for, and its length is not known yet.
        $wrapped = new static($type === null ? $psr : $psr->withHeader('Content-Type', $type)->withoutHeader('Content-Length'));
        $wrapped->transferStats = $response->transferStats;
        $wrapped->service = $service;
        $wrapped->frame = $type === null ? null : (string) $psr->getBody();

        return $wrapped;
    }

    /**
     * The body as JSON, be it sent as JSON or in a frame.
     */
    #[Override]
    public function body(): string
    {
        return $this->frame === null ? parent::body() : $this->text ??= \Bridge\transcode($this->frame);
    }

    #[Override]
    public function json($key = null, $default = null, $flags = null): mixed
    {
        if ($this->frame === null) {
            return parent::json($key, $default, $flags);
        }

        $this->decoded ??= \Bridge\decode($this->frame);

        return $key === null ? $this->decoded : data_get($this->decoded, $key, $default);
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
