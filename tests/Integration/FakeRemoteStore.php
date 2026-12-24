<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\RemoteStore;

/** A place off the host kept in memory: what was put and deleted is there to read, and $fail makes every put fail. */
final class FakeRemoteStore implements RemoteStore
{
    /** @var list<string> */
    public array $put = [];

    /** @var list<string> */
    public array $deleted = [];

    public ?\Throwable $fail = null;

    /** @param list<string> $names */
    public function __construct(private array $names)
    {
    }

    public function put(string $file, string $name): void
    {
        $this->fail === null || throw $this->fail;
        $this->put[] = $name;
        $this->names[] = $name;
    }

    public function names(): array
    {
        return $this->names;
    }

    public function delete(string $name): void
    {
        $this->deleted[] = $name;
    }
}
