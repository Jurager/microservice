<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\Logger;
use Throwable;

/**
 * Which log records to read: the type, lowest level, time range, text, request, traces, component and ID.
 */
final readonly class LogQuery
{
    /** @param  list<string>  $traceIds */
    public function __construct(
        public ?LogType $type = null,
        public ?Level $level = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $search = null,
        public ?string $requestId = null,
        public array $traceIds = [],
        public ?string $component = null,
        public ?string $id = null,
        public int $limit = 100,
    ) {
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            type: LogType::tryFrom((string) ($data['type'] ?? '')),
            level: self::level($data['level'] ?? null),
            from: self::time($data['from'] ?? null),
            to: self::time($data['to'] ?? null),
            search: self::text($data['search'] ?? null),
            requestId: self::text($data['request_id'] ?? null),
            traceIds: self::list($data['trace_id'] ?? null),
            component: self::text($data['component'] ?? null),
            id: self::text($data['id'] ?? null),
            limit: max(1, min(500, (int) ($data['limit'] ?? 100))),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type?->value,
            'level' => $this->level === null ? null : strtolower($this->level->getName()),
            'from' => $this->from?->format('Y-m-d\TH:i:s.uP'),
            'to' => $this->to?->format('Y-m-d\TH:i:s.uP'),
            'search' => $this->search,
            'request_id' => $this->requestId,
            'trace_id' => $this->traceIds === [] ? null : implode(',', $this->traceIds),
            'component' => $this->component,
            'id' => $this->id,
            'limit' => $this->limit,
        ];
    }

    private static function level(mixed $value): ?Level
    {
        try {
            return is_string($value) && $value !== '' ? Logger::toMonologLevel($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        try {
            return is_string($value) && $value !== '' ? new DateTimeImmutable($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        return is_string($value) && $value !== '' ? explode(',', $value) : [];
    }
}
