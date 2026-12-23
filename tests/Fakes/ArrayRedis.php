<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Fakes;

use Illuminate\Contracts\Redis\Factory;
use RuntimeException;

/**
 * Redis lists and hashes kept in memory, as much as the log store uses.
 */
final class ArrayRedis implements Factory
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    /** @var array<string, array<string, string>> */
    public array $hashes = [];

    public bool $down = false;

    public function connection($name = null): self
    {
        if ($this->down) {
            throw new RuntimeException('Connection refused');
        }

        return $this;
    }

    /** @return list<mixed> The result of every command. */
    public function pipeline(callable $callback): array
    {
        $pipe = new class($this)
        {
            /** @var list<mixed> */
            public array $results = [];

            public function __construct(private readonly ArrayRedis $redis)
            {
            }

            public function __call(string $command, array $arguments): void
            {
                $this->results[] = $this->redis->{$command}(...$arguments);
            }
        };

        $callback($pipe);

        return $pipe->results;
    }

    public function hincrby(string $key, string $field, int $by): int
    {
        $this->hashes[$key][$field] = (string) ((int) ($this->hashes[$key][$field] ?? 0) + $by);

        return (int) $this->hashes[$key][$field];
    }

    public function hset(string $key, string $field, string $value): int
    {
        $this->hashes[$key][$field] = $value;

        return 1;
    }

    /** @return array<string, string> */
    public function hgetall(string $key): array
    {
        return $this->hashes[$key] ?? [];
    }

    public function expire(string $key, int $seconds): bool
    {
        return true;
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
