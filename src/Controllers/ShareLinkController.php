<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Share\ShareLinks;

/**
 * Admin → "Links públicos": create, edit, regenerate, revoke and delete links that
 * open dashboards of one client in TV mode without login.
 *
 * Super Admins manage the links of every client. A Client Admin manages the links
 * of their clients only when a Super Admin allowed it on that client
 * (tenants.allow_share_links, off by default).
 */
final class ShareLinkController extends Controller
{
    private const MAX_ITEMS = 100;

    /** @return list<int> */
    private function tenantsFor(array $u): array
    {
        return ShareLinks::manageableTenants($this->db(), $u);
    }

    private function requireManager(Request $req): array
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        if (!Auth::isSuper($u) && !$this->tenantsFor($u)) {
            throw new HttpException(403, 'Um Super Admin ainda não liberou os links públicos para os seus clientes.');
        }
        return $u;
    }

    /** Link the user may manage (404 otherwise). */
    private function find(array $u, int $id): array
    {
        $l = $this->db()->one('SELECT * FROM share_links WHERE id = :id', ['id' => $id]);
        if (!$l || !in_array((int) $l['tenant_id'], $this->tenantsFor($u), true)) {
            throw new HttpException(404, 'Link não encontrado.');
        }
        return $l;
    }

    private function row(array $l, array $names, array $tenantNames): array
    {
        $token = ShareLinks::decrypt($this->crypto(), $l['token_enc']);
        $screens = ShareLinks::screens($this->db(), $l);
        $items = self::jsonCol($l['items']) ?: [];
        $expired = $l['expires_at'] !== null && strtotime((string) $l['expires_at']) <= time();
        return [
            'id' => (int) $l['id'],
            'name' => $l['name'],
            'tenant_id' => (int) $l['tenant_id'],
            'tenant_name' => $tenantNames[(int) $l['tenant_id']] ?? null,
            'url' => $token !== null ? ShareLinks::url($token) : null,
            'kind' => $l['kind'],
            'items' => array_map(fn ($it) => ['dashboard_uid' => $it['dashboard_uid'], 'interval' => $it['interval'] ?? null], $items),
            'playlist_id' => $l['playlist_id'] === null ? null : (int) $l['playlist_id'],
            'default_interval' => (int) $l['default_interval'],
            'screens' => array_map(fn ($s) => ['title' => $s['title'], 'interval' => $s['interval']], $screens),
            'allowed_ips' => ShareLinks::ipList($l['allowed_ips']),
            'expires_at' => $l['expires_at'],
            'state' => $l['revoked_at'] !== null ? 'revoked' : ($expired ? 'expired' : 'active'),
            'revoked_at' => $l['revoked_at'],
            'last_access_at' => $l['last_access_at'],
            'last_access_ip' => $l['last_access_ip'],
            'access_count' => (int) $l['access_count'],
            'created_by' => $names[(int) $l['created_by']] ?? null,
            'created_at' => $l['created_at'],
        ];
    }

    /** GET /api/share-links: links, plus what the form can offer (clients, dashboards, playlists). */
    public function index(Request $req): void
    {
        $u = $this->requireManager($req);
        $tenants = $this->tenantsFor($u);
        $ids = '{' . implode(',', $tenants ?: [0]) . '}';
        $tenantRows = $this->db()->all('SELECT id, name, is_active FROM tenants WHERE id = ANY(CAST(:ids AS bigint[])) ORDER BY name', ['ids' => $ids]);
        $tenantNames = array_column($tenantRows, 'name', 'id');
        $names = array_column($this->db()->all('SELECT id, name FROM users'), 'name', 'id');
        $links = array_map(
            fn ($l) => $this->row($l, $names, $tenantNames),
            $this->db()->all('SELECT * FROM share_links WHERE tenant_id = ANY(CAST(:ids AS bigint[])) ORDER BY created_at DESC', ['ids' => $ids])
        );
        $dashboards = $this->db()->all(
            'SELECT uid, title, tenant_id FROM dashboards WHERE tenant_id = ANY(CAST(:ids AS bigint[])) ORDER BY title',
            ['ids' => $ids]
        );
        $playlists = [];
        foreach ($this->playlists($u, $tenants) as $p) {
            $playlists[] = ['id' => (int) $p['id'], 'name' => $p['name'], 'tenant_id' => (int) $p['tenant_id'], 'items' => count(self::jsonCol($p['items']) ?: [])];
        }
        Response::json([
            'links' => $links,
            'tenants' => array_map(fn ($t) => ['id' => (int) $t['id'], 'name' => $t['name'], 'is_active' => (bool) $t['is_active']], $tenantRows),
            'dashboards' => array_map(fn ($d) => ['uid' => $d['uid'], 'title' => $d['title'], 'tenant_id' => (int) $d['tenant_id']], $dashboards),
            'playlists' => $playlists,
        ]);
    }

    /**
     * Playlists the user can see (same rule as the TV Wall) that belong to one of the
     * clients: a Super Admin's own single-client playlists, a client's shared ones.
     * @return list<array<string,mixed>>
     */
    private function playlists(array $u, array $tenants): array
    {
        if (!$tenants) {
            return [];
        }
        $rows = $this->db()->all(
            'SELECT id, name, tenant_id, owner_user_id, items FROM playlists WHERE tenant_id = ANY(CAST(:ids AS bigint[])) ORDER BY name',
            ['ids' => '{' . implode(',', $tenants) . '}']
        );
        return array_values(array_filter($rows, fn ($p) => $p['owner_user_id'] !== null
            ? (int) $p['owner_user_id'] === (int) $u['id']
            : !Auth::isSuper($u) && in_array((int) $p['tenant_id'], $u['tenant_ids'], true)));
    }

    /** Validated fields of the form. @return array<string,mixed> */
    private function fields(Request $req, array $u): array
    {
        $tenantId = $this->int($req, 'tenant_id');
        if (!in_array($tenantId, $this->tenantsFor($u), true)) {
            throw new HttpException(403, 'Você não pode criar links para este cliente.');
        }
        $name = $this->str($req, 'name', 150, true, 'Nome');
        $kind = $req->input('kind') === 'playlist' ? 'playlist' : 'dashboards';
        $interval = $this->int($req, 'default_interval', 60, 10, 3600);
        $items = [];
        $playlistId = null;
        if ($kind === 'playlist') {
            $playlistId = $this->int($req, 'playlist_id');
            $ok = array_filter($this->playlists($u, [$tenantId]), fn ($p) => (int) $p['id'] === $playlistId);
            if (!$ok) {
                throw new HttpException(422, 'Escolha uma playlist deste cliente.', ['field' => 'playlist_id']);
            }
        } else {
            $uids = array_column($this->db()->all('SELECT uid FROM dashboards WHERE tenant_id = :t', ['t' => $tenantId]), 'uid');
            foreach (array_slice((array) $req->input('items', []), 0, self::MAX_ITEMS) as $it) {
                $uid = is_array($it) ? (string) ($it['dashboard_uid'] ?? '') : '';
                if (!in_array($uid, $uids, true)) {
                    throw new HttpException(422, 'O link contém um dashboard inexistente ou de outro cliente.');
                }
                $iv = isset($it['interval']) && $it['interval'] !== '' && $it['interval'] !== null ? max(10, min(3600, (int) $it['interval'])) : null;
                $items[] = ['dashboard_uid' => $uid, 'interval' => $iv];
            }
            if (!$items) {
                throw new HttpException(422, 'Escolha ao menos um dashboard.', ['field' => 'items']);
            }
        }
        $ips = ShareLinks::parseIps($req->input('allowed_ips', ''));
        if (is_string($ips)) {
            throw new HttpException(422, "IP ou rede inválido: $ips (use 10.20.0.27 ou 10.20.0.0/24).", ['field' => 'allowed_ips']);
        }
        $expires = $req->input('expires_at');
        $expiresAt = null;
        if (is_string($expires) && trim($expires) !== '') {
            try {
                $dt = new \DateTimeImmutable($expires);
            } catch (\Exception) {
                throw new HttpException(422, 'Data de validade inválida.', ['field' => 'expires_at']);
            }
            if ($dt->getTimestamp() <= time()) {
                throw new HttpException(422, 'A validade precisa ser uma data futura.', ['field' => 'expires_at']);
            }
            $expiresAt = $dt->format(DATE_ATOM);
        }
        return [
            't' => $tenantId, 'n' => $name, 'k' => $kind, 'it' => json_encode($items), 'p' => $playlistId,
            'i' => $interval, 'ip' => json_encode($ips), 'e' => $expiresAt,
        ];
    }

    /** POST /api/share-links */
    public function create(Request $req): void
    {
        $u = $this->requireManager($req);
        Session::verifyCsrf($req);
        $f = $this->fields($req, $u);
        $token = ShareLinks::generateToken();
        $id = (int) $this->db()->scalar(
            'INSERT INTO share_links (tenant_id, name, token_hash, token_enc, kind, items, playlist_id, default_interval, allowed_ips, expires_at, created_by, updated_by)
             VALUES (:t, :n, :h, :enc, :k, CAST(:it AS jsonb), :p, :i, CAST(:ip AS jsonb), CAST(:e AS timestamptz), :u, :u) RETURNING id',
            $f + ['h' => ShareLinks::hash($token), 'enc' => ShareLinks::encrypt($this->crypto(), $token), 'u' => (int) $u['id']]
        );
        Audit::log($req, (int) $u['id'], 'share_link.create', 'share_link', $id, ['name' => $f['n'], 'kind' => $f['k'], 'ips' => json_decode($f['ip']), 'expires_at' => $f['e']], $f['t']);
        Response::json(['ok' => true, 'id' => $id, 'url' => ShareLinks::url($token)]);
    }

    /** PUT /api/share-links/{id}: same token, new content/restrictions. */
    public function update(Request $req): void
    {
        $u = $this->requireManager($req);
        Session::verifyCsrf($req);
        $l = $this->find($u, $req->intParam('id'));
        $f = $this->fields($req, $u);
        $this->db()->run(
            'UPDATE share_links SET tenant_id = :t, name = :n, kind = :k, items = CAST(:it AS jsonb), playlist_id = :p, default_interval = :i,
                    allowed_ips = CAST(:ip AS jsonb), expires_at = CAST(:e AS timestamptz), updated_by = :u WHERE id = :id',
            $f + ['u' => (int) $u['id'], 'id' => $l['id']]
        );
        Audit::log($req, (int) $u['id'], 'share_link.update', 'share_link', $l['id'], ['name' => $f['n'], 'kind' => $f['k'], 'ips' => json_decode($f['ip']), 'expires_at' => $f['e']], $f['t']);
        Response::json(['ok' => true]);
    }

    /** POST /api/share-links/{id}/regenerate: new token; the old URL stops working at once. */
    public function regenerate(Request $req): void
    {
        $u = $this->requireManager($req);
        Session::verifyCsrf($req);
        $l = $this->find($u, $req->intParam('id'));
        $token = ShareLinks::generateToken();
        $this->db()->run(
            'UPDATE share_links SET token_hash = :h, token_enc = :enc, updated_by = :u, last_access_at = NULL, last_access_ip = NULL, access_count = 0 WHERE id = :id',
            ['h' => ShareLinks::hash($token), 'enc' => ShareLinks::encrypt($this->crypto(), $token), 'u' => (int) $u['id'], 'id' => $l['id']]
        );
        Audit::log($req, (int) $u['id'], 'share_link.regenerate', 'share_link', $l['id'], ['name' => $l['name']], (int) $l['tenant_id']);
        Response::json(['ok' => true, 'url' => ShareLinks::url($token)]);
    }

    /** POST /api/share-links/{id}/revoke {revoked: bool}: revoke, or reactivate a revoked link. */
    public function revoke(Request $req): void
    {
        $u = $this->requireManager($req);
        Session::verifyCsrf($req);
        $l = $this->find($u, $req->intParam('id'));
        $revoke = $this->bool($req, 'revoked', true);
        $this->db()->run(
            'UPDATE share_links SET revoked_at = ' . ($revoke ? 'now()' : 'NULL') . ', updated_by = :u WHERE id = :id',
            ['u' => (int) $u['id'], 'id' => $l['id']]
        );
        Audit::log($req, (int) $u['id'], $revoke ? 'share_link.revoke' : 'share_link.reactivate', 'share_link', $l['id'], ['name' => $l['name']], (int) $l['tenant_id']);
        Response::json(['ok' => true]);
    }

    /** DELETE /api/share-links/{id} */
    public function delete(Request $req): void
    {
        $u = $this->requireManager($req);
        Session::verifyCsrf($req);
        $l = $this->find($u, $req->intParam('id'));
        $this->db()->run('DELETE FROM share_links WHERE id = :id', ['id' => $l['id']]);
        Audit::log($req, (int) $u['id'], 'share_link.delete', 'share_link', $l['id'], ['name' => $l['name']], (int) $l['tenant_id']);
        Response::json(['ok' => true]);
    }
}
