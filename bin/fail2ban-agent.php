<?php
declare(strict_types=1);

/**
 * Fail2Ban agent for Admin → "Fail2Ban".
 *
 * Runs as ROOT, from:
 *   - opengraph-fail2ban.path  when the panel (PHP, www-data) drops a request file in
 *     STATE_DIR/fail2ban-request/ (ban, unban, whitelist, refresh);
 *   - opengraph-fail2ban.timer every minute, to expire timed manual bans and refresh
 *     the status shown in the panel.
 *
 * Writes STATE_DIR/fail2ban-status.json (0644). The web server cannot talk to
 * fail2ban (it runs unprivileged, without exec()), so this is the only bridge.
 *
 * Trust boundary: request files are written by www-data. Every field is validated
 * here against strict allowlists (IP/CIDR syntax, known jail names, fixed durations)
 * and passed to fail2ban-client through escapeshellarg(); free text (reason, author)
 * is only stored in JSON, never reaches a command line. Like host-status.php this
 * script reads nothing else from config/ or storage/.
 *
 *   sudo php /var/www/opengraph/bin/fail2ban-agent.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "Execute como root.\n");
    exit(1);
}
putenv('LC_ALL=C');

const MANUAL_JAIL = 'opengraph-manual';
const DURATIONS = [600, 3600, 21600, 86400, 604800, 2592000, 0]; // 0 = permanent
const MAX_REQUESTS = 50;
const MAX_BANNED_LISTED = 2000;
const IGNORE_FILE = '/etc/fail2ban/jail.d/opengraph-ignoreip.local';
const DEFAULT_IGNORE = ['127.0.0.1/8', '::1'];

$stateDir = getenv('OPENGRAPH_STATE_DIR') ?: '/var/lib/opengraph';
$reqDir = "$stateDir/fail2ban-request";
$statusFile = "$stateDir/fail2ban-status.json";
$adminFile = "$stateDir/fail2ban-admin.json"; // root-owned: manual bans + whitelist

// Local time zone of the server (fail2ban prints ban times in local time).
$tz = 'UTC';
if (is_link('/etc/localtime') && preg_match('#zoneinfo/(.+)$#', (string) readlink('/etc/localtime'), $m)) {
    $tz = $m[1];
} elseif (is_readable('/etc/timezone')) {
    $tz = trim((string) file_get_contents('/etc/timezone')) ?: 'UTC';
}
if (!@date_default_timezone_set($tz)) {
    date_default_timezone_set('UTC');
}

$lock = fopen('/run/opengraph-fail2ban.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    exit(0);
}

/** Runs a fixed command line; returns [exitCode, output]. */
function run(string $cmd): array
{
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    return [$code, trim(implode("\n", $out))];
}

function f2b(string ...$args): array
{
    return run('timeout 20 fail2ban-client ' . implode(' ', array_map('escapeshellarg', $args)));
}

/** Normalised IP, or null. */
function normIp(string $ip): ?string
{
    $ip = trim($ip);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return null;
    }
    return inet_ntop((string) inet_pton($ip)) ?: null;
}

/** Normalised IP or CIDR (a.b.c.d/nn, v6/nnn), or null. */
function normCidr(string $v): ?string
{
    $v = trim($v);
    if (!str_contains($v, '/')) {
        return normIp($v);
    }
    [$ip, $bits] = explode('/', $v, 2);
    $ip = normIp($ip);
    if ($ip === null || !preg_match('/^\d{1,3}$/', $bits)) {
        return null;
    }
    $max = str_contains($ip, ':') ? 128 : 32;
    $bits = (int) $bits;
    return $bits >= 0 && $bits <= $max ? "$ip/$bits" : null;
}

function inCidr(string $ip, string $cidr): bool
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

function cleanText(mixed $v, int $max): string
{
    $s = is_scalar($v) ? (string) $v : '';
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}

function writeJson(string $file, array $data): void
{
    $dir = dirname($file);
    $tmp = tempnam($dir, '.' . basename($file) . '.');
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    chmod($tmp, 0644);
    rename($tmp, $file);
}

// ------------------------------------------------------------------ state
$admin = is_file($adminFile) && !is_link($adminFile) ? json_decode((string) file_get_contents($adminFile), true) : null;
$admin = is_array($admin) ? $admin : [];
$admin += ['manual' => [], 'whitelist' => [], 'results' => []];

$installed = run('command -v fail2ban-client')[0] === 0;
$active = $installed && run('systemctl is-active --quiet fail2ban')[0] === 0;

/** @return list<string> */
function jails(): array
{
    [$code, $st] = f2b('status');
    if ($code !== 0 || !preg_match('/Jail list:\s*(.*)$/m', $st, $m)) {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $m[1])), fn ($j) => preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $j)));
}
$jails = $active ? jails() : [];

function whitelisted(string $ip, array $admin): bool
{
    foreach (array_merge(DEFAULT_IGNORE, array_column($admin['whitelist'], 'ip')) as $c) {
        if (inCidr($ip, $c)) {
            return true;
        }
    }
    return false;
}

function writeIgnoreFile(array $admin): void
{
    $list = array_merge(DEFAULT_IGNORE, array_column($admin['whitelist'], 'ip'));
    $body = "# Gerado pelo OpenGraph (Administração → Fail2Ban). Não edite: o painel regrava este arquivo.\n"
        . "[DEFAULT]\nignoreip = " . implode(' ', $list) . "\n";
    $tmp = IGNORE_FILE . '.tmp';
    if (@file_put_contents($tmp, $body) !== false) {
        chmod($tmp, 0644);
        rename($tmp, IGNORE_FILE);
    }
}

// ------------------------------------------------------------------ requests
$results = [];
$files = is_dir($reqDir) ? (glob("$reqDir/*.json") ?: []) : [];
sort($files);
foreach (array_slice($files, 0, MAX_REQUESTS) as $file) {
    $id = basename($file, '.json');
    $raw = null;
    if (preg_match('/^[a-f0-9]{16}$/', $id) && is_file($file) && !is_link($file) && filesize($file) <= 4096) {
        $raw = file_get_contents($file, false, null, 0, 4096);
    }
    @unlink($file); // never follows symlinks
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        continue;
    }
    $r = is_string($raw) ? json_decode($raw, true) : null;
    $res = ['id' => $id, 'ok' => false, 'message' => 'Pedido inválido.', 'at' => gmdate('c')];
    if (!is_array($r)) {
        $results[] = $res;
        continue;
    }
    $action = (string) ($r['action'] ?? '');
    $by = cleanText($r['by'] ?? '', 190);
    if ($action !== 'refresh' && !$active) {
        $res['message'] = 'O fail2ban não está em execução no servidor.';
        $results[] = $res;
        continue;
    }

    switch ($action) {
        case 'refresh':
            $res = ['ok' => true, 'message' => 'Status atualizado.'] + $res;
            break;

        case 'ban':
            $ip = normIp((string) ($r['ip'] ?? ''));
            $dur = is_int($r['duration'] ?? null) ? $r['duration'] : -1;
            if ($ip === null) {
                $res['message'] = 'Endereço IP inválido.';
            } elseif (!in_array($dur, DURATIONS, true)) {
                $res['message'] = 'Duração inválida.';
            } elseif (!in_array(MANUAL_JAIL, $jails, true)) {
                $res['message'] = 'O jail de bloqueio manual (' . MANUAL_JAIL . ') não está ativo. Rode o install.sh atualizado com --fail2ban.';
            } elseif (whitelisted($ip, $admin)) {
                $res['message'] = "$ip está na whitelist: remova-o da whitelist antes de bloquear.";
            } else {
                [$code, $out] = f2b('set', MANUAL_JAIL, 'banip', $ip);
                if ($code === 0) {
                    $admin['manual'][$ip] = [
                        'reason' => cleanText($r['reason'] ?? '', 120) ?: 'Bloqueio administrativo manual',
                        'by' => $by, 'banned_at' => gmdate('c'), 'duration' => $dur,
                        'expires_at' => $dur > 0 ? gmdate('c', time() + $dur) : null,
                    ];
                    $res = ['ok' => true, 'message' => "$ip bloqueado."] + $res;
                } else {
                    $res['message'] = 'fail2ban-client recusou o bloqueio: ' . mb_substr($out, 0, 200);
                }
            }
            break;

        case 'unban':
            $ip = normIp((string) ($r['ip'] ?? ''));
            $jail = (string) ($r['jail'] ?? '');
            if ($ip === null) {
                $res['message'] = 'Endereço IP inválido.';
            } elseif ($jail !== '*' && !in_array($jail, $jails, true)) {
                $res['message'] = 'Jail desconhecido.';
            } else {
                [$code, $out] = $jail === '*' ? f2b('unban', $ip) : f2b('set', $jail, 'unbanip', $ip);
                if ($code === 0) {
                    if ($jail === '*' || $jail === MANUAL_JAIL) {
                        unset($admin['manual'][$ip]);
                    }
                    $res = ['ok' => true, 'message' => "$ip desbloqueado" . ($jail === '*' ? '' : " ($jail)") . '.'] + $res;
                } else {
                    $res['message'] = 'fail2ban-client recusou o desbloqueio: ' . mb_substr($out, 0, 200);
                }
            }
            break;

        case 'whitelist_add':
            $cidr = normCidr((string) ($r['ip'] ?? ''));
            if ($cidr === null) {
                $res['message'] = 'Endereço IP ou rede (CIDR) inválido.';
            } elseif (count($admin['whitelist']) >= 200) {
                $res['message'] = 'Whitelist cheia (200 entradas).';
            } else {
                $admin['whitelist'] = array_values(array_filter($admin['whitelist'], fn ($w) => $w['ip'] !== $cidr));
                $admin['whitelist'][] = ['ip' => $cidr, 'note' => cleanText($r['note'] ?? '', 120), 'by' => $by, 'at' => gmdate('c')];
                writeIgnoreFile($admin);
                foreach ($jails as $j) {
                    f2b('set', $j, 'addignoreip', $cidr);
                }
                if (!str_contains($cidr, '/')) {
                    f2b('unban', $cidr); // a whitelisted address must not stay blocked
                    unset($admin['manual'][$cidr]);
                }
                $res = ['ok' => true, 'message' => "$cidr adicionado à whitelist."] + $res;
            }
            break;

        case 'whitelist_remove':
            $cidr = normCidr((string) ($r['ip'] ?? ''));
            $before = count($admin['whitelist']);
            $admin['whitelist'] = array_values(array_filter($admin['whitelist'], fn ($w) => $w['ip'] !== $cidr));
            if ($cidr === null || count($admin['whitelist']) === $before) {
                $res['message'] = 'Entrada não encontrada na whitelist.';
            } else {
                writeIgnoreFile($admin);
                foreach ($jails as $j) {
                    f2b('set', $j, 'delignoreip', $cidr);
                }
                $res = ['ok' => true, 'message' => "$cidr removido da whitelist."] + $res;
            }
            break;

        default:
            $res['message'] = 'Ação desconhecida.';
    }
    $results[] = $res;
}

// ------------------------------------------------------------------ expire timed manual bans
if ($active && in_array(MANUAL_JAIL, $jails, true)) {
    foreach ($admin['manual'] as $ip => $m) {
        if (!empty($m['expires_at']) && strtotime((string) $m['expires_at']) <= time()) {
            f2b('set', MANUAL_JAIL, 'unbanip', (string) $ip);
            unset($admin['manual'][$ip]);
        }
    }
}

// ------------------------------------------------------------------ collect status
$status = [
    'generated_at' => gmdate('c'),
    'version' => 1,
    'installed' => $installed,
    'active' => $active,
    'fail2ban_version' => null,
    'manual_jail' => MANUAL_JAIL,
    'manual_jail_active' => in_array(MANUAL_JAIL, $jails, true),
    'jails' => [],
    'banned' => [],
    'whitelist' => $admin['whitelist'],
    'default_ignore' => DEFAULT_IGNORE,
    'durations' => DURATIONS,
];
if ($installed) {
    [$c, $v] = f2b('version');
    if ($c === 0 && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $v, $m)) {
        $status['fail2ban_version'] = $m[1];
    }
}

// Ban counts / failures from fail2ban's own database, when PDO SQLite is available.
$dbInfo = [];
if ($active && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    [$c, $dbfile] = f2b('get', 'dbfile');
    $dbfile = trim((string) preg_replace('/^.*?(\/\S+)\s*$/s', '$1', $dbfile));
    if ($c === 0 && str_starts_with($dbfile, '/') && is_file($dbfile)) {
        try {
            $pdo = new PDO('sqlite:file:' . $dbfile . '?mode=ro', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 2000');
            foreach ($pdo->query('SELECT jail, ip, bancount, data FROM bips') ?: [] as $row) {
                $d = json_decode((string) $row['data'], true);
                $dbInfo[$row['jail'] . '|' . $row['ip']] = ['bancount' => (int) $row['bancount'], 'failures' => (int) ($d['failures'] ?? 0)];
            }
        } catch (\Throwable) {
            // older fail2ban (no bips table) or locked database: counts are optional
        }
    }
}

$listed = 0;
$now = time();
$seenManual = [];
foreach ($jails as $jail) {
    [, $js] = f2b('status', $jail);
    $num = fn (string $label) => preg_match('/' . $label . ':\s*(\d+)/', $js, $m) ? (int) $m[1] : 0;
    $status['jails'][$jail] = [
        'currently_failed' => $num('Currently failed'),
        'total_failed' => $num('Total failed'),
        'currently_banned' => $num('Currently banned'),
        'total_banned' => $num('Total banned'),
    ];
    [$c, $bl] = f2b('get', $jail, 'banip', '--with-time');
    $lines = $c === 0 ? explode("\n", $bl) : [];
    if ($c !== 0 && preg_match('/Banned IP list:\s*(.*)$/m', $js, $m)) {
        $lines = preg_split('/\s+/', trim($m[1])) ?: []; // fail2ban < 0.11: no --with-time
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $listed >= MAX_BANNED_LISTED) {
            continue;
        }
        // 203.0.113.7 	2026-12-17 22:52:05 + 3600 = 2026-12-17 23:52:05
        $ip = preg_split('/\s+/', $line)[0];
        $ip = normIp($ip);
        if ($ip === null) {
            continue;
        }
        $bannedAt = $expires = null;
        $bantime = null;
        if (preg_match('/(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\s*\+\s*(-?\d+)\s*=\s*(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)?/', $line, $m)) {
            $bannedAt = gmdate('c', (int) strtotime($m[1]));
            $bantime = (int) $m[2];
            $expires = $bantime < 0 || empty($m[3]) ? null : gmdate('c', (int) strtotime($m[3]));
        }
        $row = [
            'ip' => $ip, 'jail' => $jail, 'banned_at' => $bannedAt, 'expires_at' => $expires,
            'permanent' => $bantime !== null && $bantime < 0,
            'reason' => null, 'by' => null, 'manual' => false,
        ] + ($dbInfo["$jail|$ip"] ?? ['bancount' => null, 'failures' => null]);
        if ($jail === MANUAL_JAIL && isset($admin['manual'][$ip])) {
            $mm = $admin['manual'][$ip];
            $seenManual[$ip] = true;
            $row = array_merge($row, [
                'reason' => $mm['reason'] ?? null, 'by' => $mm['by'] ?? null, 'manual' => true,
                'banned_at' => $mm['banned_at'] ?? $bannedAt, 'expires_at' => $mm['expires_at'] ?? null,
                'permanent' => empty($mm['expires_at']),
            ]);
        } elseif ($jail === MANUAL_JAIL) {
            $row['manual'] = true;
        }
        $status['banned'][] = $row;
        $listed++;
    }
}
// Manual bans removed outside the panel (fail2ban-client, restart without DB…): forget them.
if ($active && in_array(MANUAL_JAIL, $jails, true)) {
    $admin['manual'] = array_intersect_key($admin['manual'], $seenManual);
}
usort($status['banned'], fn ($a, $b) => strcmp((string) $b['banned_at'], (string) $a['banned_at']));
$status['truncated'] = $listed >= MAX_BANNED_LISTED;

$admin['results'] = array_slice(array_merge($results, $admin['results']), 0, 50);
$status['results'] = $admin['results'];

writeJson($adminFile, $admin);
chmod($adminFile, 0600);
writeJson($statusFile, $status);
if ($results) {
    foreach ($results as $r) {
        echo "fail2ban-agent: {$r['id']} " . ($r['ok'] ? 'ok' : 'erro') . ": {$r['message']}\n";
    }
}
