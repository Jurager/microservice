<?php

declare(strict_types=1);

namespace Jurager\Microservice\Events;

use Illuminate\Foundation\Events\Dispatchable;

class MessageHandled
{
    use Dispatchable;

    /**
     * @param  bool  $queued  The handler was queued as a job rather than run at once.
     * @param  bool  $handled  False when the handler failed and the message was rejected.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $handler,
        public readonly bool $queued,
        public readonly int $milliseconds,
        public readonly bool $handled,
    ) {
    }
}
