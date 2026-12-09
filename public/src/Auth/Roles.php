<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Roles and their permissions. The owner role always has every permission and
 * cannot be changed or deleted; the other built-in roles can be changed but
 * not deleted; custom roles can be deleted once nobody holds them.
 */
final class Roles
{
    public const OWNER = 'owner';

    /** The owner can always do everything, so the role lists no permissions. */
    public const OWNER_ROLE = ['name' => 'Owner', 'description' => 'Everything, including managing owners.', 'permissions' => []];

    public const ADMIN = 'admin';

    /** Bound to the administrator role: it always has it, and no other role can get it. */
    public const ADMIN_PERMISSION = 'roles.manage';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A role's permissions with the administrator's own added or taken out.
     *
     * @param array<string> $permissions
     * @return list<string>
     */
    public static function bound(bool $isAdmin, array $permissions): array
    {
        $permissions = array_values(array_unique(array_diff($permissions, [self::ADMIN_PERMISSION])));

        return $isAdmin ? [...$permissions, self::ADMIN_PERMISSION] : $permissions;
    }

    /** @return list<array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}> */
    public function all(): array
    {
        $rows = $this->db->all(
            'SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS users
             FROM roles r ORDER BY r.is_system DESC, r.id',
        );

        return array_map(self::shape(...), $rows);
    }

    /** @return array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one(
            'SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS users FROM roles r WHERE r.id = ?',
            [$id],
        );

        return $row === null ? null : self::shape($row);
    }

    public function idOf(string $slug): ?int
    {
        $id = $this->db->value('SELECT id FROM roles WHERE slug = ?', [$slug]);

        return $id === null ? null : (int) $id;
    }

    /** @param list<string> $permissions */
    public function create(string $name, string $description, array $permissions): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new ValidationException(['name' => 'Enter a name of up to 190 characters.']);
        }
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($this->ascii($name))), '-') ?: 'role';
        $slug = $base;
        for ($i = 2; $this->idOf($slug) !== null; $i++) {
            $slug = $base . '-' . $i;
        }

        return $this->db->insert('roles', [
            'slug' => substr($slug, 0, 64),
            'name' => $name,
            'description' => mb_substr(trim($description), 0, 500),
            'permissions' => json_encode(self::bound(false, $permissions), JSON_THROW_ON_ERROR),
            'is_system' => 0,
            'created_at' => Database::now(),
            'updated_at' => Database::now(),
        ]);
    }

    /**
     * @param list<string> $permissions keys from Permissions are kept, and so are keys the role
     *                                  already has that nothing registers now: a turned-off
     *                                  module's, which count again once it is back on
     * @param list<string> $known
     */
    public function setPermissions(int $id, array $permissions, array $known): void
    {
        $role = $this->find($id);
        if ($role === null || $role['slug'] === self::OWNER) {
            return;
        }
        $permissions = self::bound($role['slug'] === self::ADMIN, array_intersect($permissions, [...$known, ...$role['permissions']]));
        $this->db->update(
            'roles',
            ['permissions' => json_encode($permissions, JSON_THROW_ON_ERROR), 'updated_at' => Database::now()],
            ['id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $role = $this->find($id);
        if ($role === null) {
            return;
        }
        if ($role['system']) {
            throw new ValidationException(['role' => 'Built-in roles cannot be deleted.']);
        }
        if ($role['users'] > 0) {
            throw new ValidationException(['role' => 'Move the people in this role to another role first.']);
        }
        $this->db->delete('roles', ['id' => $id]);
    }

    /**
     * Creates the owner and the default roles, once.
     *
     * @param list<string> $allPermissions
     */
    public function seedDefaults(array $allPermissions): void
    {
        $roles = [self::OWNER => self::OWNER_ROLE] + Permissions::DEFAULT_ROLES;
        foreach ($roles as $slug => $role) {
            if ($this->idOf($slug) !== null) {
                continue;
            }
            $permissions = $role['permissions'] === '*' ? $allPermissions : $role['permissions'];
            $this->db->insert('roles', [
                'slug' => $slug,
                'name' => $role['name'],
                'description' => $role['description'],
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'is_system' => 1,
                'created_at' => Database::now(),
                'updated_at' => Database::now(),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}
     */
    private static function shape(array $row): array
    {
        $permissions = json_decode((string) $row['permissions'], true);

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'permissions' => is_array($permissions) ? array_values(array_filter($permissions, 'is_string')) : [],
            'system' => (bool) $row['is_system'],
            'users' => (int) ($row['users'] ?? 0),
        ];
    }

    private function ascii(string $text): string
    {
        $map = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

        return strtr(mb_strtolower($text), $map);
    }
}
