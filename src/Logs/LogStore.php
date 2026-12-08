<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use DateTimeImmutable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Redis\Factory as Redis;
use Throwable;

/**
 * The latest log records of the service, kept in Redis as one list per type.
 */
class LogStore
{
    private readonly string $host;

    private ?string $component;

    /**
     * @param  int  $maxRecords  Records kept for each type.
     * @param  array<string, string>  $components  The component of the processes each command starts.
     */
    public function __construct(
        private readonly Redis $redis,
        #[Config('microservice.logs.connection', 'default')] private readonly string $connection = 'default',
        #[Config('microservice.logs.max_records', 1000)] private readonly int $maxRecords = 1000,
        #[Config('microservice.logs.components', [])] private readonly array $components = [],
    ) {
        $this->host = (string) gethostname();
        $this->component = getenv('SERVICE_LOGS_COMPONENT') ?: null;
    }

    /**
     * Keep a record, dropping the oldest of its type beyond the limit.
     */
    public function push(LogType $type, string $record): void
    {
        $key = self::key($type);

        try {
            $this->redis->connection($this->connection)->pipeline(function ($pipe) use ($key, $record): void {
                $pipe->lpush($key, $record);
                $pipe->ltrim($key, 0, $this->maxRecords - 1);
            });
        } catch (Throwable) {
            // A record that cannot be kept must not fail the request or job that logs.
        }
    }

    /**
     * Records matching the query, newest first, and whether older ones were left out.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     */
    public function read(LogQuery $query): array
    {
        $search = $query->search === null ? null : substr((string) json_encode($query->search, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
        $entries = [];

        foreach ((array) $this->redis->connection($this->connection)->lrange(self::key($query->type), 0, -1) as $line) {
            if (! is_string($line)
                || ($search !== null && mb_stripos($line, $search) === false)
                || ($query->requestId !== null && ! str_contains($line, $query->requestId))) {
                continue;
            }

            $record = json_decode($line, true);

            if (! is_array($record)) {
                continue;
            }

            $time = self::time($record);

            if ($query->from !== null && $time !== null && $time < $query->from) {
                break;
            }

            if (! self::matches($record, $time, $query)) {
                continue;
            }

            if (count($entries) === $query->limit) {
                return ['entries' => $entries, 'more' => true];
            }

            $extra = (array) ($record['extra'] ?? []);

            $entries[] = [
                'id' => substr(md5($line), 0, 16),
                'datetime' => $record['datetime'] ?? null,
                'level' => strtolower((string) ($record['level_name'] ?? '')),
                'message' => $record['message'] ?? '',
                'context' => $record['context'] ?? [],
                'extra' => array_diff_key($extra, ['host' => true, 'component' => true]),
                'host' => $extra['host'] ?? null,
                'component' => $extra['component'] ?? null,
            ];
        }

        return ['entries' => $entries, 'more' => false];
    }

    /**
     * The host and the component of this process, added to every record.
     *
     * @return array{host: string, component: string}
     */
    public function origin(): array
    {
        return ['host' => $this->host, 'component' => $this->component ?? 'app'];
    }

    /**
     * Name the component of this process after the first command it runs. The commands the
     * process starts, such as scheduled tasks, inherit the name from its environment.
     */
    public function runs(string $command): void
    {
        if ($this->component !== null) {
            return;
        }

        $this->component = $this->components[$command] ?? $command;

        putenv("SERVICE_LOGS_COMPONENT={$this->component}");
        $_ENV['SERVICE_LOGS_COMPONENT'] = $_SERVER['SERVICE_LOGS_COMPONENT'] = $this->component;
    }

    private static function key(LogType $type): string
    {
        return 'microservice:logs:'.$type->value;
    }

    /** @param  array<string, mixed>  $record */
    private static function matches(array $record, ?DateTimeImmutable $time, LogQuery $query): bool
    {
        if ($query->level !== null && (int) ($record['level'] ?? 0) < $query->level->value) {
            return false;
        }

        if ($query->to !== null && $time !== null && $time > $query->to) {
            return false;
        }

        if ($query->component !== null && ($record['extra']['component'] ?? null) !== $query->component) {
            return false;
        }

        return $query->requestId === null || ($record['extra']['request_id'] ?? null) === $query->requestId;
    }

    /** @param  array<string, mixed>  $record */
    private static function time(array $record): ?DateTimeImmutable
    {
        try {
            return is_string($record['datetime'] ?? null) ? new DateTimeImmutable($record['datetime']) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
