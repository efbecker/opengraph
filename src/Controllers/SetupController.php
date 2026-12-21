<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Database;
use OpenGraph\Core\Env;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Setup\LocalDbInstaller;
use OpenGraph\Setup\Migrator;
use OpenGraph\Setup\PostgresProvisioner;
use OpenGraph\Setup\SetupService;

final class SetupController extends Controller
{
    /**
     * When installed, /setup is locked and only reopens for an authenticated Super Admin.
     */
    private function guard(Request $req): void
    {
        if (!Env::isInstalled()) {
            return;
        }
        $u = Auth::user();
        if (!$u) {
            if ($req->isApi()) {
                throw new HttpException(403, 'Instalação já concluída. /setup requer Super Admin.');
            }
            Response::redirect('/login?next=/setup');
        }
        if (!Auth::isSuper($u)) {
            throw new HttpException(403, 'Instalação já concluída. /setup requer Super Admin.');
        }
    }

    public function page(Request $req): void
    {
        $this->guard($req);
        $installed = Env::isInstalled();
        $migrations = [];
        if ($installed) {
            try {
                $migrations = (new Migrator(Database::get()))->status();
            } catch (\Throwable $e) {
                $migrations = [['file' => 'erro: ' . $e->getMessage(), 'applied' => false]];
            }
        }
        $scheme = (!empty($req->server['HTTPS']) && $req->server['HTTPS'] !== 'off') ? 'https' : 'http';
        Response::view('setup', [
            'installed' => $installed,
            'migrations' => $migrations,
            'requirements' => SetupService::requirements(),
            'tokenRequired' => !$installed && SetupService::tokenRequired(),
            'appUrl' => Env::get('APP_URL') ?: $scheme . '://' . ($req->server['HTTP_HOST'] ?? 'localhost'),
            'serverIp' => $req->server['SERVER_ADDR'] ?? '',
            'localDbAvailable' => !$installed && LocalDbInstaller::available(),
            'localDbRunning' => !$installed && LocalDbInstaller::localServerRunning(),
        ]);
    }

    private function checkToken(Request $req): void
    {
        if (!Env::isInstalled() && !SetupService::checkToken((string) $req->input('setup_token', ''))) {
            throw new HttpException(403, 'Token de instalação inválido. Consulte config/setup.token no servidor (exibido pelo install.sh).');
        }
    }

    /** @return array<string,mixed> */
    private function dbFromRequest(Request $req): array
    {
        $db = (array) $req->input('db', []);
        $cfg = [
            'host' => trim((string) ($db['host'] ?? '')),
            'port' => (int) ($db['port'] ?? 5432),
            'name' => trim((string) ($db['name'] ?? '')),
            'user' => trim((string) ($db['user'] ?? '')),
            'password' => (string) ($db['password'] ?? ''),
            'sslmode' => in_array($db['sslmode'] ?? 'prefer', ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'], true) ? ($db['sslmode'] ?? 'prefer') : 'prefer',
        ];
        if ($cfg['host'] === '' || !preg_match('/^[A-Za-z0-9.\-:]+$/', $cfg['host'])) {
            throw new HttpException(422, 'Host do banco inválido.');
        }
        if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $cfg['name']) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $cfg['user'])) {
            throw new HttpException(422, 'Nome do banco/usuário inválido.');
        }
        return $cfg;
    }

    public function testDb(Request $req): void
    {
        $this->guard($req);
        Session::verifyCsrf($req);
        $this->checkToken($req);
        try {
            $info = SetupService::testDatabase($this->dbFromRequest($req));
            Response::json(['ok' => true] + $info);
        } catch (\PDOException $e) {
            Response::json(['ok' => false, 'error' => self::pdoMessage($e)], 422);
        }
    }

    public static function pdoMessage(\PDOException $e): string
    {
        $m = $e->getMessage();
        return preg_replace('/^SQLSTATE\[\w+\] \[\d+\]\s*/', '', $m) ?? $m;
    }

    /**
     * Runs the installation and streams NDJSON log lines in real time:
     * {"level":"step|ok|info|warn|out|error|done","msg":"...","t":...}
     */
    public function run(Request $req): void
    {
        $this->guard($req);
        Session::verifyCsrf($req);
        $this->checkToken($req);
        $body = $req->json();
        $mode = in_array($body['mode'] ?? '', ['provision', 'local'], true) ? (string) $body['mode'] : 'existing';
        if ($mode === 'local' && Env::isInstalled()) {
            throw new HttpException(409, 'A instalação automática do PostgreSQL local só está disponível antes da instalação.');
        }
        $admin = (array) ($body['admin'] ?? []);
        $appUrl = trim((string) ($body['app_url'] ?? ''));
        if (!preg_match('#^https?://[^\s/]+#i', $appUrl)) {
            throw new HttpException(422, 'URL pública do OpenGraph inválida.');
        }
        $tz = (string) ($body['timezone'] ?? 'UTC');
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = 'UTC';
        }
        if (!Env::isInstalled() || !empty($admin['email'])) {
            Auth::validatePasswordStrength((string) ($admin['password'] ?? ''));
        }
        $provisionOpts = null;
        if ($mode === 'provision') {
            try {
                $provisionOpts = PostgresProvisioner::validate((array) ($body['ssh'] ?? []));
            } catch (\InvalidArgumentException $e) {
                throw new HttpException(422, $e->getMessage());
            }
            $db = null;
        } elseif ($mode === 'local') {
            if (!LocalDbInstaller::available()) {
                throw new HttpException(409, 'Instalação do PostgreSQL local indisponível: rode o install.sh novamente neste servidor.');
            }
            $db = null;
        } else {
            $db = $this->dbFromRequest($req);
        }

        // --- streaming response ---------------------------------------------
        Session::close();
        @set_time_limit(0);
        ignore_user_abort(true);
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $t0 = microtime(true);
        $emit = static function (string $level, string $msg, array $extra = []) use ($t0): void {
            echo json_encode(['level' => $level, 'msg' => $msg, 't' => round(microtime(true) - $t0, 1)] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            @flush();
        };
        // Pad to defeat proxy buffering of the first chunk.
        echo str_repeat(' ', 2048) . "\n";
        @flush();

        try {
            if ($mode === 'provision') {
                $emit('info', 'Modo: provisionar novo servidor PostgreSQL via SSH + sudo.');
                $p = new PostgresProvisioner($provisionOpts, $emit);
                $p->run();
                $db = $p->result;
            } elseif ($mode === 'local') {
                $emit('info', 'Modo: instalar PostgreSQL neste servidor (127.0.0.1, acesso só local).');
                $db = (new LocalDbInstaller($emit))->run();
            } else {
                $emit('info', 'Modo: banco local/existente.');
            }
            SetupService::finalize($db, $admin, $appUrl, $tz, $emit);
            $emit('done', 'Pronto! Redirecionando para o login…', ['redirect' => '/login']);
        } catch (\PDOException $e) {
            $emit('error', 'Erro de banco: ' . self::pdoMessage($e));
        } catch (\Throwable $e) {
            error_log('[opengraph] setup failure: ' . $e->getMessage());
            $emit('error', $e->getMessage());
        }
        exit;
    }

    public function migrate(Request $req): void
    {
        if (!Env::isInstalled()) {
            throw new HttpException(409, 'Sistema ainda não instalado.');
        }
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $log = [];
        $applied = (new Migrator(Database::get()))->migrate(function ($m) use (&$log) {
            $log[] = $m;
        });
        \OpenGraph\Core\Audit::log($req, (int) $u['id'], 'setup.migrate', 'system', null, ['applied' => $applied]);
        Response::json(['ok' => true, 'applied' => $applied, 'log' => $log]);
    }

    /** Estado da instalação para a aba Manutenção do admin (Super Admin). */
    public function status(Request $req): void
    {
        if (!Env::isInstalled()) {
            throw new HttpException(409, 'Sistema ainda não instalado.');
        }
        Auth::requireRole($req, 'super_admin');
        try {
            $migrations = (new Migrator(Database::get()))->status();
            $error = null;
        } catch (\Throwable $e) {
            $migrations = [];
            $error = $e->getMessage();
        }
        Response::json([
            'migrations' => $migrations,
            'pending' => count(array_filter($migrations, static fn ($m) => !$m['applied'])),
            'error' => $error,
            'requirements' => SetupService::requirements(),
        ]);
    }

    public function generatePassword(Request $req): void
    {
        $this->guard($req);
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.~';
        $pw = '';
        for ($i = 0; $i < 32; $i++) {
            $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        Response::json(['password' => $pw]);
    }
}
