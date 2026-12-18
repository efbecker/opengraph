<?php
declare(strict_types=1);

namespace OpenGraph\Auth;

use OpenGraph\Branding\Branding;
use OpenGraph\Core\Database;
use OpenGraph\Security\Crypto;
use OpenGraph\Security\Totp;

/**
 * Two-factor authentication (TOTP + one-time recovery codes) and the 2FA policy.
 *
 * - The TOTP secret is encrypted with AES-256-GCM (key derived from APP_KEY, purpose
 *   "totp", AAD bound to the user id) — a DB dump alone does not reveal it.
 * - Each 30 s step is accepted once (users.totp_last_step), so a code cannot be replayed.
 * - Recovery codes are stored as SHA-256 hashes and are single use.
 */
final class TwoFactor
{
    public const PURPOSE = 'totp';
    public const RECOVERY_CODES = 10;
    private const ENROLL_TTL = 900;

    /** @var array{require_2fa_admins:bool,require_2fa_viewers:bool}|null */
    private static ?array $settings = null;

    public function __construct(private Database $db, private Crypto $crypto)
    {
    }

    public static function make(): self
    {
        return new self(Database::get(), Crypto::fromEnv());
    }

    /** @return array{require_2fa_admins:bool,require_2fa_viewers:bool,available:bool} */
    public static function settings(): array
    {
        if (self::$settings === null) {
            try {
                $r = Database::get()->one('SELECT require_2fa_admins, require_2fa_viewers FROM security_settings WHERE id = 1');
                self::$settings = [
                    'require_2fa_admins' => (bool) ($r['require_2fa_admins'] ?? false),
                    'require_2fa_viewers' => (bool) ($r['require_2fa_viewers'] ?? false),
                    'available' => $r !== null,
                ];
            } catch (\PDOException) {
                // Migration 0004 not applied yet: never lock anybody out.
                self::$settings = ['require_2fa_admins' => false, 'require_2fa_viewers' => false, 'available' => false];
            }
        }
        return self::$settings;
    }

    public static function resetCache(): void
    {
        self::$settings = null;
    }

    public static function requiredFor(string $role): bool
    {
        $s = self::settings();
        return $role === 'noc_viewer' ? $s['require_2fa_viewers'] : $s['require_2fa_admins'];
    }

    /**
     * 2FA required for this user: set on the user by an administrator
     * (Administração → Usuários → "Exigir 2FA") or by the role policy.
     */
    public static function requiredForUser(array $user): bool
    {
        return self::flag($user['require_2fa'] ?? null) || self::requiredFor((string) ($user['role'] ?? ''));
    }

    /** Boolean column read either as a PHP bool or as to_jsonb() text ('true'/'false'). */
    public static function flag(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
    }

    /** True when the signed-in user must enrol before using the application. */
    public static function mustEnroll(array $user): bool
    {
        return empty($user['totp_enabled_at']) && self::requiredForUser($user);
    }

    // ------------------------------------------------------------------ enrolment

    /** @return array{secret:string,uri:string} */
    public function beginEnrollment(array $user): array
    {
        $secret = Totp::generateSecret();
        $_SESSION['totp_enroll'] = ['uid' => (int) $user['id'], 'secret' => $secret, 'at' => time()];
        $issuer = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', Branding::name()) ?: 'OpenGraph';
        return ['secret' => $secret, 'uri' => Totp::uri($secret, (string) $user['email'], $issuer)];
    }

    /**
     * Confirms the pending enrolment with a code from the app.
     *
     * @return list<string>|null recovery codes (shown once), or null when the code is wrong
     */
    public function confirmEnrollment(array $user, string $code): ?array
    {
        $p = $_SESSION['totp_enroll'] ?? null;
        if (!is_array($p) || (int) $p['uid'] !== (int) $user['id'] || time() - (int) $p['at'] > self::ENROLL_TTL) {
            throw new \DomainException('A configuração expirou. Gere um novo QR code.');
        }
        $step = Totp::verify((string) $p['secret'], $code);
        if ($step === null) {
            return null;
        }
        $enc = $this->crypto->encrypt((string) $p['secret'], self::PURPOSE, 'user:' . (int) $user['id']);
        $codes = $this->db->transaction(function (Database $db) use ($user, $enc, $step) {
            $db->run(
                'UPDATE users SET totp_secret_enc = :s, totp_enabled_at = now(), totp_last_step = :st WHERE id = :id',
                ['s' => $enc, 'st' => $step, 'id' => $user['id']]
            );
            return $this->storeRecoveryCodes($db, (int) $user['id']);
        });
        unset($_SESSION['totp_enroll']);
        return $codes;
    }

    // ------------------------------------------------------------------ verification

    /**
     * Verifies a TOTP code or a recovery code for the user.
     *
     * @return 'totp'|'recovery'|null
     */
    public function verify(int $userId, string $code): ?string
    {
        $code = trim($code);
        $row = $this->db->one('SELECT totp_secret_enc, totp_last_step FROM users WHERE id = :id AND totp_enabled_at IS NOT NULL', ['id' => $userId]);
        if (!$row || !$row['totp_secret_enc']) {
            return null;
        }
        if (preg_match('/^\d[\d\s]{4,8}\d$/', $code)) {
            $secret = $this->crypto->decrypt((string) $row['totp_secret_enc'], self::PURPOSE, 'user:' . $userId);
            $last = $row['totp_last_step'] === null ? null : (int) $row['totp_last_step'];
            $step = Totp::verify($secret, $code, $last);
            if ($step === null) {
                return null;
            }
            // Atomic "use once": a concurrent request with the same code loses the race.
            $ok = $this->db->run(
                'UPDATE users SET totp_last_step = :s WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :s)',
                ['s' => $step, 'id' => $userId]
            )->rowCount() === 1;
            return $ok ? 'totp' : null;
        }
        $norm = self::normaliseRecovery($code);
        if ($norm === null) {
            return null;
        }
        $used = $this->db->scalar(
            'UPDATE user_recovery_codes SET used_at = now()
              WHERE user_id = :u AND code_hash = :h AND used_at IS NULL RETURNING id',
            ['u' => $userId, 'h' => hash('sha256', $norm)]
        );
        return $used !== null ? 'recovery' : null;
    }

    // ------------------------------------------------------------------ management

    /** @return list<string> */
    public function regenerateRecoveryCodes(int $userId): array
    {
        return $this->db->transaction(fn (Database $db) => $this->storeRecoveryCodes($db, $userId));
    }

    public function remainingRecoveryCodes(int $userId): int
    {
        return (int) $this->db->scalar('SELECT count(*) FROM user_recovery_codes WHERE user_id = :u AND used_at IS NULL', ['u' => $userId]);
    }

    /** Removes 2FA from the account (self-service disable or admin reset). */
    public function disable(int $userId, bool $bumpSessions): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $bumpSessions) {
            $db->run(
                'UPDATE users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL'
                . ($bumpSessions ? ', session_version = session_version + 1' : '') . ' WHERE id = :id',
                ['id' => $userId]
            );
            $db->run('DELETE FROM user_recovery_codes WHERE user_id = :u', ['u' => $userId]);
        });
    }

    /** @return list<string> */
    private function storeRecoveryCodes(Database $db, int $userId): array
    {
        $db->run('DELETE FROM user_recovery_codes WHERE user_id = :u', ['u' => $userId]);
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            // 10 chars of base32 (50 bits), shown as xxxxx-xxxxx.
            $raw = strtolower(substr(Totp::base32Encode(random_bytes(8)), 0, 10));
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            $db->run('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (:u, :h)', ['u' => $userId, 'h' => hash('sha256', $raw)]);
        }
        return $codes;
    }

    private static function normaliseRecovery(string $code): ?string
    {
        $c = strtolower(preg_replace('/[\s-]+/', '', $code) ?? '');
        return preg_match('/^[a-z2-7]{10}$/', $c) ? $c : null;
    }
}
