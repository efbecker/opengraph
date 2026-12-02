#!/usr/bin/env php
<?php
declare(strict_types=1);

// OpenGraph application backups (same engine as Admin → Backup). Run as www-data:
//   sudo -u www-data php bin/app-backup.php scheduled          # used by opengraph-app-backup.timer
//   sudo -u www-data php bin/app-backup.php create             # backup now (+ verification)
//   sudo -u www-data php bin/app-backup.php list
//   sudo -u www-data php bin/app-backup.php verify ID [--password SENHA]
//   sudo -u www-data php bin/app-backup.php restore ARQUIVO.ogbak [--password SENHA]   # large files, no upload limit

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use OpenGraph\Backup\BackupService;
use OpenGraph\Core\Database;
use OpenGraph\Core\Env;

if (!Env::isInstalled()) {
    fwrite(STDERR, "OpenGraph não instalado.\n");
    exit(1);
}
$args = array_slice($argv, 1);
$cmd = $args[0] ?? 'help';
$pw = null;
if (($i = array_search('--password', $args, true)) !== false) {
    $pw = (string) ($args[$i + 1] ?? '');
}
$db = Database::get();
try {
    $db->scalar('SELECT 1 FROM backup_settings LIMIT 1');
} catch (\PDOException) {
    fwrite(STDERR, "Migration 0005 pendente: rode bin/migrate.php.\n");
    exit($cmd === 'scheduled' ? 0 : 1);
}
$svc = BackupService::make();

try {
    switch ($cmd) {
        case 'scheduled':
            // One run at a time, even if the timer fires again during a long backup.
            if (!$db->scalar('SELECT pg_try_advisory_lock(727002)')) {
                exit(0);
            }
            $svc->applyRetention();
            if (!$svc->isDue(time())) {
                exit(0);
            }
            $b = $svc->create('scheduled', 'agendador');
            printf("backup %s: %s · verificação: %s\n", $b['filename'], $b['message'], $b['verify_status']);
            exit($b['verify_status'] === 'failed' ? 2 : 0);
        case 'create':
            $b = $svc->create('manual', 'cli', $pw);
            printf("%s\n%s\nVerificação: %s %s\n", $svc->path($b), $b['message'], $b['verify_status'], $b['verify_message']);
            exit(0);
        case 'list':
            foreach ($svc->history() as $b) {
                printf("%5d  %s  %-9s %-7s %-8s %10s  %s\n", $b['id'], substr((string) $b['created_at'], 0, 19), $b['kind'], $b['status'],
                    $b['verify_status'] ?? '-', $b['size_bytes'] ?? '-', $b['filename'] ?? '');
            }
            exit(0);
        case 'verify':
            $b = $svc->verify((int) ($args[1] ?? 0), $pw);
            printf("%s: %s\n", $b['verify_status'], $b['verify_message']);
            exit($b['verify_status'] === 'ok' ? 0 : 2);
        case 'restore':
            $file = (string) ($args[1] ?? '');
            if (!is_file($file)) {
                throw new RuntimeException("Arquivo não encontrado: $file");
            }
            fwrite(STDOUT, "Isto SUBSTITUI todos os dados do OpenGraph por $file (um backup de segurança é feito antes).\nDigite RESTAURAR para continuar: ");
            if (trim((string) fgets(STDIN)) !== 'RESTAURAR') {
                exit(1);
            }
            $r = $svc->restore($file, $pw, 'cli');
            printf("Restaurado: %d tabelas, %d registros. Backup de segurança #%d.\n", $r['tables'], $r['rows'], $r['safety_id']);
            exit(0);
        default:
            fwrite(STDOUT, "Uso: php bin/app-backup.php scheduled|create|list|verify ID|restore ARQUIVO [--password SENHA]\n");
            exit($cmd === 'help' ? 0 : 1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERRO: ' . $e->getMessage() . "\n");
    exit(1);
}
