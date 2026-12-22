<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Http\Request;

/**
 * The connection to Nox, Dotify's console for many Lumos sites. The site and Nox share a key, made here and
 * pasted into Nox. Every request from Nox is signed with it (HMAC-SHA256) over its time, a one-off value, the method,
 * the address and the body, and is refused when the time is more than five minutes away or the value was seen.
 *
 * Headers: X-Nox-Time (Unix seconds), X-Nox-Nonce (16 to 64 of A-Z a-z 0-9 _ -), X-Nox-Signature (hex).
 * Signed text: time, nonce, method, path with its query, and the SHA-256 of the body in hex, each on its own line.
 */
final class Nox
{
    public const SECRET = 'nox.secret';

    /** Seconds a request's time may be away from the site's. */
    public const WINDOW = 300;

    public function __construct(private readonly Database $db, private readonly Settings $settings)
    {
    }

    public function connected(): bool
    {
        return ($this->settings->secret(self::SECRET) ?? '') !== '';
    }

    /** A new key, kept encrypted; the one before stops working. */
    public function connect(int $now): string
    {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->settings->setSecret(self::SECRET, $key);
        $this->settings->set('nox.connected_at', gmdate('Y-m-d H:i:s', $now));

        return $key;
    }

    public function disconnect(): void
    {
        $this->settings->setSecret(self::SECRET, '');
        $this->settings->set('nox.connected_at', '');
    }

    /** Refuses a request Nox did not sign, or one sent before. Not connected, the address is not there. */
    public function verify(Request $request, int $now): void
    {
        $target = $request->path . ($request->query === [] ? '' : '?' . http_build_query($request->query, '', '&', PHP_QUERY_RFC3986));
        $this->check(
            [$request->header('x-nox-time') ?? '', $request->header('x-nox-nonce') ?? '', $request->header('x-nox-signature') ?? ''],
            $request->method,
            $target,
            $request->rawBody,
            $now,
        );
    }

    /**
     * Refuses a link Nox did not make, or one opened before. The link carries time, nonce and signature in its query,
     * signed over its path and the rest of its query, in the order sent, as a GET with no body.
     */
    public function verifyLink(Request $request, int $now): void
    {
        $query = $request->query;
        $signed = [];
        foreach (['time', 'nonce', 'signature'] as $name) {
            $signed[] = is_string($query[$name] ?? null) ? $query[$name] : '';
        }
        unset($query['signature']);
        $this->check($signed, 'GET', $request->path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), '', $now);
    }

    /**
     * @param array{string, string, string} $signed time, nonce and signature, as sent
     * @throws HttpException 404 when not connected, 401 when not signed right or sent before
     */
    private function check(array $signed, string $method, string $target, string $body, int $now): void
    {
        $key = $this->settings->secret(self::SECRET) ?? '';
        if ($key === '') {
            throw HttpException::notFound();
        }
        [$time, $nonce, $signature] = $signed;
        $signature = strtolower($signature);
        if (
            preg_match('/^\d{1,12}$/D', $time) !== 1 || abs($now - (int) $time) > self::WINDOW
            || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $signature) !== 1
        ) {
            throw new HttpException(401, 'The request is not signed by Nox.');
        }
        if (!hash_equals(self::sign($key, (int) $time, $nonce, $method, $target, $body), $signature)) {
            throw new HttpException(401, 'The request is not signed by Nox.');
        }
        $this->db->run('DELETE FROM nox_nonces WHERE seen_at < ?', [gmdate('Y-m-d H:i:s', $now - 2 * self::WINDOW)]);
        $fresh = $this->db->run('INSERT IGNORE INTO nox_nonces (nonce, seen_at) VALUES (?, ?)', [$nonce, gmdate('Y-m-d H:i:s', $now)]);
        if ($fresh->rowCount() !== 1) {
            throw new HttpException(401, 'This request was sent before.');
        }
    }

    /**
     * The headers of a request signed as Nox signs it, so the site can read itself after an update.
     *
     * @return list<string>
     */
    public function headers(string $method, string $target, string $body, int $now): array
    {
        $nonce = bin2hex(random_bytes(16));
        $signature = self::sign($this->settings->secret(self::SECRET) ?? '', $now, $nonce, $method, $target, $body);

        return ['X-Nox-Time: ' . $now, 'X-Nox-Nonce: ' . $nonce, 'X-Nox-Signature: ' . $signature];
    }

    /** The signature of a request: what Nox sends, and what the site expects. */
    public static function sign(string $key, int $time, string $nonce, string $method, string $target, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [$time, $nonce, strtoupper($method), $target, hash('sha256', $body)]), $key);
    }
}
