<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Copies a backup off the host: to an S3-compatible bucket (AWS, Backblaze B2, Cloudflare R2, Wasabi, Hetzner, OVH)
 * over HTTPS, to an SFTP server (PHP's ssh2 extension), or to a WebDAV folder (Nextcloud, a storage box, a NAS). The
 * file is streamed, never read into memory. In a bucket or an SFTP folder only the newest few of the copies Lumos
 * made stay (keep()); a WebDAV folder's old copies are left to its own rules. A copy that fails is recorded (RESULT)
 * and never fails the backup.
 */
final class RemoteCopy
{
    public const TARGETS = ['', 's3', 'sftp', 'webdav'];

    /** The settings kept as secrets; the others are plain. */
    public const SECRETS = ['s3_secret', 'sftp_password', 'webdav_password'];

    public const FIELDS = [
        's3_endpoint', 's3_region', 's3_bucket', 's3_key', 's3_prefix',
        'sftp_host', 'sftp_port', 'sftp_user', 'sftp_folder', 'sftp_fingerprint',
        'webdav_url', 'webdav_user', 'keep',
    ];

    /** The setting that holds how the last copy went: at, ok, error and code. */
    public const RESULT = 'backups.remote_result';

    public const KEEP = 7;

    private const HOST = '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/iD';

    /** The backups Lumos itself made (Backups::write); whatever else is in a bucket or folder is not Lumos's to remove. */
    private const MADE = '/^lumos-\d{8}-\d{6}-[0-9a-f]{6}\.zip$/D';

    /** What a secret goes with: the fields that say where it is sent. */
    private const WHERE = [
        's3_secret' => ['s3', ['s3_endpoint', 's3_key']],
        'sftp_password' => ['sftp', ['sftp_host', 'sftp_port', 'sftp_user']],
        'webdav_password' => ['webdav', ['webdav_url', 'webdav_user']],
    ];

    /** @var \Closure(non-empty-string, string, list<string>, ?string): array{0: int, 1: string} what sends a request, the file as its body */
    private \Closure $send;

    /**
     * @param (\Closure(non-empty-string, string, list<string>, ?string): array{0: int, 1: string})|null $send tests pass their own
     * @param (\Closure(string): ?RemoteStore)|null $store tests pass the store of a target
     */
    public function __construct(private readonly Settings $settings, ?\Closure $send = null, private readonly ?\Closure $store = null)
    {
        $this->send = $send ?? self::curl(...);
    }

    /**
     * A SHA-1 key fingerprint as 40 lowercase hex digits, from hex (colons allowed) or ssh-keygen's "SHA1:base64"; otherwise as given.
     */
    public static function fingerprint(string $given): string
    {
        $plain = preg_replace('/^sha1:/i', '', str_replace(' ', '', $given)) ?? $given;
        if (preg_match('/^([0-9a-f]{2}:?){19}[0-9a-f]{2}$/iD', $plain) === 1) {
            return strtolower(str_replace(':', '', $plain));
        }
        $raw = base64_decode($plain, true);

        return $raw !== false && strlen($raw) === 20 ? bin2hex($raw) : $plain;
    }

    public function target(): string
    {
        $target = $this->settings->string('backups.remote');

        return in_array($target, self::TARGETS, true) ? $target : '';
    }

    /** How many copies stay, from 1 to 90. */
    public function keep(): int
    {
        return max(1, min(90, $this->settings->int('backups.keep', self::KEEP)));
    }

    /**
     * Checks and stores where copies go. A secret left empty keeps the one stored, unless where it goes changed.
     *
     * @param array<string, string> $input target and the fields
     */
    public function save(array $input): void
    {
        $target = $input['target'] ?? '';
        $value = static fn (string $key): string => trim($input[$key] ?? '');
        $port = $value('sftp_port') === '' ? 22 : (preg_match('/^\d{1,5}$/', $value('sftp_port')) === 1 ? (int) $value('sftp_port') : 0);
        $keep = $value('keep') === '' ? self::KEEP : (preg_match('/^\d{1,3}$/', $value('keep')) === 1 ? (int) $value('keep') : 0);
        $errors = [];
        if (!in_array($target, self::TARGETS, true)) {
            $errors['target'] = 'Choose where copies go.';
        }
        foreach (['s3_endpoint', 'webdav_url'] as $url) {
            if ($value($url) !== '' && !self::address($value($url), $url === 's3_endpoint')) {
                $errors[$url] = 'Enter an address that starts with https://.';
            }
        }
        $needed = match ($target) {
            's3' => ['s3_endpoint', 's3_region', 's3_bucket', 's3_key', 's3_secret'],
            'sftp' => ['sftp_host', 'sftp_user', 'sftp_password', 'sftp_fingerprint'],
            'webdav' => ['webdav_url', 'webdav_user'],
            default => [],
        };
        foreach ($needed as $field) {
            $stored = in_array($field, self::SECRETS, true) && $this->settings->hasSecret('backups.' . $field);
            if ($value($field) === '' && !$stored) {
                $errors[$field] ??= 'Fill this in.';
            }
        }
        if ($target === 's3') {
            if (preg_match('/^[a-z0-9][a-z0-9.-]{1,62}$/', $value('s3_bucket')) !== 1) {
                $errors['s3_bucket'] ??= 'Enter a bucket name: lowercase letters, digits, dots and hyphens.';
            }
            if (preg_match('/^[A-Za-z0-9-]{1,40}$/', $value('s3_region')) !== 1) {
                $errors['s3_region'] ??= 'Enter the region, such as eu-central-1.';
            }
        }
        $prefix = $value('s3_prefix');
        if ($prefix !== '' && (preg_match('#^[A-Za-z0-9._/ -]{1,200}$#', $prefix) !== 1 || str_contains($prefix, '..'))) {
            $errors['s3_prefix'] = 'Use letters, digits, dots, hyphens and slashes.';
        }
        if ($target === 'sftp' && preg_match(self::HOST, $value('sftp_host')) !== 1) {
            $errors['sftp_host'] ??= 'Enter the server\'s name, such as sftp.example.com.';
        }
        // The server's key is checked on every copy, so a password never goes to a server posing as it.
        $fingerprint = self::fingerprint($value('sftp_fingerprint'));
        if ($fingerprint !== '' && preg_match('/^[0-9a-f]{40}$/D', $fingerprint) !== 1) {
            $errors['sftp_fingerprint'] = 'Enter the server\'s SHA-1 key fingerprint as ssh-keygen shows it.';
        }
        if ($port < 1 || $port > 65535) {
            $errors['sftp_port'] = 'Enter a port from 1 to 65535.';
        }
        foreach (['s3_key', 'sftp_user', 'sftp_folder', 'webdav_user'] as $text) {
            if (mb_strlen($value($text)) > 190 || preg_match('/[\x00-\x1f]/', $value($text)) === 1) {
                $errors[$text] = 'Keep this to 190 characters.';
            }
        }
        if ($keep < 1 || $keep > 90) {
            $errors['keep'] = 'Enter a number from 1 to 90.';
        }
        // A stored secret goes only where it was given for: another address, server, port or user needs it again.
        $given = ['sftp_port' => (string) $port] + $input;
        foreach (self::WHERE as $secret => [$kind, $where]) {
            $moved = false;
            foreach ($where as $field) {
                $was = $this->settings->string('backups.' . $field, $field === 'sftp_port' ? '22' : '');
                $moved = $moved || trim($given[$field] ?? '') !== $was;
            }
            if ($target === $kind && $moved && $value($secret) === '' && $this->settings->hasSecret('backups.' . $secret)) {
                $errors[$secret] = 'Enter this again for the changed server.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($target !== $this->target()) {
            $this->settings->set(self::RESULT, null);
        }
        $this->settings->set('backups.remote', $target);
        foreach (self::FIELDS as $field) {
            $this->settings->set('backups.' . $field, match ($field) {
                'sftp_port' => $port,
                'keep' => $keep,
                's3_prefix' => trim($prefix, '/ '),
                'sftp_fingerprint' => $fingerprint,
                default => $value($field),
            });
        }
        foreach (self::SECRETS as $field) {
            if ($value($field) !== '') {
                $this->settings->setSecret('backups.' . $field, $value($field));
            }
        }
    }

    /**
     * Copies the file there under $name and removes the older copies, if a target is set, and records how it went.
     * Never throws: a failed copy is the result, not a failed backup. Returns the error, or null.
     */
    public function copy(string $file, string $name, int $now): ?string
    {
        if ($this->target() === '') {
            return null;
        }
        $result = ['at' => $now, 'ok' => true, 'error' => null, 'code' => 0];
        try {
            if ($this->target() === 'webdav') {
                $this->webdav($file, $name);
            } else {
                $this->keepNewest($this->store($now) ?? throw new LumosException('This kind of copy is not available here.'), $file, $name);
            }
        } catch (\Throwable $exception) {
            $known = $exception instanceof LumosException;
            $result = [
                'ok' => false,
                'error' => $known ? $exception->getMessage() : 'The copy failed.',
                'code' => $known ? $exception->getCode() : 0,
            ] + $result;
        }
        $this->settings->set(self::RESULT, $result);

        return $result['error'];
    }

    /** @return array{at: int, ok: bool, error: string|null, code: int}|null how the last copy went */
    public function result(): ?array
    {
        $result = $this->settings->get(self::RESULT);
        if (!is_array($result) || !is_int($result['at'] ?? null)) {
            return null;
        }

        return [
            'at' => $result['at'],
            'ok' => ($result['ok'] ?? false) === true,
            'error' => is_string($result['error'] ?? null) ? $result['error'] : null,
            'code' => is_int($result['code'] ?? null) ? $result['code'] : 0,
        ];
    }

    /**
     * The Authorization header of AWS Signature Version 4 for S3.
     *
     * @param array<string, string> $headers every header signed, by name
     * @param string $query the query string, its names sorted and encoded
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
        string $query = '',
    ): string {
        $signed = [];
        foreach ($headers as $name => $value) {
            $signed[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        ksort($signed);
        $canonical = implode("\n", [
            $method,
            $path,
            $query,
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

    /** Throws unless the status is a success; 0 is no answer. */
    public static function check(int $status): void
    {
        if ($status < 200 || $status > 299) {
            throw $status === 0
                ? new LumosException('The copy could not reach the server.')
                : new LumosException('The server refused the copy.', $status);
        }
    }

    /** Puts the file there, then removes all but the newest copies Lumos made; never the one just put. */
    private function keepNewest(RemoteStore $store, string $file, string $name): void
    {
        $store->put($file, $name);
        $made = array_values(array_filter($store->names(), static fn (string $each): bool => preg_match(self::MADE, $each) === 1));
        // The names start with the time they were made.
        rsort($made);
        foreach (array_slice($made, $this->keep()) as $old) {
            if ($old !== $name) {
                $store->delete($old);
            }
        }
    }

    private function store(int $now): ?RemoteStore
    {
        if ($this->store !== null) {
            return ($this->store)($this->target());
        }
        $setting = fn (string $field): string => $this->settings->string('backups.' . $field);

        return match ($this->target()) {
            's3' => new S3Store(
                $setting('s3_endpoint'),
                $setting('s3_region'),
                $setting('s3_bucket'),
                $setting('s3_prefix'),
                $setting('s3_key'),
                (string) $this->settings->secret('backups.s3_secret'),
                $this->send,
                $now,
            ),
            'sftp' => SftpStore::available() ? new SftpStore(
                $setting('sftp_host'),
                $this->settings->int('backups.sftp_port', 22),
                $setting('sftp_user'),
                (string) $this->settings->secret('backups.sftp_password'),
                $setting('sftp_folder'),
                $setting('sftp_fingerprint'),
            ) : null,
            default => null,
        };
    }

    /** An https address; for S3 an http one too, to this machine. */
    private static function address(string $address, bool $local): bool
    {
        if (filter_var($address, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return str_starts_with($address, 'https://')
            || ($local && str_starts_with($address, 'http://')
                && in_array(parse_url($address, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true));
    }

    private function webdav(string $file, string $name): void
    {
        $url = rtrim($this->settings->string('backups.webdav_url'), '/') . '/' . rawurlencode($name);
        $login = $this->settings->string('backups.webdav_user') . ':' . (string) $this->settings->secret('backups.webdav_password');
        $headers = ['Authorization: Basic ' . base64_encode($login), 'Content-Type: application/zip'];
        self::check(($this->send)('PUT', $url, $headers, $file)[0]);
    }

    /**
     * @param non-empty-string $method
     * @param list<string> $headers
     * @return array{0: int, 1: string} the HTTP status, 0 without an answer, and the body
     */
    private static function curl(string $method, string $url, array $headers, ?string $file): array
    {
        $body = $file === null ? null : fopen($file, 'rb');
        $curl = curl_init($url);
        if ($body === false || $curl === false) {
            return [0, ''];
        }
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => str_starts_with($url, 'http://') ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 3600,
        ]);
        if (is_resource($body)) {
            $size = (int) (fstat($body)['size'] ?? 0);
            curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $body, CURLOPT_INFILESIZE => $size]);
        }
        $answer = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        is_resource($body) && fclose($body);

        return [$status, is_string($answer) ? $answer : ''];
    }
}
