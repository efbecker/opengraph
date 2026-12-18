#!/usr/bin/env php
<?php
declare(strict_types=1);

// Unattended first installation, run by install.sh on a fresh server (no config/.env):
// applies the migrations, creates the default first access (login "admin", random
// password that must be changed on the first login), generates APP_KEY and writes .env.
//
//   echo '{"db":{...},"app_url":"https://noc.example.com","timezone":"America/Sao_Paulo","admin_email":"admin@noc.example.com"}' \
//     | sudo -u www-data php bin/auto-setup.php
//
// The input comes on stdin (never argv, so the database password is not visible in `ps`).
// Log lines go to stderr; the last stdout line is JSON: {"ok":true,"username":"admin","email":"…","password":"…"}.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Env;
use OpenGraph\Setup\SetupService;

if (Env::isInstalled()) {
    fwrite(STDERR, "OpenGraph já está configurado (" . OG_ENV_FILE . "). Nada a fazer.\n");
    exit(3);
}
$in = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($in) || !is_array($in['db'] ?? null)) {
    fwrite(STDERR, "Entrada JSON inválida.\n");
    exit(2);
}
$db = [
    'host' => (string) ($in['db']['host'] ?? '127.0.0.1'),
    'port' => (int) ($in['db']['port'] ?? 5432),
    'name' => (string) ($in['db']['name'] ?? 'opengraph'),
    'user' => (string) ($in['db']['user'] ?? 'opengraph_app'),
    'password' => (string) ($in['db']['password'] ?? ''),
    'sslmode' => (string) ($in['db']['sslmode'] ?? 'prefer'),
];
$appUrl = (string) ($in['app_url'] ?? '');
if (!preg_match('#^https?://[^\s/]+#i', $appUrl)) {
    fwrite(STDERR, "app_url inválida.\n");
    exit(2);
}
$tz = (string) ($in['timezone'] ?? 'UTC');
if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
    $tz = 'UTC';
}

// 20 random characters without look-alikes, with lower, upper, digits and a symbol.
$sets = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '-_.@#%+='];
do {
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    $all = implode('', $sets);
    while (count($chars) < 20) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    $password = implode('', $chars);
    try {
        Auth::validatePasswordStrength($password);
        $strong = true;
    } catch (\Throwable) {
        $strong = false;
    }
} while (!$strong);

$admin = [
    'name' => 'Administrador',
    'email' => strtolower((string) ($in['admin_email'] ?? 'admin@opengraph.local')),
    'username' => 'admin',
    'password' => $password,
    'must_change_password' => true,
];

try {
    SetupService::finalize($db, $admin, $appUrl, $tz, static function (string $level, string $msg): void {
        fwrite(STDERR, "  [$level] $msg\n");
    });
} catch (\Throwable $e) {
    fwrite(STDERR, 'Falha na configuração automática: ' . $e->getMessage() . "\n");
    exit(1);
}
// Database reused from an earlier installation: the existing accounts were kept.
$hash = (string) \OpenGraph\Core\Database::get()->scalar('SELECT password_hash FROM users WHERE email = :e', ['e' => $admin['email']]);
if (!password_verify($password, $hash)) {
    echo json_encode(['ok' => true, 'existing' => true]) . "\n";
    exit(0);
}
echo json_encode(['ok' => true, 'username' => 'admin', 'email' => $admin['email'], 'password' => $password], JSON_UNESCAPED_SLASHES) . "\n";
