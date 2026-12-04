<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use DateTimeImmutable;
use DateTimeInterface;
use Monolog\Level;
use Monolog\Logger;
use Throwable;

/**
 * Which log records to read: the type, lowest level, time range, text, request and component.
 */
final readonly class LogQuery
{
    public function __construct(
        public LogType $type = LogType::Laravel,
        public ?Level $level = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $search = null,
        public ?string $requestId = null,
        public ?string $component = null,
        public int $limit = 100,
    ) {
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            type: LogType::tryFrom((string) ($data['type'] ?? '')) ?? LogType::Laravel,
            level: self::level($data['level'] ?? null),
            from: self::time($data['from'] ?? null),
            to: self::time($data['to'] ?? null),
            search: self::text($data['search'] ?? null),
            requestId: self::text($data['request_id'] ?? null),
            component: self::text($data['component'] ?? null),
            limit: max(1, min(500, (int) ($data['limit'] ?? 100))),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'level' => $this->level === null ? null : strtolower($this->level->getName()),
            'from' => $this->from?->format(DateTimeInterface::RFC3339_EXTENDED),
            'to' => $this->to?->format(DateTimeInterface::RFC3339_EXTENDED),
            'search' => $this->search,
            'request_id' => $this->requestId,
            'component' => $this->component,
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
}
