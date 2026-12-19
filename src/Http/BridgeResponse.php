<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use JsonSerializable;
use Override;
use Symfony\Component\HttpFoundation\Request;

/**
 * Encodes response data as JSON or a binary Bridge frame.
 */
class BridgeResponse extends JsonResponse
{
    public const string FRAME = 'application/vnd.bridge';

    public function __construct(
        $data = null,
        $status = 200,
        $headers = [],
        $options = 0,
        $json = false,
        private readonly bool $framed = false,
    ) {
        parent::__construct($data, $status, $headers, $options, $json);
    }

    /**
     * Get the original content type from a Bridge frame header.
     */
    public static function typeOfFrame(string $header): ?string
    {
        if (! str_starts_with($header, self::FRAME)) {
            return null;
        }

        $type = explode('type=', $header, 2)[1] ?? 'application/json';

        return trim($type, '"');
    }

    #[Override]
    public function setData($data = []): static
    {
        // Delegate custom JSON encoding options to Laravel.
        if (! $this->framed && $this->encodingOptions !== 0) {
            return parent::setData($data);
        }

        $this->original = $data;

        // Prefer JSON serialization when both interfaces are implemented.
        if ($data instanceof Arrayable && ! $data instanceof JsonSerializable) {
            $data = $data->toArray();
        }

        $this->data = $this->framed
            ? \Bridge\encode($data)
            : \Bridge\json($data);

        return $this->update();
    }

    #[Override]
    public function getData($assoc = false, $depth = 512): mixed
    {
        return $this->framed
            ? \Bridge\decode($this->data)
            : parent::getData($assoc, $depth);
    }

    #[Override]
    public function prepare(Request $request): static
    {
        // Laravel resources may override the content type before preparation.
        if ($this->framed) {
            $this->prepareFrameHeaders();
        }

        return parent::prepare($request);
    }

    /**
     * Preserve the original content type in the Bridge frame header.
     */
    private function prepareFrameHeaders(): void
    {
        $contentType = (string) $this->headers->get('Content-Type');

        if (self::typeOfFrame($contentType) !== null) {
            return;
        }

        $this->headers->set('Content-Type', sprintf(
            '%s; type="%s"',
            self::FRAME,
            $contentType,
        ));
    }
}
