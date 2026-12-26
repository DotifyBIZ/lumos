<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Reads a WordPress site through its Lumos exporter (ADR 0004). Requests go
 * only to public addresses over HTTPS, pinned to the address the name had
 * when it was checked, so a name cannot be pointed at this server's own
 * network between the check and the request. The one exception is a site on
 * this computer while Lumos itself runs on it, for development.
 */
class Client
{
    /** Seconds a request may take; a step must finish well within a shared host's limit. */
    private const TIMEOUT = 20;

    /** Seconds a file download may take: a big image from a slow site; a step's own limit is 120. */
    private const DOWNLOAD_TIMEOUT = 60;

    /** The largest JSON answer read: a page of 50 entries, Elementor data included. */
    private const MAX_JSON = 48 * 1024 * 1024;

    private const LOCAL = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param string $address the site's address, as address() gave it
     * @param bool   $local   whether Lumos runs on this computer, so a site on it may be read too
     */
    public function __construct(
        private readonly string $address,
        private readonly string $token,
        private readonly bool $local = false,
    ) {
    }

    /**
     * The site's address as typed, made into the form the requests use: https (or http on this computer), host, path, with a slash.
     *
     * @throws ValidationException
     */
    public static function address(string $typed, bool $local): string
    {
        $typed = trim($typed);
        $parts = parse_url(preg_match('~^[a-z][a-z0-9+.-]*://~i', $typed) === 1 ? $typed : 'https://' . $typed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $onThisComputer = in_array($host, self::LOCAL, true);
        if (
            $parts === false || $host === '' || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || !($scheme === 'https' || ($scheme === 'http' && $local && $onThisComputer))
        ) {
            throw new ValidationException(['address' => 'Enter the address of the WordPress site, starting with https://.']);
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . '://' . $host . $port . rtrim((string) ($parts['path'] ?? ''), '/') . '/';
    }

    /** The site as import_map names it: its host and path, without the scheme. */
    public function site(): string
    {
        return substr(rtrim((string) preg_replace('~^https?://~', '', $this->address), '/'), 0, 190);
    }

    /**
     * One route of the exporter, as decoded JSON.
     *
     * @param array<string, string|int> $query
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function get(string $route, array $query = []): array
    {
        $url = $this->address . '?' . http_build_query(['rest_route' => '/lumos-export/v1/' . $route] + $query);
        $body = '';
        $headers = ['X-Lumos-Token: ' . $this->token, 'Accept: application/json'];
        $status = $this->request($url, $headers, static function (string $chunk) use (&$body): bool {
            $body .= $chunk;

            return strlen($body) <= self::MAX_JSON;
        });
        if ($status === 401 || $status === 403) {
            throw new ValidationException(['token' => 'The site refused the token. Create a new one in Tools → Lumos export.']);
        }
        if ($status === 404 && $route === 'manifest') {
            $message = 'No Lumos exporter answers at this address. Install and activate the plugin first.';
            throw new ValidationException(['address' => $message]);
        }
        if ($status === 404 && in_array($route, ['comments', 'users', 'submissions'], true)) {
            // An exporter older than the one that reads comments, users or submissions.
            throw new ValidationException(['route' => 'The exporter has no such route.']);
        }
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new ValidationException(['import' => 'The site gave an answer that could not be read. Try again in a moment.']);
        }
        if (($data['v'] ?? null) !== 1) {
            throw new ValidationException(['import' => 'The exporter on the site speaks another version. Update Lumos or the plugin.']);
        }

        return $data;
    }

    /**
     * Downloads a file of the site, such as a media file, into $path; at most $maxBytes.
     *
     * @throws ValidationException
     */
    public function download(string $url, string $path, int $maxBytes): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new ValidationException(['file' => 'The server could not save the file.']);
        }
        $written = 0;
        $sink = static function (string $chunk) use ($file, &$written, $maxBytes): bool {
            $written += strlen($chunk);

            return $written <= $maxBytes && fwrite($file, $chunk) === strlen($chunk);
        };
        try {
            try {
                $status = $this->request($url, [], $sink, null, self::DOWNLOAD_TIMEOUT);
            } catch (ValidationException) {
                // ponytail: one more try for a dropped connection; a site that stays away is a problem in the report.
                $written = 0;
                ftruncate($file, 0);
                rewind($file);
                $status = $this->request($url, [], $sink, null, self::DOWNLOAD_TIMEOUT);
            }
        } finally {
            fclose($file);
        }
        if ($written > $maxBytes) {
            throw new ValidationException(['file' => 'The file is larger than the largest file set in Settings.']);
        }
        if ($status !== 200) {
            throw new ValidationException(['file' => 'The site did not give the file.']);
        }
    }

    /**
     * Whether a page of the old site may be shown in a frame of this site ($origin): false when its headers forbid it.
     * Only the headers are read. Unknown (not reached, a redirect) counts as yes, for the browser to try.
     */
    public function frameable(string $url, string $origin): bool
    {
        $forbidden = false;
        try {
            $read = static function (string $line) use (&$forbidden, $origin): void {
                [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
                $name = strtolower(trim($name));
                $value = strtolower(trim($value));
                if ($name === 'x-frame-options' && $value !== '') {
                    $forbidden = true;
                }
                if ($name === 'content-security-policy' && preg_match('/frame-ancestors([^;]*)/', $value, $found) === 1) {
                    $allowed = preg_split('/\s+/', trim($found[1])) ?: [];
                    $forbidden = $forbidden || (!in_array('*', $allowed, true) && !in_array(strtolower($origin), $allowed, true));
                }
            };
            $this->request($url, [], static fn (string $chunk): bool => false, $read, 4);
        } catch (ValidationException) {
            return true;
        }

        return !$forbidden;
    }

    /**
     * Whether the site gives a file, without downloading it: the request stops at the first bytes of the answer.
     *
     * @throws ValidationException
     */
    public function check(string $url): void
    {
        if ($this->request($url, [], static fn (string $chunk): bool => false) !== 200) {
            throw new ValidationException(['file' => 'The site did not give the file.']);
        }
    }

    /**
     * A GET request whose body goes to $sink, which returns false to stop it. Returns the status code.
     *
     * @param list<string>            $headers
     * @param \Closure(string): bool  $sink
     * @param \Closure(string): void|null $onHeader each header line of the answer
     * @throws ValidationException
     */
    protected function request(string $url, array $headers, \Closure $sink, ?\Closure $onHeader = null, int $timeout = self::TIMEOUT): int
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['https', 'http'], true) || $host === '') {
            throw new ValidationException(['import' => 'The site gave an address that cannot be read.']);
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $local = $this->local && in_array($host, self::LOCAL, true);
        if ($scheme === 'http' && !$local) {
            throw new ValidationException(['import' => 'Only addresses that start with https:// can be read.']);
        }
        $ip = $local ? '127.0.0.1' : $this->publicAddress($host);

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => [trim($host, '[]') . ':' . $port . ':' . $ip],
            CURLOPT_HTTPHEADER => [...$headers, 'User-Agent: Lumos importer'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use ($onHeader): int {
                if ($onHeader !== null) {
                    $onHeader($line);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static fn ($curl, string $chunk): int => $sink($chunk) ? strlen($chunk) : 0,
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);
        curl_close($curl);
        if ($ok === false && $error !== CURLE_WRITE_ERROR) {
            throw new ValidationException(['import' => 'The site could not be reached. Check the address and try again.']);
        }

        return $status;
    }

    /** The public IPv4 address a name has; a private, reserved or other non-global one is refused. */
    private function publicAddress(string $host): string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : gethostbynamel($host);
        $ip = is_array($ips) ? ($ips[0] ?? null) : null;
        if ($ip === null) {
            throw new ValidationException(['address' => 'No site answers at this address. Check it and try again.']);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            throw new ValidationException(['address' => 'This address points into a private network, which is not read.']);
        }

        return $ip;
    }
}
