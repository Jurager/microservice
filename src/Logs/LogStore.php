<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use DateTimeImmutable;
use Generator;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Redis\Factory as Redis;
use Monolog\Level;
use Throwable;

/**
 * Store recent log records in Redis by type, keeping problems apart from routine records.
 */
class LogStore
{
    private const string COMPONENT_ENV = 'SERVICE_LOGS_COMPONENT';

    private const string PROBLEMS = ':problems';

    private const string REPEATS = ':repeats';

    /**
     * Records of the same problem listed within an hour. Further ones are found by request or trace.
     */
    private const int MAX_REPEATS = 10;

    private const int REPEATS_TTL = 604_800;

    private const int CHUNK_SIZE = 200;

    private readonly string $host;

    private ?string $component;

    /**
     * @param  int  $maxRecords  Maximum number of routine records, problems and their repeats per log type.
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
    public function push(LogType $type, string $record, Level $level): void
    {
        try {
            $key = self::key($type, match (true) {
                ! self::isProblem($level) => '',
                $this->countRepeat($type, $record) > self::MAX_REPEATS => self::REPEATS,
                default => self::PROBLEMS,
            });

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
        $entries = [];

        foreach ($query->type === null ? LogType::cases() : [$query->type] as $type) {
            foreach (self::lists($query) as $list) {
                $entries += $this->entries($type, $list, $query);
            }
        }

        $entries = self::newestFirst(array_values($entries));

        return [
            'entries' => $this->withRepeats(array_slice($entries, 0, $query->limit)),
            'more' => count($entries) > $query->limit,
        ];
    }

    /**
     * Sort entries of several lists by time.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    public static function newestFirst(array $entries): array
    {
        return array_values(collect($entries)->sortByDesc(self::timestamp(...))->all());
    }

    /**
     * Get the time of an entry in microseconds.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function timestamp(array $entry): int
    {
        return (int) self::time($entry)?->format('Uu');
    }

    /**
     * Collect matching entries of a list by ID, one more than asked to tell whether older ones exist.
     *
     * @return array<string, array<string, mixed>>
     */
    private function entries(LogType $type, string $list, LogQuery $query): array
    {
        $search = self::searchTerm($query->search);
        $entries = [];

        foreach ($this->lines(self::key($type, $list)) as $line) {
            if (! self::matchesLine($line, $search, $query)) {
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

            $entries[self::id($line)] = self::formatEntry($type, $record, $line);

            if (count($entries) > $query->limit) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Read a list in chunks, newest first.
     *
     * @return Generator<int, string>
     */
    private function lines(string $key): Generator
    {
        $connection = $this->redis->connection($this->connection);

        for ($start = 0; ; $start += self::CHUNK_SIZE) {
            $lines = (array) $connection->lrange($key, $start, $start + self::CHUNK_SIZE - 1);

            yield from $lines;

            if (count($lines) < self::CHUNK_SIZE) {
                return;
            }
        }
    }

    /**
     * Count the problem among the same ones of the hour.
     */
    private function countRepeat(LogType $type, string $line): int
    {
        $record = json_decode($line, true);
        $key = self::repeatsKey($type, $record);

        $results = $this->redis
            ->connection($this->connection)
            ->pipeline(function ($pipe) use ($key, $record): void {
                $pipe->hincrby($key, 'count', 1);
                $pipe->hset($key, 'last_at', $record['datetime']);
                $pipe->expire($key, self::REPEATS_TTL);
            });

        return (int) $results[0];
    }

    /**
     * Tell how often each problem was repeated within its hour.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function withRepeats(array $entries): array
    {
        $problems = array_filter($entries, static fn (array $entry): bool => self::isProblem(Level::fromName($entry['level'])));

        if ($problems === []) {
            return $entries;
        }

        $repeats = $this->redis
            ->connection($this->connection)
            ->pipeline(static function ($pipe) use ($problems): void {
                foreach ($problems as $entry) {
                    $pipe->hgetall(self::repeatsKey(LogType::from($entry['type']), $entry));
                }
            });

        foreach (array_keys($problems) as $position => $index) {
            $count = (int) ($repeats[$position]['count'] ?? 0);

            if ($count > 1) {
                $entries[$index]['context']['repeats'] = ['count' => $count, 'last_at' => $repeats[$position]['last_at']];
            }
        }

        return $entries;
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

    private static function isProblem(Level $level): bool
    {
        return ! $level->isLowerThan(Level::Warning);
    }

    /**
     * Choose the lists that may hold matching records.
     *
     * @return list<string>
     */
    private static function lists(LogQuery $query): array
    {
        $lists = [self::PROBLEMS];

        if ($query->level === null || ! self::isProblem($query->level)) {
            $lists[] = '';
        }

        if ($query->requestId !== null || $query->traceIds !== [] || $query->id !== null) {
            $lists[] = self::REPEATS;
        }

        return $lists;
    }

    private static function key(LogType $type, string $list): string
    {
        return 'microservice:logs:'.$type->value.$list;
    }

    /**
     * Name the counter of a problem within an hour, whatever values its message carries.
     *
     * @param  array<string, mixed>  $record
     */
    private static function repeatsKey(LogType $type, array $record): string
    {
        $message = preg_replace(["/'[^']*'/", '/[0-9a-f]{8}-[0-9a-f-]{27}/', '/\d+/', '/#(, ?#)+/'], '#', $record['message']);
        $file = $record['context']['exception']['file'] ?? '';
        $hour = substr($record['datetime'], 0, 13);

        return "microservice:logs:repeats:$type->value:$hour:".md5($message.$file);
    }

    private static function id(string $line): string
    {
        return substr(md5($line), 0, 16);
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
    private static function matchesLine(string $line, ?string $search, LogQuery $query): bool
    {
        if ($query->id !== null && self::id($line) !== $query->id) {
            return false;
        }

        if ($search !== null && mb_stripos($line, $search) === false) {
            return false;
        }

        if ($query->requestId !== null && ! str_contains($line, $query->requestId)) {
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

        if ($query->traceIds !== [] && ! in_array($extra['trace_id'] ?? null, $query->traceIds, true)) {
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
    private static function formatEntry(LogType $type, array $record, string $line): array
    {
        $extra = (array) ($record['extra'] ?? []);

        return [
            'id' => self::id($line),
            'type' => $type->value,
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
