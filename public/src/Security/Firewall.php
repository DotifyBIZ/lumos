<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

use Dotify\Lumos\Http\Request;

/**
 * Light request filtering, before anything else runs: requests that only scanners and attacks send are refused.
 * It reads the path, the query and the user agent, never the body, which carries HTML from the editor. Old
 * WordPress addresses that a redirect may answer, such as /wp-content/uploads/…, are left alone.
 *
 * ponytail: fixed patterns, no learning or rate limits; the host's own firewall does the heavy lifting.
 */
final class Firewall
{
    /** Files and tools that are never part of a Lumos site. */
    private const PATH = '~(?:^|/)(?:\.(?:env|git|svn|hg|htpasswd|DS_Store)(?:/|$)|wp-login\.php|xmlrpc\.php|wp-admin(?:/|$)|wp-config'
        . '|phpmyadmin|adminer\.php|vendor/phpunit|cgi-bin/|etc/passwd|proc/self/)|\.\.(?:/|\\\\|$)~i';

    /** Injection and traversal in any part of the query, keys included. */
    private const QUERY = '~\.\./|\.\.\\\\|\x00|<\s*script|javascript\s*:|\bunion(?:\s|/\*.*?\*/)+(?:all\s+)?select\b'
        . '|\binformation_schema\b|\b(?:sleep|benchmark|load_file)\s*\(|[\'"]\s*or\s+[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d+'
        . '|\$\{jndi:|\b(?:php|phar|expect)://|\bbase64_decode\s*\(|\beval\s*\(~i';

    private const AGENTS = '~sqlmap|nikto|nmap|masscan|wpscan|acunetix|nessus|zgrab|dirbuster|gobuster|nuclei~i';

    /** What the request was refused for: "path", "query" or "agent"; null to let it through. */
    public static function refuses(Request $request): ?string
    {
        if (preg_match(self::PATH, $request->path) === 1) {
            return 'path';
        }
        $parts = [];
        $query = $request->query;
        array_walk_recursive($query, static function (mixed $value, mixed $key) use (&$parts): void {
            $parts[] = (string) $key;
            $parts[] = is_scalar($value) ? (string) $value : '';
        });
        foreach (array_keys($request->query) as $key) {
            $parts[] = (string) $key;
        }
        foreach ($parts as $part) {
            // Once more decoded, for what was encoded twice.
            if ($part !== '' && (preg_match(self::QUERY, $part) === 1 || preg_match(self::QUERY, rawurldecode($part)) === 1)) {
                return 'query';
            }
        }

        return preg_match(self::AGENTS, $request->header('user-agent') ?? '') === 1 ? 'agent' : null;
    }
}
