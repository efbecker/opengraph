<?php
declare(strict_types=1);

namespace OpenGraph\Share;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Database;
use OpenGraph\Core\ProxyTrust;
use OpenGraph\Security\Crypto;

/**
 * Public links ("Links públicos"): read-only TV-mode access to dashboards of one
 * client, without login.
 *
 * The token (32 url-safe characters, 192 random bits) is the only credential. The
 * database keeps its SHA-256 for lookup and a copy encrypted with APP_KEY so that
 * admins can copy the URL again from the list.
 */
final class ShareLinks
{
    public const TOKEN_RE = '/^[A-Za-z0-9_-]{32}$/';
    private const PURPOSE = 'share-link';

    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function encrypt(Crypto $c, string $token): string
    {
        return $c->encrypt($token, self::PURPOSE);
    }

    public static function decrypt(Crypto $c, string $enc): ?string
    {
        try {
            return $c->decrypt($enc, self::PURPOSE);
        } catch (\Throwable) {
            return null; // APP_KEY changed: the admin can regenerate the link
        }
    }

    public static function url(string $token): string
    {
        return '/share/' . $token;
    }

    /** Link row for a token, whatever its state (null = unknown token). */
    public static function findByToken(Database $db, string $token): ?array
    {
        if (!preg_match(self::TOKEN_RE, $token)) {
            return null;
        }
        return $db->one(
            'SELECT l.*, t.name AS tenant_name, t.is_active AS tenant_active
               FROM share_links l JOIN tenants t ON t.id = l.tenant_id WHERE l.token_hash = :h',
            ['h' => self::hash($token)]
        );
    }

    /**
     * Why a link cannot be used from $ip right now (null = it can).
     * @return array{0:int,1:string,2:string}|null [HTTP status, code, message]
     */
    public static function denial(array $link, string $ip): ?array
    {
        if ($link['revoked_at'] !== null) {
            return [410, 'revoked', 'Este link foi revogado por um administrador.'];
        }
        if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
            return [410, 'expired', 'A validade deste link terminou.'];
        }
        if (!$link['tenant_active']) {
            return [403, 'tenant_inactive', 'O cliente deste link está inativo.'];
        }
        $ips = self::ipList($link['allowed_ips']);
        if ($ips && !ProxyTrust::inList($ip, $ips)) {
            return [403, 'ip', 'Este link não pode ser aberto deste endereço IP (' . $ip . ').'];
        }
        return null;
    }

    /** @return list<string> */
    public static function ipList(mixed $v): array
    {
        $v = is_string($v) ? json_decode($v, true) : $v;
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    /**
     * Normalises "10.20.0.0/24, 10.20.0.27\n2001:db8::/32" into a list of IPs/CIDRs.
     * @return list<string>|string list, or the first invalid entry
     */
    public static function parseIps(mixed $raw): array|string
    {
        $parts = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach (array_slice($parts ?: [], 0, 100) as $p) {
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            [$ip, $bits] = str_contains($p, '/') ? explode('/', $p, 2) : [$p, null];
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return $p;
            }
            $max = strlen($bin) * 8;
            if ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max)) {
                return $p;
            }
            $norm = inet_ntop($bin) . ($bits !== null && (int) $bits !== $max ? '/' . (int) $bits : '');
            $out[$norm] = true;
        }
        return array_keys($out);
    }

    /**
     * Screens of a link, in order: dashboards of the link's client only.
     * @return list<array{index:int,dashboard_id:int,uid:string,title:string,interval:int}>
     */
    public static function screens(Database $db, array $link): array
    {
        $interval = (int) $link['default_interval'];
        if ($link['kind'] === 'playlist') {
            if ($link['playlist_id'] === null) {
                return [];
            }
            $p = $db->one('SELECT default_interval, items FROM playlists WHERE id = :id', ['id' => $link['playlist_id']]);
            if (!$p) {
                return [];
            }
            $interval = (int) $p['default_interval'];
            $items = $p['items'];
        } else {
            $items = $link['items'];
        }
        $items = is_string($items) ? json_decode($items, true) : $items;
        $items = is_array($items) ? $items : [];
        $uids = array_values(array_filter(array_map(fn ($it) => is_array($it) ? (string) ($it['dashboard_uid'] ?? '') : '', $items)));
        if (!$uids) {
            return [];
        }
        $byUid = [];
        foreach ($db->all(
            'SELECT id, uid, title FROM dashboards WHERE tenant_id = :t AND uid::text = ANY(CAST(:u AS text[]))',
            ['t' => $link['tenant_id'], 'u' => '{' . implode(',', array_map(fn ($u) => preg_replace('/[^0-9a-f-]/', '', $u), $uids)) . '}']
        ) as $d) {
            $byUid[$d['uid']] = $d;
        }
        $out = [];
        foreach ($items as $it) {
            $d = $byUid[is_array($it) ? (string) ($it['dashboard_uid'] ?? '') : ''] ?? null;
            if (!$d) {
                continue; // deleted, or (playlist) of another client
            }
            $iv = isset($it['interval']) && $it['interval'] !== null ? (int) $it['interval'] : $interval;
            $out[] = ['index' => count($out), 'dashboard_id' => (int) $d['id'], 'uid' => $d['uid'], 'title' => $d['title'], 'interval' => max(10, min(3600, $iv))];
        }
        return $out;
    }

    /** Clients whose links the user manages. @return list<int> */
    public static function manageableTenants(Database $db, array $u): array
    {
        if (Auth::isSuper($u)) {
            return $u['tenant_ids'];
        }
        if ($u['role'] !== 'client_admin' || !$u['tenant_ids']) {
            return [];
        }
        try {
            return array_map('intval', array_column($db->all(
                'SELECT id FROM tenants WHERE id = ANY(CAST(:ids AS bigint[])) AND allow_share_links',
                ['ids' => '{' . implode(',', $u['tenant_ids']) . '}']
            ), 'id'));
        } catch (\PDOException) {
            return []; // migration 0012 pending
        }
    }

    /** Records an access (throttled; $count = a new page open). */
    public static function touch(Database $db, array $link, string $ip, bool $count): void
    {
        try {
            $db->run(
                "UPDATE share_links SET last_access_at = now(), last_access_ip = CAST(:ip AS inet), access_count = access_count + :n
                  WHERE id = :id AND (:n = 1 OR last_access_at IS NULL OR last_access_at < now() - interval '30 seconds'
                                      OR last_access_ip IS DISTINCT FROM CAST(:ip AS inet))",
                ['ip' => $ip, 'n' => $count ? 1 : 0, 'id' => $link['id']]
            );
        } catch (\Throwable $e) {
            error_log('[opengraph] share link touch: ' . $e->getMessage());
        }
    }
}
