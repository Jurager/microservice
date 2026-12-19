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
use Throwable;

class MicroserviceServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__.'/../config/microservice.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG_PATH, 'microservice');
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
            $this->registerConsole();
        }
    }

    private function registerCacheStore(): void
    {
        $this->app
            ->when([Idempotency::class, ManifestRepository::class])
            ->needs(CacheRepository::class)
            ->give(self::resolveSharedCache(...));
    }

    /**
     * Preserve the application's cache binding when no store is specified.
     */
    private static function resolveSharedCache(Application $app): CacheRepository
    {
        $name = config('microservice.cache.store');

        if (is_string($name) && $name !== '') {
            $store = $app['cache']->store($name);
        } else {
            $store = $app->make(CacheRepository::class);
            $name = (string) config('cache.default');
        }

        self::assertSharedCache($app, $name, $store);

        return $store;
    }

    private static function assertSharedCache(Application $app, string $name, CacheRepository $store): void
    {
        $driver = config("cache.stores.$name.driver");
        $localDrivers = ['file', 'apc', 'null'];

        if (! $app->environment('testing')) {
            $localDrivers[] = 'array';
        }

        if (in_array($driver, $localDrivers, true)) {
            throw new RuntimeException(
                "The microservice package needs a cache shared by every instance of the service, "
                ."but the [$name] store uses the local [$driver] driver. "
                .'Use redis, memcached, dynamodb or database, or point microservice.cache.store at such a store.'
            );
        }

        if (! $store->getStore() instanceof LockProvider) {
            throw new RuntimeException(
                "The [$name] cache store does not support atomic locks, which the microservice package requires."
            );
        }
    }

    private function registerResponses(): void
    {
        if (! config('microservice.bridge')) {
            return;
        }

        $this->app->singleton(
            ResponseFactoryContract::class,
            static fn (Application $app): ResponseFactory => new ResponseFactory(
                $app->make(ViewFactory::class),
                $app->make('redirect'),
            ),
        );
    }

    protected function registerSchedule(): void
    {
        $interval = (int) config('microservice.manifest.sync_interval', 5);

        if ($interval <= 0 || SyncCommand::services() === []) {
            return;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($interval): void {
            $schedule->command(SyncCommand::class)->cron("*/{$interval} * * * *");
        });
    }

    protected function registerOptimize(): void
    {
        if (SyncCommand::services() !== []) {
            $this->optimizes(optimize: 'microservice:sync', key: 'manifests');
        }
    }

    /**
     * Refresh routes before matching without initializing an unused gateway.
     */
    protected function registerGatewayRefresh(): void
    {
        $this->app['events']->listen(Routing::class, function (): void {
            if ($this->app->resolved(Gateway::class)) {
                $this->app->make(Gateway::class)->refresh();
            }
        });
    }

    protected function registerWorkerHeartbeat(): void
    {
        $path = (string) config('microservice.queue.heartbeat');

        if ($path === '' || ! $this->app->runningInConsole()) {
            return;
        }

        (new WorkerHeartbeat($path))->subscribe($this->app['events']);
    }

    protected function registerLogs(): void
    {
        if (! config('microservice.logs.enabled')) {
            return;
        }

        $this->registerLogChannel();

        $events = $this->app['events'];
        $this->app->make(Recorder::class)->subscribe($events);

        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            $this->app->make(LogStore::class)->runs((string) $event->command);
        });
    }

    private function registerLogChannel(): void
    {
        config([
            'logging.channels.microservice' => [
                'driver' => 'monolog',
                'handler' => LogHandler::class,
                'formatter' => 'default',
                'level' => config('microservice.logs.level', 'debug'),
            ],
        ]);

        $this->addToDefaultLogStack();
    }

    private function addToDefaultLogStack(): void
    {
        $default = (string) config('logging.default');
        $stack = "logging.channels.$default";

        if (config("$stack.driver") !== 'stack') {
            return;
        }

        $channels = (array) config("$stack.channels", []);

        if (in_array('microservice', $channels, true)) {
            return;
        }

        config(["$stack.channels" => ['microservice', ...$channels]]);

        // Rebuild the stack on its next use if logging has already started.
        if ($this->app->resolved('log')) {
            $this->app['log']->forgetChannel($default);
        }
    }

    private function registerAbout(): void
    {
        AboutCommand::add('Microservice', fn (): array => [
            'Service' => (string) config('microservice.name'),
            'Cache store' => $this->cacheStatus(),
            'Services' => (string) config('microservice.url'),
            'Message bus' => config('microservice.bus.enabled')
                ? 'exchange '.config('microservice.bus.exchange')
                : 'disabled',
        ]);
    }

    private function cacheStatus(): string
    {
        $name = (string) (config('microservice.cache.store') ?: config('cache.default'));

        try {
            $this->app->make(ManifestRepository::class);

            return "<fg=green;options=bold>$name</>";
        } catch (Throwable $exception) {
            return '<fg=red;options=bold>'.$exception->getMessage().'</>';
        }
    }

    private function registerConsole(): void
    {
        $this->publishes([self::CONFIG_PATH => config_path('microservice.php')], 'microservice-config');

        $this->commands([
            SyncCommand::class,
            ListenCommand::class,
            EventsCommand::class,
            EmitCommand::class,
        ]);
    }
}
