<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Security\WebAuthn\RegisteredCredential;

/** The passkeys registered by each user. */
final class Passkeys
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id: int, name: string, created_at: string, last_used_at: string|null, backed_up: bool}> */
    public function forUser(int $userId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'created_at' => (string) $row['created_at'],
            'last_used_at' => isset($row['last_used_at']) ? (string) $row['last_used_at'] : null,
            'backed_up' => (bool) $row['backed_up'],
        ], $this->db->all(
            'SELECT id, name, created_at, last_used_at, backed_up FROM passkeys WHERE user_id = ? ORDER BY id',
            [$userId],
        ));
    }

    /** @return list<string> base64url credential ids */
    public function credentialIds(int $userId): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['credential_id'],
            $this->db->all('SELECT credential_id FROM passkeys WHERE user_id = ?', [$userId]),
        );
    }

    public function add(int $userId, RegisteredCredential $credential, string $name): int
    {
        $name = trim($name);

        return $this->db->insert('passkeys', [
            'user_id' => $userId,
            'credential_id' => $credential->id,
            'credential_hash' => hash('sha256', $credential->id),
            'public_key' => $credential->publicKey,
            'algorithm' => $credential->algorithm,
            'sign_count' => $credential->signCount,
            'transports' => implode(',', $credential->transports),
            'backed_up' => $credential->backedUp ? 1 : 0,
            'name' => mb_substr($name === '' ? 'Passkey' : $name, 0, 190),
            'created_at' => Database::now(),
        ]);
    }

    /** @return array{id: int, user_id: int, public_key: string, sign_count: int}|null */
    public function findByCredentialId(string $credentialId): ?array
    {
        $row = $this->db->one(
            'SELECT id, user_id, public_key, sign_count FROM passkeys WHERE credential_hash = ?',
            [hash('sha256', $credentialId)],
        );

        return $row === null ? null : [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'public_key' => (string) $row['public_key'],
            'sign_count' => (int) $row['sign_count'],
        ];
    }

    public function recordUse(int $id, int $signCount): void
    {
        $this->db->update('passkeys', ['sign_count' => $signCount, 'last_used_at' => Database::now()], ['id' => $id]);
    }

    public function delete(int $userId, int $id): bool
    {
        return $this->db->delete('passkeys', ['id' => $id, 'user_id' => $userId]) === 1;
    }
}
