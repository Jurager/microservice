<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Jurager\Microservice\Tests\TestCase;

class ManifestControllerTest extends TestCase
{
    public function test_returns_manifest_with_routes(): void
    {
        $this->get('/microservice/manifest')
            ->assertOk()
            ->assertJsonStructure(['service', 'routes', 'timestamp']);
    }

    public function test_returns_correct_service_name(): void
    {
        $this->app['config']->set('microservice.name', 'pim');

        $this->get('/microservice/manifest')
            ->assertOk()
            ->assertJsonPath('service', 'pim');
    }
}
