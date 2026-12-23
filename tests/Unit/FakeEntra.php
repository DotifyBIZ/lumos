<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Entra\Entra;

/** Microsoft Entra for tests: a tenant key with its certificate, and ID tokens signed with it. */
final class FakeEntra
{
    public const TENANT = '11111111-2222-3333-4444-555555555555';
    public const CLIENT = '66666666-7777-8888-9999-000000000000';
    public const EDITORS = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    /** Ada's object id: her account in the tenant, whatever its email. */
    public const ADA = 'adadadad-0000-4000-8000-adadadadadad';
    public const ADMINS = 'abababab-cdcd-efef-0101-232323232323';

    /** @var array<string, mixed> the claims the next token answer carries; the test fills in the nonce */
    public array $next = [];

    /** @var list<string> the addresses asked, in order */
    public array $asked = [];

    private \OpenSSLAsymmetricKey $key;
    private string $certificate;

    public function __construct()
    {
        // Modules are not autoloaded: Lumos requires them when they are on.
        require_once LUMOS_ROOT . '/modules/entra/src/EntraException.php';
        require_once LUMOS_ROOT . '/modules/entra/src/Entra.php';
        $cnf = sys_get_temp_dir() . '/lumos-test-openssl.cnf';
        file_put_contents($cnf, "[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n");
        $config = ['config' => $cnf, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($config) ?: throw new \RuntimeException('openssl cannot create a key');
        $request = openssl_csr_new(['commonName' => 'login.microsoftonline.com'], $key, $config);
        if (!$request instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('no csr');
        }
        $certificate = openssl_csr_sign($request, null, $key, 1, $config) ?: throw new \RuntimeException('no certificate');
        openssl_x509_export($certificate, $pem);
        $this->key = $key;
        $this->certificate = (string) preg_replace('/-----[A-Z ]+-----|\s/', '', $pem);
    }

    /**
     * @param list<string> $groups
     * @return array<string, mixed> claims Entra sends for an editor, valid now
     */
    public static function claims(string $nonce, array $groups = [self::EDITORS]): array
    {
        return [
            'iss' => 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'tid' => self::TENANT,
            'oid' => self::ADA,
            'aud' => self::CLIENT,
            'exp' => time() + 3600,
            'nbf' => time() - 10,
            'nonce' => $nonce,
            'name' => 'Ada Entra',
            'preferred_username' => 'ada@example.com',
            'groups' => $groups,
        ];
    }

    /** @param array<string, mixed> $claims */
    public function token(array $claims, ?\OpenSSLAsymmetricKey $key = null, string $kid = 'key-1'): string
    {
        $head = Entra::base64url((string) json_encode(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT']));
        $body = Entra::base64url((string) json_encode($claims));
        openssl_sign($head . '.' . $body, $signature, $key ?? $this->key, OPENSSL_ALGO_SHA256);

        return $head . '.' . $body . '.' . Entra::base64url($signature);
    }

    /** What Entra answers: its keys, and for the code, an ID token with the next claims. */
    public function http(): \Closure
    {
        return function (string $url, ?array $form): ?string {
            $this->asked[] = $url;
            if (str_ends_with($url, '/discovery/v2.0/keys')) {
                return (string) json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'key-1', 'x5c' => [$this->certificate]]]]);
            }
            $token = str_ends_with($url, '/oauth2/v2.0/token');
            if ($token && ($form['code'] ?? null) === 'the-code' && ($form['client_secret'] ?? null) === 'shh') {
                return (string) json_encode(['id_token' => $this->token($this->next)]);
            }

            return null;
        };
    }

    public function entra(): Entra
    {
        return new Entra($this->http(), self::TENANT, self::CLIENT, 'shh', [[self::ADMINS, 'admin'], [self::EDITORS, 'editor']]);
    }
}
