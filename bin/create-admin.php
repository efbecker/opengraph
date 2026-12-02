#!/usr/bin/env php
<?php
declare(strict_types=1);

// Emergency CLI to create (or reset the password of) a Super Admin.
//   sudo -u www-data php bin/create-admin.php admin@example.com "Nome"

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Database;
use OpenGraph\Core\Env;

if (!Env::isInstalled()) {
    fwrite(STDERR, "OpenGraph não instalado.\n");
    exit(1);
}
$email = strtolower(trim($argv[1] ?? ''));
$name = trim($argv[2] ?? 'Administrador');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Uso: php bin/create-admin.php email@dominio \"Nome\"\n");
    exit(1);
}
fwrite(STDOUT, 'Senha (mín. 12, 3 tipos): ');
system('stty -echo 2>/dev/null');
$pw = trim((string) fgets(STDIN));
system('stty echo 2>/dev/null');
fwrite(STDOUT, "\n");
try {
    Auth::validatePasswordStrength($pw);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$db = Database::get();
$db->run(
    "INSERT INTO users (email, name, password_hash, role) VALUES (:e, :n, :p, 'super_admin')
     ON CONFLICT (email) DO UPDATE SET password_hash = EXCLUDED.password_hash, role = 'super_admin', is_active = true,
        failed_logins = 0, locked_until = NULL, session_version = users.session_version + 1",
    ['e' => $email, 'n' => $name, 'p' => Auth::passwordHash($pw)]
);
echo "Super Admin $email pronto.\n";
