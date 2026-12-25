<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Security\Crypto;

/** Users, their passwords and their TOTP secrets. */
final class Users
{
    private const SELECT = 'SELECT u.*, r.slug AS role_slug, r.name AS role_name, r.permissions AS role_permissions
        FROM users u JOIN roles r ON r.id = u.role_id';

    public const MIN_PASSWORD = 12;
    private const MAX_PASSWORD = 200;
    private const MAX_BIO = 500;

    public function __construct(private readonly Database $db, private readonly Crypto $crypto)
    {
    }

    public function find(int $id): ?User
    {
        $row = $this->db->one(self::SELECT . ' WHERE u.id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->one(self::SELECT . ' WHERE u.email = ?', [self::normaliseEmail($email)]);

        return $row === null ? null : User::fromRow($row);
    }

    /** @return list<User> */
    public function all(): array
    {
        return array_map(User::fromRow(...), $this->db->all(self::SELECT . ' ORDER BY u.name, u.id'));
    }

    public function create(string $email, string $name, int $roleId, ?string $password = null): int
    {
        $email = $this->validEmail($email);
        $name = $this->validName($name);
        if ($this->findByEmail($email) !== null) {
            throw new ValidationException(['email' => 'Someone already uses this email address.']);
        }
        if ($password !== null) {
            $this->assertPassword($password, $email);
        }

        return $this->db->insert('users', [
            'email' => $email,
            'name' => $name,
            'password_hash' => $password === null ? null : self::hash($password),
            'role_id' => $roleId,
            'status' => 'active',
            'password_changed_at' => $password === null ? null : Database::now(),
            'created_at' => Database::now(),
            'updated_at' => Database::now(),
        ]);
    }

    public function updateProfile(int $id, string $name, string $email, ?string $locale): void
    {
        $email = $this->validEmail($email);
        $other = $this->findByEmail($email);
        if ($other !== null && $other->id !== $id) {
            throw new ValidationException(['email' => 'Someone already uses this email address.']);
        }
        $this->db->update('users', [
            'name' => $this->validName($name),
            'email' => $email,
            'locale' => $locale,
            'updated_at' => Database::now(),
        ], ['id' => $id]);
    }

    /** The language of the admin for this user; null for the site's. */
    public function setLocale(int $id, ?string $locale): void
    {
        $this->db->update('users', ['locale' => $locale, 'updated_at' => Database::now()], ['id' => $id]);
    }

    /** A short bio in plain text, and a picture from the media library (its id; null for none). */
    public function updateAbout(int $id, string $bio, ?int $pictureId, Media $media): void
    {
        $bio = trim(str_replace(["\r\n", "\r"], "\n", $bio));
        if (mb_strlen($bio) > self::MAX_BIO || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $bio) === 1) {
            throw new ValidationException(['bio' => 'Enter a bio of up to 500 characters, in plain text.']);
        }
        if ($pictureId !== null && $media->image($pictureId) === null) {
            throw new ValidationException(['picture' => 'Choose an image from the media library.']);
        }
        $this->db->update('users', ['bio' => $bio, 'picture_id' => $pictureId, 'updated_at' => Database::now()], ['id' => $id]);
    }

    public function setRoleAndStatus(int $id, int $roleId, bool $active): void
    {
        $this->db->update(
            'users',
            ['role_id' => $roleId, 'status' => $active ? 'active' : 'disabled', 'updated_at' => Database::now()],
            ['id' => $id],
        );
    }

    public function setPassword(int $id, string $password, string $email): void
    {
        $this->assertPassword($password, $email);
        $this->db->update('users', [
            'password_hash' => self::hash($password), 'legacy_hash' => null, 'welcome' => 0,
            'password_changed_at' => Database::now(), 'updated_at' => Database::now(),
        ], ['id' => $id]);
    }

    /**
     * Marks an account an import made: the old site's password hash, when it is one Lumos can check (LegacyHash),
     * the welcome it gets at its first sign-in, and whether a Microsoft sign-in may claim it.
     */
    public function markImported(int $id, ?string $legacyHash, bool $entraClaim): void
    {
        $this->db->update('users', [
            'legacy_hash' => $legacyHash !== null && LegacyHash::usable($legacyHash) ? $legacyHash : null,
            'welcome' => 1,
            'entra_claim' => $entraClaim ? 1 : 0,
            'updated_at' => Database::now(),
        ], ['id' => $id]);
    }

    /** Brings an imported account that has not signed in yet up to date with the old site; any other stays as it is. */
    public function refreshImported(User $user, string $name, ?string $legacyHash): void
    {
        if ($user->welcome && $user->passwordHash === null) {
            $this->db->update('users', [
                'name' => $this->validName($name),
                'legacy_hash' => $legacyHash !== null && LegacyHash::usable($legacyHash) ? $legacyHash : null,
                'updated_at' => Database::now(),
            ], ['id' => $user->id]);
        }
    }

    /** The old site's password hash of an imported account that has no password here yet. */
    public function legacyHash(User $user): ?string
    {
        if ($user->passwordHash !== null) {
            return null;
        }
        $hash = $this->db->value('SELECT legacy_hash FROM users WHERE id = ?', [$user->id]);

        return is_string($hash) ? $hash : null;
    }

    /**
     * After the old site's password was right: it becomes the password here, even one shorter than Lumos asks for,
     * which the welcome asks to change, and the old hash is forgotten.
     */
    public function adoptLegacy(int $id, string $password): void
    {
        $this->db->update('users', [
            'password_hash' => self::hash($password), 'legacy_hash' => null,
            'password_changed_at' => Database::now(), 'updated_at' => Database::now(),
        ], ['id' => $id]);
    }

    /** Whether this was the first sign-in of an imported account, which ends its welcome. */
    public function welcomed(int $id): bool
    {
        return $this->db->run('UPDATE users SET welcome = 0 WHERE id = ? AND welcome = 1', [$id])->rowCount() > 0;
    }

    /** Whether this account was waiting for its first Microsoft sign-in, which only one sign-in can take. */
    public function takeEntraClaim(int $id): bool
    {
        return $this->db->run('UPDATE users SET entra_claim = 0 WHERE id = ? AND entra_claim = 1', [$id])->rowCount() > 0;
    }

    public function setEntraClaim(int $id, bool $claim): void
    {
        $this->db->update('users', ['entra_claim' => $claim ? 1 : 0, 'updated_at' => Database::now()], ['id' => $id]);
    }

    /** Stores a new hash when the algorithm or its cost has changed since the password was set. */
    public function rehashIfNeeded(User $user, string $password): void
    {
        if ($user->passwordHash !== null && password_needs_rehash($user->passwordHash, self::algorithm())) {
            $this->db->update('users', ['password_hash' => self::hash($password)], ['id' => $user->id]);
        }
    }

    public function delete(int $id): void
    {
        $this->db->delete('users', ['id' => $id]);
    }

    public function totpSecret(User $user): ?string
    {
        $encrypted = $this->db->value('SELECT totp_secret FROM users WHERE id = ?', [$user->id]);

        return is_string($encrypted) ? $this->crypto->decrypt($encrypted) : null;
    }

    public function totpLastStep(User $user): ?int
    {
        $step = $this->db->value('SELECT totp_last_step FROM users WHERE id = ?', [$user->id]);

        return $step === null ? null : (int) $step;
    }

    public function setTotp(int $id, ?string $secret, ?int $lastStep = null): void
    {
        $this->db->update('users', [
            'totp_secret' => $secret === null ? null : $this->crypto->encrypt($secret),
            'totp_last_step' => $lastStep,
            'updated_at' => Database::now(),
        ], ['id' => $id]);
    }

    public function recordTotpStep(int $id, int $step): void
    {
        $this->db->update('users', ['totp_last_step' => $step], ['id' => $id]);
    }

    public function recordLogin(int $id): void
    {
        $this->db->update('users', ['last_login_at' => Database::now()], ['id' => $id]);
    }

    /** Inside a transaction the owners' rows stay locked, so two owners demoting each other at once cannot both pass. */
    public function countActiveOwners(): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'owner' AND u.status = 'active' FOR UPDATE",
        );
    }

    /** Passes when the password is long enough, not too long and not the email address. */
    public function assertPassword(string $password, string $email): void
    {
        $length = mb_strlen($password);
        if ($length < self::MIN_PASSWORD) {
            throw new ValidationException(['password' => 'Use at least 12 characters.']);
        }
        if ($length > self::MAX_PASSWORD) {
            throw new ValidationException(['password' => 'Use at most 200 characters.']);
        }
        if (mb_strtolower($password) === self::normaliseEmail($email)) {
            throw new ValidationException(['password' => 'Do not use your email address as the password.']);
        }
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** A hash to compare against when the account does not exist, so both paths take as long. */
    /**
     * What a password is checked against when there is no account or no
     * password yet, so that takes as long as a wrong password. A fixed hash
     * with the default cost: making one per request would take twice as long
     * (AuthTest keeps the cost in step with password_hash()).
     */
    public static function dummyHash(): string
    {
        return defined('PASSWORD_ARGON2ID')
            ? '$argon2id$v=19$m=65536,t=4,p=1$QTVCRmpYS3pmdFVnNDY1cQ$Xfzjoxrh5LxI/zJQ6X2echy5YFnYQOaEHsks2mDE3NE'
            : '$2y$10$L0YSLG2PUXS5RxveKzwhxOU8UhuXxfv.z4.ovhNE2GO4PGQ.Xi1JK';
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    private static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private function validEmail(string $email): string
    {
        $email = self::normaliseEmail($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
            throw new ValidationException(['email' => 'Enter a valid email address.']);
        }

        return $email;
    }

    private function validName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 190) {
            throw new ValidationException(['name' => 'Enter a name of up to 190 characters.']);
        }

        return $name;
    }
}
