<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\RecoveryCodes;
use Dotify\Lumos\Security\Totp;

/**
 * The second step of signing in: an authenticator app code (TOTP), a passkey,
 * or a one-time recovery code. Codes are checked with atomic updates, so the
 * same code cannot be used twice, not even by two requests at once.
 */
final class TwoFactor
{
    public function __construct(
        private readonly Database $db,
        private readonly Users $users,
        private readonly Crypto $crypto,
    ) {
    }

    /** True when the user has an authenticator app or at least one passkey. */
    public function isEnabled(User $user): bool
    {
        return $user->hasTotp || (int) $this->db->value('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$user->id]) > 0;
    }

    public function verifyTotp(User $user, string $code, ?int $now = null): bool
    {
        $secret = $this->users->totpSecret($user);
        if ($secret === null) {
            return false;
        }
        $step = Totp::verify($secret, $code, $now ?? time(), $this->users->totpLastStep($user));
        if ($step === null) {
            return false;
        }

        // Claim the step; a second request with the same code loses this race.
        return $this->db->run(
            'UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
            [$step, $user->id, $step],
        )->rowCount() === 1;
    }

    /** Turns TOTP on once the user proves their app shows the right code for the new secret. */
    public function enableTotp(User $user, string $secret, string $code, ?int $now = null): bool
    {
        $step = Totp::verify($secret, $code, $now ?? time());
        if ($step === null) {
            return false;
        }
        $this->users->setTotp($user->id, $secret, $step);

        return true;
    }

    public function disableTotp(User $user): void
    {
        $this->users->setTotp($user->id, null);
    }

    /**
     * Replaces the user's recovery codes. The codes are returned once, to show;
     * only their HMAC is stored.
     *
     * @return list<string>
     */
    public function newRecoveryCodes(User $user): array
    {
        $codes = RecoveryCodes::generate();
        $this->db->transaction(function () use ($user, $codes): void {
            $this->db->delete('recovery_codes', ['user_id' => $user->id]);
            foreach ($codes as $code) {
                $this->db->insert('recovery_codes', [
                    'user_id' => $user->id,
                    'code_hash' => $this->hash($code),
                    'created_at' => Database::now(),
                ]);
            }
        });

        return $codes;
    }

    public function useRecoveryCode(User $user, string $code): bool
    {
        $normalised = RecoveryCodes::normalise($code);
        if ($normalised === '') {
            return false;
        }

        return $this->db->run(
            'UPDATE recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [Database::now(), $user->id, $this->hash($normalised)],
        )->rowCount() === 1;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL', [$user->id]);
    }

    /** Removes every second factor, for an administrator helping a locked-out user. */
    public function reset(User $user): void
    {
        $this->db->transaction(function () use ($user): void {
            $this->users->setTotp($user->id, null);
            $this->db->delete('recovery_codes', ['user_id' => $user->id]);
            $this->db->delete('passkeys', ['user_id' => $user->id]);
        });
    }

    private function hash(string $code): string
    {
        return bin2hex($this->crypto->hmac('recovery-code', RecoveryCodes::normalise($code)));
    }
}
