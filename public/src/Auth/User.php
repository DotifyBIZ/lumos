<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

/** A user as read from the database, with the permissions of their role. */
final class User
{
    /** @param list<string> $permissions */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly string $name,
        public readonly int $roleId,
        public readonly string $roleSlug,
        public readonly string $roleName,
        public readonly array $permissions,
        public readonly string $status,
        public readonly ?string $locale,
        public readonly ?string $passwordHash,
        public readonly bool $hasTotp,
        public readonly ?string $passwordChangedAt,
        public readonly ?string $lastLoginAt,
        public readonly string $bio = '',
        public readonly ?int $pictureId = null,
        /** Came in with an import and has not signed in since. */
        public readonly bool $welcome = false,
        /** The first Microsoft sign-in with this email may take the account over (EntraController). */
        public readonly bool $entraClaim = false,
    ) {
    }

    /** @param array<string, mixed> $row a users row joined with its role */
    public static function fromRow(array $row): self
    {
        $permissions = json_decode((string) ($row['role_permissions'] ?? '[]'), true);

        return new self(
            (int) $row['id'],
            (string) $row['email'],
            (string) $row['name'],
            (int) $row['role_id'],
            (string) $row['role_slug'],
            (string) $row['role_name'],
            is_array($permissions) ? array_values(array_filter($permissions, 'is_string')) : [],
            (string) $row['status'],
            isset($row['locale']) ? (string) $row['locale'] : null,
            isset($row['password_hash']) ? (string) $row['password_hash'] : null,
            ($row['totp_secret'] ?? null) !== null,
            isset($row['password_changed_at']) ? (string) $row['password_changed_at'] : null,
            isset($row['last_login_at']) ? (string) $row['last_login_at'] : null,
            (string) ($row['bio'] ?? ''),
            isset($row['picture_id']) ? (int) $row['picture_id'] : null,
            (bool) ($row['welcome'] ?? false),
            (bool) ($row['entra_claim'] ?? false),
        );
    }

    public function isOwner(): bool
    {
        return $this->roleSlug === Roles::OWNER;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function can(string $permission): bool
    {
        return $this->isOwner() || in_array($permission, $this->permissions, true);
    }

    /**
     * Whether this user may change, sign-in links included, the other one: never
     * someone who can do more, or a sign-in link would make them that person.
     * Owners are managed by owners only.
     */
    public function mayManage(User $other): bool
    {
        return $this->isOwner() || (!$other->isOwner() && array_diff($other->permissions, $this->permissions) === []);
    }

    /**
     * Whether this user may give the role to someone: only a role that can do
     * nothing they cannot, and the owner role only as an owner.
     *
     * @param array{slug: string, permissions: list<string>} $role
     */
    public function mayGive(array $role): bool
    {
        return $this->isOwner() || ($role['slug'] !== Roles::OWNER && array_diff($role['permissions'], $this->permissions) === []);
    }

    /** Up to two letters for the avatar. */
    public function initials(): string
    {
        $words = preg_split('/\s+/u', trim($this->name)) ?: [];
        $letters = array_map(static fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)), array_slice($words, 0, 2));

        return implode('', $letters) ?: '?';
    }
}
