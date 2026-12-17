<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Copies a backup off the host: to an S3-compatible bucket (AWS, Backblaze B2, Cloudflare R2, Wasabi, Hetzner, OVH)
 * or a WebDAV folder (Nextcloud, a storage box, a NAS), over HTTPS. The file is streamed, never read into memory.
 * Older copies there are left to the bucket's or folder's own rules.
 */
final class RemoteCopy
{
    public const TARGETS = ['', 's3', 'webdav'];

    /** The settings kept as secrets; the others are plain. */
    public const SECRETS = ['s3_secret', 'webdav_password'];

    public const FIELDS = ['s3_endpoint', 's3_region', 's3_bucket', 's3_key', 's3_prefix', 'webdav_url', 'webdav_user'];

    /** @var \Closure(string, list<string>, string): int what PUTs a file to an address and returns the HTTP status */
    private \Closure $send;

    /** @param (\Closure(string, list<string>, string): int)|null $send tests pass their own */
    public function __construct(private readonly Settings $settings, ?\Closure $send = null)
    {
        $this->send = $send ?? self::curl(...);
    }

    public function target(): string
    {
        $target = $this->settings->string('backups.remote');

        return in_array($target, self::TARGETS, true) ? $target : '';
    }

    /**
     * Checks and stores where copies go. A secret left empty keeps the one stored.
     *
     * @param array<string, string> $input target and the fields
     */
    public function save(array $input): void
    {
        $target = $input['target'] ?? '';
        $value = static fn (string $key): string => trim($input[$key] ?? '');
        $errors = [];
        if (!in_array($target, self::TARGETS, true)) {
            $errors['target'] = 'Choose where copies go.';
        }
        foreach (['s3_endpoint', 'webdav_url'] as $url) {
            $address = $value($url);
            if ($address !== '' && (!str_starts_with($address, 'https://') || filter_var($address, FILTER_VALIDATE_URL) === false)) {
                $errors[$url] = 'Enter an address that starts with https://.';
            }
        }
        $needed = match ($target) {
            's3' => ['s3_endpoint', 's3_region', 's3_bucket', 's3_key'],
            'webdav' => ['webdav_url', 'webdav_user'],
            default => [],
        };
        foreach ($needed as $field) {
            if ($value($field) === '') {
                $errors[$field] ??= 'Fill this in.';
            }
        }
        if ($target === 's3' && preg_match('/^[a-z0-9][a-z0-9.-]{1,62}$/', $value('s3_bucket')) !== 1) {
            $errors['s3_bucket'] ??= 'Enter a bucket name: lowercase letters, digits, dots and hyphens.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->settings->set('backups.remote', $target);
        foreach (self::FIELDS as $field) {
            $this->settings->set('backups.' . $field, mb_substr($value($field), 0, 300));
        }
        foreach (self::SECRETS as $field) {
            if ($value($field) !== '') {
                $this->settings->setSecret('backups.' . $field, $value($field));
            }
        }
    }

    /** Copies the file there under $name, if a target is set; says why it could not. */
    public function copy(string $file, string $name, int $now): void
    {
        match ($this->target()) {
            's3' => $this->s3($file, $name, $now),
            'webdav' => $this->webdav($file, $name),
            default => null,
        };
    }

    /**
     * The Authorization header of AWS Signature Version 4 for S3.
     *
     * @param array<string, string> $headers every header signed, by name
     */
    public static function authorization(
        string $method,
        string $path,
        array $headers,
        string $payloadHash,
        string $region,
        string $key,
        string $secret,
        int $now,
    ): string {
        $signed = [];
        foreach ($headers as $name => $value) {
            $signed[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        ksort($signed);
        $canonical = implode("\n", [
            $method,
            $path,
            '',
            implode('', array_map(static fn (string $name, string $value): string => "$name:$value\n", array_keys($signed), $signed)),
            implode(';', array_keys($signed)),
            $payloadHash,
        ]);
        $day = gmdate('Ymd', $now);
        $scope = $day . '/' . $region . '/s3/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n" . gmdate('Ymd\THis\Z', $now) . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signingKey = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac(
            'sha256',
            $region,
            hash_hmac('sha256', $day, 'AWS4' . $secret, true),
            true,
        ), true), true);

        return 'AWS4-HMAC-SHA256 Credential=' . $key . '/' . $scope . ',SignedHeaders=' . implode(';', array_keys($signed))
            . ',Signature=' . hash_hmac('sha256', $toSign, $signingKey);
    }

    private function s3(string $file, string $name, int $now): void
    {
        $setting = fn (string $field): string => $this->settings->string('backups.' . $field);
        $endpoint = rtrim($setting('s3_endpoint'), '/');
        $prefix = trim($setting('s3_prefix'), '/');
        $object = ($prefix === '' ? '' : $prefix . '/') . $name;
        // Path-style addresses: every S3-compatible service takes them.
        $path = '/' . rawurlencode($setting('s3_bucket')) . '/' . implode('/', array_map(rawurlencode(...), explode('/', $object)));
        $port = parse_url($endpoint, PHP_URL_PORT);
        $host = (string) parse_url($endpoint, PHP_URL_HOST) . ($port !== null && $port !== false ? ':' . $port : '');
        $headers = ['host' => $host, 'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD', 'x-amz-date' => gmdate('Ymd\THis\Z', $now)];
        $authorization = self::authorization(
            'PUT',
            $path,
            $headers,
            'UNSIGNED-PAYLOAD',
            $setting('s3_region'),
            $setting('s3_key'),
            (string) $this->settings->secret('backups.s3_secret'),
            $now,
        );
        $this->put($endpoint . $path, [
            'Authorization: ' . $authorization,
            'x-amz-content-sha256: UNSIGNED-PAYLOAD',
            'x-amz-date: ' . $headers['x-amz-date'],
            'Content-Type: application/zip',
        ], $file);
    }

    private function webdav(string $file, string $name): void
    {
        $url = rtrim($this->settings->string('backups.webdav_url'), '/') . '/' . rawurlencode($name);
        $login = $this->settings->string('backups.webdav_user') . ':' . (string) $this->settings->secret('backups.webdav_password');
        $this->put($url, ['Authorization: Basic ' . base64_encode($login), 'Content-Type: application/zip'], $file);
    }

    /** @param list<string> $headers */
    private function put(string $url, array $headers, string $file): void
    {
        $status = ($this->send)($url, $headers, $file);
        if ($status < 200 || $status > 299) {
            throw $status === 0
                ? new LumosException('The copy could not reach the server.')
                : new LumosException('The server refused the copy (HTTP ' . $status . ').', $status);
        }
    }

    /** @param list<string> $headers */
    private static function curl(string $url, array $headers, string $file): int
    {
        $body = fopen($file, 'rb');
        $curl = curl_init($url);
        if ($body === false || $curl === false) {
            return 0;
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $body,
            CURLOPT_INFILESIZE => (int) filesize($file),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 3600,
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        fclose($body);

        return $status;
    }
}
