<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Fakes;

use Illuminate\Contracts\Redis\Factory;
use RuntimeException;

/**
 * Redis lists kept in memory, as much as the log store uses.
 */
final class ArrayRedis implements Factory
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    public bool $down = false;

    public function connection($name = null): self
    {
        if ($this->down) {
            throw new RuntimeException('Connection refused');
        }

        return $this;
    }

    public function pipeline(callable $callback): void
    {
        $callback($this);
    }

    public function lpush(string $key, string ...$values): int
    {
        $this->lists[$key] = [...array_reverse($values), ...($this->lists[$key] ?? [])];

        return count($this->lists[$key]);
    }

    public function ltrim(string $key, int $start, int $stop): bool
    {
        $this->lists[$key] = array_slice($this->lists[$key] ?? [], $start, $stop - $start + 1);

        return true;
    }

    /** @return list<string> */
    public function lrange(string $key, int $start, int $stop): array
    {
        return array_slice($this->lists[$key] ?? [], $start, $stop < 0 ? null : $stop - $start + 1);
    }
}
