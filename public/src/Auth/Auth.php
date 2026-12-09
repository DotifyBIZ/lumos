<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Audit;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Session;
use Dotify\Lumos\Security\Crypto;

/**
 * Who is signed in. The PHP session holds the user id and a registry token;
 * the user_sessions row for that token can be ended from any other browser,
 * which signs this one out on its next request.
 */
final class Auth
{
    /** How long a password or second factor counts as just confirmed. */
    public const CONFIRM_SECONDS = 15 * 60;
    /** How long the second step may wait after the password. */
    private const PENDING_SECONDS = 10 * 60;
    private const TOUCH_SECONDS = 60;

    private ?User $user = null;
    private bool $loaded = false;

    public function __construct(
        private readonly Session $session,
        private readonly Users $users,
        private readonly Database $db,
        private readonly Audit $audit,
        private readonly Request $request,
    ) {
    }

    public function user(): ?User
    {
        if ($this->loaded) {
            return $this->user;
        }
        $this->loaded = true;
        $userId = $this->session->get('auth.user_id');
        $token = $this->session->get('auth.registry');
        if (!is_int($userId) || !is_string($token)) {
            return null;
        }
        $registry = $this->db->one(
            'SELECT last_seen_at FROM user_sessions WHERE id = ? AND user_id = ? AND revoked_at IS NULL',
            [hash('sha256', $token), $userId],
        );
        $user = $registry === null ? null : $this->users->find($userId);
        if ($user === null || !$user->isActive()) {
            $this->forget();

            return null;
        }
        if (strtotime((string) $registry['last_seen_at'] . ' UTC') < time() - self::TOUCH_SECONDS) {
            $this->db->update('user_sessions', ['last_seen_at' => Database::now()], ['id' => hash('sha256', $token)]);
        }

        return $this->user = $user;
    }

    public function login(User $user, string $method): void
    {
        $this->session->regenerate();
        // A change someone else left waiting in this browser is never offered to this user.
        foreach (['auth.pending', 'confirm.pending', 'confirm.return'] as $key) {
            $this->session->remove($key);
        }
        $token = Crypto::randomToken(32);
        $this->db->insert('user_sessions', [
            'id' => hash('sha256', $token),
            'user_id' => $user->id,
            'ip' => $this->request->ip(),
            'user_agent' => mb_substr($this->request->userAgent(), 0, 500),
            'method' => $method,
            'created_at' => Database::now(),
            'last_seen_at' => Database::now(),
        ]);
        $this->session->set('auth.user_id', $user->id);
        $this->session->set('auth.registry', $token);
        $this->session->set('auth.confirmed_at', time());
        $this->users->recordLogin($user->id);
        $this->audit->record($user->id, 'auth.signed_in', 'user:' . $user->id, $this->request->ip(), ['method' => $method]);
        $this->user = $user;
        $this->loaded = true;
    }

    public function logout(): void
    {
        $user = $this->user();
        $token = $this->session->get('auth.registry');
        if (is_string($token)) {
            $this->db->update('user_sessions', ['revoked_at' => Database::now()], ['id' => hash('sha256', $token)]);
        }
        if ($user !== null) {
            $this->audit->record($user->id, 'auth.signed_out', 'user:' . $user->id, $this->request->ip());
        }
        $this->forget();
    }

    /** Remembers that the password was right while the second step is pending. */
    public function beginSecondStep(User $user): void
    {
        $this->session->regenerate();
        $this->session->set('auth.pending', ['user_id' => $user->id, 'at' => time(), 'tries' => 0]);
    }

    public function pendingUser(): ?User
    {
        $pending = $this->session->get('auth.pending');
        if (!is_array($pending) || !is_int($pending['user_id'] ?? null) || (int) ($pending['at'] ?? 0) < time() - self::PENDING_SECONDS) {
            return null;
        }
        $user = $this->users->find($pending['user_id']);

        return $user !== null && $user->isActive() ? $user : null;
    }

    /** Counts a wrong code; after five the password has to be entered again. */
    public function failSecondStep(): bool
    {
        $pending = $this->session->get('auth.pending');
        if (!is_array($pending)) {
            return false;
        }
        $pending['tries'] = (int) ($pending['tries'] ?? 0) + 1;
        if ($pending['tries'] >= 5) {
            $this->session->remove('auth.pending');

            return false;
        }
        $this->session->set('auth.pending', $pending);

        return true;
    }

    public function confirmedRecently(): bool
    {
        $at = $this->session->get('auth.confirmed_at');

        return is_int($at) && $at >= time() - self::CONFIRM_SECONDS;
    }

    public function markConfirmed(): void
    {
        $this->session->set('auth.confirmed_at', time());
    }

    /** @return list<array{id: string, ip: string, user_agent: string, method: string, created_at: string, last_seen_at: string, current: bool}> */
    public function sessions(User $user): array
    {
        $token = $this->session->get('auth.registry');
        $current = is_string($token) ? hash('sha256', $token) : '';

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'ip' => (string) $row['ip'],
            'user_agent' => (string) $row['user_agent'],
            'method' => (string) $row['method'],
            'created_at' => (string) $row['created_at'],
            'last_seen_at' => (string) $row['last_seen_at'],
            'current' => hash_equals((string) $row['id'], $current),
        ], $this->db->all(
            'SELECT * FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 50',
            [$user->id],
        ));
    }

    public function revokeSession(User $user, string $id): void
    {
        $this->db->run(
            'UPDATE user_sessions SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL',
            [Database::now(), $id, $user->id],
        );
    }

    /** Ends every session of a user, for example after their password or role changed. */
    public function revokeAll(int $userId, bool $exceptCurrent = false): void
    {
        $token = $this->session->get('auth.registry');
        $keep = $exceptCurrent && is_string($token) ? hash('sha256', $token) : '';
        $this->db->run(
            'UPDATE user_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL AND id <> ?',
            [Database::now(), $userId, $keep],
        );
    }

    private function forget(): void
    {
        $keys = [
            'auth.user_id', 'auth.registry', 'auth.confirmed_at', 'auth.pending', 'auth.intended', 'confirm.pending', 'confirm.return',
        ];
        foreach ($keys as $key) {
            $this->session->remove($key);
        }
        $this->user = null;
        if ($this->session->isStarted()) {
            $this->session->regenerate();
        }
    }
}
