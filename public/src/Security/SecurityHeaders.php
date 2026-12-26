<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use Dotify\Lumos\Http\Response;

/**
 * The security headers every response carries. The admin allows only its own
 * files: no inline script or style, no other origin. The public site starts
 * from the same policy and adds the sources its theme declares in theme.json
 * and the owner adds in settings.
 */
final class SecurityHeaders
{
    /** What a page may embed: videos, and maps once a visitor opens one. */
    public const EMBED_SOURCES = [
        'https://www.youtube-nocookie.com', 'https://www.youtube.com', 'https://player.vimeo.com', 'https://maps.google.com',
        'https://www.google.com',
    ];

    /**
     * @param array<mixed> $extraSources CSP directive => list of extra sources, for the site area only.
     *                                   Modules fill it, so entries of any other shape are dropped.
     */
    public static function apply(Response $response, string $area, bool $https, array $extraSources = [], bool $hsts = true): Response
    {
        $policy = match ($area) {
            'api' => ['default-src' => ["'none'"], 'frame-ancestors' => ["'none'"]],
            'site' => self::sitePolicy($extraSources),
            default => self::adminPolicy(),
        };
        // A screen of the admin may show one other site in a frame (the import's comparison): no other directive.
        if ($area === 'admin' && is_array($extraSources['frame-src'] ?? null)) {
            foreach ($extraSources['frame-src'] as $source) {
                if (is_string($source) && self::isAllowedSource($source)) {
                    $policy['frame-src'][] = $source;
                }
            }
        }
        if ($https && $area === 'site') {
            $policy['upgrade-insecure-requests'] = [];
        }

        $response->withHeader('Content-Security-Policy', self::serialise($policy));
        $response->withHeader('X-Content-Type-Options', 'nosniff');
        $response->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->withHeader('X-Frame-Options', $area === 'site' ? 'SAMEORIGIN' : 'DENY');

        if ($area !== 'site') {
            $response->withHeader('Cross-Origin-Opener-Policy', 'same-origin');
            $response->withHeader('Cache-Control', 'no-store');
        }
        if ($area === 'admin' || $area === 'install') {
            $response->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($https && $hsts) {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    /** @return array<string, list<string>> */
    private static function adminPolicy(): array
    {
        return [
            'default-src' => ["'self'"],
            'script-src' => ["'self'"],
            'style-src' => ["'self'"],
            'img-src' => ["'self'", 'data:', 'blob:'],
            'font-src' => ["'self'"],
            'connect-src' => ["'self'"],
            'media-src' => ["'self'"],
            'frame-src' => ["'self'", ...self::EMBED_SOURCES],
            'object-src' => ["'none'"],
            'base-uri' => ["'none'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];
    }

    /**
     * @param array<mixed> $extraSources
     * @return array<string, list<string>>
     */
    private static function sitePolicy(array $extraSources): array
    {
        $policy = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'"],
            'style-src' => ["'self'"],
            'img-src' => ["'self'", 'data:', 'https:'],
            'font-src' => ["'self'"],
            'connect-src' => ["'self'"],
            'media-src' => ["'self'", 'https:'],
            'frame-src' => self::EMBED_SOURCES,
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ];
        foreach ($extraSources as $directive => $sources) {
            if (
                !is_string($directive) || !is_array($sources) || !isset($policy[$directive])
                || in_array($directive, ['object-src', 'base-uri', 'frame-ancestors'], true)
            ) {
                continue;
            }
            foreach ($sources as $source) {
                if (is_string($source) && self::isAllowedSource($source) && !in_array($source, $policy[$directive], true)) {
                    $policy[$directive][] = $source;
                }
            }
        }

        return $policy;
    }

    /**
     * An extra source must be an https origin or path, the names below a domain
     * (https://*.example.com), a wss origin for a tool's live connection, or the
     * hash of one inline script or style. Keywords that weaken the policy
     * ('unsafe-inline', 'unsafe-eval', *, data: for scripts) are refused.
     */
    public static function isAllowedSource(string $source): bool
    {
        return preg_match('#^(https|wss)://(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $source) === 1
            || preg_match("#^'sha(256|384|512)-[A-Za-z0-9+/]+={0,2}'$#D", $source) === 1;
    }

    /** @param array<string, list<string>> $policy */
    private static function serialise(array $policy): string
    {
        $parts = [];
        foreach ($policy as $directive => $sources) {
            $parts[] = trim($directive . ' ' . implode(' ', $sources));
        }

        return implode('; ', $parts);
    }
}
