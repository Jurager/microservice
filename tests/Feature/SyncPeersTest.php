<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Jurager\Microservice\Manifest\ManifestRepository;
use Jurager\Microservice\Tests\TestCase;

class SyncPeersTest extends TestCase
{
    public function test_sync_pulls_peers_from_their_own_url_alongside_services(): void
    {
        $manifest = static fn (string $service) => Http::response([
            'service' => $service,
            'routes' => [['methods' => ['GET'], 'uri' => '/v1/secure/attributes', 'name' => 'secure_attributes.index']],
        ]);

        Http::fake([
            'pim.svc/*' => $manifest('pim'),
            'api.example.com/*' => $manifest('api'),
        ]);

        $this->app['config']->set('microservice.manifest.services', ['pim']);
        $this->app['config']->set('microservice.peers', ['api' => 'https://api.example.com', 'shop' => '']);
        $this->app['config']->set('microservice.url', 'http://{service}.svc');

        $this->artisan('microservice:sync')->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->url() === 'http://pim.svc/microservice/manifest');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/microservice/manifest');
        Http::assertSentCount(2);

        $registry = $this->app->make(ManifestRepository::class);
        $this->assertNotNull($registry->get('pim'));
        $this->assertSame('api', $registry->get('api')['service']);
    }

    public function test_manifest_services_are_read_from_a_comma_separated_list(): void
    {
        $_ENV['SERVICE_MANIFEST_SERVICES'] = ' pim, oms ,,';

        $this->assertSame(['pim', 'oms'], (require __DIR__.'/../../config/microservice.php')['manifest']['services']);

        unset($_ENV['SERVICE_MANIFEST_SERVICES']);
    }
}
