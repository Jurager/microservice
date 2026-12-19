<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use DateTimeImmutable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Redis\Factory as Redis;
use Throwable;

/**
 * Store recent log records in Redis, grouped by type.
 */
class LogStore
{
    private const string COMPONENT_ENV = 'SERVICE_LOGS_COMPONENT';

    private readonly string $host;

    private ?string $component;

    /**
     * @param  int  $maxRecords  Maximum number of records per log type.
     * @param  array<string, string>  $components  Component names mapped by command.
     */
    public function __construct(
        private readonly Redis $redis,
        #[Config('microservice.logs.connection', 'default')]
        private readonly string $connection = 'default',
        #[Config('microservice.logs.max_records', 1000)]
        private readonly int $maxRecords = 1000,
        #[Config('microservice.logs.components', [])]
        private readonly array $components = [],
    ) {
        $this->host = (string) gethostname();
        $this->component = getenv(self::COMPONENT_ENV) ?: null;
    }

    /**
     * Prepend a record and discard older entries beyond the retention limit.
     */
    public function push(LogType $type, string $record): void
    {
        $key = self::key($type);

        try {
            $connection = $this->redis->connection($this->connection);

            $connection->pipeline(function ($pipe) use ($key, $record): void {
                $pipe->lpush($key, $record);
                $pipe->ltrim($key, 0, $this->maxRecords - 1);
            });
        } catch (Throwable) {
            // Logging failures must not interrupt the current request or job.
        }
    }

    /**
     * Retrieve matching log entries, newest first.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     */
    public function read(LogQuery $query): array
    {
        $search = self::searchTerm($query->search);
        $entries = [];

        $records = $this->redis
            ->connection($this->connection)
            ->lrange(self::key($query->type), 0, -1);

        foreach ((array) $records as $line) {
            if (! is_string($line) || ! self::matchesLine($line, $search, $query->requestId)) {
                continue;
            }

            $record = json_decode($line, true);

            if (! is_array($record)) {
                continue;
            }

            $time = self::time($record);

            // Records are ordered newest first.
            if ($query->from !== null && $time !== null && $time < $query->from) {
                break;
            }

            if (! self::matches($record, $time, $query)) {
                continue;
            }

            // One additional match confirms that more entries are available.
            if (count($entries) === $query->limit) {
                return ['entries' => $entries, 'more' => true];
            }

            $entries[] = self::formatEntry($record, $line);
        }

        return ['entries' => $entries, 'more' => false];
    }

    /**
     * Identify the host and component producing the log records.
     *
     * @return array{host: string, component: string}
     */
    public function origin(): array
    {
        return [
            'host' => $this->host,
            'component' => $this->component ?? 'app',
        ];
    }

    /**
     * Resolve the component from the first command and share it with child processes.
     */
    public function runs(string $command): void
    {
        if ($this->component !== null) {
            return;
        }

        $this->component = $this->components[$command] ?? $command;

        putenv(self::COMPONENT_ENV.'='.$this->component);

        $_ENV[self::COMPONENT_ENV] = $this->component;
        $_SERVER[self::COMPONENT_ENV] = $this->component;
    }

    private static function key(LogType $type): string
    {
        return 'microservice:logs:'.$type->value;
    }

    /**
     * Escape the search term to match its representation in the raw JSON.
     */
    private static function searchTerm(?string $search): ?string
    {
        if ($search === null) {
            return null;
        }

        $encoded = json_encode($search, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Remove the surrounding JSON quotes.
        return substr((string) $encoded, 1, -1);
    }

    /**
     * Skip unrelated records before decoding JSON.
     */
    private static function matchesLine(string $line, ?string $search, ?string $requestId): bool
    {
        if ($search !== null && mb_stripos($line, $search) === false) {
            return false;
        }

        if ($requestId !== null && ! str_contains($line, $requestId)) {
            return false;
        }

        return true;
    }

    /**
     * Apply filters that require a decoded record.
     *
     * @param  array<string, mixed>  $record
     */
    private static function matches(array $record, ?DateTimeImmutable $time, LogQuery $query): bool
    {
        if ($query->level !== null && (int) ($record['level'] ?? 0) < $query->level->value) {
            return false;
        }

        if ($query->to !== null && $time !== null && $time > $query->to) {
            return false;
        }

        $extra = $record['extra'] ?? [];

        if ($query->component !== null && ($extra['component'] ?? null) !== $query->component) {
            return false;
        }

        if ($query->requestId !== null && ($extra['request_id'] ?? null) !== $query->requestId) {
            return false;
        }

        return true;
    }

    /**
     * Parse the record timestamp, ignoring missing or invalid values.
     *
     * @param  array<string, mixed>  $record
     */
    private static function time(array $record): ?DateTimeImmutable
    {
        $datetime = $record['datetime'] ?? null;

        if (! is_string($datetime)) {
            return null;
        }

        try {
            return new DateTimeImmutable($datetime);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Normalize a log record and expose its origin as top-level fields.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function formatEntry(array $record, string $line): array
    {
        $extra = (array) ($record['extra'] ?? []);

        return [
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
}
