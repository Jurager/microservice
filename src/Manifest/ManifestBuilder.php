<?php

declare(strict_types=1);

namespace Jurager\Microservice\Manifest;

use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Routing\Route;

/**
 * Build a manifest of routes exposed by the service.
 */
class ManifestBuilder
{
    /**
     * @param  string  $service  Service name.
     * @param  string|list<string>  $prefix  Route prefixes as a comma-separated string or list.
     */
    public function __construct(
        private readonly Registrar $router,
        #[Config('microservice.name', 'app')]
        private readonly string $service = 'app',
        #[Config('microservice.manifest.prefix', '')]
        private readonly string|array $prefix = '',
    ) {
    }

    /**
     * @return array{service: string, routes: list<array<string, mixed>>, timestamp: string}
     */
    public function build(): array
    {
        return [
            'service' => $this->service,
            'routes' => $this->routes(),
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * Collect routes matching the configured prefixes.
     *
     * @return list<array<string, mixed>>
     */
    private function routes(): array
    {
        $prefixes = $this->prefixes();
        $routes = [];

        /** @var Route $route */
        foreach ($this->router->getRoutes() as $route) {
            if (! self::matchesPrefix($route->uri(), $prefixes)) {
                continue;
            }

            $methods = array_diff($route->methods(), ['HEAD']);

            if ($methods === []) {
                continue;
            }

            $routes[] = self::describeRoute($route, array_values($methods));
        }

        return $routes;
    }

    /**
     * Build a route definition, omitting null attributes.
     *
     * @param  list<string>  $methods
     * @return array<string, mixed>
     */
    private static function describeRoute(Route $route, array $methods): array
    {
        $attributes = [
            'methods' => $methods,
            'uri' => '/'.ltrim($route->uri(), '/'),
            'name' => $route->getName(),
            ...($route->getMetadata() ?? []),
        ];

        return array_filter($attributes, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Normalize the configured prefixes and discard empty values.
     *
     * @return list<string>
     */
    private function prefixes(): array
    {
        $prefixes = is_array($this->prefix)
            ? $this->prefix
            : explode(',', $this->prefix);

        $prefixes = array_map('trim', $prefixes);
        $prefixes = array_filter($prefixes, static fn (string $prefix): bool => $prefix !== '');

        return array_values($prefixes);
    }

    /**
     * Match complete URI segments. An empty prefix list exposes all routes.
     *
     * @param  list<string>  $prefixes
     */
    private static function matchesPrefix(string $uri, array $prefixes): bool
    {
        if ($prefixes === []) {
            return true;
        }

        return array_any($prefixes, static fn (string $prefix): bool =>
            $uri === $prefix || str_starts_with($uri, $prefix.'/')
        );
    }
}
