<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Illuminate\Http\Request;
use Jurager\Microservice\Client\PendingServiceRequest;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Facades\Microservice;
use Jurager\Microservice\Tests\TestCase;

class RemotePaginatorTest extends TestCase
{
    /** @param  array<string, mixed>  $body  The response of the service. */
    private function request(array $body = ['data' => []]): PendingServiceRequest
    {
        Microservice::fake(['pim' => ['GET /v1/products' => $body]]);

        return $this->app->make(ServiceClient::class)->service('pim')->get('/v1/products');
    }

    public function test_a_page_has_the_records_the_total_and_the_meta_of_the_service(): void
    {
        $request = $this->request([
            'data' => [['id' => '3', 'type' => 'product'], ['id' => '4', 'type' => 'product']],
            'meta' => ['total' => 5, 'facets' => ['color' => ['red' => 1]]],
        ])->withQueryParameters(['page' => ['number' => '2', 'size' => '2']]);

        $page = $request->paginate();

        $this->assertSame([3, 4], $page->getCollection()->modelKeys());
        $this->assertSame([5, 2, 2, 3], [$page->total(), $page->perPage(), $page->currentPage(), $page->lastPage()]);
        $this->assertSame(['facets' => ['color' => ['red' => 1]]], $page->meta);
        $this->assertSame(['size' => '2', 'number' => '2'], $request->getQuery()['page']);
    }

    public function test_the_request_asks_for_the_default_page_size_unless_the_query_has_one(): void
    {
        $request = $this->request();
        $page = $request->paginate(30);

        $this->assertSame(['page' => ['size' => 30]], $request->getQuery());
        $this->assertSame([0, 30, 1], [$page->total(), $page->perPage(), $page->currentPage()]);
    }

    public function test_the_pages_are_those_of_the_current_request_and_not_of_the_service(): void
    {
        $this->app->instance('request', Request::create('http://shop.test/v1/catalog'));

        $this->assertSame('http://shop.test/v1/catalog', $this->request()->paginate()->path());
    }

    public function test_a_skipped_request_is_an_empty_page(): void
    {
        $page = $this->request()->skipIf(true)->paginate();

        $this->assertSame([0, 15, 1, []], [$page->total(), $page->perPage(), $page->currentPage(), $page->meta]);
    }
}
