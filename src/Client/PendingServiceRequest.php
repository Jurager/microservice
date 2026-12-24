<?php

declare(strict_types=1);

namespace Jurager\Microservice\Client;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use JsonException;
use Jurager\Microservice\Exceptions\ServiceRequestException;
use Jurager\Microservice\Exceptions\ServiceUnavailableException;
use Jurager\Microservice\Tracing\RequestId;
use LogicException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Build an HTTP request to another service.
 */
class PendingServiceRequest
{
    /**
     * HTTP methods treated as safe to retry.
     */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * The query parameters PHP reads by default (max_input_vars), silently dropping the rest.
     */
    private const int MAX_QUERY_PARAMETERS = 1000;

    protected string $method = 'GET';

    protected string $path = '/';

    /** @var array<string, string> */
    protected array $headers = [];

    /** @var array<string, mixed> */
    protected array $query = [];

    /**
     * Keep JSON as an array until serialization so callers can merge fields.
     */
    protected ?array $json = null;

    /**
     * Raw body supplied by withBody().
     */
    protected ?string $content = null;

    protected string $contentType = 'application/json';

    /** @var list<array<string, mixed>>|null Guzzle-style multipart parts. */
    protected ?array $multipart = null;

    /**
     * A null timeout uses the configured default.
     */
    protected ?int $timeout = null;

    /**
     * Throw ServiceRequestException for a response that is not 2xx.
     */
    protected bool $throwOnFailure = true;

    /**
     * The receiving service can safely deduplicate this write.
     */
    protected bool $idempotent = false;

    /**
     * Skip the network call when retrieving models or a page.
     */
    protected bool $skipped = false;

    /** @var list<callable(array): array> Applied to the query before sending. */
    protected array $queryCallbacks = [];

    public function __construct(
        protected readonly ServiceClient $client,
        protected readonly string $service,
    ) {
    }

    public function get(string $path): static
    {
        return $this->withMethod('GET', $path);
    }

    public function post(string $path, ?array $json = null): static
    {
        return $this->withMethod('POST', $path, $json);
    }

    public function put(string $path, ?array $json = null): static
    {
        return $this->withMethod('PUT', $path, $json);
    }

    public function patch(string $path, ?array $json = null): static
    {
        return $this->withMethod('PATCH', $path, $json);
    }

    public function delete(string $path): static
    {
        return $this->withMethod('DELETE', $path);
    }

    /**
     * Set the request method, path and optional JSON body.
     * Preserve an existing request ID for writes and remove it for safe methods.
     */
    public function withMethod(string $method, string $path, ?array $json = null): static
    {
        // A value put into the path unencoded could add a fragment or a dot segment and reach another resource.
        if (str_contains($path, '#') || array_intersect(explode('/', explode('?', $path, 2)[0]), ['.', '..']) !== []) {
            throw new NotFoundHttpException();
        }

        $this->method = strtoupper($method);
        $this->path = $path;
        $this->json = $json;
        $this->content = null;

        if ($this->isSafe()) {
            unset($this->headers['X-Request-Id']);
        } else {
            $this->headers['X-Request-Id'] ??= (string) Str::uuid();
        }

        return $this;
    }

    /**
     * Whether the request is side-effect free (GET, HEAD, OPTIONS).
     */
    public function isSafe(): bool
    {
        return in_array($this->method, self::SAFE_METHODS, true);
    }

    /** @param  array<string, string>  $headers */
    public function withHeaders(array $headers): static
    {
        $this->headers = [...$this->headers, ...$headers];

        return $this;
    }

    /**
     * Merge query string parameters, dropping null values.
     */
    public function withQueryParameters(array $query): static
    {
        $this->query = [...$this->query, ...self::withoutNulls($query)];

        return $this;
    }

    /**
     * Merge query parameters, combining arrays and comma-separated values.
     */
    public function mergeQueryParameters(array $query): static
    {
        foreach (self::withoutNulls($query) as $key => $value) {
            $existing = $this->query[$key] ?? null;

            // Move updated keys to the end of the query string.
            unset($this->query[$key]);

            $this->query[$key] = match (true) {
                is_string($value) && is_string($existing) => self::mergeCsv($existing, $value),
                is_array($value) && is_array($existing) => self::mergeArrays($existing, $value),
                default => $value,
            };
        }

        return $this;
    }

    private static function mergeCsv(string $existing, string $incoming): string
    {
        $values = [...explode(',', $existing), ...explode(',', $incoming)];

        // Preserve the original filtering of empty strings and "0".
        $values = array_filter($values);

        return implode(',', array_unique($values));
    }

    /**
     * Merge nested maps and move updated keys to the end.
     * If either array is a list, use the incoming array as a whole.
     */
    private static function mergeArrays(array $existing, array $incoming): array
    {
        if (array_is_list($existing) || array_is_list($incoming)) {
            return $incoming;
        }

        foreach ($incoming as $key => $value) {
            $current = $existing[$key] ?? null;
            unset($existing[$key]);

            $existing[$key] = is_array($current) && is_array($value)
                ? self::mergeArrays($current, $value)
                : $value;
        }

        return $existing;
    }

    /**
     * Send the given array as the JSON body.
     */
    public function withJson(array $json): static
    {
        $this->json = $json;
        $this->content = null;

        return $this;
    }

    /**
     * Merge fields into the JSON body, dropping null values.
     */
    public function mergeJson(array $fields): static
    {
        return $this->withJson([
            ...($this->json ?? []),
            ...self::withoutNulls($fields),
        ]);
    }

    /**
     * Forward the raw body without encoding it again.
     */
    public function withBody(string $content, string $contentType = 'application/json'): static
    {
        $this->content = $content;
        $this->contentType = $contentType;
        $this->json = null;

        return $this;
    }

    /** @param  list<array<string, mixed>>  $multipart  Guzzle multipart form data. */
    public function withMultipart(array $multipart): static
    {
        $this->multipart = $multipart;

        return $this;
    }

    public function timeout(int $seconds): static
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Return non-2xx responses from send() without throwing.
     */
    public function withoutThrowing(): static
    {
        $this->throwOnFailure = false;

        return $this;
    }

    /**
     * Allow retries when the service deduplicates writes by X-Request-Id.
     * Supply a key to reuse the same ID across requests for this operation.
     */
    public function idempotent(?string $key = null): static
    {
        $this->idempotent = true;

        if ($key !== null) {
            $this->headers['X-Request-Id'] = RequestId::for($key);
        }

        return $this;
    }

    /**
     * Once skipped, model helpers return empty results and send() throws.
     */
    public function skipIf(bool $condition): static
    {
        $this->skipped = $this->skipped || $condition;

        return $this;
    }

    /**
     * Register a query transformation to apply whenever the query is read.
     *
     * @param  callable(array): array  $callback
     */
    public function mapQuery(callable $callback): static
    {
        $this->queryCallbacks[] = $callback;

        return $this;
    }

    /**
     * Send the request.
     *
     * @throws ServiceUnavailableException
     * @throws ServiceRequestException unless withoutThrowing() was called
     */
    public function send(): ServiceResponse
    {
        if ($this->skipped) {
            throw new LogicException(
                'A request skipped with skipIf() has no response; '
                .'use models(), model() or paginate() to receive nothing.'
            );
        }

        $response = $this->client->send($this);

        if ($this->throwOnFailure && ! $response->successful()) {
            throw $this->failure($response);
        }

        return $response;
    }

    /**
     * Retrieve the response records as remote models.
     *
     * @return Collection<int, RemoteModel>
     */
    public function models(): Collection
    {
        return $this->skipped ? new Collection() : $this->send()->models();
    }

    /**
     * Return the first matching model, if any.
     */
    public function model(): ?RemoteModel
    {
        return $this->models()->first();
    }

    /**
     * Fetch a page of models. Explicit page parameters override the default size.
     */
    public function paginate(int $perPage = 15): RemotePaginator
    {
        $page = ['size' => $perPage, ...($this->query['page'] ?? [])];
        $this->query['page'] = $page;

        $response = $this->skipped ? null : $this->send();
        $models = $response?->models() ?? new Collection();
        $meta = (array) $response?->json('meta');

        $total = (int) ($meta['total'] ?? $models->count());
        $size = max(1, (int) $page['size']);
        $number = max(1, (int) ($page['number'] ?? 1));

        unset($meta['total']);

        return new RemotePaginator($models, $total, $size, $number, $meta);
    }

    /**
     * Fetch records by an arbitrary set of values, in chunks sent concurrently.
     *
     * @param  array<int, mixed>  $values
     * @param  callable(static, array<int, mixed>): static  $callback  Configures one chunk's request from a copy of this one.
     * @return Collection<int, RemoteModel>
     *
     * @throws ServiceUnavailableException
     * @throws ServiceRequestException when any chunk's response is not 2xx
     */
    public function chunk(
        array $values,
        callable $callback,
        int $chunkSize = 100,
        int $concurrency = 5,
    ): Collection {
        if ($values === []) {
            return new Collection();
        }

        $requests = [];

        $chunks = array_chunk(array_values($values), max(1, $chunkSize));

        foreach ($chunks as $chunk) {
            $request = clone $this;

            // Give each write a distinct ID to prevent replaying another chunk’s response.
            if (! $request->isSafe()) {
                $request->headers['X-Request-Id'] = (string) Str::uuid();
            }

            $requests[] = $callback($request, $chunk);
        }

        $models = new Collection();

        foreach ($this->client->parallel($requests, $concurrency) as $key => $response) {
            if (! $response->successful()) {
                throw $requests[$key]->failure($response);
            }

            $models = $models->concat($response->models());
        }

        return $models;
    }

    /**
     * Return the input values whose lookup returned HTTP 404.
     *
     * @param  array<int|string, mixed>  $values
     * @param  callable(mixed): string  $path  Build the lookup path for a value.
     * @return list<mixed>
     *
     * @throws ServiceUnavailableException
     * @throws ServiceRequestException for non-2xx responses other than 404
     */
    public function missing(array $values, callable $path): array
    {
        if ($values === []) {
            return [];
        }

        $requests = array_map(
            fn (mixed $value): static => (clone $this)->get($path($value)),
            $values,
        );

        $missing = [];

        foreach ($this->client->parallel($requests) as $key => $response) {
            if ($response->status() === 404) {
                $missing[] = $values[$key];
                continue;
            }

            if (! $response->successful()) {
                throw $requests[$key]->failure($response);
            }
        }

        return $missing;
    }

    /**
     * Whether the response may be reused for the rest of the current request or job.
     */
    public function shouldMemoize(): bool
    {
        return in_array($this->method, ['GET', 'HEAD'], true) && $this->multipart === null;
    }

    /**
     * Whether a failed attempt may be repeated without applying the request twice.
     */
    public function isRepeatable(): bool
    {
        return $this->isSafe() || $this->idempotent;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * The query string parameters, after mapQuery() callbacks.
     */
    public function getQuery(): array
    {
        $query = $this->query;

        foreach ($this->queryCallbacks as $callback) {
            $query = $callback($query);
        }

        return $query;
    }

    /**
     * The query string exactly as it is sent.
     */
    public function getQueryString(): string
    {
        $query = http_build_query($this->getQuery(), '', '&', PHP_QUERY_RFC3986);

        // Sent anyway, the parameters past the limit would never reach the service, whatever they restrict.
        if (substr_count($query, '&') >= self::MAX_QUERY_PARAMETERS) {
            throw new BadRequestHttpException('Too many query parameters.');
        }

        return $query;
    }

    /**
     * The request target: the path followed by its query string, if any.
     */
    public function target(): string
    {
        $query = $this->getQueryString();

        if ($query === '') {
            return $this->path;
        }

        // A path with its own query takes no parameters: an unencoded value could have added that query.
        if (str_contains($this->path, '?')) {
            throw new NotFoundHttpException();
        }

        return $this->path.'?'.$query;
    }

    public function getJson(): ?array
    {
        return $this->json;
    }

    /**
     * Return the raw body or encode the configured JSON payload.
     *
     * @throws JsonException
     */
    public function getBody(): ?string
    {
        if ($this->content !== null || $this->json === null) {
            return $this->content;
        }

        return json_encode(
            $this->json,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public function getContentType(): string
    {
        return $this->content !== null ? $this->contentType : 'application/json';
    }

    public function getMultipart(): ?array
    {
        return $this->multipart;
    }

    public function getTimeout(): ?int
    {
        return $this->timeout;
    }

    /**
     * Build an exception from a failed service response.
     */
    protected function failure(ServiceResponse $response): ServiceRequestException
    {
        $body = $response->json();

        return new ServiceRequestException(
            $response->status(),
            body: is_array($body) ? $body : [],
            service: $this->service,
        );
    }

    /** @return array<array-key, mixed> */
    private static function withoutNulls(array $values): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $result[$key] = self::withoutNulls($value);
            } elseif ($value !== null) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
