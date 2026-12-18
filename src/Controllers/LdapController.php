<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\Ldap;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;

/**
 * Administração → Active Directory (Super Admin): connection to the domain controllers
 * used by users whose authentication is "Active Directory".
 */
final class LdapController extends Controller
{
    public function show(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $s = Ldap::settings();
        if (!$s) {
            throw new HttpException(503, 'Aplique a migration 0009 em /setup antes de configurar o Active Directory.');
        }
        $s['has_bind_password'] = !empty($s['bind_password_enc']);
        unset($s['bind_password_enc']);
        $s['extension'] = Ldap::available();
        $s['ad_users'] = (int) $this->db()->scalar("SELECT count(*) FROM users WHERE auth_source = 'ldap'");
        Response::json(['ldap' => $s]);
    }

    /** @return array<string,mixed> */
    private function fromRequest(Request $req): array
    {
        $enc = (string) $req->input('encryption', 'ldaps');
        if (!in_array($enc, ['ldaps', 'starttls', 'none'], true)) {
            throw new HttpException(422, 'Criptografia inválida.');
        }
        $hosts = trim(preg_replace('/[\s,;]+/', ' ', $this->str($req, 'hosts', 500, false)) ?? '');
        foreach ($hosts === '' ? [] : explode(' ', $hosts) as $h) {
            if (!preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9A-Fa-f:]+\]$/', $h)) {
                throw new HttpException(422, "Servidor inválido: $h (use nome DNS ou IP, sem ldap://).", ['field' => 'hosts']);
            }
        }
        $enabled = $this->bool($req, 'enabled', false);
        $base = $this->str($req, 'base_dn', 500, $enabled, 'Base DN');
        if ($enabled && $hosts === '') {
            throw new HttpException(422, 'Informe pelo menos um controlador de domínio.', ['field' => 'hosts']);
        }
        $domain = strtolower($this->str($req, 'domain', 255, false));
        if ($domain !== '' && !preg_match('/^[a-z0-9.\-]+$/', $domain)) {
            throw new HttpException(422, 'Domínio inválido (ex.: empresa.local).', ['field' => 'domain']);
        }
        return [
            'enabled' => $enabled,
            'hosts' => $hosts,
            'port' => $this->int($req, 'port', $enc === 'ldaps' ? 636 : 389, 1, 65535),
            'encryption' => $enc,
            'verify_tls' => $this->bool($req, 'verify_tls', true),
            'base_dn' => $base,
            'domain' => $domain,
            'bind_dn' => $this->str($req, 'bind_dn', 500, false) ?: null,
            'required_group' => $this->str($req, 'required_group', 500, false) ?: null,
            'timeout_s' => $this->int($req, 'timeout_s', 8, 1, 60),
        ];
    }

    public function save(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $s = $this->fromRequest($req);
        $sql = 'UPDATE ldap_settings SET enabled = :enabled, hosts = :hosts, port = :port, encryption = :encryption, verify_tls = :verify_tls,
                       base_dn = :base_dn, domain = :domain, bind_dn = :bind_dn, required_group = :required_group, timeout_s = :timeout_s,
                       updated_by = :uid, updated_at = now()';
        $params = $s + ['uid' => $u['id']];
        $pw = (string) $req->input('bind_password', '');
        if ($pw !== '') {
            $sql .= ', bind_password_enc = :pw';
            $params['pw'] = $this->crypto()->encrypt($pw, Ldap::PURPOSE);
        } elseif ($this->bool($req, 'clear_bind_password') || $s['bind_dn'] === null) {
            $sql .= ', bind_password_enc = NULL';
        }
        $this->db()->run($sql . ' WHERE id = 1', $params);
        Audit::log($req, (int) $u['id'], 'ldap.update', 'ldap', 1, ['enabled' => $s['enabled'], 'hosts' => $s['hosts'], 'encryption' => $s['encryption']]);
        Response::json(['ok' => true]);
    }

    /** Tests the values in the form (saved or not). The saved service password is used when the field is empty. */
    public function test(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $s = $this->fromRequest($req);
        if ($s['hosts'] === '') {
            throw new HttpException(422, 'Informe pelo menos um controlador de domínio.', ['field' => 'hosts']);
        }
        $pw = (string) $req->input('bind_password', '');
        if ($pw === '' && $s['bind_dn'] !== null) {
            $saved = Ldap::settings();
            $pw = !empty($saved['bind_password_enc']) ? $this->crypto()->decrypt((string) $saved['bind_password_enc'], Ldap::PURPOSE) : '';
        }
        $testUser = Auth::normaliseLogin($this->str($req, 'test_username', 64, false));
        $testPw = (string) $req->input('test_password', '');
        $t = microtime(true);
        $steps = (new Ldap($s, $pw))->test($testUser, $testPw);
        $ok = !in_array(false, array_column($steps, 'ok'), true);
        Audit::log($req, (int) $u['id'], $ok ? 'ldap.test_ok' : 'ldap.test_failed', 'ldap', 1, ['hosts' => $s['hosts'], 'test_user' => $testUser]);
        Response::json(['ok' => $ok, 'steps' => $steps, 'elapsed_ms' => (int) ((microtime(true) - $t) * 1000)]);
    }
}
