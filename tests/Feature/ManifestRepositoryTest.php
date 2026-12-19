<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Contracts\Cache\Repository as Cache;
use Jurager\Microservice\Manifest\ManifestRepository;
use Jurager\Microservice\Tests\TestCase;
use Mockery;
use RuntimeException;

class ManifestRepositoryTest extends TestCase
{
    private Cache $cache;

    private ManifestRepository $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = Mockery::mock(Cache::class);
        $this->registry = new ManifestRepository($this->cache);
    }

    public function test_get_all_manifests_returns_manifests_from_redis(): void
    {
        $manifest = [
            'service' => 'pim',
            'routes' => [['methods' => ['GET'], 'uri' => '/api/products']],
        ];

        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(['pim']);

        $this->cache->shouldReceive('many')
            ->once()
            ->with(['microservice:manifest:pim'])
            ->andReturn([$manifest]);

        $result = $this->registry->all();

        $this->assertArrayHasKey('pim', $result);
        $this->assertSame('pim', $result['pim']['service']);
    }

    public function test_get_all_manifests_returns_empty_when_no_keys(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn([]);

        $this->assertEmpty($this->registry->all());
    }

    public function test_get_all_manifests_skips_null_and_false_values(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(['pim', 'gone1', 'gone2']);

        $this->cache->shouldReceive('many')
            ->once()
            ->with(['microservice:manifest:pim', 'microservice:manifest:gone1', 'microservice:manifest:gone2'])
            ->andReturn([
                ['service' => 'pim', 'routes' => []],
                null,
                false,
            ]);

        $manifests = $this->registry->all();

        $this->assertCount(1, $manifests);
        $this->assertArrayHasKey('pim', $manifests);
    }

    public function test_get_all_manifests_skips_data_without_service_key(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(['noservice']);

        $this->cache->shouldReceive('many')
            ->once()
            ->with(['microservice:manifest:noservice'])
            ->andReturn([['routes' => []]]);

        $this->assertEmpty($this->registry->all());
    }

    public function test_get_all_manifests_sorts_by_service_name(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(['zzz', 'aaa']);

        $this->cache->shouldReceive('many')
            ->once()
            ->with(['microservice:manifest:zzz', 'microservice:manifest:aaa'])
            ->andReturn([
                ['service' => 'zzz', 'routes' => []],
                ['service' => 'aaa', 'routes' => []],
            ]);

        $manifests = $this->registry->all();
        $keys = array_keys($manifests);

        $this->assertSame('aaa', $keys[0]);
        $this->assertSame('zzz', $keys[1]);
    }

    public function test_get_returns_false_treated_as_empty(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(false);

        $this->assertEmpty($this->registry->all());
    }

    public function test_an_unreachable_cache_is_left_to_the_caller(): void
    {
        $this->cache->shouldReceive('get')
            ->once()
            ->with('microservice:manifests', [])
            ->andReturn(['pim']);

        $this->cache->shouldReceive('many')
            ->once()
            ->andThrow(new RuntimeException('Connection refused'));

        $this->expectExceptionObject(new RuntimeException('Connection refused'));

        $this->registry->all();
    }

    public function test_the_version_changes_when_a_manifest_is_stored_but_not_when_touched(): void
    {
        $repository = $this->app->make(ManifestRepository::class);

        $this->assertNull($repository->version());

        $repository->store(['service' => 'pim', 'routes' => []]);
        $stored = $repository->version();

        $this->assertNotNull($stored);

        $repository->touch('pim');

        $this->assertSame($stored, $repository->version());

        $repository->store(['service' => 'pim', 'routes' => []]);

        $this->assertNotSame($stored, $repository->version());
    }

    public function test_a_manifest_the_index_missed_is_listed_again_when_touched(): void
    {
        $repository = $this->app->make(ManifestRepository::class);
        $repository->store(['service' => 'pim', 'routes' => []]);

        // As a store that timed out on the index lock leaves it.
        cache()->put('microservice:manifests', []);

        $version = $repository->version();

        $repository->touch('pim');

        $this->assertArrayHasKey('pim', $repository->all());
        $this->assertNotSame($version, $repository->version());
    }
}
