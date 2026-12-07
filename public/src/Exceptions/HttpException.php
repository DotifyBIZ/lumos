<?php

declare(strict_types=1);

namespace Dotify\Lumos\Exceptions;

/** Ends a request with an HTTP error status and a message safe to show. */
class HttpException extends LumosException
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(): self
    {
        return new self(404, 'Not found');
    }

    public static function forbidden(string $message = 'Forbidden'): self
    {
        return new self(403, $message);
    }
}
