<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * Maps a method and a path to a handler. Patterns use "{name}" for one path
 * segment, "{name:regex}" for a custom match and "{name:.*}" for the rest of
 * the path. Routes match in the order they were added; a route with the
 * option "fallback" gives way to a 405 when an earlier route has the path.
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
        // Literal text is quoted, and each placeholder becomes a named group, so a
        // group inside a custom regex cannot shift the parameters.
        preg_match_all(
            '/\{([a-z][a-zA-Z0-9_]*)(?::((?:[^{}]|\{[^{}]*\})+))?\}/',
            $pattern,
            $placeholders,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        $names = [];
        $regex = '';
        $offset = 0;
        foreach ($placeholders as $placeholder) {
            [$whole, $position] = $placeholder[0];
            $name = $placeholder[1][0];
            $custom = isset($placeholder[2]) && $placeholder[2][1] !== -1 ? $placeholder[2][0] : '[^/]+';
            $regex .= preg_quote(substr($pattern, $offset, $position - $offset), '#') . '(?P<' . $name . '>' . $custom . ')';
            $names[] = $name;
            $offset = $position + strlen($whole);
        }
        $regex .= preg_quote(substr($pattern, $offset), '#');

        $this->routes[] = new Route(
            methods: $methods,
            pattern: $pattern,
            regex: '#^' . $regex . '$#uD',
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
            if ($allowed !== [] && $route->option('fallback') === true) {
                // A catch-all does not hide that the path answers other methods.
                break;
            }
            $params = [];
            foreach ($route->params as $name) {
                $params[$name] = $matches[$name];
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
