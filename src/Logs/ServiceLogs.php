<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

use Illuminate\Container\Attributes\Config;
use Jurager\Microservice\Client\PendingServiceRequest;
use Jurager\Microservice\Client\ServiceClient;
use Jurager\Microservice\Client\ServiceResponse;
use Jurager\Microservice\Exceptions\ServiceUnavailableException;
use Monolog\Level;

/**
 * Reads the log records of services: this one from its store, others through /microservice/logs.
 */
class ServiceLogs
{
    /**
     * @param  list<string>  $services
     * @param  array<string, string|null>  $peers
     */
    public function __construct(
        private readonly LogStore $store,
        private readonly ServiceClient $client,
        #[Config('microservice.name', 'app')] private readonly string $name = 'app',
        #[Config('microservice.manifest.services', [])] private readonly array $services = [],
        #[Config('microservice.peers', [])] private readonly array $peers = [],
    ) {
    }

    /**
     * The services whose records can be read.
     *
     * @return list<string>
     */
    public function services(): array
    {
        return array_values(array_unique([...$this->services, ...array_keys($this->peers), $this->name]));
    }

    /**
     * The latest records of a service, or of every service, newest first, and whether older ones were left out.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool, unavailable: list<string>}
     */
    public function read(?string $service, LogQuery $query): array
    {
        if ($service !== null) {
            return $this->merge([$service => $this->fetch($service, $query)], $query);
        }

        $results = $this->fetchAll(array_fill_keys($this->services(), $query));
        $unavailable = array_values(array_diff($this->services(), array_keys($results)));

        return [...$this->merge($results, $query), 'unavailable' => $unavailable];
    }

    /**
     * Put the records of the services into one list.
     *
     * @param  array<string, array{entries: list<array<string, mixed>>, more: bool}>  $results
     * @return array{entries: list<array<string, mixed>>, more: bool, unavailable: list<string>}
     */
    private function merge(array $results, LogQuery $query): array
    {
        $entries = [];
        $more = false;

        foreach ($results as $service => $result) {
            foreach ($result['entries'] as $entry) {
                $entries[] = ['service' => $service, ...$entry];
            }

            $more = $more || $result['more'];
        }

        return [
            'entries' => $this->withCauses(array_slice(LogStore::newestFirst($entries), 0, $query->limit)),
            'more' => $more || count($entries) > $query->limit,
            'unavailable' => [],
        ];
    }

    /** @return array{entries: list<array<string, mixed>>, more: bool} */
    private function fetch(string $service, LogQuery $query): array
    {
        return $service === $this->name
            ? $this->store->read($query)
            : self::parse($this->request($service, $query)->send());
    }

    /**
     * Read several services at once, leaving out the ones that do not answer.
     *
     * @param  array<string, LogQuery>  $queries
     * @return array<string, array{entries: list<array<string, mixed>>, more: bool}>
     */
    private function fetchAll(array $queries): array
    {
        $results = [];
        $requests = [];

        foreach ($queries as $service => $query) {
            if ($service === $this->name) {
                $results[$service] = $this->store->read($query);
            } else {
                $requests[$service] = $this->request($service, $query)->timeout(3);
            }
        }

        foreach ($this->answers($requests) as $service => $response) {
            if ($response->successful()) {
                $results[$service] = self::parse($response);
            }
        }

        return $results;
    }

    /**
     * Send the requests at once. The answered ones are memoized, so only the rest are sent again.
     *
     * @param  array<string, PendingServiceRequest>  $requests
     * @return array<string|int, ServiceResponse>
     */
    private function answers(array $requests): array
    {
        try {
            return $this->client->parallel($requests);
        } catch (ServiceUnavailableException $e) {
            unset($requests[$e->service]);

            return $this->answers($requests);
        }
    }

    private function request(string $service, LogQuery $query): PendingServiceRequest
    {
        return $this->client->service($service)
            ->get('/microservice/logs')
            ->withQueryParameters($query->toArray());
    }

    /** @return array{entries: list<array<string, mixed>>, more: bool} */
    private static function parse(ServiceResponse $response): array
    {
        $body = $response->json();

        return [
            'entries' => array_values((array) ($body['entries'] ?? [])),
            'more' => (bool) ($body['more'] ?? false),
        ];
    }

    /**
     * Give failures the error that caused them, logged in the same trace.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function withCauses(array $entries): array
    {
        $traceIds = [];

        foreach ($entries as $entry) {
            $service = $this->failedService($entry);

            if ($service !== null) {
                $traceIds[$service][] = $entry['extra']['trace_id'];
            }
        }

        $errors = $this->fetchAll(array_map(
            static fn (array $ids): LogQuery => new LogQuery(level: Level::Error, traceIds: array_values(array_unique($ids)), limit: 500),
            $traceIds,
        ));

        return array_map(function (array $entry) use ($errors): array {
            $service = $this->failedService($entry);

            return $service !== null && isset($errors[$service])
                ? self::withCause($entry, $service, $errors[$service]['entries'])
                : $entry;
        }, $entries);
    }

    /**
     * Get the service that knows the cause of a failure recorded without one.
     *
     * @param  array<string, mixed>  $entry
     */
    private function failedService(array $entry): ?string
    {
        if (($entry['level'] ?? null) !== 'error' || ! isset($entry['extra']['trace_id'])) {
            return null;
        }

        $context = $entry['context'] ?? [];
        $exception = $context['exception'] ?? [];

        if (! is_array($exception) || isset($exception['previous'])) {
            return null;
        }

        if ($exception === [] && ($entry['type'] ?? null) === LogType::Schedule->value) {
            return $entry['service'];
        }

        $service = $context['service'] ?? $context['upstream_service'] ?? null;

        return in_array($service, $this->services(), true) ? $service : null;
    }

    /**
     * Add the closest error of the trace to the record.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<array<string, mixed>>  $errors
     * @return array<string, mixed>
     */
    private static function withCause(array $entry, string $service, array $errors): array
    {
        $loggedAt = LogStore::timestamp($entry);

        $error = collect($errors)
            ->where('extra.trace_id', $entry['extra']['trace_id'])
            ->where('id', '!==', $entry['id'])
            ->sortBy(static fn (array $error): int => abs(LogStore::timestamp($error) - $loggedAt))
            ->first();

        if ($error === null) {
            return $entry;
        }

        $exception = $error['context']['exception'] ?? null;
        $cause = ['service' => $service, ...(is_array($exception) ? $exception : ['message' => $error['message']])];

        if (isset($entry['context']['exception'])) {
            $entry['context']['exception']['previous'] = $cause;
        } else {
            $entry['context']['exception'] = $cause;
        }

        return $entry;
    }
}
