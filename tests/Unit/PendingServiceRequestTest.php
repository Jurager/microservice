<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Jurager\Microservice\Client\PendingServiceRequest;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Client\ServiceResponse;
use Jurager\Microservice\Exceptions\ServiceRequestException;
use Jurager\Microservice\Tracing\RequestId;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PendingServiceRequestTest extends TestCase
{
    private PendingServiceRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = new PendingServiceRequest(Mockery::mock(ServiceClient::class), 'oms');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private static function response(int $status = 200, array|string $body = []): ServiceResponse
    {
        return new ServiceResponse(new Response($status, [], is_array($body) ? json_encode($body) : $body));
    }

    /** A client answering send() and parallel() with the given responses, in order. */
    private static function client(ServiceResponse ...$responses): ServiceClient
    {
        $client = Mockery::mock(ServiceClient::class);
        $client->shouldReceive('send')->andReturnUsing(static function () use (&$responses): ServiceResponse {
            return array_shift($responses);
        });
        $client->shouldReceive('parallel')->andReturnUsing(static function (array $requests) use (&$responses): array {
            return array_map(static function () use (&$responses): ServiceResponse {
                return array_shift($responses);
            }, $requests);
        });

        return $client;
    }

    public function test_verbs_set_method_path_and_json_body(): void
    {
        $this->request->post('/api/orders', ['item' => 1]);

        $this->assertSame('POST', $this->request->getMethod());
        $this->assertSame('/api/orders', $this->request->getPath());
        $this->assertSame(['item' => 1], $this->request->getJson());
        $this->assertSame('{"item":1}', $this->request->getBody());

        $this->request->delete('/api/orders/1');

        $this->assertSame('DELETE', $this->request->getMethod());
        $this->assertNull($this->request->getBody());
    }

    public static function pathsLeavingTheirResource(): array
    {
        return [
            'a fragment' => ['/v1/products/phone#'],
            'a dot segment' => ['/v1/categories/../imports'],
        ];
    }

    #[DataProvider('pathsLeavingTheirResource')]
    public function test_a_path_with_a_fragment_or_a_dot_segment_is_not_found(string $path): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->request->get($path);
    }

    public function test_dots_inside_a_segment_stay_in_the_path(): void
    {
        $this->assertSame('/v1/entries/a..b', $this->request->get('/v1/entries/a..b')->getPath());
    }

    public function test_a_path_with_its_own_query_is_sent_as_it_is(): void
    {
        $this->assertSame('/v1/callback?z=1&a[]=2&path=../x', $this->request->post('/v1/callback?z=1&a[]=2&path=../x')->target());
    }

    public function test_a_path_with_its_own_query_takes_no_query_parameters(): void
    {
        $this->request->get('/v1/products/phone?include=prices')->withQueryParameters(['filter' => ['is_active' => 1]]);

        $this->expectException(NotFoundHttpException::class);

        $this->request->target();
    }

    public function test_a_query_longer_than_a_service_reads_is_refused(): void
    {
        $this->request->get('/v1/orders')->withQueryParameters(['ids' => array_fill(0, 1000, 1)]);

        $this->assertSame(999, substr_count($this->request->getQueryString(), '&'));

        $this->request->withQueryParameters(['filter' => ['status' => 'new']]);

        $this->expectException(BadRequestHttpException::class);

        $this->request->getQueryString();
    }

    public function test_a_write_gets_a_request_id_and_a_read_drops_it(): void
    {
        $this->request->post('/api/orders');
        $this->assertArrayHasKey('X-Request-Id', $this->request->getHeaders());

        $this->request->get('/api/orders');
        $this->assertArrayNotHasKey('X-Request-Id', $this->request->getHeaders());
    }

    public function test_with_headers_merges_headers(): void
    {
        $this->request->withHeaders(['X-Foo' => 'bar'])->withHeaders(['X-Baz' => 'qux']);

        $this->assertSame(['X-Foo' => 'bar', 'X-Baz' => 'qux'], $this->request->getHeaders());
    }

    public function test_with_query_parameters_merges_and_drops_nulls(): void
    {
        $this->request->withQueryParameters(['page' => 1, 'q' => null])->withQueryParameters(['limit' => 10]);

        $this->assertSame(['page' => 1, 'limit' => 10], $this->request->getQuery());
    }

    public function test_merge_query_parameters_joins_comma_lists_and_merges_arrays(): void
    {
        $this->request
            ->withQueryParameters(['sort' => 'name', 'filter' => ['a' => 1]])
            ->mergeQueryParameters(['sort' => 'price,name', 'filter' => ['b' => 2]]);

        $this->assertSame(['sort' => 'name,price', 'filter' => ['a' => 1, 'b' => 2]], $this->request->getQuery());
    }

    public function test_merged_query_parameters_go_last_so_they_win_over_equivalent_keys(): void
    {
        $this->request
            ->withQueryParameters(['filter' => ['customer.user_id' => ['eq' => 1], 'customer' => ['user_id' => ['eq' => 99]], 'status' => 'new']])
            ->mergeQueryParameters(['filter' => ['customer.user_id' => ['eq' => 7]]]);

        $this->assertSame(
            ['filter' => ['customer' => ['user_id' => ['eq' => 99]], 'status' => 'new', 'customer.user_id' => ['eq' => 7]]],
            $this->request->getQuery(),
        );
    }

    public function test_merge_query_parameters_replaces_lists_instead_of_merging_them_by_index(): void
    {
        $this->request
            ->withQueryParameters(['filter' => ['and' => [['id' => ['in' => '123']]], 'ids' => [5, 6, 7]]])
            ->mergeQueryParameters(['filter' => ['and' => [['category_id' => ['tree' => '10']]], 'ids' => [1]]]);

        $this->assertSame(['filter' => ['and' => [['category_id' => ['tree' => '10']]], 'ids' => [1]]], $this->request->getQuery());
    }

    public function test_map_query_changes_the_query_that_is_sent(): void
    {
        $this->request->get('/v1/products')
            ->withQueryParameters(['page' => 1])
            ->mapQuery(static fn (array $query): array => [...$query, 'filter' => ['search' => 'lamp']]);

        $this->assertSame('/v1/products?page=1&filter%5Bsearch%5D=lamp', $this->request->target());
    }

    public function test_with_json_replaces_and_merge_json_merges_dropping_nulls(): void
    {
        $this->request->post('/api/orders', ['a' => 1])->withJson(['b' => 2]);
        $this->assertSame(['b' => 2], $this->request->getJson());

        $this->request->mergeJson(['c' => null, 'qty' => 0, 'active' => false, 'name' => '']);
        $this->assertSame(['b' => 2, 'qty' => 0, 'active' => false, 'name' => ''], $this->request->getJson());
    }

    public function test_with_body_sends_content_as_given(): void
    {
        $this->request->post('/api/orders', ['a' => 1])->withBody('<order/>', 'application/xml');

        $this->assertNull($this->request->getJson());
        $this->assertSame('<order/>', $this->request->getBody());
        $this->assertSame('application/xml', $this->request->getContentType());
    }

    public function test_timeout_and_multipart(): void
    {
        $this->assertNull($this->request->getTimeout());
        $this->assertNull($this->request->getMultipart());

        $parts = [['name' => 'import_type', 'contents' => 'products']];
        $this->request->timeout(10)->withMultipart($parts);

        $this->assertSame(10, $this->request->getTimeout());
        $this->assertSame($parts, $this->request->getMultipart());
    }

    public function test_only_safe_requests_and_idempotent_writes_are_repeatable(): void
    {
        $this->assertTrue($this->request->get('/a')->isRepeatable());
        $this->assertFalse($this->request->post('/a')->isRepeatable());
        $this->assertTrue($this->request->post('/a')->idempotent()->isRepeatable());
    }

    public function test_an_idempotency_key_gives_a_write_the_same_request_id_on_every_send(): void
    {
        $id = static fn (string $key): string => (new PendingServiceRequest(Mockery::mock(ServiceClient::class), 'oms'))
            ->post('/api/orders')
            ->idempotent($key)
            ->getHeaders()['X-Request-Id'];

        $this->assertSame($id('checkout:1'), $id('checkout:1'));
        $this->assertNotSame($id('checkout:1'), $id('checkout:2'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id('checkout:1'));
    }

    public function test_an_idempotency_key_is_kept_whenever_the_method_is_set(): void
    {
        $this->request->idempotent('checkout:1')->post('/api/orders');

        $this->assertSame(RequestId::for('checkout:1'), $this->request->getHeaders()['X-Request-Id']);
        $this->assertTrue($this->request->isRepeatable());
    }

    public function test_get_is_memoized_and_post_is_not(): void
    {
        $this->assertTrue($this->request->get('/api/orders')->shouldMemoize());
        $this->assertFalse($this->request->post('/api/orders', ['a' => 1])->shouldMemoize());
    }

    public function test_a_skipped_request_cannot_be_sent(): void
    {
        $this->expectException(LogicException::class);

        $this->request->get('/api/orders')->skipIf(true)->send();
    }

    public function test_skip_if_false_sends_the_request(): void
    {
        $models = (new PendingServiceRequest(self::client(self::response(body: ['data' => [['id' => '1', 'type' => 'order']]])), 'oms'))
            ->get('/api/orders')->skipIf(false)->models();

        $this->assertSame([1], $models->modelKeys());
    }

    public function test_send_returns_a_successful_response(): void
    {
        $response = self::response();

        $this->assertSame($response, (new PendingServiceRequest(self::client($response), 'oms'))->get('/api/orders')->send());
    }

    public function test_send_throws_with_the_upstream_errors_on_failure(): void
    {
        $body = ['message' => 'Name is required', 'errors' => ['name' => ['Name is required']]];

        try {
            (new PendingServiceRequest(self::client(self::response(422, $body)), 'oms'))->get('/api/orders')->send();
            $this->fail('Expected ServiceRequestException');
        } catch (ServiceRequestException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('oms', $e->service);
            $this->assertSame($body, $e->body);
        }
    }

    public function test_without_throwing_returns_a_failed_response(): void
    {
        $response = (new PendingServiceRequest(self::client(self::response(404)), 'pim'))->get('/v1/currencies/1')->withoutThrowing()->send();

        $this->assertSame(404, $response->status());
    }

    public function test_models_and_model_read_the_records_of_the_response(): void
    {
        $body = ['data' => [['id' => '1', 'type' => 'product', 'attributes' => ['code' => 'phone']], ['id' => '2', 'type' => 'product']]];

        $models = (new PendingServiceRequest(self::client(self::response(body: $body)), 'pim'))->get('/v1/products')->models();
        $model = (new PendingServiceRequest(self::client(self::response(body: ['data' => $body['data'][0]])), 'pim'))->get('/v1/products/1')->model();

        $this->assertSame([1, 2], $models->modelKeys());
        $this->assertSame('phone', $model->code);
    }

    public function test_a_skipped_request_has_no_models(): void
    {
        // The mocked client expects no send(), so a clean result proves nothing was sent.
        $this->assertTrue($this->request->get('/v1/products')->skipIf(true)->models()->isEmpty());
        $this->assertNull($this->request->get('/v1/products/1')->skipIf(true)->model());
    }

    public function test_chunk_has_no_models_without_a_request(): void
    {
        $this->assertTrue($this->request->get('/v1/products')->chunk([], fn ($request) => $request)->isEmpty());
    }

    public function test_chunk_lets_the_caller_shape_each_chunk_and_joins_their_models(): void
    {
        $client = Mockery::mock(ServiceClient::class);
        $client->shouldReceive('parallel')->once()->andReturnUsing(function (array $requests, int $concurrency) {
            $this->assertSame(5, $concurrency);
            $this->assertSame([['ids' => [1]], ['ids' => [2]]], array_map(fn (PendingServiceRequest $r) => $r->getJson(), $requests));

            return [self::response(body: ['data' => [['id' => '1']]]), self::response(body: ['data' => [['id' => '2']]])];
        });

        $result = (new PendingServiceRequest($client, 'pim'))
            ->get('/v1/products')
            ->chunk([1, 2], fn ($request, $values) => $request->withJson(['ids' => $values]), chunkSize: 1);

        $this->assertSame([1, 2], $result->modelKeys());
    }

    public function test_chunk_throws_on_a_failed_chunk(): void
    {
        $this->expectException(ServiceRequestException::class);

        (new PendingServiceRequest(self::client(self::response(500)), 'pim'))
            ->get('/v1/products')
            ->chunk([1], fn ($request, $values) => $request->withJson(['ids' => $values]));
    }

    public function test_chunks_of_a_write_carry_their_own_request_ids(): void
    {
        $client = Mockery::mock(ServiceClient::class);
        $client->shouldReceive('parallel')->once()->andReturnUsing(function (array $requests) {
            $ids = array_map(fn (PendingServiceRequest $r) => $r->getHeaders()['X-Request-Id'], $requests);

            $this->assertCount(2, array_unique($ids));

            return [];
        });

        (new PendingServiceRequest($client, 'pim'))
            ->post('/v1/products/search')
            ->chunk([1, 2], fn ($request, $values) => $request->withJson(['ids' => $values]), chunkSize: 1);
    }

    public function test_missing_returns_empty_array_without_a_request(): void
    {
        $this->assertSame([], $this->request->missing([], fn ($value) => "/v1/price_types/{$value}"));
    }

    public function test_missing_returns_the_values_answered_with_404_keeping_the_request_settings(): void
    {
        $client = Mockery::mock(ServiceClient::class);
        $client->shouldReceive('parallel')->once()->andReturnUsing(function (array $requests) {
            $this->assertSame(['/v1/price_types/1', '/v1/price_types/sku-b'], array_values(array_map(fn ($r) => $r->getPath(), $requests)));

            foreach ($requests as $request) {
                $this->assertSame('GET', $request->getMethod());
                $this->assertSame('de', $request->getHeaders()['Accept-Language']);
                $this->assertSame(3, $request->getTimeout());
            }

            return [0 => self::response(), 1 => self::response(404)];
        });

        $result = (new PendingServiceRequest($client, 'pim'))
            ->withHeaders(['Accept-Language' => 'de'])
            ->timeout(3)
            ->missing([1, 'sku-b'], fn ($value) => "/v1/price_types/{$value}");

        $this->assertSame(['sku-b'], $result);
    }

    public function test_missing_throws_when_existence_cannot_be_determined(): void
    {
        $this->expectException(ServiceRequestException::class);

        (new PendingServiceRequest(self::client(self::response(404), self::response(500)), 'pim'))
            ->missing([1, 2], fn ($value) => "/v1/price_types/{$value}");
    }
}
