#!/usr/bin/env php
<?php
declare(strict_types=1);

// Prints the HTTPS certificate saved in Admin → "Certificado/HTTPS" as JSON
// ({"domain","fullchain","key"}, or null), for install.sh to hand to the root agent:
//   sudo -u www-data php bin/tls-export.php | sudo php bin/tls-agent.php --restore
// Runs as www-data (it reads config/.env and the database, like bin/migrate.php).

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Controllers\TlsController;
use OpenGraph\Core\Env;

if (!Env::isInstalled()) {
    echo "null\n";
    exit(0);
}
try {
    echo json_encode(TlsController::exportActive(), JSON_UNESCAPED_SLASHES), "\n";
} catch (\Throwable $e) {
    // Table missing (migrations not applied yet), key unreadable…: no certificate to restore.
    fwrite(STDERR, 'Certificado HTTPS do banco não exportado: ' . $e->getMessage() . "\n");
    echo "null\n";
}
