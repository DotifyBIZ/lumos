<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

use RuntimeException;

/** A passkey ceremony failed; the message is for logs, never for the user. */
final class WebAuthnException extends RuntimeException
{
}
