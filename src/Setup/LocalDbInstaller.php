<?php
declare(strict_types=1);

namespace OpenGraph\Setup;

/**
 * Installs PostgreSQL on this same server for the /setup wizard.
 *
 * PHP runs as www-data and cannot install packages, so it only drops a request
 * file; a root path unit installed by install.sh (opengraph-localdb.path) runs
 * /usr/local/sbin/opengraph-local-db, which takes no input from PHP. This class
 * follows that script's log and returns the credentials it generated.
 */
final class LocalDbInstaller
{
    private const PICKUP_TIMEOUT = 45;      // seconds for systemd to start the job
    private const RUN_TIMEOUT = 1800;       // apt can be slow on a fresh server

    /** @var callable(string,string):void */
    private $log;

    /** @param callable(string $level, string $message):void $log */
    public function __construct(callable $log)
    {
        $this->log = $log;
    }

    private static function dir(): string
    {
        return rtrim(OG_STATE_DIR, '/');
    }

    /** True when install.sh set up the root helper (request dir writable by www-data). */
    public static function available(): bool
    {
        $req = self::dir() . '/localdb-request';
        return @is_dir($req) && @is_writable($req);
    }

    /** True when something already accepts TCP connections on 127.0.0.1:5432. */
    public static function localServerRunning(): bool
    {
        $fp = @fsockopen('127.0.0.1', 5432, $errno, $errstr, 0.5);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    /** @return array<string,mixed>|null */
    private static function readJson(string $file): ?array
    {
        $path = self::dir() . '/' . $file;
        if (!@is_file($path)) {
            return null;
        }
        clearstatcache(true, $path);
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    /**
     * Requests the installation, streams the root script's log and returns the
     * DB config for SetupService::finalize().
     *
     * @return array{host:string,port:int,name:string,user:string,password:string,sslmode:string}
     */
    public function run(): array
    {
        if (!self::available()) {
            throw new \RuntimeException(
                'A instalação automática do PostgreSQL local não está disponível neste servidor. '
                . 'Rode o install.sh novamente (ele ativa o serviço opengraph-localdb.path) ou use "sudo install.sh --with-local-db".'
            );
        }
        $log = $this->log;
        $requestedAt = time();
        $reqFile = self::dir() . '/localdb-request/install.request';
        if (@file_put_contents($reqFile, gmdate('c') . "\n") === false) {
            throw new \RuntimeException('Não foi possível registrar o pedido em ' . dirname($reqFile) . ' (permissões).');
        }
        $log('step', 'Pedido enviado ao serviço do sistema (opengraph-localdb) para instalar o PostgreSQL neste servidor');

        $logFile = self::dir() . '/localdb.log';
        $offset = 0;
        $started = false;
        $buffer = '';
        $deadline = $requestedAt + self::PICKUP_TIMEOUT;
        while (true) {
            $status = self::readJson('localdb-status.json');
            $mine = $status !== null && (int) ($status['started_epoch'] ?? 0) >= $requestedAt - 1;
            if ($mine && !$started) {
                $started = true;
                $deadline = time() + self::RUN_TIMEOUT;
                $offset = 0;
            }
            if ($started) {
                $offset = $this->pump($logFile, $offset, $buffer);
                $state = (string) ($status['state'] ?? '');
                if ($state === 'ok' || $state === 'failed') {
                    $this->pump($logFile, $offset, $buffer);
                    if ($buffer !== '') {
                        $this->emitLine($buffer);
                    }
                    if ($state === 'failed') {
                        throw new \RuntimeException('Instalação do PostgreSQL local falhou: ' . (string) ($status['message'] ?? 'veja o log acima.'));
                    }
                    break;
                }
            }
            if (time() > $deadline) {
                @unlink($reqFile);
                throw new \RuntimeException($started
                    ? 'A instalação do PostgreSQL local passou do tempo limite. Veja ' . $logFile . ' no servidor.'
                    : 'O serviço opengraph-localdb não respondeu. Confira com "systemctl status opengraph-localdb.path" ou rode o install.sh de novo.');
            }
            usleep(500000);
        }

        $c = self::readJson('localdb-credentials.json');
        if ($c === null || (int) ($c['created_epoch'] ?? 0) < $requestedAt - 1 || (string) ($c['password'] ?? '') === '') {
            throw new \RuntimeException('O PostgreSQL foi instalado, mas as credenciais geradas não puderam ser lidas.');
        }
        $log('ok', 'PostgreSQL local instalado; credenciais geradas no próprio servidor (senha aleatória de 32 caracteres).');
        return [
            'host' => '127.0.0.1',
            'port' => (int) ($c['port'] ?? 5432),
            'name' => (string) $c['name'],
            'user' => (string) $c['user'],
            'password' => (string) $c['password'],
            'sslmode' => 'prefer',
        ];
    }

    /** Reads new bytes from the log and emits complete lines. Returns the new offset. */
    private function pump(string $file, int $offset, string &$buffer): int
    {
        clearstatcache(true, $file);
        $size = @is_file($file) ? (int) @filesize($file) : 0;
        if ($size <= $offset) {
            return $size < $offset ? 0 : $offset;
        }
        $fh = @fopen($file, 'rb');
        if (!$fh) {
            return $offset;
        }
        fseek($fh, $offset);
        $chunk = (string) stream_get_contents($fh);
        fclose($fh);
        $buffer .= $chunk;
        while (($p = strpos($buffer, "\n")) !== false) {
            $this->emitLine(substr($buffer, 0, $p));
            $buffer = substr($buffer, $p + 1);
        }
        return $offset + strlen($chunk);
    }

    private function emitLine(string $line): void
    {
        $line = trim((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]|\r/', '', $line));
        if ($line === '') {
            return;
        }
        $line = mb_convert_encoding($line, 'UTF-8', 'UTF-8');
        $map = ['▶ ' => 'step', '✔ ' => 'ok', '⚠ ' => 'warn', '✖ ' => 'error'];
        foreach ($map as $prefix => $level) {
            if (str_starts_with($line, $prefix)) {
                // The final failure is reported by run(); show it as a warning line here.
                ($this->log)($level === 'error' ? 'warn' : $level, substr($line, strlen($prefix)));
                return;
            }
        }
        ($this->log)('out', $line);
    }
}
