<?php

declare(strict_types=1);

namespace Jurager\Microservice;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\ServiceProvider;
use Jurager\Microservice\Bus\Connection;
use Jurager\Microservice\Bus\ConnectionFactory;
use Jurager\Microservice\Bus\HandlerDiscovery;
use Jurager\Microservice\Bus\Listener;
use Jurager\Microservice\Bus\MessageBus;
use Jurager\Microservice\Client\ResponseMemo;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Commands\EmitCommand;
use Jurager\Microservice\Commands\EventsCommand;
use Jurager\Microservice\Commands\ListenCommand;
use Jurager\Microservice\Commands\SyncCommand;
use Jurager\Microservice\Gateway\Gateway;
use Jurager\Microservice\Http\Middleware\Idempotency;
use Jurager\Microservice\Http\ResponseFactory;
use Jurager\Microservice\Logs\LogChannels;
use Jurager\Microservice\Logs\LogHandler;
use Jurager\Microservice\Logs\LogStore;
use Jurager\Microservice\Logs\Recorder;
use Jurager\Microservice\Manifest\ManifestRepository;
use Jurager\Microservice\Queue\WorkerHeartbeat;
use Jurager\Microservice\Tracing\RequestTiming;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class MicroserviceServiceProvider extends ServiceProvider
{
    /**
     * Register application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/microservice.php', 'microservice');
        $this->configureExceptions();

        $this->registerCacheStore();

        $this->app->singleton(ManifestRepository::class);
        $this->app->singleton(Gateway::class);
        $this->app->scoped(ResponseMemo::class);
        $this->app->scoped(RequestTiming::class);
        $this->app->singleton(ServiceClient::class);
        $this->app->singleton(Connection::class);
        $this->app->singleton(MessageBus::class);
        $this->app->singleton(Listener::class);
        $this->app->singleton(HandlerDiscovery::class);
        $this->app->singleton(ConnectionFactory::class);
        $this->app->singleton(LogStore::class);
        $this->app->singleton(LogChannels::class);
    }

    /**
     * Resolve the configured shared cache store when needed.
     */
    private function registerCacheStore(): void
    {
        $this->app->when([
            Idempotency::class,
            ManifestRepository::class,
        ])->needs(CacheRepository::class)->give(static function (Application $app): CacheRepository {
            $name = config('microservice.cache.store');
            $store = is_string($name) && $name !== '' ? $app['cache']->store($name) : $app->make(CacheRepository::class);

            self::assertSharedCache($app, is_string($name) && $name !== '' ? $name : (string) config('cache.default'), $store);

            return $store;
        });
    }

    /**
     * Ensure the cache store is shared and supports atomic locks.
     */
    private static function assertSharedCache(Application $app, string $name, CacheRepository $store): void
    {
        $driver = config("cache.stores.$name.driver");
        $local = $app->environment('testing') ? ['file', 'apc', 'null'] : ['array', 'file', 'apc', 'null'];

        if (in_array($driver, $local, true)) {
            throw new RuntimeException("The microservice package needs a cache shared by every instance of the service, but the [$name] store uses the local [$driver] driver. Use redis, memcached, dynamodb or database, or point microservice.cache.store at such a store.");
        }

        if (! $store->getStore() instanceof LockProvider) {
            throw new RuntimeException("The [$name] cache store does not support atomic locks, which the microservice package requires.");
        }
    }

    /**
     * Bootstrap application services.
     */
    public function boot(): void
    {
        $this->registerResponses();
        $this->registerSchedule();
        $this->registerOptimize();
        $this->registerGatewayRefresh();
        $this->registerWorkerHeartbeat();
        $this->registerLogs();

        $this->registerAbout();

        $this->loadRoutesFrom(__DIR__.'/../routes/microservice.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/microservice.php' => config_path('microservice.php'),
            ], 'microservice-config');

            $this->commands([
                SyncCommand::class,
                ListenCommand::class,
                EventsCommand::class,
                EmitCommand::class,
            ]);
        }
    }

    /**
     * Let the bridge extension write the responses.
     */
    private function registerResponses(): void
    {
        if (config('microservice.bridge')) {
            $this->app->singleton(ResponseFactoryContract::class, static fn (Application $app): ResponseFactory => new ResponseFactory($app->make(ViewFactory::class), $app->make('redirect')));
        }
    }

    /**
     * Register the package configuration status with the about command.
     */
    private function registerAbout(): void
    {
        AboutCommand::add('Microservice', fn (): array => [
            'Service' => (string) config('microservice.name'),
            'Cache store' => self::status(fn () => $this->app->make(ManifestRepository::class), (string) (config('microservice.cache.store') ?: config('cache.default'))),
            'Services' => (string) config('microservice.url'),
            'Message bus' => config('microservice.bus.enabled') ? 'exchange '.config('microservice.bus.exchange') : 'disabled',
        ]);
    }

    /**
     * "OK" (or the given text) when the check passes, the reason it fails otherwise.
     */
    private static function status(callable $check, string $ok = 'OK'): string
    {
        try {
            $check();

            return "<fg=green;options=bold>$ok</>";
        } catch (Throwable $e) {
            return '<fg=red;options=bold>'.$e->getMessage().'</>';
        }
    }

    /**
     * Report server failures only.
     */
    private function configureExceptions(): void
    {
        $this->callAfterResolving(Handler::class, function (Handler $handler): void {
            $handler->stopIgnoring(HttpException::class);
            $handler->dontReportWhen(static fn (Throwable $exception): bool => $exception instanceof HttpExceptionInterface
                && $exception->getStatusCode() < 500);
        });
    }

    /**
     * Register console schedule for manifest synchronization.
     */
    protected function registerSchedule(): void
    {
        $interval = (int) config('microservice.manifest.sync_interval', 5);

        if ($interval <= 0 || SyncCommand::services() === []) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($interval): void {
            $schedule->command(SyncCommand::class)->cron("*/{$interval} * * * *");
        });
    }

    /**
     * Sync manifests when the application is optimized.
     */
    protected function registerOptimize(): void
    {
        if (SyncCommand::services() !== []) {
            $this->optimizes(optimize: 'microservice:sync', key: 'manifests');
        }
    }

    /**
     * Register gateway routes again before routing, once the manifests change.
     */
    protected function registerGatewayRefresh(): void
    {
        $this->app['events']->listen(Routing::class, function (): void {
            if ($this->app->resolved(Gateway::class)) {
                $this->app->make(Gateway::class)->refresh();
            }
        });
    }

    /**
     * Touch the heartbeat file from queue:work, if one is configured.
     */
    protected function registerWorkerHeartbeat(): void
    {
        $path = (string) config('microservice.queue.heartbeat');

        if ($path === '' || ! $this->app->runningInConsole()) {
            return;
        }

        (new WorkerHeartbeat($path))->subscribe($this->app['events']);
    }

    /**
     * Keep the application log, queries, jobs, tasks and service calls in the log store.
     */
    protected function registerLogs(): void
    {
        if (! config('microservice.logs.enabled')) {
            return;
        }

        $this->registerLogChannel();
        $this->app->make(Recorder::class)->subscribe($this->app['events']);

        $this->app['events']->listen(CommandStarting::class, function (CommandStarting $event): void {
            $this->app->make(LogStore::class)->runs((string) $event->command);
        });
    }

    /**
     * Keep the records of the default stack channel in the log store as well.
     */
    private function registerLogChannel(): void
    {
        config(['logging.channels.microservice' => [
            'driver' => 'monolog',
            'handler' => LogHandler::class,
            'formatter' => 'default',
            'level' => config('microservice.logs.level', 'debug'),
        ]]);

        $default = (string) config('logging.default');
        $channels = (array) config("logging.channels.$default.channels", []);

        if (config("logging.channels.$default.driver") !== 'stack' || in_array('microservice', $channels, true)) {
            return;
        }

        config(["logging.channels.$default.channels" => ['microservice', ...$channels]]);

        if ($this->app->resolved('log')) {
            $this->app['log']->forgetChannel($default);
        }
    }
}
