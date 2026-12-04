<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Log\ContextLogProcessor;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Loggers keeping records in the service's log store, one per type.
 */
class LogChannels
{
    /** @var array<string, LoggerInterface> */
    private array $loggers = [];

    private readonly Level $level;

    public function __construct(
        private readonly LogStore $store,
        private readonly Container $container,
        #[Config('microservice.logs.enabled', false)] private readonly bool $enabled = false,
        #[Config('microservice.logs.level', 'debug')] string $level = 'debug',
        #[Config('app.env', 'production')] private readonly string $environment = 'production',
    ) {
        $this->level = Logger::toMonologLevel($level);
    }

    public function channel(LogType $type): LoggerInterface
    {
        if (! $this->enabled) {
            return new NullLogger();
        }

        return $this->loggers[$type->value] ??= new Logger(
            $this->environment,
            [new LogHandler($this->store, $type, $this->level)],
            [$this->container->make(ContextLogProcessor::class)],
        );
    }

    /**
     * Whether records of the level are kept.
     */
    public function accepts(Level $level): bool
    {
        return $this->enabled && $this->level->includes($level);
    }
}
