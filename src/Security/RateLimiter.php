<?php
declare(strict_types=1);

namespace OpenGraph\Security;

use OpenGraph\Core\Database;

/**
 * Brute-force protection backed by the login_attempts table.
 *  - per e-mail: MAX_PER_ACCOUNT failures in WINDOW => account locked LOCK_MINUTES
 *  - per IP    : MAX_PER_IP failures in WINDOW      => IP blocked until window clears
 */
final class RateLimiter
{
    public const WINDOW_MINUTES = 15;
    public const MAX_PER_ACCOUNT = 5;
    public const MAX_PER_IP = 20;
    public const LOCK_MINUTES = 15;

    public function __construct(private Database $db)
    {
    }

    /** Returns seconds remaining until the IP may try again (0 = allowed). */
    public function ipBlockedFor(string $ip): int
    {
        $row = $this->db->one(
            "SELECT count(*) AS n, min(created_at) AS first
               FROM login_attempts
              WHERE ip = :ip AND NOT success AND created_at > now() - make_interval(mins => :w)",
            ['ip' => $ip, 'w' => self::WINDOW_MINUTES]
        );
        if ((int) $row['n'] < self::MAX_PER_IP) {
            return 0;
        }
        $first = strtotime((string) $row['first']);
        return max(1, $first + self::WINDOW_MINUTES * 60 - time());
    }

    public function record(string $ip, ?string $email, bool $success): void
    {
        $this->db->run(
            'INSERT INTO login_attempts (ip, email, success) VALUES (:ip, :e, :s)',
            ['ip' => $ip, 'e' => $email, 's' => $success]
        );
        if (random_int(1, 50) === 1) {
            $this->db->run("DELETE FROM login_attempts WHERE created_at < now() - interval '7 days'");
        }
    }

    /** Registers an account failure and locks the account when the threshold is reached. */
    public function accountFailure(int $userId): void
    {
        $this->db->run(
            "UPDATE users
                SET failed_logins = failed_logins + 1,
                    locked_until = CASE WHEN failed_logins + 1 >= :max
                                        THEN now() + make_interval(mins => :lock) ELSE locked_until END
              WHERE id = :id",
            ['max' => self::MAX_PER_ACCOUNT, 'lock' => self::LOCK_MINUTES, 'id' => $userId]
        );
    }

    public function accountSuccess(int $userId, string $ip): void
    {
        $this->db->run(
            'UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = now(), last_login_ip = :ip WHERE id = :id',
            ['ip' => $ip, 'id' => $userId]
        );
    }

    /** Generic limiter for other sensitive endpoints (e.g. forgot-password). */
    public function tooMany(string $ip, string $email, int $max, int $minutes): bool
    {
        $n = (int) $this->db->scalar(
            "SELECT count(*) FROM password_resets pr JOIN users u ON u.id = pr.user_id
              WHERE (pr.request_ip = :ip OR u.email = :e) AND pr.created_at > now() - make_interval(mins => :m)",
            ['ip' => $ip, 'e' => $email, 'm' => $minutes]
        );
        return $n >= $max;
    }
}
