<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Illuminate\Container\Attributes\Config;
use Jurager\Microservice\Client\ServiceClient;

/**
 * Reads the log records of any service: this one from its store, others through /microservice/logs.
 */
class ServiceLogs
{
    public function __construct(
        private readonly LogStore $store,
        private readonly ServiceClient $client,
        #[Config('microservice.name', 'app')] private readonly string $name = 'app',
    ) {
    }

    /**
     * The latest records of the service matching the query, newest first, and whether older ones were left out.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     */
    public function read(string $service, LogQuery $query): array
    {
        if ($service === $this->name) {
            return $this->store->read($query);
        }

        $body = $this->client->service($service)
            ->get('/microservice/logs')
            ->withQueryParameters(array_filter($query->toArray(), static fn (mixed $value): bool => $value !== null))
            ->send()
            ->json();

        return [
            'entries' => array_values((array) ($body['entries'] ?? [])),
            'more' => (bool) ($body['more'] ?? false),
        ];
    }
}
