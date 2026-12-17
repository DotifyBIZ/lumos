<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/** The outcome of matching a request against the router. */
final class RouteMatch
{
    /**
     * @param array<string, string> $params
     * @param list<string>          $allowedMethods set when the path exists under other methods only
     */
    public function __construct(
        public readonly ?Route $route,
        public readonly array $params,
        public readonly array $allowedMethods,
    ) {
    }
}
