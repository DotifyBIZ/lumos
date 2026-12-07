<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * One registered route. Options the application reads:
 *  - area: "site" (default), "admin", "api" or "install"; decides the session,
 *    the authentication and the Content-Security-Policy
 *  - public: true for an admin route reachable without signing in (the sign-in pages)
 *  - permission: the permission an admin route needs
 *  - scope: the token scope an API route needs
 *  - csrf: false to skip the CSRF check on a state-changing admin route (never by default)
 *  - stepUp: true when the action destroys something or changes access, so the
 *    user must confirm it is them first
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
