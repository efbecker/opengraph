<?php
declare(strict_types=1);

namespace OpenGraph\Core;

/**
 * Reverse-proxy / CDN support (Cloudflare, Nginx, HAProxy…).
 *
 * When the TCP peer (REMOTE_ADDR) is in the trusted list, the original scheme and
 * client IP are taken from the forwarding headers and normalised into $_SERVER
 * (HTTPS, SERVER_PORT, REMOTE_ADDR), so the rest of the app needs no changes.
 * Headers from untrusted peers are ignored, so they cannot be spoofed.
 *
 * Trusted proxies come from the Apache vhost (SetEnv OG_TRUSTED_PROXIES, written
 * by install.sh --behind-proxy) or TRUSTED_PROXIES in config/.env.
 */
final class ProxyTrust
{
    public static function apply(): void
    {
        // Whether the TCP connection to this server itself is TLS (before any proxy header is
        // honoured). Used by the security panel to spot Cloudflare "Flexible" (CF -> origin in HTTP).
        $_SERVER['OG_ORIGIN_TLS'] = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '1' : '0';
        $list = (string) ($_SERVER['OG_TRUSTED_PROXIES'] ?? getenv('OG_TRUSTED_PROXIES') ?: Env::get('TRUSTED_PROXIES', ''));
        $cidrs = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $list) ?: [])));
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$cidrs || $peer === '' || !self::inList($peer, $cidrs)) {
            return;
        }
        $_SERVER['OG_PROXY_PEER'] = $peer;

        // Scheme: Cloudflare's CF-Visitor first, then the de-facto standard header.
        $proto = null;
        if (!empty($_SERVER['HTTP_CF_VISITOR'])) {
            $v = json_decode((string) $_SERVER['HTTP_CF_VISITOR'], true);
            $proto = is_array($v) ? ($v['scheme'] ?? null) : null;
        }
        $proto ??= isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            ? strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]))
            : null;
        if ($proto === 'https') {
            $_SERVER['HTTPS'] = 'on';
            $_SERVER['REQUEST_SCHEME'] = 'https';
            $_SERVER['SERVER_PORT'] = '443';
        } elseif ($proto === 'http') {
            unset($_SERVER['HTTPS']);
            $_SERVER['REQUEST_SCHEME'] = 'http';
        }

        // Client IP: CF-Connecting-IP, else the right-most untrusted X-Forwarded-For hop.
        $client = null;
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            $client = $cf;
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $hops = array_reverse(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($hops as $hop) {
                if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                    break;
                }
                $client = $hop;
                if (!self::inList($hop, $cidrs)) {
                    break;
                }
            }
        }
        if ($client !== null) {
            $_SERVER['REMOTE_ADDR'] = $client;
        }
    }

    /** @param list<string> $cidrs */
    public static function inList(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $c) {
            if (self::inCidr($ip, $c)) {
                return true;
            }
        }
        return false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        $bits = $bits === null ? $max : (int) $bits;
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
