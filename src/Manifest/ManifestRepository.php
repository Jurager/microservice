<?php

declare(strict_types=1);

namespace Jurager\Microservice\Manifest;

use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * Manage service manifests in the shared cache.
 */
class ManifestRepository
{
    private const string PREFIX = 'microservice:manifest:';

    private const string INDEX = 'microservice:manifests';

    private const string VERSION = 'microservice:manifests:version';

    private const string INDEX_LOCK = self::INDEX.'_lock';

    /**
     * @param  int  $ttl  Manifest lifetime in seconds, or zero for indefinite storage.
     */
    public function __construct(
        private readonly Cache $cache,
        #[Config('microservice.manifest.ttl', 0)]
        private readonly int $ttl = 0,
    ) {
    }

    public function get(string $service): ?array
    {
        return $this->cache->get(self::key($service));
    }

    public function has(string $service): bool
    {
        return $this->cache->has(self::key($service));
    }

    /**
     * Retrieve all available manifests, sorted by service name.
     *
     * @return array<string, array>
     */
    public function all(): array
    {
        $services = $this->services();

        if ($services === []) {
            return [];
        }

        $keys = array_map(self::key(...), $services);
        $manifests = [];

        foreach ($this->cache->many($keys) as $manifest) {
            if (! isset($manifest['service'])) {
                continue;
            }

            $manifests[$manifest['service']] = $manifest;
        }

        ksort($manifests);

        return $manifests;
    }

    /**
     * Get the current version of the manifest collection.
     */
    public function version(): ?string
    {
        $version = $this->cache->get(self::VERSION);

        return is_string($version) ? $version : null;
    }

    /**
     * Store a manifest and invalidate the previous collection version.
     */
    public function store(array $manifest): void
    {
        $service = $manifest['service'] ?? null;

        if ($service === null) {
            return;
        }

        $this->persist($service, $manifest);
        $this->addToIndex($service);
        $this->renewVersion();
    }

    /**
     * Refresh the synchronization timestamp and restore missing index entries.
     */
    public function touch(string $service): void
    {
        $manifest = $this->get($service);

        if ($manifest === null) {
            return;
        }

        $this->persist($service, $manifest);

        if ($this->addToIndex($service)) {
            $this->renewVersion();
        }
    }

    private static function key(string $service): string
    {
        return self::PREFIX.$service;
    }

    /**
     * Get the names of indexed services.
     *
     * @return list<string>
     */
    private function services(): array
    {
        $services = $this->cache->get(self::INDEX, []);

        return is_array($services) ? $services : [];
    }

    /**
     * Write the manifest with a fresh synchronization timestamp.
     */
    private function persist(string $service, array $manifest): void
    {
        $manifest['synced_at'] = now()->toIso8601String();

        $this->cache->put(
            self::key($service),
            $manifest,
            $this->ttl > 0 ? $this->ttl : null,
        );
    }

    /**
     * Add a service to the index if it is not already listed.
     */
    private function addToIndex(string $service): bool
    {
        if (in_array($service, $this->services(), true)) {
            return false;
        }

        try {
            $lock = $this->cache->lock(self::INDEX_LOCK, 10);

            return $lock->block(5, function () use ($service): bool {
                $services = $this->services();

                // Another process may have added the service while we waited.
                if (in_array($service, $services, true)) {
                    return false;
                }

                $services[] = $service;

                $this->cache->put(self::INDEX, $services);

                return true;
            });
        } catch (LockTimeoutException) {
            // The next synchronization will retry the index update.
            return false;
        }
    }

    /**
     * Generate a new version for the manifest collection.
     */
    private function renewVersion(): void
    {
        $this->cache->forever(self::VERSION, (string) Str::uuid());
    }
}
