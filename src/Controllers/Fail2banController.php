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
 * Admin → "Fail2Ban" (Super Admin only).
 *
 * PHP runs as www-data without exec(), so it never talks to fail2ban directly: it
 * reads OG_STATE_DIR/fail2ban-status.json and drops request files in
 * OG_STATE_DIR/fail2ban-request/, which the root agent (bin/fail2ban-agent.php,
 * started by opengraph-fail2ban.path) validates again and applies.
 */
final class Fail2banController extends Controller
{
    private const DURATIONS = [600, 3600, 21600, 86400, 604800, 2592000, 0];
    private const MAX_PENDING = 30;
    /** Status older than this while the timer runs every minute = agent stopped. */
    private const STALE_AFTER = 300;

    public function status(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        $st = self::readStatus();
        $myIp = $req->ip();
        $whitelist = $st['whitelist'] ?? [];
        $matched = null;
        foreach (array_merge(array_map(fn ($c) => ['ip' => $c], $st['default_ignore'] ?? []), $whitelist) as $w) {
            if (self::inCidr($myIp, (string) $w['ip'])) {
                $matched = $w['ip'];
                break;
            }
        }
        $age = $st ? time() - (int) strtotime((string) ($st['generated_at'] ?? '1970-01-01')) : null;
        Response::json([
            'available' => self::available(),
            'status' => $st,
            'stale' => $age !== null && $age > self::STALE_AFTER,
            'age' => $age,
            'pending' => self::pending(),
            'my_ip' => $myIp,
            'my_ip_whitelisted' => $matched,
            'behind_proxy' => trim((string) ($req->server['OG_TRUSTED_PROXIES'] ?? '')) !== '' || !empty($req->server['OG_PROXY_PEER']),
        ]);
    }

    public function ban(Request $req): void
    {
        $u = $this->guard($req);
        $ip = self::normIp($this->str($req, 'ip', 64, true, 'endereço IP'));
        if ($ip === null) {
            throw new HttpException(422, 'Endereço IP inválido.', ['field' => 'ip']);
        }
        $duration = $this->int($req, 'duration', 3600);
        if (!in_array($duration, self::DURATIONS, true)) {
            throw new HttpException(422, 'Duração inválida.', ['field' => 'duration']);
        }
        if ($ip === self::normIp($req->ip())) {
            throw new HttpException(422, 'Esse é o seu próprio endereço IP: bloqueá-lo tiraria você do servidor.', ['field' => 'ip']);
        }
        $server = self::normIp((string) ($req->server['SERVER_ADDR'] ?? ''));
        if ($ip === $server || self::inCidr($ip, '127.0.0.0/8') || $ip === '::1') {
            throw new HttpException(422, 'Não é possível bloquear o próprio servidor.', ['field' => 'ip']);
        }
        if (!empty($req->server['OG_PROXY_PEER']) && $ip === self::normIp((string) $req->server['OG_PROXY_PEER'])) {
            throw new HttpException(422, 'Esse IP é do proxy (Cloudflare) pelo qual o site é acessado: bloqueá-lo derrubaria o acesso de todos.', ['field' => 'ip']);
        }
        $reason = $this->str($req, 'reason', 120, false) ?: 'Bloqueio administrativo manual';
        $id = $this->submit($u, ['action' => 'ban', 'ip' => $ip, 'duration' => $duration, 'reason' => $reason]);
        Audit::log($req, (int) $u['id'], 'fail2ban.ban', 'fail2ban', $ip, ['duration' => $duration, 'reason' => $reason]);
        Response::json(['ok' => true, 'request_id' => $id]);
    }

    public function unban(Request $req): void
    {
        $u = $this->guard($req);
        $ip = self::normIp($this->str($req, 'ip', 64, true, 'endereço IP'));
        $jail = $this->str($req, 'jail', 64, false) ?: '*';
        if ($ip === null) {
            throw new HttpException(422, 'Endereço IP inválido.');
        }
        if ($jail !== '*' && !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $jail)) {
            throw new HttpException(422, 'Jail inválido.');
        }
        $id = $this->submit($u, ['action' => 'unban', 'ip' => $ip, 'jail' => $jail]);
        Audit::log($req, (int) $u['id'], 'fail2ban.unban', 'fail2ban', $ip, ['jail' => $jail]);
        Response::json(['ok' => true, 'request_id' => $id]);
    }

    public function whitelistAdd(Request $req): void
    {
        $u = $this->guard($req);
        $raw = $this->str($req, 'ip', 64, false);
        $cidr = self::normCidr($raw !== '' ? $raw : $req->ip());
        if ($cidr === null) {
            throw new HttpException(422, 'Endereço IP ou rede (CIDR) inválido.', ['field' => 'ip']);
        }
        if (str_contains($cidr, '/') && (int) explode('/', $cidr)[1] < (str_contains($cidr, ':') ? 32 : 8)) {
            throw new HttpException(422, 'Rede grande demais para a whitelist.', ['field' => 'ip']);
        }
        $note = $this->str($req, 'note', 120, false) ?: ($raw === '' ? 'IP de ' . $u['email'] : '');
        $id = $this->submit($u, ['action' => 'whitelist_add', 'ip' => $cidr, 'note' => $note]);
        Audit::log($req, (int) $u['id'], 'fail2ban.whitelist_add', 'fail2ban', $cidr, ['note' => $note]);
        Response::json(['ok' => true, 'request_id' => $id, 'ip' => $cidr]);
    }

    public function whitelistRemove(Request $req): void
    {
        $u = $this->guard($req);
        $cidr = self::normCidr($this->str($req, 'ip', 64, true, 'endereço IP'));
        if ($cidr === null) {
            throw new HttpException(422, 'Endereço IP ou rede (CIDR) inválido.');
        }
        $id = $this->submit($u, ['action' => 'whitelist_remove', 'ip' => $cidr]);
        Audit::log($req, (int) $u['id'], 'fail2ban.whitelist_remove', 'fail2ban', $cidr);
        Response::json(['ok' => true, 'request_id' => $id]);
    }

    public function refresh(Request $req): void
    {
        $u = $this->guard($req);
        Response::json(['ok' => true, 'request_id' => $this->submit($u, ['action' => 'refresh'])]);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string,mixed> */
    private function guard(Request $req): array
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        if (!self::available()) {
            throw new HttpException(409, 'O gerenciamento do fail2ban pelo painel não está instalado neste servidor. Rode o install.sh atualizado com --fail2ban (ou --harden).');
        }
        if (count(self::pending()) >= self::MAX_PENDING) {
            throw new HttpException(429, 'Muitos pedidos aguardando o serviço do servidor. Aguarde alguns segundos.');
        }
        return $u;
    }

    /** @param array<string,mixed> $data */
    private function submit(array $u, array $data): string
    {
        $id = bin2hex(random_bytes(8));
        $dir = self::requestDir();
        $data += ['by' => (string) $u['email'], 'at' => gmdate('c')];
        $tmp = "$dir/.tmp-$id";
        // Written under a temporary name and renamed, so the agent never sees half a file.
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false
            || !@rename($tmp, "$dir/$id.json")) {
            @unlink($tmp);
            throw new HttpException(500, "Não foi possível registrar o pedido em $dir (permissões).");
        }
        return $id;
    }

    private static function requestDir(): string
    {
        return OG_STATE_DIR . '/fail2ban-request';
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
        return array_values(array_filter(array_map(fn ($f) => basename($f, '.json'), $files), fn ($id) => preg_match('/^[a-f0-9]{16}$/', $id)));
    }

    /** @return array<string,mixed>|null */
    private static function readStatus(): ?array
    {
        $path = OG_STATE_DIR . '/fail2ban-status.json';
        if (!@is_file($path)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    private static function normIp(string $ip): ?string
    {
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        return inet_ntop((string) inet_pton($ip)) ?: null;
    }

    private static function normCidr(string $v): ?string
    {
        $v = trim($v);
        if (!str_contains($v, '/')) {
            return self::normIp($v);
        }
        [$ip, $bits] = explode('/', $v, 2);
        $ip = self::normIp($ip);
        if ($ip === null || !preg_match('/^\d{1,3}$/', $bits)) {
            return null;
        }
        $bits = (int) $bits;
        return $bits <= (str_contains($ip, ':') ? 128 : 32) ? "$ip/$bits" : null;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
