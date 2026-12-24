<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/** An S3-compatible bucket, with path-style addresses and AWS Signature Version 4 (RemoteCopy::authorization). */
final class S3Store implements RemoteStore
{
    private const EMPTY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** Pages of 1000 names read at most. */
    private const PAGES = 50;

    /** @param \Closure(non-empty-string, string, list<string>, ?string): array{0: int, 1: string} $http method, address, headers, file */
    public function __construct(
        private readonly string $endpoint,
        private readonly string $region,
        private readonly string $bucket,
        private readonly string $prefix,
        private readonly string $key,
        private readonly string $secret,
        private readonly \Closure $http,
        private readonly int $now,
    ) {
    }

    public function put(string $file, string $name): void
    {
        $this->call('PUT', $this->object($name), '', $file);
    }

    public function names(): array
    {
        $folder = $this->prefix === '' ? '' : $this->prefix . '/';
        $names = [];
        $token = '';
        for ($page = 0; $page < self::PAGES; $page++) {
            $query = ['list-type' => '2', 'prefix' => $folder] + ($token === '' ? [] : ['continuation-token' => $token]);
            ksort($query);
            $body = $this->call('GET', '', implode('&', array_map(
                static fn (string $name, string $value): string => rawurlencode($name) . '=' . rawurlencode($value),
                array_keys($query),
                $query,
            )));
            preg_match_all('#<Key>(.*?)</Key>#s', $body, $keys);
            foreach ($keys[1] as $key) {
                $name = substr(html_entity_decode($key, ENT_XML1), strlen($folder));
                if ($name !== '' && !str_contains($name, '/')) {
                    $names[] = $name;
                }
            }
            if (preg_match('#<NextContinuationToken>(.*?)</NextContinuationToken>#s', $body, $next) !== 1) {
                break;
            }
            $token = html_entity_decode($next[1], ENT_XML1);
        }

        return $names;
    }

    public function delete(string $name): void
    {
        $this->call('DELETE', $this->object($name));
    }

    private function object(string $name): string
    {
        return ($this->prefix === '' ? '' : $this->prefix . '/') . $name;
    }

    /** @param non-empty-string $method */
    private function call(string $method, string $object, string $query = '', ?string $file = null): string
    {
        $endpoint = rtrim($this->endpoint, '/');
        $path = '/' . rawurlencode($this->bucket)
            . ($object === '' ? '' : '/' . implode('/', array_map(rawurlencode(...), explode('/', $object))));
        $port = parse_url($endpoint, PHP_URL_PORT);
        $host = (string) parse_url($endpoint, PHP_URL_HOST) . ($port !== null && $port !== false ? ':' . $port : '');
        $hash = $file === null ? self::EMPTY : 'UNSIGNED-PAYLOAD';
        $date = gmdate('Ymd\THis\Z', $this->now);
        $authorization = RemoteCopy::authorization(
            $method,
            $path,
            ['host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $date],
            $hash,
            $this->region,
            $this->key,
            $this->secret,
            $this->now,
            $query,
        );
        $headers = ['Authorization: ' . $authorization, 'x-amz-content-sha256: ' . $hash, 'x-amz-date: ' . $date];
        if ($file !== null) {
            $headers[] = 'Content-Type: application/zip';
        }
        [$status, $body] = ($this->http)($method, $endpoint . $path . ($query === '' ? '' : '?' . $query), $headers, $file);
        RemoteCopy::check($status);

        return $body;
    }
}
