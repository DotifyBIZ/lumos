<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * Maps a method and a path to a handler. Patterns use "{name}" for one path
 * segment, "{name:regex}" for a custom match and "{name:.*}" for the rest of
 * the path. Routes match in the order they were added.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /**
     * @param callable|array{class-string, string} $handler [Controller::class, 'method'] or a callable
     * @param array<string, mixed> $options
     */
    public function get(string $pattern, callable|array $handler, array $options = []): void
    {
        $this->add(['GET', 'HEAD'], $pattern, $handler, $options);
    }

    /**
     * @param callable|array{class-string, string} $handler [Controller::class, 'method'] or a callable
     * @param array<string, mixed> $options
     */
    public function post(string $pattern, callable|array $handler, array $options = []): void
    {
        $this->add(['POST'], $pattern, $handler, $options);
    }

    /**
     * @param list<string> $methods
     * @param callable|array{class-string, string} $handler [Controller::class, 'method'] or a callable
     * @param array<string, mixed> $options
     */
    public function add(array $methods, string $pattern, callable|array $handler, array $options = []): void
    {
        $names = [];
        $regex = preg_replace_callback(
            '/\{([a-z][a-zA-Z0-9_]*)(?::((?:[^{}]|\{[^{}]*\})+))?\}/',
            static function (array $match) use (&$names): string {
                $names[] = $match[1];

                return '(' . ($match[2] ?? '[^/]+') . ')';
            },
            $pattern,
        );

        $this->routes[] = new Route(
            methods: $methods,
            pattern: $pattern,
            regex: '#^' . $regex . '$#u',
            params: $names,
            handler: $handler,
            options: $options,
        );
    }

    /**
     * The first route that matches, with its parameters. When the path matches
     * only under other methods, the result says which, for a 405.
     */
    public function match(string $method, string $path): RouteMatch
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route->regex, $path, $matches) !== 1) {
                continue;
            }
            if (!in_array($method, $route->methods, true)) {
                array_push($allowed, ...$route->methods);
                continue;
            }
            $params = [];
            foreach ($route->params as $index => $name) {
                $params[$name] = $matches[$index + 1];
            }

            return new RouteMatch($route, $params, []);
        }

        return new RouteMatch(null, [], array_values(array_unique($allowed)));
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }
}
