<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

use Dotify\Lumos\Utils\Ip;

/**
 * One HTTP request, read once from the PHP globals. The client address and the
 * scheme honour X-Forwarded-* only from proxies the owner listed in settings.
 */
final class Request
{
    private string $ip;

    private bool $secure;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @param array<string, mixed>  $files
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $cookies
     * @param array<string, mixed>  $attributes values the application attaches while handling it
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $basePath,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $files = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $remoteAddr = '127.0.0.1',
        bool $secure = false,
        public readonly string $host = 'localhost',
        public readonly string $rawBody = '',
        public array $attributes = [],
    ) {
        $this->ip = $remoteAddr;
        $this->secure = $secure;
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        // Apache hides Authorization from PHP on CGI hosts; public/.htaccess passes it on under this name.
        if (!isset($headers['authorization']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        // dirname() answers "\" for "/index.php" on Windows.
        $basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/.');
        // Not parse_url(): it reads "//host/admin" as a host and "/a:1" as no path at all,
        // while the web server sees the paths "/host/admin" and "/a:1".
        $uriPath = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];
        $path = self::normalisePath(rawurldecode($uriPath));
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath));
        }

        $rawBody = '';
        $body = $_POST;
        $contentType = $headers['content-type'] ?? '';
        if (str_starts_with($contentType, 'application/json')) {
            $rawBody = (string) file_get_contents('php://input');
            $decoded = json_decode($rawBody, true);
            $body = is_array($decoded) ? $decoded : [];
        } elseif ($contentType === 'application/zip') {
            // A package Nox pushes, signed over its bytes (NoxController::update).
            $rawBody = (string) file_get_contents('php://input');
        }

        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: self::normalisePath($path),
            basePath: $basePath,
            query: $_GET,
            body: $body,
            files: $_FILES,
            headers: $headers,
            cookies: array_filter($_COOKIE, 'is_string'),
            remoteAddr: (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
            secure: $https !== '' && $https !== 'off',
            host: strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost')),
            rawBody: $rawBody,
        );
    }

    /** Collapses repeated slashes, drops a null byte and always starts with "/". */
    public static function normalisePath(string $path): string
    {
        $path = str_replace("\0", '', $path);
        $path = (string) preg_replace('#/{2,}#', '/', '/' . ltrim($path, '/'));

        return $path;
    }

    /**
     * Honour X-Forwarded-For and X-Forwarded-Proto only when the direct peer is
     * one of the trusted proxies.
     *
     * @param list<string> $trustedProxies addresses or CIDR ranges
     */
    public function trustProxies(array $trustedProxies): void
    {
        if ($trustedProxies === [] || !Ip::matchesAny($this->remoteAddr, $trustedProxies)) {
            return;
        }
        $forwarded = $this->header('x-forwarded-for');
        if ($forwarded !== null) {
            // The right-most address that is not itself a trusted proxy is the client.
            $hops = array_reverse(array_map('trim', explode(',', $forwarded)));
            foreach ($hops as $hop) {
                if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                $this->ip = $hop;
                if (!Ip::matchesAny($hop, $trustedProxies)) {
                    break;
                }
            }
        }
        $proto = strtolower((string) $this->header('x-forwarded-proto'));
        if ($proto === 'https' || $proto === 'http') {
            $this->secure = $proto === 'https';
        }
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function isSecure(): bool
    {
        return $this->secure;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** A string field from the request body; arrays and missing fields read as the default. */
    public function input(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * An array field from the request body, such as checkboxes named "roles[]".
     *
     * @return array<array-key, mixed>
     */
    public function inputArray(string $key): array
    {
        $value = $this->body[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    public function queryString(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    /** The ?page= number, from 1; a huge one stops at a page no list reaches, so an offset stays an integer. */
    public function page(): int
    {
        return min(max(1, (int) $this->queryString('page', '1')), 1_000_000);
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    /** POST, PUT, PATCH and DELETE change state and need a CSRF token. */
    public function changesState(): bool
    {
        return !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    public function wantsJson(): bool
    {
        return str_contains((string) $this->header('accept'), 'application/json')
            || $this->header('x-requested-with') !== null
            || str_starts_with((string) $this->header('content-type'), 'application/json');
    }

    public function userAgent(): string
    {
        return mb_substr((string) $this->header('user-agent'), 0, 255);
    }

    /** The scheme and host this request arrived on, used only before the site URL is configured. */
    public function origin(): string
    {
        return ($this->secure ? 'https' : 'http') . '://' . $this->host;
    }
}
