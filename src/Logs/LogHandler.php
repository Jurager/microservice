<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Keeps records of one type in the service's log store, with the host and component that wrote them.
 */
class LogHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly LogStore $store,
        private readonly LogType $type = LogType::Laravel,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);

        $this->pushProcessor(fn (LogRecord $record): LogRecord => $record->with(extra: [...$record->extra, ...$this->store->origin()]));
    }

    /**
     * Keep the record, unless it repeats a failed task already recorded with its cause.
     */
    protected function write(LogRecord $record): void
    {
        if (str_starts_with($record->message, Recorder::EXIT_CODE_FAILURE)) {
            return;
        }

        $this->store->push($this->type, (string) $record->formatted, $record->level);
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false, false, true);
    }
}
