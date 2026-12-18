<?php
declare(strict_types=1);

namespace OpenGraph\Setup;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Database;
use OpenGraph\Core\Env;
use OpenGraph\Security\Crypto;

/**
 * Shared final steps of the wizard: test DB from the web server, migrate,
 * create the first Super Admin, generate APP_KEY and write the .env file.
 */
final class SetupService
{
    public const TOKEN_FILE = OG_ROOT . '/config/setup.token';

    /** @return list<array{label:string,ok:bool,detail:string}> */
    public static function requirements(): array
    {
        $checks = [];
        $checks[] = ['label' => 'PHP ≥ 8.3 (recomendado 8.4)', 'ok' => PHP_VERSION_ID >= 80300, 'detail' => PHP_VERSION];
        foreach (['pdo_pgsql', 'curl', 'mbstring', 'openssl', 'sodium', 'json'] as $ext) {
            $checks[] = ['label' => "Extensão $ext", 'ok' => extension_loaded($ext), 'detail' => extension_loaded($ext) ? 'ok' : 'ausente'];
        }
        $checks[] = ['label' => 'Argon2id disponível', 'ok' => defined('PASSWORD_ARGON2ID'), 'detail' => defined('PASSWORD_ARGON2ID') ? 'ok' : 'compile PHP com libargon2/sodium'];
        $checks[] = ['label' => 'AES-256-GCM (OpenSSL)', 'ok' => in_array('aes-256-gcm', openssl_get_cipher_methods(), true), 'detail' => OPENSSL_VERSION_TEXT];
        $dir = dirname(OG_ENV_FILE);
        $checks[] = ['label' => 'Diretório de configuração gravável', 'ok' => is_dir($dir) && is_writable($dir), 'detail' => $dir];
        $sess = OG_ROOT . '/storage/sessions';
        $checks[] = ['label' => 'Diretório de sessões gravável', 'ok' => is_dir($sess) && is_writable($sess), 'detail' => $sess];
        $checks[] = ['label' => 'phpseclib3 (SSH)', 'ok' => class_exists(\phpseclib3\Net\SSH2::class), 'detail' => 'vendor/phpseclib'];
        return $checks;
    }

    public static function tokenRequired(): bool
    {
        return is_file(self::TOKEN_FILE);
    }

    public static function checkToken(string $token): bool
    {
        if (!self::tokenRequired()) {
            return true;
        }
        $expected = trim((string) @file_get_contents(self::TOKEN_FILE));
        return $expected !== '' && hash_equals($expected, trim($token));
    }

    /**
     * @param array{host:string,port:int|string,name:string,user:string,password:string,sslmode?:string} $db
     * @return array{version:string,latency_ms:int}
     */
    public static function testDatabase(array $db): array
    {
        $t = microtime(true);
        $conn = Database::connect($db, 8);
        $v = (string) $conn->scalar('SHOW server_version');
        return ['version' => $v, 'latency_ms' => (int) round((microtime(true) - $t) * 1000)];
    }

    /**
     * @param array<string,mixed> $db
     * @param array{name?:string,email?:string,password?:string} $admin
     * @param callable(string,string):void $log
     */
    public static function finalize(array $db, array $admin, string $appUrl, string $timezone, callable $log): void
    {
        $log('step', 'Testando conexão do servidor web com o PostgreSQL');
        $info = self::testDatabase($db);
        $log('ok', "Conectado: PostgreSQL {$info['version']} ({$info['latency_ms']} ms).");
        if ((int) $info['version'] < 17) {
            $log('warn', 'Recomendado PostgreSQL 17+; versões ≥ 13 funcionam.');
        }
        $conn = Database::connect($db, 8);
        Database::setInstance($conn);

        $log('step', 'Executando migrations SQL');
        $applied = (new Migrator($conn))->migrate(fn ($m) => $log('out', $m));
        $log('ok', count($applied) . ' migration(s) aplicada(s).');

        $log('step', 'Conta Super Admin');
        $hasSuper = (bool) $conn->scalar("SELECT 1 FROM users WHERE role = 'super_admin' AND is_active LIMIT 1");
        if (!empty($admin['email'])) {
            $email = strtolower(trim((string) $admin['email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('E-mail do Super Admin inválido.');
            }
            Auth::validatePasswordStrength((string) ($admin['password'] ?? ''));
            $exists = $conn->scalar('SELECT id FROM users WHERE email = :e', ['e' => $email]);
            if ($exists) {
                $log('warn', "Usuário $email já existe; mantido sem alterações.");
            } else {
                $id = (int) $conn->scalar(
                    "INSERT INTO users (email, name, password_hash, role) VALUES (:e, :n, :p, 'super_admin') RETURNING id",
                    ['e' => $email, 'n' => trim((string) ($admin['name'] ?? 'Administrador')) ?: 'Administrador', 'p' => Auth::passwordHash((string) $admin['password'])]
                );
                // Default first access created by install.sh: login "admin", password replaced on the first login.
                if (!empty($admin['username'])) {
                    $conn->run(
                        'UPDATE users SET username = :u WHERE id = :id AND NOT EXISTS (SELECT 1 FROM users WHERE username = :u2)',
                        ['u' => strtolower((string) $admin['username']), 'u2' => strtolower((string) $admin['username']), 'id' => $id]
                    );
                }
                if (!empty($admin['must_change_password'])) {
                    $conn->run('UPDATE users SET must_change_password = true WHERE id = :id', ['id' => $id]);
                }
                $log('ok', "Super Admin $email criado (hash Argon2id)" . (!empty($admin['username']) ? ", login \"{$admin['username']}\"" : '') . '.');
            }
        } elseif (!$hasSuper) {
            throw new \InvalidArgumentException('Informe os dados do primeiro Super Admin.');
        } else {
            $log('info', 'Super Admin existente mantido.');
        }
        if (!(int) $conn->scalar('SELECT count(*) FROM tenants')) {
            $conn->run("INSERT INTO tenants (name, slug, description) VALUES ('Cliente Padrão', 'default', 'Criado pelo assistente de instalação')");
            $log('ok', 'Cliente (tenant) "Cliente Padrão" criado.');
        }

        $log('step', 'Gerando APP_KEY e gravando .env');
        $appKey = Env::get('APP_KEY') ?: Crypto::generateKey();
        if (Env::get('APP_KEY')) {
            $log('info', 'APP_KEY existente preservada (segredos criptografados continuam válidos).');
        } else {
            $log('ok', 'APP_KEY de 256 bits gerada (random_bytes).');
        }
        $https = str_starts_with(strtolower($appUrl), 'https://');
        Env::write(OG_ENV_FILE, [
            'APP_NAME' => 'OpenGraph',
            'APP_URL' => rtrim($appUrl, '/'),
            'APP_KEY' => $appKey,
            'APP_DEBUG' => false,
            'APP_TIMEZONE' => $timezone ?: 'UTC',
            'SESSION_SECURE' => $https,
            'SESSION_IDLE' => '28800',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_NAME' => (string) $db['name'],
            'DB_USER' => (string) $db['user'],
            'DB_PASSWORD' => (string) $db['password'],
            'DB_SSLMODE' => (string) ($db['sslmode'] ?? 'prefer'),
        ]);
        $log('ok', '.env gravado em ' . OG_ENV_FILE . ' (modo 0640).');
        if (!$https) {
            $log('warn', 'APP_URL sem HTTPS: cookies sem flag Secure. Use HTTPS em produção.');
        }
        if (is_file(self::TOKEN_FILE)) {
            @unlink(self::TOKEN_FILE);
        }
        $conn->run(
            "INSERT INTO audit_logs (action, entity, details) VALUES ('setup.completed', 'system', CAST(:d AS jsonb))",
            ['d' => json_encode(['db_host' => $db['host'], 'db_name' => $db['name']])]
        );
        $log('ok', 'Instalação concluída. A rota /setup agora exige Super Admin.');
    }
}
