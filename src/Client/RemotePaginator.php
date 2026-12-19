<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

/**
 * A page of records of another service.
 *
 * @extends LengthAwarePaginator<int, RemoteModel>
 */
class RemotePaginator extends LengthAwarePaginator
{
    /** @param  array<string, mixed>  $meta  What the service has sent about the page besides its total. */
    public function __construct(mixed $items, int $total, int $perPage, int $currentPage, public array $meta = [])
    {
        parent::__construct($items, $total, $perPage, $currentPage, ['path' => Paginator::resolveCurrentPath()]);
    }
}
