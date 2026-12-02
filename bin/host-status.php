<?php
declare(strict_types=1);

/**
 * Collects host security facts for Admin → "Segurança e Atualizações".
 *
 * Runs as ROOT from the systemd timer opengraph-host-status.timer (installed by
 * install.sh) because the web server user cannot (and must not) run apt, read the
 * firewall or talk to fail2ban. Writes /var/lib/opengraph/host-status.json (0644).
 *
 *   sudo php /var/www/opengraph/bin/host-status.php [--no-apt-update]
 *
 * Deliberately standalone: it reads nothing from config/ or storage/ (writable by
 * www-data), so a compromised web app cannot influence what root executes.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "Execute como root.\n");
    exit(1);
}
putenv('LC_ALL=C');
putenv('DEBIAN_FRONTEND=noninteractive');
$stateDir = getenv('OPENGRAPH_STATE_DIR') ?: '/var/lib/opengraph';
$noAptUpdate = in_array('--no-apt-update', $argv, true);

/** Runs a fixed command line; returns [exitCode, stdout]. */
function run(string $cmd): array
{
    $out = [];
    $code = 0;
    exec($cmd . ' 2>/dev/null', $out, $code);
    return [$code, implode("\n", $out)];
}

function has(string $bin): bool
{
    return run('command -v ' . escapeshellarg($bin))[0] === 0;
}

$s = ['generated_at' => gmdate('c'), 'version' => 1];

// ------------------------------------------------------------------ OS
$os = @parse_ini_file('/etc/os-release') ?: [];
$s['os'] = (string) ($os['PRETTY_NAME'] ?? php_uname('s'));
$s['kernel'] = php_uname('r');

// ------------------------------------------------------------------ packages
$phpv = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$pkgs = ['apache2', "php$phpv-fpm", 'openssl', 'openssh-server', 'postgresql', 'fail2ban', 'unattended-upgrades', 'linux-image-' . php_uname('r')];
[, $q] = run('dpkg-query -W -f=\'${Package}\t${db:Status-Abbrev}\t${Version}\n\' ' . implode(' ', array_map('escapeshellarg', $pkgs)));
$s['packages'] = [];
foreach (explode("\n", $q) as $line) {
    $p = explode("\t", $line);
    if (count($p) === 3 && str_starts_with($p[1], 'ii')) {
        $s['packages'][$p[0]] = $p[2];
    }
}

// ------------------------------------------------------------------ apt
// Refresh package lists when older than 12 h (unattended-upgrades does it daily when enabled).
$lists = '/var/lib/apt/lists';
$listsAge = PHP_INT_MAX;
foreach (glob("$lists/*_InRelease") ?: [] as $f) {
    $listsAge = min($listsAge, time() - (int) filemtime($f));
}
if (!$noAptUpdate && $listsAge > 12 * 3600) {
    run('timeout 300 apt-get update -qq');
}
$newest = 0;
foreach (glob("$lists/*_InRelease") ?: [] as $f) {
    $newest = max($newest, (int) filemtime($f));
}
$up = [];
[, $l] = run('apt list --upgradable');
foreach (explode("\n", $l) as $line) {
    // pkg/trixie-security,trixie 1.2-3 amd64 [upgradable from: 1.2-2]
    if (preg_match('#^([^/\s]+)/(\S+)\s+(\S+)\s+\S+(?:\s+\[upgradable from:\s+([^\]]+)\])?#', $line, $m)) {
        $up[] = ['name' => $m[1], 'suite' => $m[2], 'candidate' => $m[3], 'current' => $m[4] ?? '', 'security' => str_contains($m[2], '-security')];
    }
}
$s['apt'] = ['upgradable' => $up, 'lists_updated_at' => $newest ? gmdate('c', $newest) : null];
$s['reboot_required'] = is_file('/run/reboot-required') || is_file('/var/run/reboot-required');
$s['reboot_packages'] = array_values(array_filter(array_map('trim', @file('/run/reboot-required.pkgs') ?: [])));

// ------------------------------------------------------------------ unattended-upgrades
$uuEnabled = false;
foreach (glob('/etc/apt/apt.conf.d/*') ?: [] as $f) {
    if (preg_match('/APT::Periodic::Unattended-Upgrade\s+"(\d+)"/', (string) @file_get_contents($f), $m)) {
        $uuEnabled = (int) $m[1] > 0; // later files override earlier ones
    }
}
$uuLog = '/var/log/unattended-upgrades/unattended-upgrades.log';
$s['unattended_upgrades'] = [
    'installed' => isset($s['packages']['unattended-upgrades']),
    'enabled' => $uuEnabled && isset($s['packages']['unattended-upgrades']),
    'last_run' => is_file($uuLog) ? gmdate('c', (int) filemtime($uuLog)) : null,
];

// ------------------------------------------------------------------ fail2ban
$f2b = ['installed' => has('fail2ban-client'), 'active' => false, 'jails' => []];
if ($f2b['installed'] && run('systemctl is-active --quiet fail2ban')[0] === 0) {
    $f2b['active'] = true;
    [, $st] = run('fail2ban-client status');
    if (preg_match('/Jail list:\s*(.+)$/m', $st, $m)) {
        foreach (array_filter(array_map('trim', explode(',', $m[1]))) as $jail) {
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', $jail)) {
                continue;
            }
            [, $js] = run('fail2ban-client status ' . escapeshellarg($jail));
            preg_match('/Currently banned:\s*(\d+)/', $js, $b);
            preg_match('/Total failed:\s*(\d+)/', $js, $t);
            $f2b['jails'][$jail] = ['banned' => (int) ($b[1] ?? 0), 'failed' => (int) ($t[1] ?? 0)];
        }
    }
}
$s['fail2ban'] = $f2b;

// ------------------------------------------------------------------ firewall
$fw = ['active' => false, 'kind' => null];
if (has('ufw') && str_contains(run('ufw status')[1], 'Status: active')) {
    $fw = ['active' => true, 'kind' => 'ufw'];
} elseif (has('nft')) {
    [, $rules] = run('nft list ruleset');
    // A ruleset that only contains fail2ban's own table is not a firewall.
    $real = preg_replace('/table inet f2b-table \{.*?\n\}\n?/s', '', $rules) ?? '';
    if (preg_match('/hook input .* policy drop|\b(drop|reject)\b/', $real)) {
        $fw = ['active' => true, 'kind' => 'nftables'];
    }
}
$s['firewall'] = $fw;

// ------------------------------------------------------------------ listening sockets
$listen = [];
[, $ss] = run('ss -H -ltnp');
foreach (explode("\n", $ss) as $line) {
    $c = preg_split('/\s+/', trim($line));
    if (count($c) < 4) {
        continue;
    }
    $local = $c[3];
    $pos = strrpos($local, ':');
    if ($pos === false) {
        continue;
    }
    $addr = trim(substr($local, 0, $pos), '[]');
    $addr = preg_replace('/%.*$/', '', $addr) ?? $addr;
    $port = (int) substr($local, $pos + 1);
    preg_match('/users:\(\("([^"]+)"/', $line, $pm);
    $public = !in_array($addr, ['127.0.0.1', '::1', 'localhost'], true) && !str_starts_with($addr, '127.');
    $key = ($pm[1] ?? '?') . ":$port:" . ($public ? 1 : 0);
    $listen[$key] = ['process' => $pm[1] ?? '', 'port' => $port, 'address' => $addr, 'public' => $public];
}
usort($listen, fn ($a, $b) => $a['port'] <=> $b['port']);
$s['listening'] = array_values($listen);

// ------------------------------------------------------------------ ssh
if (has('sshd')) {
    [, $t] = run('sshd -T');
    $ssh = [];
    foreach (['permitrootlogin', 'passwordauthentication', 'pubkeyauthentication', 'port'] as $k) {
        if (preg_match('/^' . $k . '\s+(\S+)/m', $t, $m)) {
            $ssh[$k] = strtolower($m[1]);
        }
    }
    $s['ssh'] = $ssh;
}

// ------------------------------------------------------------------ write
if (!is_dir($stateDir)) {
    mkdir($stateDir, 0755, true);
}
$tmp = tempnam($stateDir, '.host-status.');
file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
chmod($tmp, 0644);
rename($tmp, "$stateDir/host-status.json");
echo "host-status: " . count($up) . " pacote(s) com atualização, " . count(array_filter($up, fn ($p) => $p['security'])) . " de segurança.\n";
