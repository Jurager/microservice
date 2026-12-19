<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tests\Feature;

use Jurager\Microservice\Exceptions\ServiceRequestException;
use Jurager\Microservice\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ServiceRequestExceptionTest extends TestCase
{
    private const array BODY = ['message' => 'The name is taken.', 'errors' => ['name' => ['The name is taken.']], 'product_id' => 42];

    protected function defineRoutes($router): void
    {
        $router->get('/failure/{status}', fn (int $status) => throw new ServiceRequestException($status, body: self::BODY, service: 'pim'));
    }

    #[TestWith(['application/json'])]
    #[TestWith(['text/html'])]
    public function test_the_client_gets_the_answer_of_the_service_whatever_it_accepts(string $accept): void
    {
        $this->get('/failure/422', ['Accept' => $accept])->assertStatus(422)->assertExactJson(self::BODY);
    }

    #[TestWith([500])]
    #[TestWith([401])]
    public function test_a_failure_that_is_not_the_clients_hides_the_answer_of_the_service(int $status): void
    {
        $this->getJson("/failure/{$status}")
            ->assertStatus(502)
            ->assertJsonPath('message', "Service [pim] request failed with status {$status}.")
            ->assertDontSee('The name is taken.');
    }

    public function test_the_log_context_names_the_service_and_its_status(): void
    {
        $this->assertSame(
            ['upstream_service' => 'pim', 'upstream_status' => 500, 'http_status' => 502],
            (new ServiceRequestException(500, service: 'pim'))->context(),
        );
    }
}
