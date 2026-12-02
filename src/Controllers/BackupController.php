<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Backup\BackupPasswordRequired;
use OpenGraph\Backup\BackupService;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;

/**
 * Admin → Backup (Super Admin only).
 */
final class BackupController extends Controller
{
    private function svc(): BackupService
    {
        try {
            $this->db()->scalar('SELECT 1 FROM backup_settings LIMIT 1');
        } catch (\PDOException) {
            throw new HttpException(503, 'Atualização do banco pendente (migration 0005). Aplique as migrations em /setup.');
        }
        return BackupService::make();
    }

    public function index(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $svc = $this->svc();
        $svc->applyRetention();
        $state = rtrim(OG_STATE_DIR, '/');
        $dumpStatus = self::json("$state/backup-status.json");
        $dumpHistory = self::json("$state/backup-history.json");
        Response::json([
            'settings' => $svc->settings(),
            'history' => $svc->history(),
            'server_dump' => $dumpStatus,
            'server_dumps' => is_array($dumpHistory) ? array_slice(array_reverse($dumpHistory), 0, 30) : [],
            'live_counts' => $svc->liveCounts(),
            'dir' => OG_ROOT . '/storage/backups',
            'timezone' => date_default_timezone_get(),
            'max_upload' => self::maxUpload(),
        ]);
    }

    public function saveSettings(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $this->svc();
        $freq = (string) $req->input('frequency', 'daily');
        if (!in_array($freq, ['hourly', 'daily', 'weekly'], true)) {
            throw new HttpException(422, 'Frequência inválida.');
        }
        $runAt = (string) $req->input('run_at', '02:00');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $runAt)) {
            throw new HttpException(422, 'Horário inválido (HH:MM).');
        }
        $params = [
            'e' => $this->bool($req, 'enabled', true), 'f' => $freq, 'r' => $runAt,
            'w' => $this->int($req, 'weekday', 0, 0, 6), 'k' => $this->int($req, 'keep_count', 14, 1, 365),
            'v' => $this->bool($req, 'verify_restore', true), 'u' => $u['email'],
        ];
        $sql = 'UPDATE backup_settings SET enabled = :e, frequency = :f, run_at = CAST(:r AS time), weekday = :w, keep_count = :k,
                       verify_restore = :v, updated_by = :u, updated_at = now()';
        $pw = (string) $req->input('password', '');
        if ($pw !== '') {
            if (mb_strlen($pw) < 8) {
                throw new HttpException(422, 'A senha do backup deve ter pelo menos 8 caracteres.');
            }
            $sql .= ', password_enc = :p';
            $params['p'] = $this->crypto()->encrypt($pw, BackupService::PURPOSE);
        } elseif ($this->bool($req, 'clear_password')) {
            $sql .= ', password_enc = NULL';
        }
        $this->db()->run($sql . ' WHERE id = 1', $params);
        Audit::log($req, (int) $u['id'], 'backup.settings', 'backup', 1, ['enabled' => $params['e'], 'frequency' => $freq, 'run_at' => $runAt, 'keep' => $params['k'], 'password_changed' => $pw !== '']);
        Response::json(['ok' => true, 'settings' => BackupService::make()->settings()]);
    }

    public function run(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->svc();
        Session::close();
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            $b = $svc->create('manual', (string) $u['email']);
        } catch (\Throwable $e) {
            Audit::log($req, (int) $u['id'], 'backup.failed', 'backup', null, ['error' => $e->getMessage()]);
            throw new HttpException(500, 'Falha no backup: ' . $e->getMessage());
        }
        Audit::log($req, (int) $u['id'], 'backup.create', 'backup', $b['id'], ['file' => $b['filename'], 'verify' => $b['verify_status']]);
        Response::json(['ok' => true, 'backup' => $b]);
    }

    public function verify(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->svc();
        $id = $req->intParam('id');
        $pw = (string) $req->input('password', '');
        Session::close();
        @set_time_limit(0);
        try {
            $b = $svc->verify($id, $pw !== '' ? $pw : null);
        } catch (BackupPasswordRequired $e) {
            throw new HttpException(422, $e->getMessage(), ['password_required' => true]);
        } catch (\OutOfBoundsException $e) {
            throw new HttpException(404, $e->getMessage());
        }
        Audit::log($req, (int) $u['id'], 'backup.verify', 'backup', $id, ['result' => $b['verify_status']]);
        Response::json(['ok' => true, 'backup' => $b]);
    }

    public function download(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        $svc = $this->svc();
        try {
            $b = $svc->get($req->intParam('id'));
        } catch (\OutOfBoundsException $e) {
            throw new HttpException(404, $e->getMessage());
        }
        $path = $svc->path($b);
        if ($b['status'] !== 'ok' || !is_file($path)) {
            throw new HttpException(404, 'Arquivo não disponível.');
        }
        Audit::log($req, (int) $u['id'], 'backup.download', 'backup', $b['id']);
        Session::close();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public function delete(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->svc();
        $id = $req->intParam('id');
        try {
            $svc->delete($id);
        } catch (\OutOfBoundsException $e) {
            throw new HttpException(404, $e->getMessage());
        }
        Audit::log($req, (int) $u['id'], 'backup.delete', 'backup', $id);
        Response::json(['ok' => true]);
    }

    public function restore(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->svc();
        if ((string) $req->input('confirm', '') !== 'RESTAURAR') {
            throw new HttpException(422, 'Digite RESTAURAR para confirmar.');
        }
        try {
            $b = $svc->get($req->intParam('id'));
        } catch (\OutOfBoundsException $e) {
            throw new HttpException(404, $e->getMessage());
        }
        if ($b['status'] !== 'ok' || !is_file($svc->path($b))) {
            throw new HttpException(404, 'Arquivo do backup não está disponível.');
        }
        $this->doRestore($req, $u, $svc, $svc->path($b), (string) $req->input('password', ''), (int) $b['id']);
    }

    /** Upload of a .ogbak file; optionally restores it right away. */
    public function upload(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $svc = $this->svc();
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
            throw new HttpException(422, in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Arquivo maior que o limite de upload (' . self::maxUpload() . '). Copie para o servidor e use bin/app-backup.php restore.'
                : 'Selecione o arquivo de backup (.ogbak).');
        }
        try {
            $b = $svc->adoptUpload((string) $f['tmp_name'], (string) ($f['name'] ?? 'backup.ogbak'), (string) $u['email']);
        } catch (\RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        Audit::log($req, (int) $u['id'], 'backup.upload', 'backup', $b['id'], ['size' => $b['size_bytes']]);
        if ((string) $req->input('confirm', '') !== 'RESTAURAR') {
            Response::json(['ok' => true, 'backup' => $b]);
        }
        $this->doRestore($req, $u, $svc, $svc->path($b), (string) $req->input('password', ''), (int) $b['id']);
    }

    private function doRestore(Request $req, array $u, BackupService $svc, string $path, string $pw, int $id): never
    {
        Session::close();
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            $r = $svc->restore($path, $pw !== '' ? $pw : null, (string) $u['email']);
        } catch (BackupPasswordRequired $e) {
            throw new HttpException(422, $e->getMessage(), ['password_required' => true]);
        } catch (\Throwable $e) {
            Audit::log($req, (int) $u['id'], 'backup.restore_failed', 'backup', $id, ['error' => $e->getMessage()]);
            throw new HttpException(422, $e->getMessage());
        }
        // The audit table itself was restored: this entry is written after it.
        Audit::log($req, null, 'backup.restore', 'backup', $id, ['by' => $u['email'], 'rows' => $r['rows'], 'safety_backup' => $r['safety_id']]);
        Response::json(['ok' => true, 'result' => $r]);
    }

    /** @return mixed */
    private static function json(string $file)
    {
        return @is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    }

    private static function maxUpload(): string
    {
        $toBytes = function (string $v): int {
            $n = (int) $v;
            return match (strtoupper(substr(trim($v), -1))) { 'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n };
        };
        $min = min($toBytes((string) ini_get('upload_max_filesize')), $toBytes((string) ini_get('post_max_size')));
        return round($min / 1048576) . ' MB';
    }
}
