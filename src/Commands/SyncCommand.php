<?php

declare(strict_types=1);

namespace Jurager\Microservice\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Exceptions\ServiceRequestException;
use Jurager\Microservice\Exceptions\ServiceUnavailableException;
use Jurager\Microservice\Gateway\Gateway;
use Jurager\Microservice\Manifest\ManifestRepository;
use Throwable;

#[Signature('microservice:sync {services?* : Service names to sync (defaults to all configured)}')]
#[Description('Pull and store route manifests from configured microservices.')]
class SyncCommand extends Command implements Isolatable
{
    /**
     * Manifest members that change on every sync without changing the manifest.
     */
    private const array VOLATILE = ['timestamp', 'synced_at'];

    /**
     * Run synchronization independently on each gateway host.
     */
    public function isolatableId(): string
    {
        $services = (array) $this->input('services', []);

        sort($services);

        return gethostname().':'.implode(',', $services);
    }

    /**
     * The services to sync: those named in the configuration and the peers.
     *
     * @return list<string>
     */
    public static function services(): array
    {
        return array_values(array_unique([
            ...(array) config('microservice.manifest.services', []),
            ...array_keys(array_filter((array) config('microservice.peers', []))),
        ]));
    }

    public function handle(ServiceClient $client, ManifestRepository $registry, Gateway $gateway): void
    {
        $services = $this->input('services', []) ?: self::services();

        if (empty($services)) {
            $this->components->warn('No services configured. Set manifest.services or peers in config.');

            return;
        }

        $failed = [];

        foreach ($services as $service) {
            $manifest = $this->pull($service, $client);

            if ($manifest === null) {
                $failed[] = $service;

                continue;
            }

            if (self::content($registry->get($service)) !== self::content($manifest)) {
                $registry->store($manifest);
            } else {
                $registry->touch($service);
            }

            $this->printRoutes($manifest);
        }

        $this->clearCachedGatewayRoutes($gateway);

        foreach ($failed as $service) {
            $stale = $registry->has($service) ? ' (stale manifest retained)' : ' (no manifest stored)';
            $this->components->warn("Could not sync [$service]$stale.");
        }

        if (! empty($failed)) {
            $this->fail('Failed to sync: '.implode(', ', $failed).'.');
        }
    }

    private function clearCachedGatewayRoutes(Gateway $gateway): void
    {
        if (is_file($this->laravel->getCachedRoutesPath()) && $gateway->registered()) {
            $this->components->task('Clearing cached gateway routes', fn () => $this->callSilently('route:clear') === 0);
        }
    }

    private function pull(string $service, ServiceClient $client): ?array
    {
        $manifest = null;
        $error = null;

        $this->components->task("Syncing [$service]", function () use ($service, $client, &$manifest, &$error) {
            try {
                // Read fresh, even when this process already asked for it.
                $client->forgetMemo($service);

                $data = $client->service($service)->get('/microservice/manifest')->send()->json();

                if (! is_array($data) || ! isset($data['service'], $data['routes']) || ! is_array($data['routes'])) {
                    $error = 'Invalid manifest structure';

                    return false;
                }

                $manifest = $data;

                return true;
            } catch (ServiceRequestException $e) {
                $error = "HTTP {$e->status}";

                return false;
            } catch (Throwable $e) {
                $error = $e instanceof ServiceUnavailableException ? $e->getMessage() : get_class($e).': '.$e->getMessage();

                return false;
            }
        });

        if ($error !== null) {
            $this->components->bulletList([$error]);
        }

        return $manifest;
    }

    private function printRoutes(array $manifest): void
    {
        $this->components->info(count($manifest['routes']).' route(s) registered for ['.$manifest['service'].'].');

        if (! empty($manifest['routes'])) {
            $this->table(['Method', 'URI', 'Name'], array_map(static fn (array $route) => [
                implode('|', $route['methods'] ?? ['?']),
                $route['uri'] ?? '?',
                $route['name'] ?? '-',
            ], $manifest['routes']));
        }
    }

    /**
     * A manifest without the members that change on every sync.
     */
    private static function content(?array $manifest): ?array
    {
        return $manifest !== null ? array_diff_key($manifest, array_flip(self::VOLATILE)) : null;
    }
}
