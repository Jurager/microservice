<?php

declare(strict_types=1);

namespace Jurager\Microservice\Queue;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;

/**
 * Maintain a heartbeat file so liveness probes can detect stalled queue workers.
 *
 * Laravel's timeout handler may be delayed while PHP is blocked inside a native
 * call, such as a database query waiting for a lock.
 */
final class WorkerHeartbeat
{
    private int $lastBeat = 0;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * Update the heartbeat before each queue poll and when a job starts.
     */
    public function subscribe(Dispatcher $events): void
    {
        // Returning false from a Looping listener would pause the worker.
        $events->listen([Looping::class, JobProcessing::class], $this->beat(...));
    }

    /**
     * Update the heartbeat file at most once per second.
     */
    public function beat(): void
    {
        $now = time();

        if ($now === $this->lastBeat) {
            return;
        }

        touch($this->path);

        $this->lastBeat = $now;
    }
}
