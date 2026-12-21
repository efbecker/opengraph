<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Tls\Certificate;
use OpenGraph\Tls\CertificateError;

/**
 * Admin → "Domínio & HTTPS" (Super Admin only).
 *
 * The certificate and its key are validated here and kept in tls_certificates (the key
 * encrypted with APP_KEY). PHP runs as www-data without exec(), so it never touches
 * Apache: it drops a request file in OG_STATE_DIR/tls-request/, which the root agent
 * (bin/tls-agent.php, started by opengraph-tls.path) validates again and applies,
 * reporting the result in OG_STATE_DIR/tls-status.json.
 *
 * An upload is stored as 'pending' and only becomes 'active' once the agent reports
 * that Apache accepted it; if Apache refuses it, the previous certificate stays.
 */
final class TlsController extends Controller
{
    private const KEY_PURPOSE = 'tls-key';
    private const MAX_PENDING = 5;

    public function status(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        Response::json($this->state($req));
    }

    public function upload(Request $req): void
    {
        $u = $this->guard($req);
        $cert = self::file('certificate', 'Certificado', true);
        $key = self::file('private_key', 'Chave privada', true);
        $chain = self::file('chain', 'Cadeia intermediária', false);
        try {
            $p = Certificate::prepare($this->str($req, 'domain', 255, true, 'domínio'), (string) $cert, (string) $key, $chain);
        } catch (CertificateError $e) {
            throw new HttpException(422, $e->getMessage());
        }
        $id = $this->newId();
        $db = $this->db();
        $db->transaction(function () use ($db, $p, $id, $u): void {
            $db->run("DELETE FROM tls_certificates WHERE state = 'pending'");
            $db->run(
                "INSERT INTO tls_certificates (state, domain, fullchain_pem, key_enc, fingerprint, info, request_id, uploaded_by, uploaded_by_email)
                 VALUES ('pending', :d, :c, :k, :f, CAST(:i AS jsonb), :r, :u, :e)",
                ['d' => $p['domain'], 'c' => $p['fullchain'], 'k' => $this->crypto()->encrypt($p['key'], self::KEY_PURPOSE, $p['domain']),
                 'f' => $p['info']['fingerprint_sha256'], 'i' => json_encode($p['info'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                 'r' => $id, 'u' => (int) $u['id'], 'e' => (string) $u['email']]
            );
        });
        $this->submit($id, $u, ['action' => 'apply', 'domain' => $p['domain'], 'fullchain' => $p['fullchain'], 'key' => $p['key']]);
        Audit::log($req, (int) $u['id'], 'tls.upload', 'tls', $p['domain'], [
            'issuer' => $p['info']['issuer'], 'not_after' => substr((string) $p['info']['not_after'], 0, 10), 'fingerprint' => $p['info']['fingerprint_sha256'],
        ]);
        Response::json(['ok' => true, 'request_id' => $id, 'domain' => $p['domain']]);
    }

    /** "Aplicar novamente": writes the saved certificate to Apache again. */
    public function reapply(Request $req): void
    {
        $u = $this->guard($req);
        $row = $this->active() ?? throw new HttpException(404, 'Nenhum certificado salvo.');
        $id = $this->newId();
        $this->submit($id, $u, ['action' => 'apply', 'domain' => $row['domain'], 'fullchain' => $row['fullchain_pem'], 'key' => $this->key($row)]);
        Audit::log($req, (int) $u['id'], 'tls.apply', 'tls', $row['domain']);
        Response::json(['ok' => true, 'request_id' => $id, 'domain' => $row['domain']]);
    }

    /** Removes the certificate: Apache goes back to the configuration of the installation. */
    public function remove(Request $req): void
    {
        $u = $this->guard($req);
        $row = $this->active();
        $id = $this->newId();
        $this->db()->run("DELETE FROM tls_certificates WHERE state = 'pending'");
        if ($row) {
            $this->db()->run('UPDATE tls_certificates SET remove_request_id = :r WHERE id = :id', ['r' => $id, 'id' => $row['id']]);
        }
        $this->submit($id, $u, ['action' => 'remove']);
        Audit::log($req, (int) $u['id'], 'tls.remove', 'tls', $row['domain'] ?? null);
        Response::json(['ok' => true, 'request_id' => $id]);
    }

    // ------------------------------------------------------------------ state

    /** @return array<string,mixed> */
    private function state(Request $req): array
    {
        $agent = self::readStatus();
        $this->reconcile($agent);
        $active = $this->active();
        $pending = $this->db()->one("SELECT domain, created_at FROM tls_certificates WHERE state = 'pending'");
        $applied = $agent['applied'] ?? null;
        $cert = null;
        if ($active) {
            $info = json_decode((string) $active['info'], true) ?: [];
            $info = Certificate::describe((string) $active['fullchain_pem']) + $info; // fresh days_left
            $cert = $info + [
                'domain' => $active['domain'],
                'uploaded_by' => $active['uploaded_by_email'],
                'uploaded_at' => $active['created_at'],
                'applied_at' => $active['applied_at'],
                'removing' => $active['remove_request_id'] !== null,
            ];
        }
        $release = json_decode((string) @file_get_contents(OG_STATE_DIR . '/release.json'), true) ?: [];
        return [
            'available' => self::available(),
            'behind_proxy' => !empty($release['behind_proxy']),
            'agent' => $agent ? [
                'generated_at' => $agent['generated_at'] ?? null,
                'https_listening' => (bool) ($agent['https_listening'] ?? false),
                'supported' => (bool) ($agent['supported'] ?? false),
                'unsupported_reason' => $agent['unsupported_reason'] ?? null,
                'applied' => $applied ? ['domain' => $applied['domain'] ?? null, 'fingerprint' => $applied['fingerprint'] ?? null, 'at' => $applied['at'] ?? null] : null,
                'results' => $agent['results'] ?? [],
            ] : null,
            'certificate' => $cert,
            'in_sync' => $cert ? ($applied && ($applied['fingerprint'] ?? '') === $cert['fingerprint_sha256'] && ($applied['domain'] ?? '') === $cert['domain']) : null,
            'pending' => $pending,
            'pending_requests' => count(self::pending()),
            'current_host' => strtolower(explode(':', (string) ($req->server['HTTP_HOST'] ?? ''))[0]),
            'current_https' => !empty($req->server['HTTPS']) && $req->server['HTTPS'] !== 'off',
        ];
    }

    /**
     * Applies the agent's answers to the database: a pending upload becomes the active
     * certificate once Apache accepted it (or is dropped if Apache refused it), and a
     * removal deletes the active row once Apache is back to the base configuration.
     *
     * @param array<string,mixed>|null $agent
     */
    private function reconcile(?array $agent): void
    {
        $results = [];
        foreach (($agent['results'] ?? []) as $r) {
            if (is_array($r) && isset($r['id'])) {
                $results[(string) $r['id']] = $r;
            }
        }
        if (!$results) {
            return;
        }
        $db = $this->db();
        $pending = $db->one("SELECT id, request_id FROM tls_certificates WHERE state = 'pending'");
        if ($pending && isset($results[(string) $pending['request_id']])) {
            $ok = !empty($results[(string) $pending['request_id']]['ok']);
            $db->transaction(function () use ($db, $pending, $ok): void {
                if ($ok) {
                    $db->run("DELETE FROM tls_certificates WHERE state = 'active'");
                    $db->run("UPDATE tls_certificates SET state = 'active', applied_at = now() WHERE id = :id", ['id' => $pending['id']]);
                } else {
                    $db->run('DELETE FROM tls_certificates WHERE id = :id', ['id' => $pending['id']]);
                }
            });
        }
        $active = $db->one("SELECT id, remove_request_id FROM tls_certificates WHERE state = 'active' AND remove_request_id IS NOT NULL");
        if ($active && isset($results[(string) $active['remove_request_id']])) {
            if (!empty($results[(string) $active['remove_request_id']]['ok'])) {
                $db->run('DELETE FROM tls_certificates WHERE id = :id', ['id' => $active['id']]);
            } else {
                $db->run('UPDATE tls_certificates SET remove_request_id = NULL WHERE id = :id', ['id' => $active['id']]);
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function active(): ?array
    {
        return $this->db()->one("SELECT * FROM tls_certificates WHERE state = 'active'");
    }

    /** @param array<string,mixed> $row */
    private function key(array $row): string
    {
        try {
            return $this->crypto()->decrypt((string) $row['key_enc'], self::KEY_PURPOSE, (string) $row['domain']);
        } catch (\Throwable) {
            throw new HttpException(409, 'Não foi possível ler a chave privada salva (a APP_KEY do .env mudou?). Envie o certificado de novo.');
        }
    }

    /** Decrypted active certificate, for bin/tls-export.php. @return array{domain:string,fullchain:string,key:string}|null */
    public static function exportActive(): ?array
    {
        $c = new self();
        $row = $c->active();
        return $row ? ['domain' => (string) $row['domain'], 'fullchain' => (string) $row['fullchain_pem'], 'key' => $c->key($row)] : null;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string,mixed> */
    private function guard(Request $req): array
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        if (!self::available()) {
            throw new HttpException(409, 'O envio de certificado pelo painel ainda não está instalado neste servidor. Rode o install.sh atualizado (curl … | sudo bash).');
        }
        if (count(self::pending()) >= self::MAX_PENDING) {
            throw new HttpException(429, 'Há pedidos aguardando o serviço do servidor. Aguarde alguns segundos.');
        }
        return $u;
    }

    private static function file(string $field, string $label, bool $required): ?string
    {
        $f = $_FILES[$field] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? null) || (int) $f['error'] === UPLOAD_ERR_NO_FILE) {
            if ($required) {
                throw new HttpException(422, "Selecione o arquivo: $label.", ['field' => $field]);
            }
            return null;
        }
        $err = (int) $f['error'];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int) $f['size'] > Certificate::MAX_FILE_BYTES) {
            throw new HttpException(413, "$label: arquivo grande demais para um certificado.", ['field' => $field]);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new HttpException(400, "$label: falha no envio do arquivo (código $err).", ['field' => $field]);
        }
        $data = (string) file_get_contents((string) $f['tmp_name'], false, null, 0, Certificate::MAX_FILE_BYTES + 1);
        if ($data === '' && $required) {
            throw new HttpException(422, "$label: arquivo vazio.", ['field' => $field]);
        }
        return $data === '' ? null : $data;
    }

    private function newId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** @param array<string,mixed> $u @param array<string,mixed> $data */
    private function submit(string $id, array $u, array $data): void
    {
        $dir = self::requestDir();
        $data += ['by' => (string) $u['email'], 'at' => gmdate('c')];
        $tmp = "$dir/.tmp-$id";
        $old = umask(0077);
        // Written under a temporary name and renamed, so the agent never sees half a file.
        $ok = @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && @rename($tmp, "$dir/$id.json");
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            throw new HttpException(500, "Não foi possível registrar o pedido em $dir (permissões).");
        }
    }

    private static function requestDir(): string
    {
        return OG_STATE_DIR . '/tls-request';
    }

    private static function available(): bool
    {
        $dir = self::requestDir();
        return @is_dir($dir) && @is_writable($dir);
    }

    /** @return list<string> */
    private static function pending(): array
    {
        $files = @glob(self::requestDir() . '/*.json') ?: [];
        return array_values(array_filter(array_map(fn ($f) => basename($f, '.json'), $files), fn ($id) => (bool) preg_match('/^[a-f0-9]{16}$/', $id)));
    }

    /** @return array<string,mixed>|null */
    private static function readStatus(): ?array
    {
        $path = OG_STATE_DIR . '/tls-status.json';
        if (!@is_file($path)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }
}
