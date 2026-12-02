#!/usr/bin/env php
<?php
declare(strict_types=1);

// Emergency: removes the two-factor authentication of an account (lost phone AND
// lost recovery codes, with no other admin to reset it from the web UI).
//   sudo -u www-data php bin/reset-2fa.php admin@empresa.com

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Auth\TwoFactor;
use OpenGraph\Core\Database;
use OpenGraph\Core\Env;

if (!Env::isInstalled()) {
    fwrite(STDERR, "OpenGraph não instalado.\n");
    exit(1);
}
$email = strtolower(trim((string) ($argv[1] ?? '')));
if ($email === '') {
    fwrite(STDERR, "Uso: sudo -u www-data php bin/reset-2fa.php EMAIL\n");
    exit(1);
}
$db = Database::get();
$id = $db->scalar('SELECT id FROM users WHERE email = :e', ['e' => $email]);
if ($id === null) {
    fwrite(STDERR, "Usuário não encontrado: $email\n");
    exit(1);
}
TwoFactor::make()->disable((int) $id, true);
$db->run(
    "INSERT INTO audit_logs (user_id, action, entity, entity_id, details) VALUES (NULL, 'user.2fa_reset', 'user', :id, CAST(:d AS jsonb))",
    ['id' => (string) $id, 'd' => json_encode(['email' => $email, 'via' => 'cli'])]
);
echo "2FA removido de $email. As sessões abertas foram encerradas; o usuário configura de novo no próximo login.\n";
