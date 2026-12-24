<?php

declare(strict_types=1);

namespace Dotify\Lumos\Entra;

/**
 * Sign-in with Microsoft Entra ID (OpenID Connect, authorization code with PKCE). The ID token is checked against
 * the tenant's published keys: RS256 signature, issuer, audience, expiry and nonce. Its "groups" claim decides the
 * role through the map the owner keeps; someone in no mapped group is refused.
 *
 * @phpstan-type Http \Closure(string $url, array<string, string>|null $form): ?string
 */
final class Entra
{
    private const LOGIN = 'https://login.microsoftonline.com/';

    /** How far apart the clocks of Entra and the host may be, in seconds. */
    private const LEEWAY = 120;

    /**
     * @param Http $http GET (form null) or POST a form; the body of a 200 answer, or null
     * @param list<array{string, string}> $map [group id, role slug], first match wins
     */
    public function __construct(
        private readonly \Closure $http,
        private readonly string $tenant,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly array $map,
    ) {
    }

    public static function isId(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * "group id = role" lines: the map, or the line number that is not one.
     *
     * @param list<string> $roles role slugs that may be given
     * @return list<array{string, string}>|int
     */
    public static function parseMap(string $text, array $roles): array|int
    {
        $map = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode('=', $line, 2));
            if (count($parts) !== 2 || !self::isId($parts[0]) || !in_array($parts[1], $roles, true)) {
                return $number + 1;
            }
            $map[] = [strtolower($parts[0]), $parts[1]];
        }

        return $map;
    }

    /** Where the browser goes to sign in; $verifier is kept for the callback. */
    public function authorizeUrl(string $redirect, string $state, string $nonce, string $verifier): string
    {
        return self::LOGIN . $this->tenant . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirect,
            'response_mode' => 'query',
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    /**
     * Trades the code for an ID token and checks it.
     *
     * @return array{email: string, name: string, role: string, tid: string, oid: string} tid and oid name the account
     * @throws EntraException with a message safe to show
     */
    public function signIn(string $code, string $redirect, string $verifier, string $nonce, int $now): array
    {
        $answer = ($this->http)(self::LOGIN . $this->tenant . '/oauth2/v2.0/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'scope' => 'openid profile email',
        ]);
        $token = json_decode((string) $answer, true);
        if (!is_array($token) || !is_string($token['id_token'] ?? null)) {
            throw new EntraException('Microsoft did not confirm the sign-in. Try again.');
        }
        $claims = $this->verify($token['id_token'], $nonce, $now);

        if (isset($claims['_claim_names']) || isset($claims['hasgroups'])) {
            throw new EntraException('You are in too many groups for Microsoft to send them. Ask an administrator.');
        }
        $groups = array_map('strtolower', array_filter(is_array($claims['groups'] ?? null) ? $claims['groups'] : [], 'is_string'));
        $role = null;
        foreach ($this->map as [$group, $slug]) {
            if (in_array($group, $groups, true)) {
                $role = $slug;
                break;
            }
        }
        if ($role === null) {
            throw new EntraException('Your Microsoft account is in no group that may use this admin.');
        }
        $email = is_string($claims['email'] ?? null) ? $claims['email'] : (string) ($claims['preferred_username'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new EntraException('Your Microsoft account has no email address.');
        }
        $name = trim(is_string($claims['name'] ?? null) ? $claims['name'] : '');

        return ['email' => $email, 'name' => $name === '' ? $email : $name, 'role' => $role,
            'tid' => strtolower((string) $claims['tid']), 'oid' => strtolower((string) $claims['oid'])];
    }

    /**
     * The claims of a signed ID token from this tenant, for this app and this sign-in.
     *
     * @return array<string, mixed>
     * @throws EntraException
     */
    private function verify(string $jwt, string $nonce, int $now): array
    {
        $refused = new EntraException('The sign-in from Microsoft could not be checked. Try again.');
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw $refused;
        }
        $header = json_decode(self::unbase64url($parts[0]), true);
        $claims = json_decode(self::unbase64url($parts[1]), true);
        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? null) !== 'RS256' || !is_string($header['kid'] ?? null)) {
            throw $refused;
        }
        $key = $this->key($header['kid']);
        if ($key === null || openssl_verify($parts[0] . '.' . $parts[1], self::unbase64url($parts[2]), $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw $refused;
        }

        $issuer = self::LOGIN . $this->tenant . '/v2.0';
        $valid = ($claims['iss'] ?? null) === $issuer
            && strcasecmp((string) ($claims['tid'] ?? ''), $this->tenant) === 0
            && is_string($claims['oid'] ?? null) && self::isId($claims['oid'])
            && ($claims['aud'] ?? null) === $this->clientId
            && is_int($claims['exp'] ?? null) && $claims['exp'] + self::LEEWAY >= $now
            && (!isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf'] - self::LEEWAY <= $now))
            && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce']);
        if (!$valid) {
            throw $refused;
        }

        return $claims;
    }

    /** The tenant's public key with this id, from its certificate. */
    private function key(string $kid): ?\OpenSSLAsymmetricKey
    {
        $keys = json_decode((string) ($this->http)(self::LOGIN . $this->tenant . '/discovery/v2.0/keys', null), true);
        foreach (is_array($keys) && is_array($keys['keys'] ?? null) ? $keys['keys'] : [] as $jwk) {
            if (is_array($jwk) && ($jwk['kid'] ?? null) === $kid && is_string($jwk['x5c'][0] ?? null)) {
                $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($jwk['x5c'][0], 64, "\n") . "-----END CERTIFICATE-----\n";
                $key = openssl_pkey_get_public($pem);

                return $key === false ? null : $key;
            }
        }

        return null;
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unbase64url(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }

    /** @return Http over https only, with short timeouts */
    public static function curl(): \Closure
    {
        return static function (string $url, ?array $form): ?string {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_USERAGENT => 'Lumos',
            ] + ($form === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)]));
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);

            return $status === 200 && is_string($body) ? $body : null;
        };
    }
}
