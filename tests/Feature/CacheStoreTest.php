<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Jurager\Microservice\Manifest\ManifestRepository;
use Jurager\Microservice\Tests\TestCase;

class CacheStoreTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // A shared store named after nothing the old driver whitelist knew.
        $app['config']->set('cache.stores.shared', ['driver' => 'array']);
        $app['config']->set('microservice.cache.store', 'shared');
    }

    public function test_components_use_the_configured_store(): void
    {
        $this->app->make(ManifestRepository::class)->store(['service' => 'oms', 'routes' => []]);

        $this->assertNotNull(Cache::store('shared')->get('microservice:manifest:oms'));
        $this->assertNull(Cache::store('array')->get('microservice:manifest:oms'));
    }
}
