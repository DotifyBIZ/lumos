<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * How modules hook into the core without the core knowing them. A listener
 * reacts to something that happened; a filter changes a value on its way
 * through. Names are dotted: "content.saved", "site.head".
 */
final class Events
{
    /** @var array<string, list<callable>> */
    private array $listeners = [];

    /** @var array<string, list<callable>> */
    private array $filters = [];

    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(string $event, array $payload = []): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($payload);
        }
    }

    public function addFilter(string $name, callable $filter): void
    {
        $this->filters[$name][] = $filter;
    }

    public function filter(string $name, mixed $value, mixed ...$context): mixed
    {
        foreach ($this->filters[$name] ?? [] as $filter) {
            $value = $filter($value, ...$context);
        }

        return $value;
    }
}
