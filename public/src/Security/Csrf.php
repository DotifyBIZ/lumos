<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Session;

/**
 * One CSRF token per session. Every state-changing admin request carries it,
 * either as the "_csrf" form field or as the X-CSRF-Token header.
 */
final class Csrf
{
    public const FIELD = '_csrf';

    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get('_csrf_token');
        if (!is_string($token) || $token === '') {
            $token = Crypto::randomToken(32);
            $this->session->set('_csrf_token', $token);
        }

        return $token;
    }

    public function isValid(Request $request): bool
    {
        $expected = $this->session->get('_csrf_token');
        $given = $request->input(self::FIELD) ?: (string) $request->header('x-csrf-token');

        return is_string($expected) && $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }
}
