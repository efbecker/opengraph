<?php
declare(strict_types=1);

namespace OpenGraph\Core;

final class Session
{
    public const NAME = 'og_session';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        // Before installation the wizard may be reached over plain HTTP (e.g. first boot).
        $secure = Env::isInstalled() ? Env::bool('SESSION_SECURE', true) : $https;
        $savePath = OG_ROOT . '/storage/sessions';
        if (is_dir($savePath) && is_writable($savePath)) {
            session_save_path($savePath);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // Debian disables PHP session GC (it relies on a cron for /var/lib/php/sessions);
        // our private save path needs PHP's own GC.
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.gc_maxlifetime', (string) (int) Env::get('SESSION_LIFETIME', '43200'));
        session_name(self::NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
            'httponly' => true, 'samesite' => 'Strict',
        ]);
        session_destroy();
    }

    /** Releases the session lock (required before long-running/streaming requests). */
    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function csrfToken(): string
    {
        return (string) ($_SESSION['_csrf'] ?? '');
    }

    public static function verifyCsrf(Request $req): void
    {
        $sent = $req->header('X-CSRF-Token') ?? (string) ($req->post['_csrf'] ?? '');
        $expected = self::csrfToken();
        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            throw new HttpException(419, 'Token CSRF inválido ou expirado. Recarregue a página.');
        }
        // Defence in depth: reject cross-origin browser requests.
        $origin = $req->header('Origin');
        if ($origin !== null && $origin !== 'null') {
            $host = parse_url($origin, PHP_URL_HOST);
            $reqHost = explode(':', (string) ($req->server['HTTP_HOST'] ?? ''))[0];
            if ($host !== null && $reqHost !== '' && strcasecmp($host, $reqHost) !== 0) {
                throw new HttpException(403, 'Origem da requisição não permitida.');
            }
        }
    }
}
