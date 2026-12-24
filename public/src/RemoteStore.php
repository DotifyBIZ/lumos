<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/** A place off the host that holds copies of backups, by file name. Every method throws LumosException. */
interface RemoteStore
{
    public function put(string $file, string $name): void;

    /** @return list<string> the names of the files there */
    public function names(): array;

    public function delete(string $name): void;
}
