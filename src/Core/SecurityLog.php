<?php
declare(strict_types=1);

namespace OpenGraph\Core;

/**
 * Security events to syslog/journald (identifier "opengraph", facility authpriv),
 * in a stable one-line format that fail2ban can parse:
 *
 *   OpenGraph login failure ip=203.0.113.7 user=foo@bar.com reason=bad_password
 *
 * See deploy/fail2ban/ for the filter and jail installed by install.sh --fail2ban.
 */
final class SecurityLog
{
    private static bool $open = false;

    public static function authFailure(string $ip, string $user, string $reason): void
    {
        self::write(LOG_WARNING, sprintf('OpenGraph login failure ip=%s user=%s reason=%s', self::clean($ip), self::clean($user), self::clean($reason)));
    }

    public static function event(string $event, string $ip, string $user = '-'): void
    {
        self::write(LOG_NOTICE, sprintf('OpenGraph %s ip=%s user=%s', self::clean($event), self::clean($ip), self::clean($user)));
    }

    private static function write(int $prio, string $msg): void
    {
        try {
            if (!self::$open) {
                openlog('opengraph', LOG_PID | LOG_ODELAY, LOG_AUTHPRIV);
                self::$open = true;
            }
            syslog($prio, $msg);
        } catch (\Throwable) {
            // logging must never break authentication
        }
    }

    /** Strips anything that could forge a second log line or a fake "ip=" field. */
    private static function clean(string $v): string
    {
        $v = preg_replace('/[^A-Za-z0-9@._:+\-]/', '_', $v) ?? '';
        return $v === '' ? '-' : substr($v, 0, 120);
    }
}
