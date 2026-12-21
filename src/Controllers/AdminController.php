<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\TwoFactor;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Mail\Mailer;
use OpenGraph\Mail\SmtpException;

/**
 * /admin REST endpoints: tenants, users, SMTP, audit.
 * (Zabbix connections live in ZabbixController.)
 */
final class AdminController extends Controller
{
    public function page(Request $req): void
    {
        $u = Auth::user();
        if (!$u) {
            Response::redirect('/login?next=/admin');
        }
        if (!Auth::canEdit($u)) {
            throw new HttpException(403, 'A Central do Administrador é restrita a administradores.');
        }
        Response::view('admin', ['user' => $u, 'shareLinks' => (bool) \OpenGraph\Share\ShareLinks::manageableTenants($this->db(), $u) || Auth::isSuper($u)]);
    }

    // ------------------------------------------------------------------ tenants

    public function tenants(Request $req): void
    {
        $u = Auth::require($req);
        $rows = $this->db()->all(
            "SELECT t.id, t.name, t.slug, t.description, t.is_active, t.created_at,
                    COALESCE((to_jsonb(t) ->> 'allow_share_links')::boolean, false) AS allow_share_links,
                    (SELECT count(*) FROM user_tenants ut WHERE ut.tenant_id = t.id) AS users,
                    (SELECT count(*) FROM dashboards d WHERE d.tenant_id = t.id) AS dashboards,
                    (SELECT count(*) FROM zabbix_connections z WHERE z.tenant_id = t.id) AS connections
               FROM tenants t ORDER BY t.name"
        );
        $rows = array_values(array_filter($rows, fn ($t) => Auth::hasTenant($u, (int) $t['id'])));
        Response::json(['tenants' => $rows]);
    }

    public function saveTenant(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $id = isset($req->params['id']) ? $req->intParam('id') : null;
        $name = $this->str($req, 'name', 150, true, 'Nome');
        $slug = strtolower($this->str($req, 'slug', 80, false));
        if ($slug === '') {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name)), '-') ?: 'cliente';
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $slug)) {
            throw new HttpException(422, 'Slug inválido (a-z, 0-9 e hífen).');
        }
        $params = ['n' => $name, 's' => $slug, 'd' => $this->str($req, 'description', 2000, false), 'a' => $this->bool($req, 'is_active', true)];
        try {
            if ($id) {
                $this->db()->run('UPDATE tenants SET name = :n, slug = :s, description = :d, is_active = :a WHERE id = :id', $params + ['id' => $id]);
            } else {
                $id = (int) $this->db()->scalar('INSERT INTO tenants (name, slug, description, is_active) VALUES (:n, :s, :d, :a) RETURNING id', $params);
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'Já existe um cliente com este slug.');
            }
            throw $e;
        }
        // Public links: may this client's Client Admins create them? (migration 0012)
        $share = $this->bool($req, 'allow_share_links', false);
        try {
            $this->db()->run('UPDATE tenants SET allow_share_links = :a WHERE id = :id', ['a' => $share, 'id' => $id]);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42703') {
                throw $e;
            }
        }
        Audit::log($req, (int) $u['id'], 'tenant.save', 'tenant', $id, ['name' => $name, 'allow_share_links' => $share], $id);
        Response::json(['ok' => true, 'id' => $id]);
    }

    public function deleteTenant(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $id = $req->intParam('id');
        $name = $this->db()->scalar('DELETE FROM tenants WHERE id = :id RETURNING name', ['id' => $id]);
        if ($name === null) {
            throw new HttpException(404, 'Cliente não encontrado.');
        }
        Audit::log($req, (int) $u['id'], 'tenant.delete', 'tenant', $id, ['name' => $name]);
        Response::json(['ok' => true]);
    }

    // -------------------------------------------------------------------- users

    public function users(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        $rows = $this->db()->all(
            "SELECT u.id, u.email, u.name, u.role, u.is_active, u.last_login_at, host(u.last_login_ip) AS last_login_ip,
                    u.failed_logins, (u.locked_until > now()) AS locked, u.created_at,
                    ((to_jsonb(u) ->> 'totp_enabled_at') IS NOT NULL) AS mfa_enabled,
                    COALESCE((to_jsonb(u) ->> 'require_2fa')::boolean, false) AS require_2fa,
                    COALESCE(to_jsonb(u) ->> 'auth_source', 'local') AS auth_source, to_jsonb(u) ->> 'username' AS username,
                    COALESCE(array_to_json(array_agg(ut.tenant_id) FILTER (WHERE ut.tenant_id IS NOT NULL)), '[]') AS tenant_ids
               FROM users u LEFT JOIN user_tenants ut ON ut.user_id = u.id
              GROUP BY u.id ORDER BY u.name"
        );
        $out = [];
        foreach ($rows as $r) {
            $r['tenant_ids'] = array_map('intval', json_decode((string) $r['tenant_ids'], true) ?: []);
            if (!Auth::isSuper($u)) {
                // Client admins only see users sharing at least one of their tenants (never super admins).
                if ($r['role'] === 'super_admin' || !array_intersect($r['tenant_ids'], $u['tenant_ids'])) {
                    continue;
                }
                $r['tenant_ids'] = array_values(array_intersect($r['tenant_ids'], $u['tenant_ids']));
                $r['editable'] = $r['role'] === 'noc_viewer';
            } else {
                $r['editable'] = true;
            }
            $out[] = $r;
        }
        Response::json(['users' => $out]);
    }

    public function saveUser(Request $req): void
    {
        $actor = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $id = isset($req->params['id']) ? $req->intParam('id') : null;
        $isSuper = Auth::isSuper($actor);
        $email = $this->email($req);
        $name = $this->str($req, 'name', 150, true, 'Nome');
        $role = (string) $req->input('role', 'noc_viewer');
        if (!in_array($role, Auth::ROLES, true)) {
            throw new HttpException(422, 'Perfil inválido.');
        }
        $tenantIds = $this->intList($req->input('tenant_ids', []));
        $active = $this->bool($req, 'is_active', true);
        $password = (string) $req->input('password', '');
        $require2fa = $this->bool($req, 'require_2fa', false);
        $source = (string) $req->input('auth_source', 'local');
        if (!in_array($source, ['local', 'ldap'], true)) {
            throw new HttpException(422, 'Tipo de autenticação inválido.');
        }
        $username = Auth::normaliseLogin($this->str($req, 'username', 64, $source === 'ldap', 'Usuário'));
        if ($username !== '' && !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $username)) {
            throw new HttpException(422, 'Usuário inválido: use letras, números, ponto, hífen ou sublinhado (ex.: joao.silva).', ['field' => 'username']);
        }
        $existing = $id ? $this->db()->one('SELECT id, role, is_active, auth_source FROM users WHERE id = :id', ['id' => $id]) : null;
        if ($id && !$existing) {
            throw new HttpException(404, 'Usuário não encontrado.');
        }

        if (!$isSuper) {
            // Client admin: may only manage NOC viewers inside their own tenants.
            if ($role !== 'noc_viewer' || ($existing && $existing['role'] !== 'noc_viewer')) {
                throw new HttpException(403, 'Client Admin só pode gerenciar usuários NOC Viewer.');
            }
            if (!$tenantIds || array_diff($tenantIds, $actor['tenant_ids'])) {
                throw new HttpException(403, 'Vincule o usuário apenas aos seus clientes.');
            }
            if ($existing) {
                $theirs = array_map('intval', array_column($this->db()->all('SELECT tenant_id FROM user_tenants WHERE user_id = :u', ['u' => $id]), 'tenant_id'));
                if ($theirs && !array_intersect($theirs, $actor['tenant_ids'])) {
                    throw new HttpException(403, 'Usuário fora dos seus clientes.');
                }
                // Keep memberships in tenants the client admin cannot see.
                $tenantIds = array_values(array_unique(array_merge($tenantIds, array_diff($theirs, $actor['tenant_ids']))));
            }
        }
        if ($role !== 'super_admin' && !$tenantIds) {
            throw new HttpException(422, 'Vincule o usuário a pelo menos um cliente.');
        }
        if ($existing && (int) $id === (int) $actor['id'] && (!$active || $role !== $actor['role'])) {
            throw new HttpException(422, 'Você não pode desativar ou alterar o próprio perfil.');
        }
        if ($existing && $existing['role'] === 'super_admin' && ($role !== 'super_admin' || !$active)) {
            $supers = (int) $this->db()->scalar("SELECT count(*) FROM users WHERE role = 'super_admin' AND is_active AND id <> :id", ['id' => $id]);
            if ($supers === 0) {
                throw new HttpException(422, 'Não é possível remover o último Super Admin ativo.');
            }
        }
        if ($source === 'ldap') {
            // The password lives in the AD; the local hash is a random value nobody knows.
            $password = '';
            $localHash = ($existing && $existing['auth_source'] === 'ldap') ? null : Auth::passwordHash(bin2hex(random_bytes(32)));
        } else {
            $localHash = null;
            if (!$id || $password !== '' || $existing['auth_source'] !== 'local') {
                if ($password === '' && $existing) {
                    throw new HttpException(422, 'Defina uma senha local para o usuário que deixa de usar o Active Directory.', ['field' => 'password']);
                }
                Auth::validatePasswordStrength($password);
            }
            if ($password !== '') {
                $localHash = Auth::passwordHash($password);
            }
        }

        try {
            $id = $this->db()->transaction(function ($db) use ($id, $existing, $email, $name, $role, $active, $localHash, $tenantIds, $source, $username, $require2fa) {
                $cols = ['e' => $email, 'n' => $name, 'r' => $role, 'a' => $active, 's' => $source, 'un' => $username ?: null, 'r2' => $require2fa];
                if ($existing) {
                    $bump = (!$active && $existing['is_active']) || $localHash !== null || $role !== $existing['role'] || $source !== $existing['auth_source'];
                    $db->run(
                        'UPDATE users SET email = :e, name = :n, role = :r, is_active = :a, auth_source = :s, username = :un, require_2fa = :r2,
                                session_version = session_version + :b' . ($localHash !== null ? ', password_hash = :h, password_changed_at = now()' : '') . '
                          WHERE id = :id',
                        $cols + ['b' => $bump ? 1 : 0, 'id' => $id] + ($localHash !== null ? ['h' => $localHash] : [])
                    );
                } else {
                    $id = (int) $db->scalar(
                        'INSERT INTO users (email, name, role, is_active, auth_source, username, require_2fa, password_hash)
                         VALUES (:e, :n, :r, :a, :s, :un, :r2, :h) RETURNING id',
                        $cols + ['h' => $localHash]
                    );
                }
                $db->run('DELETE FROM user_tenants WHERE user_id = :u', ['u' => $id]);
                foreach ($tenantIds as $t) {
                    $db->run('INSERT INTO user_tenants (user_id, tenant_id) VALUES (:u, :t) ON CONFLICT DO NOTHING', ['u' => $id, 't' => $t]);
                }
                return $id;
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, str_contains($e->getMessage(), 'username') ? 'Já existe um usuário com este nome de login.' : 'Já existe um usuário com este e-mail.');
            }
            if ($e->getCode() === '23503') {
                throw new HttpException(422, 'Cliente inexistente.');
            }
            throw $e;
        }
        Audit::log($req, (int) $actor['id'], $existing ? 'user.update' : 'user.create', 'user', $id, ['email' => $email, 'role' => $role, 'active' => $active, 'tenants' => $tenantIds, 'auth' => $source, 'username' => $username, 'require_2fa' => $require2fa]);
        Response::json(['ok' => true, 'id' => $id]);
    }

    public function unlockUser(Request $req): void
    {
        $actor = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $id = $req->intParam('id');
        $this->assertManageable($actor, $id);
        $this->db()->run('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = :id', ['id' => $id]);
        Audit::log($req, (int) $actor['id'], 'user.unlock', 'user', $id);
        Response::json(['ok' => true]);
    }

    /** Removes a user's 2FA (lost phone + lost recovery codes). The user re-enrols at next login. */
    public function resetTwoFactor(Request $req): void
    {
        $actor = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $id = $req->intParam('id');
        if ($id === (int) $actor['id']) {
            throw new HttpException(422, 'Use "Segurança da conta" para gerenciar o seu próprio 2FA.');
        }
        $target = $this->assertManageable($actor, $id);
        TwoFactor::make()->disable($id, true);
        Audit::log($req, (int) $actor['id'], 'user.2fa_reset', 'user', $id, ['email' => $target['email']]);
        Response::json(['ok' => true]);
    }

    public function deleteUser(Request $req): void
    {
        $actor = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $id = $req->intParam('id');
        if ($id === (int) $actor['id']) {
            throw new HttpException(422, 'Você não pode excluir a própria conta.');
        }
        $target = $this->assertManageable($actor, $id);
        if ($target['role'] === 'super_admin'
            && !(int) $this->db()->scalar("SELECT count(*) FROM users WHERE role = 'super_admin' AND is_active AND id <> :id", ['id' => $id])) {
            throw new HttpException(422, 'Não é possível excluir o último Super Admin.');
        }
        $this->db()->run('DELETE FROM users WHERE id = :id', ['id' => $id]);
        Audit::log($req, (int) $actor['id'], 'user.delete', 'user', $id, ['email' => $target['email']]);
        Response::json(['ok' => true]);
    }

    /** @return array<string,mixed> */
    private function assertManageable(array $actor, int $id): array
    {
        $t = $this->db()->one('SELECT id, email, role FROM users WHERE id = :id', ['id' => $id]);
        if (!$t) {
            throw new HttpException(404, 'Usuário não encontrado.');
        }
        if (!Auth::isSuper($actor)) {
            $theirs = array_map('intval', array_column($this->db()->all('SELECT tenant_id FROM user_tenants WHERE user_id = :u', ['u' => $id]), 'tenant_id'));
            if ($t['role'] !== 'noc_viewer' || !array_intersect($theirs, $actor['tenant_ids'])) {
                throw new HttpException(403, 'Sem permissão sobre este usuário.');
            }
        }
        return $t;
    }

    // --------------------------------------------------------------------- SMTP

    public function smtp(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $s = (new Mailer($this->db(), $this->crypto()))->settings();
        $s['has_password'] = !empty($s['password_enc']);
        unset($s['password_enc']);
        Response::json(['smtp' => $s]);
    }

    /** @return array<string,mixed> */
    private function smtpFromRequest(Request $req): array
    {
        $security = (string) $req->input('security', 'starttls');
        if (!in_array($security, ['none', 'ssl', 'starttls'], true)) {
            throw new HttpException(422, 'Segurança SMTP inválida.');
        }
        $host = $this->str($req, 'host', 255, true, 'Host SMTP');
        if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
            throw new HttpException(422, 'Host SMTP inválido.');
        }
        return [
            'host' => $host,
            'port' => $this->int($req, 'port', 587, 1, 65535),
            'security' => $security,
            'username' => $this->str($req, 'username', 255, false) ?: null,
            'from_email' => $this->email($req, 'from_email'),
            'from_name' => $this->str($req, 'from_name', 150, false) ?: 'OpenGraph',
            'timeout_s' => $this->int($req, 'timeout_s', 15, 1, 120),
            'verify_ssl' => $this->bool($req, 'verify_ssl', true),
        ];
    }

    public function saveSmtp(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $s = $this->smtpFromRequest($req);
        $password = (string) $req->input('password', '');
        $clear = $this->bool($req, 'clear_password');
        $sql = 'UPDATE smtp_settings SET host = :host, port = :port, security = :security, username = :username,
                       from_email = :from_email, from_name = :from_name, timeout_s = :timeout_s, verify_ssl = :verify_ssl';
        $params = $s;
        if ($password !== '') {
            $sql .= ', password_enc = :pw';
            $params['pw'] = $this->crypto()->encrypt($password, Mailer::PURPOSE);
        } elseif ($clear) {
            $sql .= ', password_enc = NULL';
        }
        $this->db()->run($sql . ' WHERE id = 1', $params);
        Audit::log($req, (int) $u['id'], 'smtp.update', 'smtp', 1, ['host' => $s['host'], 'port' => $s['port']]);
        Response::json(['ok' => true]);
    }

    public function testSmtp(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $to = $this->email($req, 'to');
        $mailer = new Mailer($this->db(), $this->crypto());
        $override = null;
        if ($req->input('host')) {
            $override = $this->smtpFromRequest($req);
            $pw = (string) $req->input('password', '');
            if ($pw !== '') {
                $override['password'] = $pw;
            } else {
                $override['password_enc'] = $mailer->settings()['password_enc'] ?? null;
            }
        }
        $html = Mailer::layout('E-mail de teste', '<p>Se você está lendo esta mensagem, o SMTP do OpenGraph está funcionando corretamente. ✅</p><p>Enviado em ' . date('d/m/Y H:i:s T') . '.</p>');
        $t = microtime(true);
        try {
            $log = $mailer->send($to, 'OpenGraph — e-mail de teste', $html, $override);
            Audit::log($req, (int) $u['id'], 'smtp.test_ok', 'smtp', 1, ['to' => $to]);
            Response::json(['ok' => true, 'elapsed_ms' => (int) ((microtime(true) - $t) * 1000), 'transcript' => $log]);
        } catch (SmtpException $e) {
            Audit::log($req, (int) $u['id'], 'smtp.test_failed', 'smtp', 1, ['to' => $to, 'error' => $e->getMessage()]);
            Response::json(['ok' => false, 'error' => $e->getMessage(), 'transcript' => $e->transcript], 422);
        }
    }

    // -------------------------------------------------------------------- audit

    public function audit(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        $limit = max(1, min(500, (int) ($req->query['limit'] ?? 100)));
        $offset = max(0, (int) ($req->query['offset'] ?? 0));
        $where = '';
        $params = ['l' => $limit, 'o' => $offset];
        if (!Auth::isSuper($u)) {
            $ids = $u['tenant_ids'] ?: [0];
            $where = 'WHERE a.tenant_id = ANY(CAST(:t AS bigint[]))';
            $params['t'] = '{' . implode(',', $ids) . '}';
        }
        $rows = $this->db()->all(
            "SELECT a.id, a.action, a.entity, a.entity_id, a.details, host(a.ip) AS ip, a.created_at,
                    u.email AS user_email, t.name AS tenant_name
               FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN tenants t ON t.id = a.tenant_id
               $where ORDER BY a.id DESC LIMIT :l OFFSET :o",
            $params
        );
        foreach ($rows as &$r) {
            $r['details'] = json_decode((string) $r['details'], true);
        }
        Response::json(['logs' => $rows]);
    }
}
