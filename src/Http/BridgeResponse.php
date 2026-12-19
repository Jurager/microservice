<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use JsonSerializable;
use Override;
use Symfony\Component\HttpFoundation\Request;

/**
 * A response written by the bridge extension: a binary frame for clients that accept it, JSON for everyone else.
 */
class BridgeResponse extends JsonResponse
{
    public const string FRAME = 'application/vnd.bridge';

    public function __construct($data = null, $status = 200, $headers = [], $options = 0, $json = false, private readonly bool $framed = false)
    {
        parent::__construct($data, $status, $headers, $options, $json);
    }

    /**
     * The content type of the JSON that a frame stands for, or null when the header names something else.
     */
    public static function typeOfFrame(string $header): ?string
    {
        return str_starts_with($header, self::FRAME) ? trim(explode('type=', $header, 2)[1] ?? 'application/json', '"') : null;
    }

    #[Override]
    public function setData($data = []): static
    {
        // Only PHP knows its options of writing JSON.
        if (! $this->framed && $this->encodingOptions !== 0) {
            return parent::setData($data);
        }

        $this->original = $data;
        $data = $data instanceof Arrayable && ! $data instanceof JsonSerializable ? $data->toArray() : $data;
        $this->data = $this->framed ? \Bridge\encode($data) : \Bridge\json($data);

        return $this->update();
    }

    #[Override]
    public function getData($assoc = false, $depth = 512): mixed
    {
        return $this->framed ? \Bridge\decode($this->data) : parent::getData($assoc, $depth);
    }

    /**
     * Name the frame last: resources of Laravel set the type of their JSON.
     */
    #[Override]
    public function prepare(Request $request): static
    {
        $type = (string) $this->headers->get('Content-Type');

        if ($this->framed && self::typeOfFrame($type) === null) {
            $this->headers->set('Content-Type', self::FRAME.'; type="'.$type.'"');
        }

        return parent::prepare($request);
    }
}
