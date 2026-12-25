<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Visitors' accounts on the site, apart from the admin's users. An account signs in once its address is confirmed.
 * Links in mail are signed tokens (AccountController), not rows: a reset link carries the account's fingerprint, so
 * it stops working once the password changes, and so does every other browser signed in to that account.
 *
 * @phpstan-type Member array{id: int, email: string, name: string, password_hash: string, confirmed_at: string|null,
 *                            created_at: string, last_login_at: string|null, welcome: bool}
 */
final class Members
{
    public function __construct(private readonly Database $db, private readonly Users $users)
    {
    }

    /**
     * A new account waiting for its address to be confirmed, or null when the address already has one.
     *
     * @throws ValidationException keyed email, name or password, with the English message
     */
    public function register(string $email, string $name, string $password): ?int
    {
        $email = Users::normaliseEmail($email);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $errors = [];
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter your name, at most 100 characters.';
        }
        try {
            $this->users->assertPassword($password, $email);
        } catch (ValidationException $exception) {
            $errors += $exception->errors;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        // Hashed either way, so a taken address answers as slowly as a new one.
        $hash = Users::hash($password);
        if ($this->byEmail($email) !== null) {
            return null;
        }

        return $this->db->insert('members', [
            'email' => $email,
            'name' => $name,
            'password_hash' => $hash,
            'created_at' => Database::now(),
        ]);
    }

    /** @return Member|null */
    public function find(int $id): ?array
    {
        return self::member($this->db->one('SELECT * FROM members WHERE id = ?', [$id]));
    }

    /** @return Member|null */
    public function byEmail(string $email): ?array
    {
        return self::member($this->db->one('SELECT * FROM members WHERE email = ?', [Users::normaliseEmail($email)]));
    }

    /**
     * The account these are right for, or null; it takes as long when there is no such account.
     *
     * @return Member|null
     */
    public function check(string $email, string $password): ?array
    {
        $member = $this->byEmail($email);
        $hash = $member['password_hash'] ?? '';
        // An imported account without a password here yet is checked against the old site's hash, after the same wait.
        $valid = password_verify($password, $hash === '' ? Users::dummyHash() : $hash);
        $legacy = $member === null ? null : $this->legacyHash($member);
        if ($legacy !== null) {
            $valid = LegacyHash::verify($password, $legacy);
        }
        if (!$valid || $member === null) {
            return null;
        }
        if ($legacy !== null) {
            // Their password here from now on, even one shorter than Lumos asks for: the welcome asks to change it.
            $this->db->update('members', ['password_hash' => Users::hash($password), 'legacy_hash' => null], ['id' => $member['id']]);
            $member = $this->find($member['id']) ?? $member;
        }

        return $member;
    }

    /**
     * A new account for someone an import brought from a WordPress site (Importer): confirmed, as the old site had
     * their address, and with no password here until they sign in with the old one or set one by mail.
     */
    public function import(string $email, string $name, ?string $legacyHash): int
    {
        return $this->db->insert('members', [
            'email' => Users::normaliseEmail($email),
            'name' => mb_substr($name, 0, 100),
            'password_hash' => '',
            'legacy_hash' => $legacyHash !== null && LegacyHash::usable($legacyHash) ? $legacyHash : null,
            'welcome' => 1,
            'confirmed_at' => Database::now(),
            'created_at' => Database::now(),
        ]);
    }

    /**
     * Brings an imported account that has not signed in yet up to date with the old site; any other stays as it is.
     */
    public function refreshImported(int $id, string $name, ?string $legacyHash): void
    {
        $this->db->run(
            "UPDATE members SET name = ?, legacy_hash = ? WHERE id = ? AND welcome = 1 AND password_hash = ''",
            [mb_substr($name, 0, 100), $legacyHash !== null && LegacyHash::usable($legacyHash) ? $legacyHash : null, $id],
        );
    }

    /**
     * Whether this imported account has no password at all, here or from the old site: it sets one by mail.
     *
     * @param Member $member
     */
    public function awaitsPassword(array $member): bool
    {
        return $member['welcome'] && $member['password_hash'] === '' && $this->legacyHash($member) === null;
    }

    /** Whether this was the first sign-in of an imported account, which ends its welcome. */
    public function welcomed(int $id): bool
    {
        return $this->db->run('UPDATE members SET welcome = 0 WHERE id = ? AND welcome = 1', [$id])->rowCount() > 0;
    }

    /** @param Member $member */
    private function legacyHash(array $member): ?string
    {
        if ($member['password_hash'] !== '') {
            return null;
        }
        $hash = $this->db->value('SELECT legacy_hash FROM members WHERE id = ?', [$member['id']]);

        return is_string($hash) ? $hash : null;
    }

    public function confirm(int $id): void
    {
        $this->db->run('UPDATE members SET confirmed_at = ? WHERE id = ? AND confirmed_at IS NULL', [Database::now(), $id]);
    }

    public function signedIn(int $id): void
    {
        $this->db->update('members', ['last_login_at' => Database::now()], ['id' => $id]);
    }

    /** @throws ValidationException keyed password */
    public function setPassword(int $id, string $password, string $email): void
    {
        $this->users->assertPassword($password, $email);
        $this->db->update('members', ['password_hash' => Users::hash($password), 'legacy_hash' => null, 'welcome' => 0], ['id' => $id]);
    }

    /** @throws ValidationException keyed name */
    public function rename(int $id, string $name): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ValidationException(['name' => 'Enter your name, at most 100 characters.']);
        }
        $this->db->update('members', ['name' => $name], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM members WHERE id = ?', [$id]);
    }

    /** @return list<Member> newest first */
    public function all(): array
    {
        return array_values(array_filter(array_map(self::member(...), $this->db->all('SELECT * FROM members ORDER BY id DESC'))));
    }

    /**
     * Changes with the password: what a session and a reset link are tied to.
     *
     * @param array{password_hash: string} $member
     */
    public static function fingerprint(array $member): string
    {
        return substr(hash('sha256', $member['password_hash']), 0, 16);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return Member|null
     */
    private static function member(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'name' => (string) $row['name'],
            'password_hash' => (string) $row['password_hash'],
            'confirmed_at' => $row['confirmed_at'] === null ? null : (string) $row['confirmed_at'],
            'created_at' => (string) $row['created_at'],
            'last_login_at' => $row['last_login_at'] === null ? null : (string) $row['last_login_at'],
            'welcome' => (bool) ($row['welcome'] ?? false),
        ];
    }
}
