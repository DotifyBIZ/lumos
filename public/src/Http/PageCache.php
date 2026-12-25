<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * Finished pages of the site kept for visitors, and served before the database is opened (App::handle). A page is
 * kept only where everyone gets the same one: a GET or HEAD with no query string from someone with no session,
 * answered 200 with HTML and no cookie, at the site's own address (App::handle). Any change made in the admin clears
 * them all.
 */
final class PageCache
{
    /** The longest a page is kept: what changes with time alone, such as a list of coming events, shows within this. */
    public const KEEP_SECONDS = 3600;

    /** How long past that a page is still kept, to be sent while the database cannot be opened (stale). */
    public const STALE_SECONDS = 86400;

    public function __construct(private readonly string $directory)
    {
    }

    /** Where the page for this request is kept, or null if it is not one to keep. Decided before the request is read. */
    public function key(Request $request): ?string
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || $request->query !== []) {
            return null;
        }
        foreach (array_keys($request->cookies) as $name) {
            // A session may be someone signed in, who sees drafts and their own name (Session::cookieName).
            if (str_starts_with((string) $name, 'lumos-') || str_starts_with((string) $name, '__Host-lumos-')) {
                return null;
            }
        }
        // The key is made before the trusted proxies are known (they are settings), so the scheme a proxy says is part
        // of it: a page sent over HTTPS, with its HSTS header, is never served for plain HTTP.
        $proto = strtolower((string) $request->header('x-forwarded-proto'));
        $said = in_array($proto, ['http', 'https'], true) ? $proto . '|' : '';
        $address = $said . ($request->isSecure() ? 'https://' : 'http://') . $request->host . $request->basePath . $request->path;

        return $this->directory . '/' . hash('sha256', $address) . '.json';
    }

    public function get(string $key, int $now): ?Response
    {
        return $this->read($key, $now);
    }

    /** The page even if its time is past, within STALE_SECONDS: for while the database cannot be opened. */
    public function stale(string $key, int $now): ?Response
    {
        return $this->read($key, $now - self::STALE_SECONDS);
    }

    private function read(string $key, int $now): ?Response
    {
        $stored = is_file($key) ? json_decode((string) file_get_contents($key), true) : null;
        if (
            !is_array($stored) || !is_int($stored['until'] ?? null) || $stored['until'] <= $now
            || !is_string($stored['body'] ?? null) || !is_array($stored['headers'] ?? null)
        ) {
            // A page past its stale time goes, so the folder holds no more than the pages being asked for.
            if (is_file($key) && (!is_array($stored) || (int) ($stored['until'] ?? 0) + self::STALE_SECONDS <= time())) {
                @unlink($key);
            }

            return null;
        }
        $headers = array_filter($stored['headers'], is_string(...));

        return new Response($stored['body'], 200, $headers);
    }

    /**
     * Keeps the page until $until (a Unix time), if it is the same for everyone and was made after the last clear:
     * a page a visitor's request began before an admin saved would bring back what the save changed.
     */
    public function put(string $key, Response $response, int $until, float $started): void
    {
        if ($started <= $this->cleared()) {
            return;
        }
        $cookie = array_filter(headers_list(), static fn (string $line): bool => stripos($line, 'Set-Cookie:') === 0);
        if (
            $response->status !== 200 || $response->file !== null || $cookie !== [] || $response->header('Set-Cookie') !== null
            || !str_starts_with((string) $response->header('Content-Type'), 'text/html')
            || str_contains((string) $response->header('Cache-Control'), 'no-store')
        ) {
            return;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }
        $headers = $response->headers;
        unset($headers['X-Request-Id']);
        $kept = ['until' => $until, 'headers' => $headers, 'body' => $response->body];
        $json = json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Written aside and moved in place, so a visitor never reads half a page.
        $temporary = $key . '.' . bin2hex(random_bytes(4));
        if ($json !== false && @file_put_contents($temporary, $json) !== false && !@rename($temporary, $key)) {
            @unlink($temporary);
        }
    }

    public function clear(): void
    {
        if (is_dir($this->directory)) {
            @file_put_contents($this->directory . '/cleared', sprintf('%.6F', microtime(true)));
        }
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** When the pages were last cleared, as a Unix time with microseconds; 0 if never. */
    private function cleared(): float
    {
        $at = @file_get_contents($this->directory . '/cleared');

        return is_string($at) ? (float) $at : 0.0;
    }
}
