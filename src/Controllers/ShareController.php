<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Share\ShareLinks;
use OpenGraph\Zabbix\ZabbixService;

/**
 * Public side of "Links públicos": /share/{token} (TV player), /share/{token}/d/{n}
 * (one dashboard, embedded by the player) and their read-only JSON API.
 *
 * No session or login is used: the token is checked on every request (revoked,
 * expired, client inactive, IP not allowed), so revoking takes effect on the next
 * refresh of the TV. Zabbix is still queried by the server only; tokens and
 * Zabbix credentials never reach the browser.
 */
final class ShareController extends Controller
{
    private const RANGES = ['15m', '1h', '6h', '24h', '7d', '30d'];

    private static function headers(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
    }

    /** Link for a token, or 404 when the token is unknown. */
    private function link(Request $req): array
    {
        try {
            $link = ShareLinks::findByToken($this->db(), $req->param('token'));
        } catch (\PDOException $e) {
            $link = null; // migration 0012 pending
        }
        if (!$link) {
            throw new HttpException(404, 'Link inválido ou excluído. Peça um link novo ao administrador.');
        }
        return $link;
    }

    /** Usable link (state and IP checked) for the API. */
    private function usable(Request $req): array
    {
        $link = $this->link($req);
        $deny = ShareLinks::denial($link, $req->ip());
        if ($deny) {
            $this->logDenied($req, $link, $deny[1]);
            throw new HttpException($deny[0], $deny[2], ['code' => $deny[1]]);
        }
        return $link;
    }

    /** Audits a refused open of a known link at most once per IP and reason every 10 minutes. */
    private function logDenied(Request $req, array $link, string $code): void
    {
        if ($code !== 'ip') {
            return;
        }
        $recent = $this->db()->scalar(
            "SELECT 1 FROM audit_logs WHERE action = 'share_link.denied' AND entity_id = :id AND ip = CAST(:ip AS inet)
                AND created_at > now() - interval '10 minutes' LIMIT 1",
            ['id' => (string) $link['id'], 'ip' => $req->ip()]
        );
        if (!$recent) {
            Audit::log($req, null, 'share_link.denied', 'share_link', $link['id'], ['name' => $link['name'], 'reason' => $code], (int) $link['tenant_id']);
        }
    }

    /** GET /share/{token}: TV player. Revoked/expired links still get the page, which waits for them to come back. */
    public function page(Request $req): void
    {
        self::headers();
        Session::close();
        $link = $this->link($req);
        if (!ShareLinks::denial($link, $req->ip())) {
            // A new TV (or a TV coming back after hours) is worth an audit entry; a reload is not.
            $last = $link['last_access_at'] !== null ? strtotime((string) $link['last_access_at']) : 0;
            if ($link['last_access_ip'] !== $req->ip() || time() - $last > 6 * 3600) {
                Audit::log($req, null, 'share_link.open', 'share_link', $link['id'], ['name' => $link['name']], (int) $link['tenant_id']);
            }
            ShareLinks::touch($this->db(), $link, $req->ip(), true);
        }
        Response::view('share', ['token' => $req->param('token')]);
    }

    /** GET /share/{token}/d/{n}: one dashboard of the link, in TV mode. */
    public function dashboardPage(Request $req): void
    {
        self::headers();
        Session::close();
        $link = $this->usable($req);
        $s = $this->screen($link, $req);
        Response::view('share-dashboard', ['token' => $req->param('token'), 'index' => $s['index'], 'dashboard' => ['title' => $s['title']]]);
    }

    /** GET /api/share/{token}: what the player shows. */
    public function manifest(Request $req): void
    {
        self::headers();
        Session::close();
        $link = $this->usable($req);
        ShareLinks::touch($this->db(), $link, $req->ip(), false);
        Response::json([
            'name' => $link['name'],
            'tenant_name' => $link['tenant_name'],
            'items' => array_map(fn ($s) => ['index' => $s['index'], 'title' => $s['title'], 'interval' => $s['interval']], ShareLinks::screens($this->db(), $link)),
            'expires_at' => $link['expires_at'],
        ]);
    }

    /** @return array<string,mixed> screen {n} of the link */
    private function screen(array $link, Request $req): array
    {
        $n = $req->intParam('n');
        $screens = ShareLinks::screens($this->db(), $link);
        if (!isset($screens[$n])) {
            throw new HttpException(404, 'Esta tela não faz mais parte do link.');
        }
        return $screens[$n];
    }

    /** GET /api/share/{token}/d/{n}: dashboard layout and panels (read-only). */
    public function dashboard(Request $req): void
    {
        self::headers();
        Session::close();
        $link = $this->usable($req);
        $s = $this->screen($link, $req);
        $d = $this->db()->one('SELECT id, uid, title, description, settings FROM dashboards WHERE id = :id', ['id' => $s['dashboard_id']]);
        $settings = self::jsonCol($d['settings']) ?: [];
        $widgets = [];
        foreach ($this->db()->all(
            "SELECT id, uid, title, grid, code, options FROM widgets WHERE dashboard_id = :d ORDER BY (grid->>'y')::int, (grid->>'x')::int, id",
            ['d' => $d['id']]
        ) as $w) {
            // Metric definitions stay on the server: the panel only receives the resolved data.
            $widgets[] = [
                'id' => (int) $w['id'], 'uid' => $w['uid'], 'title' => $w['title'], 'grid' => self::jsonCol($w['grid']),
                'metrics' => [], 'code' => self::jsonCol($w['code']), 'options' => self::jsonCol($w['options']),
            ];
        }
        Response::json([
            'dashboard' => [
                'id' => $s['index'], 'uid' => $d['uid'], 'title' => $d['title'], 'description' => $d['description'], 'tags' => [],
                'tenant_name' => $link['tenant_name'],
                'settings' => [
                    'timeRange' => in_array($settings['timeRange'] ?? '', self::RANGES, true) ? $settings['timeRange'] : '1h',
                    'refresh' => in_array($settings['refresh'] ?? '', ['5s', '10s', '30s', '1m', '5m'], true) ? $settings['refresh'] : '30s',
                    'cellHeight' => max(20, min(200, (int) ($settings['cellHeight'] ?? 60))),
                    'columns' => 12,
                    'background' => $settings['background'] ?? null,
                ],
                'template' => null,
            ],
            'widgets' => $widgets,
            'can_edit' => false,
            'can_manage_templates' => false,
        ]);
    }

    /** GET /api/share/{token}/d/{n}/data?range=1h: resolved Zabbix data of the panels. */
    public function data(Request $req): void
    {
        self::headers();
        Session::close();
        $link = $this->usable($req);
        $s = $this->screen($link, $req);
        ShareLinks::touch($this->db(), $link, $req->ip(), false);
        $tenantId = (int) $link['tenant_id'];
        $settings = self::jsonCol($this->db()->scalar('SELECT settings FROM dashboards WHERE id = :id', ['id' => $s['dashboard_id']])) ?: [];
        $range = (string) ($req->query['range'] ?? '');
        if (!in_array($range, self::RANGES, true)) {
            $range = in_array($settings['timeRange'] ?? '', self::RANGES, true) ? $settings['timeRange'] : '1h';
        }
        $svc = new ZabbixService($this->db(), $this->crypto());
        $conns = [];
        $loader = function (int $id) use (&$conns, $svc, $tenantId) {
            if (!isset($conns[$id])) {
                $c = $svc->connection($id);
                if ((int) $c['tenant_id'] !== $tenantId) {
                    throw new HttpException(403, 'Conexão Zabbix não pertence ao cliente deste link.');
                }
                $conns[$id] = $c;
            }
            return $conns[$id];
        };
        $out = [];
        foreach ($this->db()->all('SELECT id, metrics FROM widgets WHERE dashboard_id = :d', ['d' => $s['dashboard_id']]) as $w) {
            $metrics = self::jsonCol($w['metrics']) ?: [];
            $out[(string) $w['id']] = $metrics ? $svc->resolveMetrics($metrics, $range, $loader) : new \stdClass();
        }
        Response::json(['widgets' => (object) $out, 'range' => $range, 'generated_at' => time()]);
    }
}
