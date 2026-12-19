<?php

declare(strict_types=1);

namespace Jurager\Microservice\Manifest;

use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * Store and retrieve service manifests from the shared cache.
 */
class ManifestRepository
{
    private const string PREFIX = 'microservice:manifest:';

    /**
     * List of every service with a stored manifest.
     */
    private const string INDEX = 'microservice:manifests';

    /**
     * Changes whenever a manifest is stored.
     */
    private const string VERSION = 'microservice:manifests:version';

    /** @param  int  $ttl  Seconds a stored manifest lives; zero keeps it until it is replaced. */
    public function __construct(
        private readonly Cache $cache,
        #[Config('microservice.manifest.ttl', 0)] private readonly int $ttl = 0,
    ) {
    }

    /**
     * The stored manifest of a service.
     */
    public function get(string $service): ?array
    {
        return $this->cache->get(self::PREFIX.$service);
    }

    public function has(string $service): bool
    {
        return $this->cache->has(self::PREFIX.$service);
    }

    /**
     * Get stored manifests by service name.
     *
     * @return array<string, array>
     */
    public function all(): array
    {
        $services = $this->cache->get(self::INDEX, []);

        if (! is_array($services) || $services === []) {
            return [];
        }

        $stored = $this->cache->many(array_map(static fn (string $service): string => self::PREFIX.$service, $services));

        $manifests = [];

        foreach ($stored as $manifest) {
            if (isset($manifest['service'])) {
                $manifests[$manifest['service']] = $manifest;
            }
        }

        ksort($manifests);

        return $manifests;
    }

    /**
     * The current version of the stored manifests.
     */
    public function version(): ?string
    {
        $version = $this->cache->get(self::VERSION);

        return is_string($version) ? $version : null;
    }

    /**
     * Store a manifest, stamped with the time it was synced.
     */
    public function store(array $manifest): void
    {
        $service = $manifest['service'] ?? null;

        if ($service === null) {
            return;
        }

        $this->cache->put(self::PREFIX.$service, [...$manifest, 'synced_at' => now()->toIso8601String()], $this->lifetime());

        $this->addToIndex($service);

        $this->renewVersion();
    }

    /**
     * Mark a stored manifest as synced again, listing it if the index missed it.
     */
    public function touch(string $service): void
    {
        $manifest = $this->get($service);

        if ($manifest === null) {
            return;
        }

        $this->cache->put(self::PREFIX.$service, [...$manifest, 'synced_at' => now()->toIso8601String()], $this->lifetime());

        if ($this->addToIndex($service)) {
            $this->renewVersion();
        }
    }

    private function renewVersion(): void
    {
        $this->cache->forever(self::VERSION, (string) Str::uuid());
    }

    /**
     * List the service among those with a manifest, unless it already is.
     */
    private function addToIndex(string $service): bool
    {
        if (in_array($service, $this->cache->get(self::INDEX, []), true)) {
            return false;
        }

        try {
            $this->cache->lock(self::INDEX.'_lock', 10)->block(5, function () use ($service): void {
                $this->cache->put(self::INDEX, array_values(array_unique([...$this->cache->get(self::INDEX, []), $service])));
            });
        } catch (LockTimeoutException) {
            // The manifest itself is stored; the index catches up on the next sync.
            return false;
        }

        return true;
    }

    private function lifetime(): ?int
    {
        return $this->ttl > 0 ? $this->ttl : null;
    }
}
