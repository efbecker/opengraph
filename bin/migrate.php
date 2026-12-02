#!/usr/bin/env php
<?php
declare(strict_types=1);

// Applies pending SQL migrations using the credentials in config/.env.
//   sudo -u www-data php bin/migrate.php [--status]

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Core\Database;
use OpenGraph\Core\Env;
use OpenGraph\Setup\Migrator;

if (!Env::isInstalled()) {
    fwrite(STDERR, "OpenGraph não instalado (" . OG_ENV_FILE . " ausente). Use o assistente /setup.\n");
    exit(1);
}
$m = new Migrator(Database::get());
if (in_array('--status', $argv, true)) {
    foreach ($m->status() as $s) {
        printf("%-40s %s\n", $s['file'], $s['applied'] ? 'aplicada' : 'PENDENTE');
    }
    exit(0);
}
$applied = $m->migrate(fn ($l) => print($l . PHP_EOL));
echo count($applied) . " migration(s) aplicada(s).\n";
