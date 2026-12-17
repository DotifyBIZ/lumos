<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;

/**
 * Tokens that let a program read the API: "lumos_<selector>_<secret>", sent as "Authorization: Bearer …". The secret is
 * shown once and only its SHA-256 is kept. Each token is limited to scopes and, if set, an expiry date; a revoked or
 * expired token is refused on its next request.
 */
final class ApiTokens
{
    /** Scope => what it allows, untranslated. */
    public const SCOPES = ['metrics' => 'Read health and metrics'];

    private const PATTERN = '/^lumos_([0-9a-f]{16})_([0-9a-f]{64})$/';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Newest first, revoked ones included.
     *
     * @return list<array{id: int, name: string, scopes: list<string>, expires_at: string|null, last_used_at: string|null,
     *                    created_at: string, revoked_at: string|null, created_by: string|null}>
     */
    public function all(): array
    {
        $rows = $this->db->all(
            'SELECT t.id, t.name, t.scopes, t.expires_at, t.last_used_at, t.created_at, t.revoked_at, u.name AS created_by
             FROM api_tokens t LEFT JOIN users u ON u.id = t.created_by ORDER BY t.id DESC'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'scopes' => explode(',', (string) $row['scopes']),
            'expires_at' => is_string($row['expires_at']) ? $row['expires_at'] : null,
            'last_used_at' => is_string($row['last_used_at']) ? $row['last_used_at'] : null,
            'created_at' => (string) $row['created_at'],
            'revoked_at' => is_string($row['revoked_at']) ? $row['revoked_at'] : null,
            'created_by' => is_string($row['created_by']) ? $row['created_by'] : null,
        ], $rows);
    }

    /**
     * A new token. Returns its id and the token itself, which is never shown again.
     *
     * @param mixed $scopes list of scope names
     * @param mixed $expires a date (Y-m-d) the token stops working at the end of, or empty for never
     * @return array{id: int, token: string}
     * @throws ValidationException
     */
    public function create(mixed $name, mixed $scopes, mixed $expires, ?int $userId): array
    {
        $errors = [];
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Give the token a name of up to 100 characters.';
        }
        $scopes = is_array($scopes) ? array_values(array_intersect(array_keys(self::SCOPES), $scopes)) : [];
        if ($scopes === []) {
            $errors['scopes'] = 'Choose what the token may do.';
        }
        $until = null;
        if (is_string($expires) && $expires !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $expires, new \DateTimeZone('UTC'));
            if ($date === false || $date->format('Y-m-d') !== $expires || $date->format('Y-m-d') < gmdate('Y-m-d')) {
                $errors['expires'] = 'Choose a date from today on, or leave it empty.';
            } else {
                $until = $date->format('Y-m-d') . ' 23:59:59';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $selector = bin2hex(random_bytes(8));
        $secret = bin2hex(random_bytes(32));
        $id = $this->db->insert('api_tokens', [
            'name' => $name,
            'selector' => $selector,
            'secret_hash' => hash('sha256', $secret),
            'scopes' => implode(',', $scopes),
            'expires_at' => $until,
            'created_by' => $userId,
            'created_at' => Database::now(),
        ]);

        return ['id' => $id, 'token' => 'lumos_' . $selector . '_' . $secret];
    }

    /** Whether a token was there to revoke. */
    public function revoke(int $id): bool
    {
        return $this->db->run(
            'UPDATE api_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
            [Database::now(), $id]
        )->rowCount() === 1;
    }

    /**
     * The id of the token the request carries, if it is live and has the scope; otherwise 401 or 403.
     *
     * @throws HttpException
     */
    public function authorize(Request $request, string $scope): int
    {
        $header = $request->header('authorization') ?? '';
        $refused = new HttpException(401, 'Send a valid API token.', ['WWW-Authenticate' => 'Bearer']);
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $bearer) !== 1 || preg_match(self::PATTERN, $bearer[1], $parts) !== 1) {
            throw $refused;
        }
        $row = $this->db->one(
            'SELECT id, secret_hash, scopes FROM api_tokens
             WHERE selector = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at >= ?)',
            [$parts[1], Database::now()]
        );
        if ($row === null || !hash_equals((string) $row['secret_hash'], hash('sha256', $parts[2]))) {
            throw $refused;
        }
        if (!in_array($scope, explode(',', (string) $row['scopes']), true)) {
            throw HttpException::forbidden('This token may not do this.');
        }
        $id = (int) $row['id'];
        $this->db->update('api_tokens', ['last_used_at' => Database::now()], ['id' => $id]);

        return $id;
    }
}
