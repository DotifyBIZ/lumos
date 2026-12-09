<?php

declare(strict_types=1);

namespace Dotify\Lumos\Exceptions;

/** Input that was rejected, with one message per field, ready to show next to the field. */
final class ValidationException extends LumosException
{
    /** @param array<string, string> $errors field name => message */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The input is not valid.');
    }

    /** The first message, for a form with one field. */
    public function first(): string
    {
        return array_values($this->errors)[0] ?? '';
    }
}
