<?php

declare(strict_types=1);

namespace Jurager\Microservice\Events;

use Illuminate\Foundation\Events\Dispatchable;

class MessagePublished
{
    use Dispatchable;

    public function __construct(
        public readonly string $type,
        public readonly string $id,
    ) {
    }
}
