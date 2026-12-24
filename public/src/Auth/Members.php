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
 *                            created_at: string, last_login_at: string|null}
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
        if (!password_verify($password, $member['password_hash'] ?? Users::dummyHash()) || $member === null) {
            return null;
        }
        return $member;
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
        $this->db->update('members', ['password_hash' => Users::hash($password)], ['id' => $id]);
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
        ];
    }
}
