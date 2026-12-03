<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;

/**
 * TV Wall playlists (saved rotations of dashboards) and the /tv player page.
 *
 * Playlists belong to clients: each client's users (NOC Viewers included) create
 * and manage their own, built only from that client's dashboards, and only that
 * client's users see them, never Super Admins or other clients. A playlist a
 * Super Admin creates is personal (owner_user_id): only that user sees it, and
 * only Super Admins may mix dashboards of several clients.
 */
final class PlaylistController extends Controller
{
    private const MAX_ITEMS = 100;

    /** GET /tv?playlist={uid} | /tv?d=uid1,uid2&interval=60 */
    public function page(Request $req): void
    {
        $u = Auth::user() ?? Response::redirect('/login?next=' . rawurlencode('/tv?' . http_build_query($req->query)));
        Response::view('tv', ['user' => $u]);
    }

    private function canSee(array $u, array $p): bool
    {
        if ($p['owner_user_id'] !== null) {
            return (int) $p['owner_user_id'] === (int) $u['id'];
        }
        return !Auth::isSuper($u) && $p['tenant_id'] !== null && in_array((int) $p['tenant_id'], $u['tenant_ids'], true);
    }

    /** @return array<string,mixed> */
    private function row(array $p, array $dashByUid): array
    {
        $items = [];
        foreach (self::jsonCol($p['items']) ?: [] as $it) {
            $d = $dashByUid[$it['dashboard_uid'] ?? ''] ?? null;
            if ($d) {
                $items[] = ['dashboard_uid' => $d['uid'], 'interval' => $it['interval'] ?? null, 'title' => $d['title'], 'tenant_name' => $d['tenant_name']];
            }
        }
        return [
            'id' => (int) $p['id'], 'uid' => $p['uid'], 'name' => $p['name'], 'tenant_id' => $p['tenant_id'] === null ? null : (int) $p['tenant_id'],
            'tenant_name' => $p['tenant_name'] ?? null, 'personal' => $p['owner_user_id'] !== null, 'default_interval' => (int) $p['default_interval'], 'items' => $items, 'updated_at' => $p['updated_at'],
        ];
    }

    /** Dashboards the user can open, by uid. @return array<string,array<string,mixed>> */
    private function visibleDashboards(array $u): array
    {
        $ids = $u['tenant_ids'] ?: [0];
        $out = [];
        foreach ($this->db()->all(
            "SELECT d.id, d.uid, d.title, d.tenant_id, t.name AS tenant_name FROM dashboards d JOIN tenants t ON t.id = d.tenant_id
              WHERE d.tenant_id = ANY(CAST(:ids AS bigint[])) AND t.is_active",
            ['ids' => '{' . implode(',', $ids) . '}']
        ) as $d) {
            $out[$d['uid']] = $d;
        }
        return $out;
    }

    public function index(Request $req): void
    {
        $u = Auth::require($req);
        $dash = $this->visibleDashboards($u);
        $out = [];
        foreach ($this->db()->all(
            'SELECT p.*, t.name AS tenant_name FROM playlists p LEFT JOIN tenants t ON t.id = p.tenant_id ORDER BY p.name'
        ) as $p) {
            if ($this->canSee($u, $p)) {
                $out[] = $this->row($p, $dash);
            }
        }
        Response::json(['playlists' => $out, 'can_save' => true, 'can_mix' => Auth::isSuper($u)]);
    }

    public function save(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $id = isset($req->params['id']) ? $req->intParam('id') : null;
        $existing = null;
        if ($id !== null) {
            $existing = $this->db()->one('SELECT * FROM playlists WHERE id = :id', ['id' => $id]);
            if (!$existing || !$this->canSee($u, $existing)) {
                throw new HttpException(404, 'Playlist não encontrada.');
            }
        }
        $name = $this->str($req, 'name', 150, true, 'Nome');
        $interval = $this->int($req, 'default_interval', 60, 10, 3600);
        $dash = $this->visibleDashboards($u);
        $items = [];
        $tenants = [];
        foreach (array_slice((array) $req->input('items', []), 0, self::MAX_ITEMS) as $it) {
            $uid = is_array($it) ? (string) ($it['dashboard_uid'] ?? '') : '';
            if (!isset($dash[$uid])) {
                throw new HttpException(422, 'A playlist contém um dashboard inexistente ou de outro cliente.');
            }
            $iv = is_array($it) && isset($it['interval']) && $it['interval'] !== '' && $it['interval'] !== null
                ? max(10, min(3600, (int) $it['interval'])) : null;
            $items[] = ['dashboard_uid' => $uid, 'interval' => $iv];
            $tenants[(int) $dash[$uid]['tenant_id']] = true;
        }
        if (count($items) < 1) {
            throw new HttpException(422, 'Adicione ao menos um dashboard à playlist.');
        }
        $tenantId = count($tenants) === 1 ? (int) array_key_first($tenants) : null;
        if ($tenantId === null && !Auth::isSuper($u)) {
            throw new HttpException(422, 'Uma playlist só pode misturar clientes quando criada por um Super Admin.');
        }
        if ($existing && $existing['tenant_id'] === null && !Auth::isSuper($u)) {
            throw new HttpException(403, 'Somente um Super Admin altera playlists com vários clientes.');
        }
        $params = ['t' => $tenantId, 'n' => $name, 'i' => $interval, 'it' => json_encode($items), 'u' => (int) $u['id']];
        $owner = Auth::isSuper($u) ? (int) $u['id'] : null;
        if ($existing) {
            $this->db()->run(
                'UPDATE playlists SET tenant_id = :t, name = :n, default_interval = :i, items = CAST(:it AS jsonb), updated_by = :u WHERE id = :id',
                $params + ['id' => $existing['id']]
            );
            $row = ['id' => (int) $existing['id'], 'uid' => $existing['uid']];
        } else {
            $row = $this->db()->one(
                'INSERT INTO playlists (tenant_id, name, default_interval, items, created_by, updated_by, owner_user_id)
                 VALUES (:t, :n, :i, CAST(:it AS jsonb), :u, :u, :o) RETURNING id, uid',
                $params + ['o' => $owner]
            );
        }
        Audit::log($req, (int) $u['id'], $existing ? 'playlist.update' : 'playlist.create', 'playlist', $row['id'], ['name' => $name, 'items' => count($items)], $tenantId);
        Response::json(['ok' => true, 'id' => (int) $row['id'], 'uid' => $row['uid']]);
    }

    public function delete(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $p = $this->db()->one('SELECT * FROM playlists WHERE id = :id', ['id' => $req->intParam('id')]);
        if (!$p || !$this->canSee($u, $p)) {
            throw new HttpException(404, 'Playlist não encontrada.');
        }
        $this->db()->run('DELETE FROM playlists WHERE id = :id', ['id' => $p['id']]);
        Audit::log($req, (int) $u['id'], 'playlist.delete', 'playlist', $p['id'], ['name' => $p['name']], $p['tenant_id'] === null ? null : (int) $p['tenant_id']);
        Response::json(['ok' => true]);
    }
}
