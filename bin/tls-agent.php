<?php
declare(strict_types=1);

/**
 * HTTPS agent for Admin → "Domínio & HTTPS".
 *
 * Runs as ROOT, from:
 *   - opengraph-tls.path when the panel (PHP, www-data) drops a request file in
 *     STATE_DIR/tls-request/ (apply a certificate, remove it);
 *   - install.sh, as `bin/tls-export.php | bin/tls-agent.php --restore`, so that the
 *     certificate saved in the database comes back on its own after a reinstall.
 *
 * Apache configuration: install.sh renders two versions of the virtual host in
 * /etc/opengraph/apache/:
 *   base.conf   what the installation itself uses (its own --cert/--key, the self-signed
 *               certificate, or plain HTTP behind a proxy);
 *   https.conf  the direct HTTPS virtual host (80 → 443), with the install's options.
 * Applying a certificate = https.conf with the domain as ServerName, the files in
 * /etc/opengraph/tls/ and port 80 redirecting to https://<domain>. Removing it =
 * base.conf again. Every change passes `apache2ctl configtest` first; if Apache refuses
 * it, the previous configuration and files are put back.
 *
 * Trust boundary: request files are written by www-data. Only the action, the domain
 * (strict hostname syntax), the certificate and the key are used, and they are parsed
 * again here with ext-openssl (src/Tls/Certificate.php, root-owned code). Nothing from
 * the request reaches a command line.
 *
 *   sudo php /var/www/opengraph/bin/tls-agent.php [--restore < export.json] [--status]
 */

use OpenGraph\Tls\Certificate;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0 && !getenv('OPENGRAPH_TLS_TEST')) {
    fwrite(STDERR, "Execute como root.\n");
    exit(1);
}
putenv('LC_ALL=C');
umask(0022);

require dirname(__DIR__) . '/src/Tls/CertificateError.php';
require dirname(__DIR__) . '/src/Tls/Certificate.php';

const MAX_REQUESTS = 10;
const MAX_REQUEST_BYTES = 1048576;
const MAX_RESULTS = 20;

$stateDir = getenv('OPENGRAPH_STATE_DIR') ?: '/var/lib/opengraph';
$etcDir = getenv('OPENGRAPH_ETC_DIR') ?: '/etc/opengraph';
$site = getenv('OPENGRAPH_APACHE_SITE') ?: '/etc/apache2/sites-available/opengraph.conf';
$reqDir = "$stateDir/tls-request";
$statusFile = "$stateDir/tls-status.json";
$tlsDir = "$etcDir/tls";
$baseConf = "$etcDir/apache/base.conf";
$httpsConf = "$etcDir/apache/https.conf";
$certFile = "$tlsDir/fullchain.pem";
$keyFile = "$tlsDir/privkey.pem";
$appliedFile = "$tlsDir/applied.json";

$lock = fopen('/run/opengraph-tls.lock', 'c') ?: fopen(sys_get_temp_dir() . '/opengraph-tls.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    exit(0);
}

/** @return array{0:int,1:string} */
function run(string $cmd): array
{
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    return [$code, trim(implode("\n", $out))];
}

function writeJson(string $file, array $data, int $mode = 0644): void
{
    $tmp = tempnam(dirname($file), '.' . basename($file) . '.');
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    chmod($tmp, $mode);
    rename($tmp, $file);
}

/** Writes a file atomically with the given mode set before any byte is written. */
function writeFile(string $file, string $data, int $mode): void
{
    $tmp = tempnam(dirname($file), '.' . basename($file) . '.');
    chmod($tmp, $mode);
    file_put_contents($tmp, $data);
    rename($tmp, $file);
}

function readIfFile(string $f): ?string
{
    return is_file($f) && !is_link($f) ? (string) file_get_contents($f) : null;
}

/** Supported = install.sh rendered both versions of the virtual host. */
function supported(): ?string
{
    global $baseConf, $httpsConf;
    if (!is_file($baseConf) || !is_file($httpsConf)) {
        return 'O instalador deste servidor é anterior ao envio de certificado pelo painel. Rode o install.sh atualizado.';
    }
    return null;
}

function httpsListening(): bool
{
    // /proc/net/tcp{,6}: local address "IP:PORT" in hex, state 0A = LISTEN. 443 = 01BB.
    foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $f) {
        foreach (@file($f) ?: [] as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (isset($cols[3]) && str_ends_with($cols[1], ':01BB') && $cols[3] === '0A') {
                return true;
            }
        }
    }
    return false;
}

/** The direct HTTPS virtual host with this domain and the panel's certificate files. */
function buildVhost(string $template, string $domain): string
{
    global $certFile, $keyFile;
    $c = (string) preg_replace('/^(\s*)ServerName\s+\S+/m', '${1}ServerName ' . $domain, $template);
    $c = (string) preg_replace('/^(\s*)SSLCertificateFile\s+.*$/m', '${1}SSLCertificateFile    ' . $certFile, $c);
    $c = (string) preg_replace('/^(\s*)SSLCertificateKeyFile\s+.*$/m', '${1}SSLCertificateKeyFile ' . $keyFile, $c);
    // Every HTTP access goes to the domain of the certificate (not to whatever Host was typed).
    $c = str_replace('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]', 'RewriteRule ^ https://' . $domain . '%{REQUEST_URI} [R=301,L]', $c);
    $c = "# Gerado por bin/tls-agent.php (Administração → Certificado/HTTPS) a partir de $GLOBALS[httpsConf].\n"
       . "# Não edite: o painel e o install.sh reescrevem este arquivo.\n" . $c;
    return $c;
}

/**
 * Writes the new files and configuration, tests and reloads Apache. On any failure the
 * previous state is restored. @param array<string,?string> $files path => contents (null = delete)
 * @return array{0:bool,1:string}
 */
function switchConfig(string $vhost, array $files): array
{
    global $site, $tlsDir;
    if (!is_dir($tlsDir)) {
        mkdir($tlsDir, 0700, true);
    }
    chmod($tlsDir, 0700);
    $snapshot = [$site => readIfFile($site)];
    foreach (array_keys($files) as $f) {
        $snapshot[$f] = readIfFile($f);
    }
    $restore = function () use ($snapshot): void {
        foreach ($snapshot as $f => $data) {
            if ($data === null) {
                @unlink($f);
            } else {
                writeFile($f, $data, str_ends_with($f, '.key') || str_ends_with($f, 'privkey.pem') ? 0600 : 0644);
            }
        }
    };
    foreach ($files as $f => $data) {
        if ($data === null) {
            @unlink($f);
        } else {
            writeFile($f, $data, str_ends_with($f, 'privkey.pem') ? 0600 : 0644);
        }
    }
    writeFile($site, $vhost, 0644);
    [$code, $out] = run('apache2ctl configtest');
    if ($code !== 0) {
        $restore();
        return [false, 'O Apache recusou a configuração; nada foi alterado. ' . $out];
    }
    [$code, $out] = run('apache2ctl graceful');
    if ($code !== 0) {
        $restore();
        run('apache2ctl graceful');
        return [false, 'O Apache não recarregou; a configuração anterior foi restaurada. ' . $out];
    }
    return [true, ''];
}

/** @return array{0:bool,1:string} */
function applyCert(string $domain, string $fullchain, string $key, string $by): array
{
    global $httpsConf, $certFile, $keyFile, $appliedFile;
    if ($why = supported()) {
        return [false, $why];
    }
    try {
        // Dates are not checked here: an expired certificate saved earlier is still better than none.
        $p = Certificate::prepare($domain, $fullchain, $key, null, false);
    } catch (\Throwable $e) {
        return [false, $e->getMessage()];
    }
    $vhost = buildVhost((string) file_get_contents($httpsConf), $p['domain']);
    $applied = json_encode(['domain' => $p['domain'], 'fingerprint' => $p['info']['fingerprint_sha256'],
        'not_after' => $p['info']['not_after'], 'at' => gmdate('c'), 'by' => $by], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    [$ok, $msg] = switchConfig($vhost, [$certFile => $p['fullchain'], $keyFile => $p['key'], $appliedFile => $applied]);
    if (!$ok) {
        return [false, $msg];
    }
    usleep(800000);
    return [true, httpsListening()
        ? "HTTPS ativo para {$p['domain']} (porta 443). O HTTP redireciona para https://{$p['domain']}."
        : "Certificado aplicado para {$p['domain']}, mas o Apache não está escutando na porta 443. Verifique: sudo ss -tlnp | grep 443"];
}

/** @return array{0:bool,1:string} */
function removeCert(): array
{
    global $baseConf, $certFile, $keyFile, $appliedFile;
    if ($why = supported()) {
        return [false, $why];
    }
    $base = (string) file_get_contents($baseConf);
    [$ok, $msg] = switchConfig($base, [$certFile => null, $keyFile => null, $appliedFile => null]);
    return $ok ? [true, 'Certificado removido. O servidor voltou à configuração da instalação.'] : [false, $msg];
}

// ------------------------------------------------------------------ main
$old = is_file($statusFile) && !is_link($statusFile) ? json_decode((string) file_get_contents($statusFile), true) : null;
$results = is_array($old['results'] ?? null) ? $old['results'] : [];
$record = function (string $id, string $action, array $r) use (&$results): void {
    array_unshift($results, ['id' => $id, 'action' => $action, 'ok' => $r[0], 'message' => mb_substr($r[1], 0, 2000), 'at' => gmdate('c')]);
};

if (in_array('--restore', $argv, true)) {
    // Called by install.sh, which has just written base.conf as the site: put back the
    // certificate saved in the database, if any.
    $in = json_decode((string) stream_get_contents(STDIN, MAX_REQUEST_BYTES), true);
    if (is_array($in) && isset($in['domain'], $in['fullchain'], $in['key'])) {
        $r = applyCert((string) $in['domain'], (string) $in['fullchain'], (string) $in['key'], 'install.sh');
        $record('restore', 'restore', $r);
        echo ($r[0] ? '' : 'ERRO: ') . $r[1] . "\n";
        $exit = $r[0] ? 0 : 2;
    } else {
        foreach ([$certFile, $keyFile, $appliedFile] as $f) {
            @unlink($f);
        }
        $exit = 0;
    }
} elseif (!in_array('--status', $argv, true)) {
    $files = is_dir($reqDir) ? (glob("$reqDir/*.json") ?: []) : [];
    usort($files, fn ($a, $b) => filemtime($a) <=> filemtime($b));
    foreach (array_slice($files, 0, MAX_REQUESTS) as $file) {
        $id = basename($file, '.json');
        $data = null;
        if (preg_match('/^[a-f0-9]{16}$/', $id) && is_file($file) && !is_link($file) && filesize($file) <= MAX_REQUEST_BYTES) {
            $data = json_decode((string) file_get_contents($file), true);
        }
        @unlink($file); // consumed first (it holds the key); unlink never follows symlinks
        if (!is_array($data)) {
            continue;
        }
        $by = preg_replace('/[^A-Za-z0-9@._+-]/', '', (string) ($data['by'] ?? '')) ?? '';
        $action = (string) ($data['action'] ?? '');
        if ($action === 'apply') {
            $record($id, 'apply', applyCert((string) ($data['domain'] ?? ''), (string) ($data['fullchain'] ?? ''), (string) ($data['key'] ?? ''), $by));
        } elseif ($action === 'remove') {
            $record($id, 'remove', removeCert());
        } else {
            $record($id, 'unknown', [false, 'Pedido desconhecido.']);
        }
    }
    // Leftovers beyond the limit wait for the next run (the .path unit fires again).
    $exit = 0;
}

$applied = ($a = readIfFile($appliedFile)) !== null ? json_decode($a, true) : null;
writeJson($statusFile, [
    'generated_at' => gmdate('c'),
    'supported' => supported() === null,
    'unsupported_reason' => supported(),
    'https_listening' => httpsListening(),
    'applied' => is_array($applied) ? $applied : null,
    'results' => array_slice($results, 0, MAX_RESULTS),
]);
exit($exit ?? 0);
