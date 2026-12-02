<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Zabbix\ZabbixException;
use OpenGraph\Zabbix\ZabbixService;

final class ZabbixController extends Controller
{
    private function service(): ZabbixService
    {
        return new ZabbixService($this->db(), $this->crypto());
    }

    // --------------------------------------------------------- connections CRUD

    public function list(Request $req): void
    {
        $u = Auth::require($req);
        $tenantId = isset($req->query['tenant_id']) ? (int) $req->query['tenant_id'] : null;
        if ($tenantId !== null) {
            Auth::requireTenant($u, $tenantId);
        }
        $rows = $this->db()->all(
            'SELECT z.id, z.tenant_id, t.name AS tenant_name, z.name, z.url, z.auth_type, z.username, z.verify_ssl,
                    z.timeout_s, z.cache_ttl_s, z.is_active, z.allowed_groups, z.zabbix_version, z.last_test_at, z.last_test_ok, z.updated_at
               FROM zabbix_connections z JOIN tenants t ON t.id = z.tenant_id
              ORDER BY t.name, z.name'
        );
        $out = [];
        foreach ($rows as $r) {
            if (!Auth::hasTenant($u, (int) $r['tenant_id']) || ($tenantId !== null && (int) $r['tenant_id'] !== $tenantId)) {
                continue;
            }
            if (!Auth::isSuper($u)) {
                // Non super-admins only need what the widget editor shows.
                $r = array_intersect_key($r, array_flip(['id', 'tenant_id', 'tenant_name', 'name', 'is_active', 'zabbix_version']));
            }
            $out[] = $r;
        }
        Response::json(['connections' => $out]);
    }

    /** @return array<string,mixed> */
    private function fromRequest(Request $req, ?array $existing): array
    {
        $url = $this->str($req, 'url', 500, true, 'URL');
        if (!preg_match('#^https?://[^\s]+$#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new HttpException(422, 'URL inválida. Ex: https://zabbix.exemplo.com/api_jsonrpc.php');
        }
        $auth = (string) $req->input('auth_type', 'token');
        if (!in_array($auth, ['token', 'userpass'], true)) {
            throw new HttpException(422, 'Método de autenticação inválido.');
        }
        $secret = (string) $req->input('secret', '');
        $c = [
            'id' => $existing['id'] ?? null,
            'tenant_id' => $this->int($req, 'tenant_id'),
            'name' => $this->str($req, 'name', 150, true, 'Nome'),
            'url' => $url,
            'auth_type' => $auth,
            'username' => $auth === 'userpass' ? $this->str($req, 'username', 255, true, 'Usuário') : null,
            'verify_ssl' => !$this->bool($req, 'ignore_ssl', false),
            'timeout_s' => $this->int($req, 'timeout_s', 10, 1, 120),
            'cache_ttl_s' => $this->int($req, 'cache_ttl_s', 30, 0, 3600),
            'is_active' => $this->bool($req, 'is_active', true),
            'allowed_groups' => $this->str($req, 'allowed_groups', 500, false) ?: null,
        ];
        if ($c['allowed_groups'] !== null) {
            ZabbixService::filterMatcher($c['allowed_groups']); // validates /regex/
        }
        if ($secret !== '') {
            $c['secret'] = $secret;
        } elseif ($existing) {
            $c['secret_enc'] = $existing['secret_enc'];
        } else {
            throw new HttpException(422, $auth === 'token' ? 'Informe o API Token.' : 'Informe a senha.');
        }
        return $c;
    }

    public function save(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->service();
        $existing = isset($req->params['id']) ? $svc->connection($req->intParam('id')) : null;
        $c = $this->fromRequest($req, $existing);
        $secretEnc = isset($c['secret']) ? $svc->encryptSecret($c['secret']) : $c['secret_enc'];
        $params = [
            't' => $c['tenant_id'], 'n' => $c['name'], 'u' => $c['url'], 'a' => $c['auth_type'], 'us' => $c['username'],
            's' => $secretEnc, 'v' => $c['verify_ssl'], 'to' => $c['timeout_s'], 'ttl' => $c['cache_ttl_s'], 'act' => $c['is_active'],
            'ag' => $c['allowed_groups'],
        ];
        try {
            if ($existing) {
                $this->db()->run(
                    'UPDATE zabbix_connections SET tenant_id = :t, name = :n, url = :u, auth_type = :a, username = :us, secret_enc = :s,
                            verify_ssl = :v, timeout_s = :to, cache_ttl_s = :ttl, is_active = :act, allowed_groups = :ag, zabbix_version = NULL WHERE id = :id',
                    $params + ['id' => $existing['id']]
                );
                $id = (int) $existing['id'];
                $this->db()->run('DELETE FROM zabbix_cache WHERE connection_id = :id', ['id' => $id]);
            } else {
                $id = (int) $this->db()->scalar(
                    'INSERT INTO zabbix_connections (tenant_id, name, url, auth_type, username, secret_enc, verify_ssl, timeout_s, cache_ttl_s, is_active, allowed_groups)
                     VALUES (:t, :n, :u, :a, :us, :s, :v, :to, :ttl, :act, :ag) RETURNING id',
                    $params
                );
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'Já existe uma conexão com este nome neste cliente.');
            }
            if ($e->getCode() === '23503') {
                throw new HttpException(422, 'Cliente inexistente.');
            }
            throw $e;
        }
        Audit::log($req, (int) $u['id'], $existing ? 'zabbix.update' : 'zabbix.create', 'zabbix_connection', $id, ['name' => $c['name'], 'url' => $c['url'], 'secret_changed' => isset($c['secret'])], $c['tenant_id']);
        Response::json(['ok' => true, 'id' => $id]);
    }

    public function delete(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $conn = $this->service()->connection($req->intParam('id'));
        $this->db()->run('DELETE FROM zabbix_connections WHERE id = :id', ['id' => $conn['id']]);
        Audit::log($req, (int) $u['id'], 'zabbix.delete', 'zabbix_connection', $conn['id'], ['name' => $conn['name']], (int) $conn['tenant_id']);
        Response::json(['ok' => true]);
    }

    /** "Testar Conexão" for saved (id) or unsaved (form) connections. */
    public function test(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->service();
        $id = (int) $req->input('id', 0);
        $existing = $id ? $svc->connection($id) : null;
        if ($req->input('url')) {
            $conn = $this->fromRequest($req, $existing);
            if (!isset($conn['secret'])) {
                $conn['secret'] = $this->crypto()->decrypt($conn['secret_enc'], ZabbixService::PURPOSE);
            }
            $conn['id'] = null; // never reuse cached session for unsaved data
        } elseif ($existing) {
            $conn = $existing;
        } else {
            throw new HttpException(422, 'Informe os dados da conexão.');
        }
        try {
            $r = $svc->test($conn);
            if ($existing) {
                $this->db()->run('UPDATE zabbix_connections SET zabbix_version = :v, last_test_at = now(), last_test_ok = true WHERE id = :id', ['v' => $r['version'], 'id' => $existing['id']]);
            }
            Response::json($r);
        } catch (ZabbixException $e) {
            if ($existing) {
                $this->db()->run('UPDATE zabbix_connections SET last_test_at = now(), last_test_ok = false WHERE id = :id', ['id' => $existing['id']]);
            }
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    // ----------------------------------------------------------------- proxy

    /** Loads a connection the user may use, optionally restricted to one tenant. */
    public function authorisedConnection(array $u, int $connId, ?int $tenantId = null): array
    {
        $conn = $this->service()->connection($connId);
        Auth::requireTenant($u, (int) $conn['tenant_id']);
        if ($tenantId !== null && (int) $conn['tenant_id'] !== $tenantId) {
            throw new HttpException(403, 'Conexão Zabbix não pertence ao cliente deste dashboard.');
        }
        return $conn;
    }

    /**
     * POST /api/zabbix/query  {connection_id, method, params}
     * Metadata browser used by the widget editor (hostgroup/host/item/trigger…).
     * Editors only; read-only methods only; results cached.
     */
    public function query(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $conn = $this->authorisedConnection($u, $this->int($req, 'connection_id'));
        $method = (string) $req->input('method', '');
        $params = $req->input('params', []);
        if (!is_array($params)) {
            throw new HttpException(422, 'params deve ser um objeto.');
        }
        // Guard rails against heavy queries.
        $params = self::sanitizeParams($method, $params);
        try {
            $result = $this->service()->query($conn, $method, $params);
            Response::json(['result' => $result]);
        } catch (ZabbixException $e) {
            Response::json(['error' => $e->getMessage()], 502);
        }
    }

    public static function sanitizeParams(string $method, array $params): array
    {
        $deny = ['auth', 'sessionid', 'output_secrets'];
        foreach ($deny as $k) {
            unset($params[$k]);
        }
        $limit = (int) ($params['limit'] ?? 0);
        $max = in_array($method, ['history.get', 'trend.get'], true) ? 20000 : 2000;
        $params['limit'] = $limit > 0 ? min($limit, $max) : $max;
        if (in_array($method, ['history.get', 'trend.get'], true)) {
            $from = (int) ($params['time_from'] ?? 0);
            if ($from <= 0 || time() - $from > 31 * 86400) {
                $params['time_from'] = time() - 3600;
            }
        }
        return $params;
    }

    /**
     * POST /api/zabbix/preview {dashboard_id, metrics:[...], range}
     * Resolves an unsaved metric mapping (editor live preview).
     */
    public function preview(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $dash = $this->db()->one('SELECT id, tenant_id FROM dashboards WHERE id = :id', ['id' => $this->int($req, 'dashboard_id')]);
        if (!$dash) {
            throw new HttpException(404, 'Dashboard não encontrado.');
        }
        Auth::requireTenantEditor($u, (int) $dash['tenant_id']);
        $metrics = DashboardController::sanitizeMetrics((array) $req->input('metrics', []));
        $range = (string) $req->input('range', '1h');
        $data = $this->service()->resolveMetrics(
            $metrics,
            $range,
            fn (int $id) => $this->authorisedConnection($u, $id, (int) $dash['tenant_id'])
        );
        Response::json(['data' => $data, 'generated_at' => time()]);
    }
}
