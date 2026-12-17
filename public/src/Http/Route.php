<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * One registered route. Options the application reads:
 *  - area: "site" (default), "admin", "api" or "install"; decides the session,
 *    the authentication and the Content-Security-Policy
 *  - auth: false for an admin route reachable without signing in (the sign-in pages)
 *  - permission: the permission an admin route needs
 *  - confirm: true when the action destroys something or changes access, so the
 *    user must have confirmed it is them in the last 15 minutes
 *  - csrf: false to skip the CSRF check on a state-changing admin route (never by default)
 *  - boot: false for a route that answers before settings and modules load
 */
final class Route
{
    /**
     * @param list<string>         $methods
     * @param list<string>         $params
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $pattern,
        public readonly string $regex,
        public readonly array $params,
        public readonly mixed $handler,
        public readonly array $options,
    ) {
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }

    public function area(): string
    {
        $area = $this->options['area'] ?? 'site';

        return is_string($area) ? $area : 'site';
    }
}
