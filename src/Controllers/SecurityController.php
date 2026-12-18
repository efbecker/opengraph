<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\TwoFactor;
use OpenGraph\Core\Audit;
use OpenGraph\Core\Env;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Setup\Migrator;

/**
 * Admin → "Segurança e Atualizações" (Super Admin only).
 *
 * The web server runs unprivileged and must not run apt or read system state, so
 * host facts (pending Debian updates, fail2ban, firewall, backups…) come from JSON
 * files written by root timers installed by install.sh into OG_STATE_DIR.
 */
final class SecurityController extends Controller
{
    private const GITHUB_CACHE_TTL = 3600;
    private const HOST_STATUS_STALE = 26 * 3600;
    /** PHP branches: end of security support (php.net/supported-versions). */
    private const PHP_EOL = ['8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'];
    private const DISABLED_EXPECTED = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];

    /** @var list<array<string,string>> */
    private array $checks = [];

    // ------------------------------------------------------------------ status

    public function status(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $host = self::readState('host-status.json');
        $backup = self::readState('backup-status.json');
        $release = self::readState('release.json');

        $this->checkApp($req);
        $this->checkTransport($req);
        $this->checkAccounts();
        $this->checkPhp();
        $this->checkHost($host);
        $this->checkBackup($backup, $host);

        $order = ['crit' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        usort($this->checks, fn ($a, $b) => $order[$a['level']] <=> $order[$b['level']]);
        $count = array_count_values(array_column($this->checks, 'level'));

        Response::json([
            'summary' => ['crit' => $count['crit'] ?? 0, 'warn' => $count['warn'] ?? 0, 'ok' => $count['ok'] ?? 0, 'info' => $count['info'] ?? 0],
            'checks' => $this->checks,
            'versions' => $this->versions($host, $release),
            'release' => $release,
            'host' => $host ? [
                'generated_at' => $host['generated_at'] ?? null,
                'updates' => $host['apt']['upgradable'] ?? [],
                'apt_checked_at' => $host['apt']['lists_updated_at'] ?? null,
                'listening' => $host['listening'] ?? [],
                'fail2ban' => $host['fail2ban'] ?? null,
            ] : null,
            'backup' => $backup,
            'settings' => TwoFactor::settings(),
            'update_command' => self::updateCommand($release),
        ]);
    }

    public function saveSettings(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        if (!TwoFactor::settings()['available']) {
            throw new HttpException(503, 'Aplique a migration 0004 em /setup antes de alterar a política.');
        }
        $admins = $this->bool($req, 'require_2fa_admins', true);
        $viewers = $this->bool($req, 'require_2fa_viewers', false);
        $this->db()->run(
            'UPDATE security_settings SET require_2fa_admins = :a, require_2fa_viewers = :v, updated_by = :u, updated_at = now() WHERE id = 1',
            ['a' => $admins, 'v' => $viewers, 'u' => $u['id']]
        );
        TwoFactor::resetCache();
        Audit::log($req, (int) $u['id'], 'security.settings', 'security', 1, ['require_2fa_admins' => $admins, 'require_2fa_viewers' => $viewers]);
        Response::json(['ok' => true]);
    }

    // ------------------------------------------------------------------ update from the panel

    /** Request older than this without the root service picking it up = service missing/stopped. */
    private const UPDATE_PICKUP_TIMEOUT = 120;
    private const UPDATE_MAX_CODE_TRIES = 5;

    /**
     * State of "Atualizar agora": the root runner (opengraph-update.service) writes
     * update-status.json + update.log; this only reads them.
     */
    public function selfUpdateStatus(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Response::json(self::selfUpdateState() + ['has_2fa' => !empty($u['totp_enabled_at'])]);
    }

    /**
     * Asks the root service to run install.sh. PHP can only create the request file:
     * no parameter reaches root. Requires a fresh 2FA code from a Super Admin.
     */
    public function selfUpdate(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $st = self::selfUpdateState();
        if (!$st['available']) {
            throw new HttpException(409, 'A atualização pelo painel ainda não está instalada neste servidor. Rode o comando de atualização no servidor uma vez.');
        }
        if (in_array($st['state'], ['pending', 'running'], true)) {
            throw new HttpException(409, 'Já existe uma atualização em andamento.');
        }
        if (empty($u['totp_enabled_at'])) {
            throw new HttpException(403, 'Ative a verificação em duas etapas na sua conta para atualizar pelo painel.');
        }
        $tries = (int) ($_SESSION['update_code_tries'] ?? 0);
        if ($tries >= self::UPDATE_MAX_CODE_TRIES) {
            throw new HttpException(429, 'Muitas tentativas com código inválido. Saia e entre novamente.');
        }
        $code = preg_replace('/\s+/', '', (string) $req->input('code', '')) ?? '';
        if (!preg_match('/^\d{6}$/', $code) || TwoFactor::make()->verify((int) $u['id'], $code) !== 'totp') {
            $_SESSION['update_code_tries'] = $tries + 1;
            Audit::log($req, (int) $u['id'], 'security.update_denied', 'security', null, ['reason' => 'bad_2fa_code']);
            throw new HttpException(422, 'Código de verificação inválido ou já utilizado.');
        }
        unset($_SESSION['update_code_tries']);

        $dir = OG_STATE_DIR . '/update-request';
        $info = json_encode(['by' => (string) $u['email'], 'at' => gmdate('c')], JSON_UNESCAPED_SLASHES);
        if (@file_put_contents("$dir/requested.json", $info . "\n", LOCK_EX) === false
            || @file_put_contents("$dir/update.request", gmdate('c') . "\n") === false) {
            throw new HttpException(500, "Não foi possível registrar o pedido em $dir (permissões).");
        }
        Audit::log($req, (int) $u['id'], 'security.update_requested', 'security', null, ['from' => self::readState('release.json')['commit'] ?? null]);
        Response::json(['ok' => true] + self::selfUpdateState());
    }

    /** @return array<string,mixed> */
    private static function selfUpdateState(): array
    {
        $status = self::readState('update-status.json');
        $dir = OG_STATE_DIR . '/update-request';
        $available = $status !== null && !empty($status['web_update']) && @is_dir($dir) && @is_writable($dir);
        $requested = @is_file("$dir/requested.json") ? json_decode((string) @file_get_contents("$dir/requested.json"), true) : null;
        $pendingSince = @is_file("$dir/update.request") ? (int) @filemtime("$dir/update.request") : 0;
        $state = (string) ($status['state'] ?? 'idle');
        if ($pendingSince > 0 && $state !== 'running') {
            $state = 'pending';
        }
        $log = '';
        $logFile = OG_STATE_DIR . '/update.log';
        if (@is_file($logFile) && @is_readable($logFile)) {
            $size = (int) @filesize($logFile);
            $fh = @fopen($logFile, 'rb');
            if ($fh) {
                if ($size > 65536) {
                    fseek($fh, -65536, SEEK_END);
                }
                $log = (string) stream_get_contents($fh);
                fclose($fh);
                // Strip terminal colours/cursor codes printed by install.sh.
                $log = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]|\r/', '', $log);
                $log = mb_convert_encoding($log, 'UTF-8', 'UTF-8');
            }
        }
        return [
            'available' => $available,
            'state' => $state,
            'stuck' => $state === 'pending' && time() - $pendingSince > self::UPDATE_PICKUP_TIMEOUT,
            'pending_since' => $pendingSince ?: null,
            'started_at' => $status['started_at'] ?? null ?: null,
            'finished_at' => $status['finished_at'] ?? null ?: null,
            'exit_code' => $status['exit_code'] ?? null,
            'from_commit' => $status['from_commit'] ?? null ?: null,
            'to_commit' => $status['to_commit'] ?? null ?: null,
            'message' => $status['message'] ?? null,
            'requested_by' => is_array($requested) ? ($requested['by'] ?? null) : null,
            'requested_at' => is_array($requested) ? ($requested['at'] ?? null) : null,
            'log' => $log,
        ];
    }

    // ------------------------------------------------------------------ updates (GitHub)

    public function updates(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $release = self::readState('release.json') ?? [];
        $repo = (string) ($release['repo'] ?? 'efbecker/opengraph');
        $ref = (string) ($release['ref'] ?? 'main');
        $installed = (string) ($release['commit'] ?? '');
        if (!preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $repo) || !preg_match('#^[A-Za-z0-9._/-]+$#', $ref)) {
            throw new HttpException(422, 'release.json inválido.');
        }
        if (!preg_match('/^[0-9a-f]{40}$/', $installed)) {
            $installed = '';
        }
        $cacheFile = OG_ROOT . '/storage/cache/github-' . hash('sha256', "$repo@$ref@$installed") . '.json';
        $force = ($req->query['refresh'] ?? '') === '1';
        $cached = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
        $age = is_array($cached) ? time() - (int) ($cached['checked_at'] ?? 0) : PHP_INT_MAX;
        // Refresh at most once a minute even when forced (GitHub allows 60 req/h per IP).
        if (is_array($cached) && ($age < self::GITHUB_CACHE_TTL && !$force || $age < 60)) {
            Response::json($cached + ['cached' => true]);
        }

        $out = ['repo' => $repo, 'ref' => $ref, 'installed' => $installed ?: null, 'checked_at' => time()];
        try {
            if ($installed !== '') {
                $cmp = self::github("/repos/$repo/compare/$installed...$ref");
                $commits = array_reverse(array_slice($cmp['commits'] ?? [], -30));
                $out += [
                    'status' => (string) ($cmp['status'] ?? ''),           // identical | ahead | behind | diverged
                    'behind_by' => (int) ($cmp['ahead_by'] ?? 0),          // commits on $ref missing here
                    'latest' => $commits[0]['sha'] ?? $installed,
                    'commits' => array_map(fn ($c) => [
                        'sha' => substr((string) $c['sha'], 0, 7),
                        'date' => $c['commit']['committer']['date'] ?? null,
                        'message' => mb_substr(strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: '', 0, 200),
                        'url' => (string) ($c['html_url'] ?? ''),
                    ], $commits),
                ];
            } else {
                $c = self::github("/repos/$repo/commits/$ref");
                $out += [
                    'status' => 'unknown', 'behind_by' => null, 'latest' => (string) ($c['sha'] ?? ''),
                    'commits' => [[
                        'sha' => substr((string) ($c['sha'] ?? ''), 0, 7),
                        'date' => $c['commit']['committer']['date'] ?? null,
                        'message' => mb_substr(strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: '', 0, 200),
                        'url' => (string) ($c['html_url'] ?? ''),
                    ]],
                ];
            }
        } catch (\RuntimeException $e) {
            Response::json($out + ['error' => $e->getMessage()]);
        }
        $dir = dirname($cacheFile);
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            @file_put_contents($cacheFile, json_encode($out), LOCK_EX);
        }
        Response::json($out + ['cached' => false]);
    }

    /** @return array<string,mixed> */
    private static function github(string $path): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Extensão php-curl ausente.');
        }
        $ch = curl_init('https://api.github.com' . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
            CURLOPT_USERAGENT => 'OpenGraph-update-check',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('Sem acesso ao GitHub a partir do servidor: ' . $err);
        }
        $data = json_decode((string) $body, true);
        if ($code !== 200 || !is_array($data)) {
            $msg = is_array($data) ? (string) ($data['message'] ?? '') : '';
            throw new \RuntimeException("GitHub respondeu HTTP $code" . ($msg !== '' ? ": $msg" : '') . '.');
        }
        return $data;
    }

    // ------------------------------------------------------------------ checks

    private function add(string $level, string $area, string $title, string $detail = '', string $fix = ''): void
    {
        $this->checks[] = compact('level', 'area', 'title', 'detail', 'fix');
    }

    private function checkApp(Request $req): void
    {
        try {
            $pending = array_values(array_filter((new Migrator($this->db()))->status(), fn ($m) => !$m['applied']));
            $pending
                ? $this->add('crit', 'Aplicação', count($pending) . ' migration(s) de banco pendente(s)', implode(', ', array_column($pending, 'file')), 'Abra /setup (Manutenção) e clique em "Aplicar pendentes", ou rode: sudo -u www-data php ' . OG_ROOT . '/bin/migrate.php')
                : $this->add('ok', 'Aplicação', 'Banco de dados com todas as migrations aplicadas');
        } catch (\Throwable $e) {
            $this->add('warn', 'Aplicação', 'Não foi possível ler o status das migrations', $e->getMessage());
        }

        Env::bool('APP_DEBUG')
            ? $this->add('warn', 'Aplicação', 'Modo debug ligado (APP_DEBUG=true)', 'Mensagens de erro internas são exibidas aos usuários.', 'Edite config/.env e defina APP_DEBUG="false".')
            : $this->add('ok', 'Aplicação', 'Modo debug desligado');

        $perms = @fileperms(OG_ENV_FILE);
        if ($perms !== false) {
            $mode = $perms & 0777;
            ($mode & 0007)
                ? $this->add('crit', 'Aplicação', sprintf('config/.env legível por qualquer usuário do servidor (modo %o)', $mode), 'Contém APP_KEY e a senha do banco.', 'sudo chmod 0640 ' . OG_ENV_FILE . ' && sudo chown www-data:www-data ' . OG_ENV_FILE)
                : $this->add('ok', 'Aplicação', sprintf('config/.env protegido (modo %o)', $mode));
        }
        if (is_file(OG_ROOT . '/config/setup.token')) {
            $this->add('warn', 'Aplicação', 'Token de instalação ainda existe', 'config/setup.token sobrou de uma instalação anterior.', 'sudo rm ' . OG_ROOT . '/config/setup.token');
        }
        if (is_writable(OG_ROOT . '/src') || is_writable(OG_ROOT . '/public/index.php')) {
            $this->add('crit', 'Aplicação', 'O código da aplicação pode ser alterado pelo servidor web', 'Se alguém explorar uma falha, poderia gravar código PHP.', 'Rode o install.sh de novo: ele restaura dono root e modo somente leitura.');
        } else {
            $this->add('ok', 'Aplicação', 'Código da aplicação somente leitura para o servidor web');
        }
        if (!Env::bool('SESSION_SECURE', true)) {
            $this->add('warn', 'Aplicação', 'Cookie de sessão sem a flag Secure (SESSION_SECURE=false)', '', 'Defina SESSION_SECURE="true" em config/.env.');
        }
    }

    private function checkTransport(Request $req): void
    {
        $https = !empty($req->server['HTTPS']) && $req->server['HTTPS'] !== 'off';
        $originTls = ($req->server['OG_ORIGIN_TLS'] ?? '0') === '1';
        $viaProxy = !empty($req->server['OG_PROXY_PEER']);
        $proxyMode = trim((string) ($req->server['OG_TRUSTED_PROXIES'] ?? '')) !== '';
        $restricted = ($req->server['OG_ORIGIN_RESTRICTED'] ?? '') === '1';
        $cf = !empty($req->server['HTTP_CF_RAY']) || !empty($req->server['HTTP_CF_VISITOR']);

        if (!$https) {
            $this->add('crit', 'Rede e TLS', 'Acesso sem HTTPS', 'Senhas e cookies trafegam em texto claro nesta conexão.', 'Publique o OpenGraph só por HTTPS (Cloudflare ou certificado próprio).');
        } elseif ($viaProxy && !$originTls) {
            $this->add('warn', 'Rede e TLS', ($cf ? 'Cloudflare em modo SSL "Flexible"' : 'Proxy reverso fala com o servidor em HTTP'),
                'O navegador usa HTTPS até o proxy, mas o trecho proxy → servidor (internet, roteador/NAT) vai em HTTP sem criptografia e sem autenticação do servidor.',
                'Use Cloudflare "Full (strict)" com Origin Certificate: gere o certificado em SSL/TLS → Origin Server, salve em /etc/ssl/opengraph/, rode o install.sh com --behind-proxy --cert … --key …, libere a porta 443 no roteador e mude o modo para Full (strict).');
        } else {
            $this->add('ok', 'Rede e TLS', $viaProxy ? 'HTTPS de ponta a ponta (proxy → servidor também em TLS)' : 'Conexão HTTPS');
        }
        if ($proxyMode) {
            $restricted
                ? $this->add('ok', 'Rede e TLS', 'Servidor só aceita conexões vindas do proxy (Cloudflare)')
                : $this->add('warn', 'Rede e TLS', 'Servidor aceita acesso direto pelo IP, contornando a Cloudflare',
                    'Quem descobrir o IP público pula o WAF, o rate limiting e a proteção DDoS da Cloudflare.',
                    'Rode o install.sh com --restrict-origin (e --allow-cidr "192.168.0.0/24" se as TVs acessam pela rede local).');
        }
        if ($https && !$viaProxy && $proxyMode && $restricted) {
            $this->add('info', 'Rede e TLS', 'Você está acessando diretamente (sem passar pelo proxy)', 'Permitido pela lista --allow-cidr.');
        }

        $sslmode = strtolower((string) Env::get('DB_SSLMODE', 'prefer'));
        $dbHost = (string) Env::get('DB_HOST', '');
        $local = $dbHost === '' || $dbHost[0] === '/' || in_array($dbHost, ['localhost', '127.0.0.1', '::1'], true);
        if (!$local && in_array($sslmode, ['disable', 'allow', 'prefer'], true)) {
            $this->add('warn', 'Rede e TLS', "Conexão com o PostgreSQL remoto ($dbHost) sem TLS obrigatório (sslmode=$sslmode)", '', 'Defina DB_SSLMODE="require" (ou verify-full) em config/.env.');
        } elseif (!$local) {
            $this->add('ok', 'Rede e TLS', "PostgreSQL remoto com TLS (sslmode=$sslmode)");
        }
    }

    private function checkAccounts(): void
    {
        $s = TwoFactor::settings();
        if (!$s['available']) {
            $this->add('crit', 'Contas', 'Verificação em duas etapas indisponível', 'A migration 0004 ainda não foi aplicada.', 'Aplique as migrations pendentes em /setup.');
            return;
        }
        $defaultPw = $this->db()->all(
            "SELECT email FROM users WHERE is_active AND (to_jsonb(users) ->> 'must_change_password')::boolean IS TRUE ORDER BY email"
        );
        if ($defaultPw) {
            $this->add('crit', 'Contas', 'Senha do primeiro acesso ainda não foi trocada', implode(', ', array_column($defaultPw, 'email')),
                'Entre com essa conta e troque a senha (o OpenGraph pede a troca no primeiro login). A senha está em /root/opengraph-first-access.txt.');
        }
        $noMfa = $this->db()->all(
            "SELECT email, role, COALESCE((to_jsonb(users) ->> 'require_2fa')::boolean, false) AS req FROM users
              WHERE is_active AND role IN ('super_admin', 'client_admin') AND totp_enabled_at IS NULL ORDER BY role, email"
        );
        if ($noMfa) {
            $list = implode(', ', array_map(fn ($r) => $r['email'] . ($r['role'] === 'super_admin' ? ' (Super Admin)' : ''), $noMfa));
            $pending = $s['require_2fa_admins'] || !in_array(false, array_map(fn ($r) => (bool) $r['req'], $noMfa), true);
            $this->add('warn', 'Contas', count($noMfa) . ' administrador(es) sem verificação em duas etapas', $list,
                $pending ? 'O 2FA já é obrigatório para eles: configuram no próximo login.'
                    : 'Recomendado: cada administrador ativa em Segurança da conta, ou marque "Exigir 2FA" no cadastro do usuário.');
        } else {
            $this->add('ok', 'Contas', 'Todos os administradores usam verificação em duas etapas');
        }
        $s['require_2fa_admins']
            ? $this->add('ok', 'Contas', '2FA obrigatório para administradores')
            : $this->add('info', 'Contas', '2FA opcional para administradores', 'O 2FA pode ser exigido por usuário (Usuários → Editar → "Exigir verificação em duas etapas") ou para todo o perfil abaixo.');
        $ldap = \OpenGraph\Auth\Ldap::settings();
        if (!empty($ldap['enabled'])) {
            if (($ldap['encryption'] ?? '') === 'none') {
                $this->add('crit', 'Contas', 'Login do Active Directory sem criptografia', 'As senhas do Windows trafegam em texto claro até o controlador de domínio.', 'Use LDAPS (636) ou STARTTLS em Administração → Active Directory.');
            } elseif (empty($ldap['verify_tls'])) {
                $this->add('warn', 'Contas', 'Certificado do Active Directory não é validado', '', 'Instale a CA interna no servidor (update-ca-certificates) e marque "Validar o certificado".');
            } else {
                $this->add('ok', 'Contas', 'Login do Active Directory com TLS validado');
            }
        }

        $supers = (int) $this->db()->scalar("SELECT count(*) FROM users WHERE is_active AND role = 'super_admin'");
        if ($supers > 3) {
            $this->add('info', 'Contas', "$supers contas Super Admin ativas", 'Quanto menos contas com acesso total, menor a superfície de ataque.');
        }
        $stale = (int) $this->db()->scalar(
            "SELECT count(*) FROM users WHERE is_active AND role <> 'noc_viewer' AND COALESCE(last_login_at, created_at) < now() - interval '90 days'"
        );
        if ($stale) {
            $this->add('info', 'Contas', "$stale administrador(es) sem login há mais de 90 dias", '', 'Desative contas que não são mais usadas.');
        }
        $f = $this->db()->one(
            "SELECT count(*) AS n, count(DISTINCT ip) AS ips FROM login_attempts WHERE NOT success AND created_at > now() - interval '24 hours'"
        );
        $n = (int) ($f['n'] ?? 0);
        $this->add($n >= 50 ? 'warn' : 'info', 'Contas', "$n falha(s) de login nas últimas 24 h", (int) ($f['ips'] ?? 0) . ' IP(s) distintos. Contas são travadas após 5 falhas e IPs após 20 (15 min).',
            $n >= 50 ? 'Veja a aba Auditoria. Atrás da Cloudflare, crie uma regra de Rate Limiting para /api/auth/login.' : '');
    }

    private function checkPhp(): void
    {
        $bad = [];
        if (filter_var(ini_get('expose_php'), FILTER_VALIDATE_BOOLEAN)) {
            $bad[] = 'expose_php=On';
        }
        if (filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) && !Env::bool('APP_DEBUG')) {
            $bad[] = 'display_errors=On';
        }
        if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            $bad[] = 'allow_url_fopen=On';
        }
        $bad
            ? $this->add('warn', 'PHP', 'Configuração do PHP-FPM fora do recomendado', implode(', ', $bad), 'Rode o install.sh de novo (grava /etc/php/*/fpm/conf.d/90-opengraph.ini).')
            : $this->add('ok', 'PHP', 'expose_php, display_errors e allow_url_fopen desligados');

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $missing = array_diff(self::DISABLED_EXPECTED, $disabled);
        $missing
            ? $this->add('warn', 'PHP', 'Funções de execução de comandos habilitadas no PHP-FPM', implode(', ', $missing), 'Rode o install.sh atualizado: ele define disable_functions e open_basedir.')
            : $this->add('ok', 'PHP', 'Execução de comandos do sistema bloqueada (disable_functions)');
        ini_get('open_basedir')
            ? $this->add('ok', 'PHP', 'open_basedir restringe o acesso a arquivos', (string) ini_get('open_basedir'))
            : $this->add('info', 'PHP', 'open_basedir não configurado', '', 'Rode o install.sh atualizado.');

        $branch = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $eol = self::PHP_EOL[$branch] ?? null;
        if ($eol !== null && strtotime($eol) < time()) {
            $this->add('crit', 'PHP', "PHP $branch sem suporte de segurança desde $eol", '', 'Atualize o Debian para uma versão com PHP suportado.');
        } elseif ($eol !== null) {
            $this->add('ok', 'PHP', 'PHP ' . PHP_VERSION . " com suporte de segurança até $eol");
        }
    }

    private function checkHost(?array $h): void
    {
        if ($h === null) {
            $this->add('warn', 'Servidor', 'Status do servidor indisponível', 'O agente que coleta atualizações do Debian, firewall e fail2ban não está instalado.', 'Rode o install.sh atualizado (instala o timer opengraph-host-status).');
            return;
        }
        $age = time() - (int) strtotime((string) ($h['generated_at'] ?? '1970-01-01'));
        if ($age > self::HOST_STATUS_STALE) {
            $this->add('warn', 'Servidor', 'Status do servidor desatualizado', 'Última coleta há ' . intdiv($age, 3600) . ' h.', 'sudo systemctl status opengraph-host-status.timer');
        }
        $up = $h['apt']['upgradable'] ?? [];
        $sec = array_values(array_filter($up, fn ($p) => !empty($p['security'])));
        if ($sec) {
            $this->add('crit', 'Servidor', count($sec) . ' atualização(ões) de SEGURANÇA do Debian pendente(s)', implode(', ', array_map(fn ($p) => $p['name'], array_slice($sec, 0, 15))) . (count($sec) > 15 ? '…' : ''), 'sudo apt update && sudo apt upgrade');
        } elseif (isset($h['apt'])) {
            $this->add('ok', 'Servidor', 'Nenhuma atualização de segurança do Debian pendente');
        }
        if (count($up) > count($sec)) {
            $this->add('info', 'Servidor', (count($up) - count($sec)) . ' outra(s) atualização(ões) disponível(is)', '', 'sudo apt update && sudo apt upgrade');
        }
        if (!empty($h['reboot_required'])) {
            $this->add('warn', 'Servidor', 'Reinicialização pendente', 'Kernel ou bibliotecas atualizados só valem após reiniciar: ' . implode(', ', array_slice((array) ($h['reboot_packages'] ?? []), 0, 8)), 'Agende: sudo systemctl reboot');
        }
        empty($h['unattended_upgrades']['enabled'])
            ? $this->add('warn', 'Servidor', 'Atualizações automáticas de segurança desligadas', '', 'Rode o install.sh com --auto-updates (ou --harden).')
            : $this->add('ok', 'Servidor', 'Atualizações automáticas de segurança ligadas (unattended-upgrades)');

        $f2b = $h['fail2ban'] ?? null;
        if (empty($f2b['active'])) {
            $this->add('warn', 'Servidor', 'fail2ban não está ativo', 'Sem bloqueio automático de força bruta no SSH.', 'Rode o install.sh com --fail2ban (ou --harden).');
        } else {
            $jails = $f2b['jails'] ?? [];
            $this->add('ok', 'Servidor', 'fail2ban ativo', implode(', ', array_map(fn ($j, $n) => "$n: " . (int) ($j['banned'] ?? 0) . ' banido(s)', $jails, array_keys($jails))));
        }
        $fw = $h['firewall'] ?? [];
        if (empty($fw['active'])) {
            $this->add('warn', 'Servidor', 'Nenhum firewall ativo no servidor', 'Toda porta aberta fica exposta a quem alcança o servidor.', 'Libere só o necessário (ex.: ufw allow 80,443/tcp e SSH apenas da rede interna).');
        } else {
            $this->add('ok', 'Servidor', 'Firewall ativo (' . ($fw['kind'] ?? '?') . ')');
        }
        $exposed = array_values(array_filter($h['listening'] ?? [], fn ($l) => !empty($l['public']) && in_array((int) $l['port'], [5432, 3306, 6379, 10050, 10051, 11211, 9200], true)));
        if ($exposed) {
            $this->add('warn', 'Servidor', 'Serviços internos escutando em todas as interfaces', implode(', ', array_map(fn ($l) => $l['process'] . ':' . $l['port'], $exposed)), 'Limite ao localhost (listen_addresses) ou bloqueie no firewall.');
        }
        $ssh = $h['ssh'] ?? [];
        if (($ssh['permitrootlogin'] ?? '') === 'yes') {
            $this->add('warn', 'Servidor', 'SSH permite login direto como root com senha', '', 'Em /etc/ssh/sshd_config.d/: PermitRootLogin prohibit-password (ou no).');
        }
        if (($ssh['passwordauthentication'] ?? '') === 'yes') {
            $this->add('info', 'Servidor', 'SSH aceita login por senha', 'Chaves SSH são bem mais resistentes a força bruta.', 'Depois de configurar sua chave: PasswordAuthentication no.');
        }
    }

    private function checkBackup(?array $b, ?array $h): void
    {
        // Application backups (Admin → Backup).
        try {
            $cfg = $this->db()->one('SELECT enabled FROM backup_settings WHERE id = 1');
            $app = $this->db()->one("SELECT created_at, verify_status, extract(epoch FROM now() - created_at)::bigint AS age
                                       FROM backups WHERE status = 'ok' AND kind IN ('manual', 'scheduled') ORDER BY id DESC LIMIT 1");
            $failed = $this->db()->one("SELECT message FROM backups WHERE kind = 'scheduled' ORDER BY id DESC LIMIT 1");
            if (!$cfg || !$cfg['enabled']) {
                $this->add('warn', 'Backup', 'Backup automático da aplicação desligado', '', 'Ative em Administração → Backup.');
            } elseif (!$app) {
                $this->add('warn', 'Backup', 'Nenhum backup da aplicação ainda', '', 'Administração → Backup → "Rodar backup agora".');
            } elseif ((int) $app['age'] > 8 * 86400) {
                $this->add('crit', 'Backup', 'Último backup da aplicação tem mais de 8 dias', (string) ($failed['message'] ?? ''), 'Veja o histórico em Administração → Backup e: systemctl status opengraph-app-backup.timer');
            } elseif ($app['verify_status'] === 'failed') {
                $this->add('crit', 'Backup', 'O último backup da aplicação falhou na verificação', '', 'Administração → Backup.');
            } else {
                $this->add('ok', 'Backup', 'Backup da aplicação em dia' . ($app['verify_status'] === 'ok' ? ' e verificado' : ''), 'Último: ' . substr((string) $app['created_at'], 0, 16));
            }
        } catch (\PDOException) {
            // migration 0005 pending: reported by the migrations check
        }

        if ($b === null || empty($b['enabled'])) {
            $this->add('info', 'Backup', 'Backup completo do PostgreSQL (pg_dump) não configurado', 'Recomendado além do backup da aplicação: inclui a APP_KEY e roda como root.', 'Rode o install.sh com --backup (ou --harden) e copie /var/backups/opengraph para fora do servidor.');
            return;
        }
        $last = isset($b['last_success_at']) ? (int) strtotime((string) $b['last_success_at']) : 0;
        if (!empty($b['last_error']) && (int) strtotime((string) ($b['last_run_at'] ?? '')) > $last) {
            $this->add('crit', 'Backup', 'Último backup falhou', (string) $b['last_error'], 'sudo systemctl start opengraph-backup.service && journalctl -u opengraph-backup -n 50');
        } elseif ($last === 0 || time() - $last > 36 * 3600) {
            $this->add('crit', 'Backup', 'Nenhum backup bem-sucedido nas últimas 36 h', '', 'journalctl -u opengraph-backup -n 50');
        } else {
            $this->add('ok', 'Backup', 'Backup diário em dia', sprintf('%s · %s · retenção de %d dias', (string) ($b['last_file'] ?? ''), self::bytes((int) ($b['last_size'] ?? 0)), (int) ($b['keep_days'] ?? 0)));
        }
        $this->add('info', 'Backup', 'Guarde uma cópia fora do servidor', 'Os arquivos ficam em ' . ($b['dir'] ?? '/var/backups/opengraph') . '. A cópia do config/.env (APP_KEY) é indispensável: sem ela os segredos do Zabbix/SMTP e o 2FA não podem ser lidos.');
    }

    // ------------------------------------------------------------------ versions

    /** @return list<array{name:string,version:string,note?:string}> */
    private function versions(?array $host, ?array $release): array
    {
        $commit = (string) ($release['commit'] ?? '');
        $v = [['name' => 'OpenGraph', 'version' => OG_VERSION . ($commit !== '' ? ' (' . substr($commit, 0, 7) . ')' : ''),
            'note' => isset($release['installed_at']) ? 'instalado em ' . $release['installed_at'] : 'release.json ausente']];
        $v[] = ['name' => 'PHP', 'version' => PHP_VERSION . ' (' . PHP_SAPI . ')'];
        try {
            $v[] = ['name' => 'PostgreSQL (servidor)', 'version' => (string) $this->db()->scalar('SHOW server_version')];
        } catch (\Throwable) {
        }
        foreach (($host['packages'] ?? []) as $name => $ver) {
            $v[] = ['name' => (string) $name, 'version' => (string) $ver];
        }
        if (!empty($host['os'])) {
            $v[] = ['name' => 'Sistema', 'version' => (string) $host['os'], 'note' => 'kernel ' . ($host['kernel'] ?? '?')];
        }
        $v[] = ['name' => 'OpenSSL (PHP)', 'version' => OPENSSL_VERSION_TEXT];
        if (class_exists(\Composer\InstalledVersions::class)) {
            foreach (['phpseclib/phpseclib', 'paragonie/constant_time_encoding'] as $pkg) {
                if (\Composer\InstalledVersions::isInstalled($pkg)) {
                    $v[] = ['name' => $pkg, 'version' => (string) \Composer\InstalledVersions::getPrettyVersion($pkg)];
                }
            }
        }
        $vendor = json_decode((string) @file_get_contents(OG_ROOT . '/public/assets/vendor/VERSIONS.json'), true);
        foreach (is_array($vendor) ? $vendor : [] as $name => $ver) {
            $v[] = ['name' => "$name (frontend)", 'version' => (string) $ver];
        }
        return $v;
    }

    private static function updateCommand(?array $release): string
    {
        $repo = (string) ($release['repo'] ?? 'efbecker/opengraph');
        $repo = preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $repo) ? $repo : 'efbecker/opengraph';
        return "curl -fsSL https://raw.githubusercontent.com/$repo/main/install.sh | sudo bash";
    }

    /** @return array<string,mixed>|null */
    private static function readState(string $file): ?array
    {
        $path = OG_STATE_DIR . '/' . $file;
        if (!@is_file($path)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    private static function bytes(int $n): string
    {
        $u = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $f = (float) $n;
        while ($f >= 1024 && $i < 3) {
            $f /= 1024;
            $i++;
        }
        return round($f, 1) . ' ' . $u[$i];
    }
}
