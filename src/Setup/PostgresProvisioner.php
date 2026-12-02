<?php
declare(strict_types=1);

namespace OpenGraph\Setup;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * Provisions a PostgreSQL server on a remote Debian 13+ host through SSH + sudo.
 *
 * Security notes:
 *  - The DB password never leaves this server in clear text: the role is
 *    created with a SCRAM-SHA-256 verifier computed locally.
 *  - The sudo password is piped through a shell builtin (printf) to `sudo -S`,
 *    so it never shows up in the remote process list, and it is never logged.
 *  - SQL is uploaded with SFTP to a 0600 temp file and removed afterwards.
 *  - pg_hba.conf only allows the given CIDR, using scram-sha-256.
 */
final class PostgresProvisioner
{
    private SFTP $ssh;
    private bool $isRoot = false;
    private string $sudoPassword = '';
    /** @var callable(string,string):void */
    private $log;

    /** @var array<string,mixed> */
    private array $o;

    /** Result data consumed by the setup wizard. */
    public array $result = [];

    /**
     * @param array<string,mixed> $options
     * @param callable(string $level, string $message):void $log
     */
    public function __construct(array $options, callable $log)
    {
        $this->o = self::validate($options);
        $this->log = $log;
        $this->sudoPassword = (string) ($this->o['sudo_password'] ?? '');
    }

    /** @return array<string,mixed> */
    public static function validate(array $o): array
    {
        $err = static fn (string $m) => throw new \InvalidArgumentException($m);
        $o['host'] = trim((string) ($o['host'] ?? ''));
        if ($o['host'] === '' || !preg_match('/^[A-Za-z0-9.\-:]+$/', $o['host'])) {
            $err('Host SSH inválido.');
        }
        $o['ssh_port'] = (int) ($o['ssh_port'] ?? 22);
        if ($o['ssh_port'] < 1 || $o['ssh_port'] > 65535) {
            $err('Porta SSH inválida.');
        }
        $o['ssh_user'] = trim((string) ($o['ssh_user'] ?? ''));
        if (!preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $o['ssh_user'])) {
            $err('Usuário SSH inválido.');
        }
        $o['auth_method'] = ($o['auth_method'] ?? 'password') === 'key' ? 'key' : 'password';
        if ($o['auth_method'] === 'password' && (string) ($o['ssh_password'] ?? '') === '') {
            $err('Informe a senha SSH.');
        }
        if ($o['auth_method'] === 'key' && trim((string) ($o['private_key'] ?? '')) === '') {
            $err('Cole a chave privada SSH.');
        }
        foreach (['db_name' => 'Nome do banco', 'db_user' => 'Usuário do banco'] as $k => $label) {
            $o[$k] = trim((string) ($o[$k] ?? ''));
            if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $o[$k])) {
                $err("$label inválido (use a-z, 0-9 e _).");
            }
        }
        if (in_array($o['db_user'], ['postgres', 'root'], true)) {
            $err('Usuário do banco reservado.');
        }
        if (strlen((string) ($o['db_password'] ?? '')) < 16) {
            $err('A senha do banco deve ter pelo menos 16 caracteres.');
        }
        $o['allowed_cidr'] = trim((string) ($o['allowed_cidr'] ?? ''));
        if (!self::isCidr($o['allowed_cidr'])) {
            $err('IP/CIDR do servidor OpenGraph inválido (ex: 10.10.20.15/32).');
        }
        $o['listen_addresses'] = trim((string) ($o['listen_addresses'] ?? '*')) ?: '*';
        if (!preg_match('/^(\*|[0-9A-Fa-f.:]+(,[0-9A-Fa-f.:]+)*)$/', $o['listen_addresses'])) {
            $err('listen_addresses inválido.');
        }
        $o['host_fingerprint'] = trim((string) ($o['host_fingerprint'] ?? ''));
        return $o;
    }

    public static function isCidr(string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return false;
        }
        [$ip, $bits] = explode('/', $cidr, 2);
        if (!ctype_digit($bits)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (int) $bits <= 32;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return (int) $bits <= 128;
        }
        return false;
    }

    private function log(string $level, string $msg): void
    {
        ($this->log)($level, $msg);
    }

    private function step(int $n, string $title): void
    {
        $this->log('step', "[$n/8] $title");
    }

    /** Runs a command as root (sudo when needed). Returns [output, exitCode]. */
    private function root(string $cmd, ?callable $stream = null, int $timeout = 120): array
    {
        $inner = 'bash -c ' . escapeshellarg($cmd);
        if ($this->isRoot) {
            $full = $inner;
        } elseif ($this->sudoPassword !== '') {
            $full = "printf '%s\\n' " . escapeshellarg($this->sudoPassword) . " | sudo -S -p '' " . $inner;
        } else {
            $full = 'sudo -n ' . $inner;
        }
        $this->ssh->setTimeout($timeout);
        $out = $stream
            ? $this->ssh->exec($full . ' 2>&1', $stream)
            : $this->ssh->exec($full . ' 2>&1');
        $code = $this->ssh->getExitStatus();
        return [is_string($out) ? $out : '', $code === false ? 0 : (int) $code];
    }

    private function mustRoot(string $cmd, string $errMsg, ?callable $stream = null, int $timeout = 120): string
    {
        [$out, $code] = $this->root($cmd, $stream, $timeout);
        if ($code !== 0) {
            throw new \RuntimeException($errMsg . ' (exit ' . $code . '): ' . trim(mb_substr($out, -1500)));
        }
        return $out;
    }

    private function psql(string $sql, string $db = 'postgres'): string
    {
        $tmp = '/tmp/og-' . bin2hex(random_bytes(8)) . '.sql';
        $this->ssh->put($tmp, $sql);
        $this->ssh->chmod(0600, $tmp);
        try {
            return $this->mustRoot(
                'runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -d ' . escapeshellarg($db) . ' < ' . escapeshellarg($tmp),
                'Falha ao executar SQL no PostgreSQL remoto'
            );
        } finally {
            $this->ssh->exec('rm -f ' . escapeshellarg($tmp));
        }
    }

    private function pgScalar(string $query): string
    {
        $out = $this->mustRoot(
            'runuser -u postgres -- psql -X -tA -d postgres -c ' . escapeshellarg($query),
            'Falha ao consultar o PostgreSQL remoto'
        );
        return trim($out);
    }

    public function run(): void
    {
        $o = $this->o;

        // ------------------------------------------------------------- 1
        $this->step(1, "Conectando via SSH em {$o['ssh_user']}@{$o['host']}:{$o['ssh_port']}");
        $this->ssh = new SFTP($o['host'], $o['ssh_port'], 15);
        $hostKey = $this->ssh->getServerPublicHostKey();
        if ($hostKey === false) {
            throw new \RuntimeException('Não foi possível negociar SSH com o host (porta fechada ou serviço indisponível).');
        }
        $parts = explode(' ', (string) $hostKey);
        $fp = 'SHA256:' . rtrim(base64_encode(hash('sha256', base64_decode($parts[1] ?? '') ?: '', true)), '=');
        $this->log('info', "Chave do host: {$parts[0]} $fp");
        if ($o['host_fingerprint'] !== '' && !hash_equals($o['host_fingerprint'], $fp)) {
            throw new \RuntimeException('Fingerprint da chave SSH do host NÃO confere com o informado. Abortando (possível MITM).');
        }
        if ($o['auth_method'] === 'key') {
            $pass = (string) ($o['key_passphrase'] ?? '');
            $key = PublicKeyLoader::load((string) $o['private_key'], $pass !== '' ? $pass : false);
            $ok = $this->ssh->login($o['ssh_user'], $key);
        } else {
            $ok = $this->ssh->login($o['ssh_user'], (string) $o['ssh_password']);
        }
        if (!$ok) {
            throw new \RuntimeException('Autenticação SSH recusada. Verifique usuário, senha ou chave.');
        }
        $this->log('ok', 'Autenticado via SSH.');

        $this->isRoot = trim((string) $this->ssh->exec('id -u')) === '0';
        if ($this->isRoot) {
            $this->log('warn', 'Conectado como root (sudo não necessário). Prefira um usuário com sudo.');
        } else {
            [$out, $code] = $this->root('true', null, 20);
            if ($code !== 0) {
                throw new \RuntimeException('Elevação sudo falhou: ' . trim($out ?: 'senha do sudo incorreta ou usuário sem permissão (NOPASSWD ausente).'));
            }
            $this->log('ok', 'Elevação sudo validada.');
        }

        $osRelease = (string) $this->ssh->exec('cat /etc/os-release');
        $os = [];
        foreach (explode("\n", $osRelease) as $l) {
            if (str_contains($l, '=')) {
                [$k, $v] = explode('=', $l, 2);
                $os[$k] = trim($v, "\"' ");
            }
        }
        $id = $os['ID'] ?? '?';
        $ver = (int) ($os['VERSION_ID'] ?? 0);
        $codename = $os['VERSION_CODENAME'] ?? '';
        $this->log('info', 'Sistema remoto: ' . ($os['PRETTY_NAME'] ?? $id));
        $isTesting = in_array($codename, ['trixie', 'forky', 'duke', 'sid'], true);
        if ($id !== 'debian' || ($ver < 13 && !$isTesting)) {
            throw new \RuntimeException('O host precisa ser Debian 13 (Trixie) ou superior.');
        }
        $this->log('ok', 'Debian compatível.');

        // ------------------------------------------------------------- 2
        $this->step(2, 'Instalando PostgreSQL (apt-get update && apt-get install -y postgresql postgresql-contrib)');
        $buffer = '';
        $stream = function (string $chunk) use (&$buffer): void {
            $buffer .= $chunk;
            while (($p = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $p), "\r");
                $buffer = substr($buffer, $p + 1);
                if ($line !== '') {
                    $this->log('out', $line);
                }
            }
        };
        $this->mustRoot(
            'export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get install -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold postgresql postgresql-contrib',
            'Falha na instalação dos pacotes',
            $stream,
            1800
        );
        if (trim($buffer) !== '') {
            $this->log('out', trim($buffer));
        }
        $this->log('ok', 'Pacotes instalados.');

        // ------------------------------------------------------------- 3
        $this->step(3, 'Habilitando e iniciando o serviço (systemctl enable --now postgresql)');
        $this->mustRoot('systemctl enable --now postgresql', 'Falha ao iniciar o PostgreSQL');
        $pgVersion = $this->pgScalar('SHOW server_version');
        $this->log('ok', "PostgreSQL $pgVersion ativo.");
        if ((int) $pgVersion < 15) {
            $this->log('warn', 'Versão inferior a 15; recomendado PostgreSQL 17+.');
        }

        // ------------------------------------------------------------- 4
        $this->step(4, "Criando role \"{$o['db_user']}\" e banco \"{$o['db_name']}\" (UTF8)");
        $verifier = ScramSha256::verifier((string) $o['db_password']);
        $u = $o['db_user'];
        $d = $o['db_name'];
        $sql = <<<SQL
            SELECT format('CREATE ROLE %I LOGIN', '$u') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$u')\\gexec
            ALTER ROLE "$u" WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 100 PASSWORD '$verifier';
            SELECT format('CREATE DATABASE %I OWNER %I ENCODING ''UTF8'' LOCALE ''C.UTF-8'' TEMPLATE template0', '$d', '$u')
             WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = '$d')\\gexec
            ALTER DATABASE "$d" OWNER TO "$u";
            REVOKE ALL ON DATABASE "$d" FROM PUBLIC;
            GRANT CONNECT, TEMPORARY, CREATE ON DATABASE "$d" TO "$u";
            SQL;
        $this->psql($sql);
        $this->psql("REVOKE CREATE ON SCHEMA public FROM PUBLIC;\nALTER SCHEMA public OWNER TO \"$u\";", $d);
        $this->log('ok', 'Role e banco criados com privilégios restritos ao próprio banco (senha enviada como verificador SCRAM).');

        // ------------------------------------------------------------- 5
        $confFile = $this->pgScalar('SHOW config_file');
        $hbaFile = $this->pgScalar('SHOW hba_file');
        $listen = $o['listen_addresses'];
        $this->step(5, "Configurando listen_addresses = '$listen' em $confFile");
        $q = escapeshellarg($confFile);
        $line = escapeshellarg("listen_addresses = '$listen'\t\t# managed by OpenGraph");
        $this->mustRoot(
            "set -e; f=$q; [ -e \"\$f.og-bak\" ] || cp -p \"\$f\" \"\$f.og-bak\"; "
            . "if grep -Eq '^[[:space:]]*#?[[:space:]]*listen_addresses[[:space:]]*=' \"\$f\"; then "
            . "  awk -v L=$line 'BEGIN{d=0} /^[[:space:]]*#?[[:space:]]*listen_addresses[[:space:]]*=/{ if(!d){print L; d=1}; next } {print}' \"\$f\" > \"\$f.og-tmp\" && cat \"\$f.og-tmp\" > \"\$f\" && rm -f \"\$f.og-tmp\"; "
            . "else printf '%s\\n' $line >> \"\$f\"; fi; grep -E '^listen_addresses' \"\$f\"",
            'Falha ao editar postgresql.conf'
        );
        $this->log('ok', 'postgresql.conf atualizado (backup em .og-bak).');

        // ------------------------------------------------------------- 6
        $ssl = $this->pgScalar('SHOW ssl') === 'on';
        $type = $ssl ? 'hostssl' : 'host';
        $cidr = $o['allowed_cidr'];
        $hbaLine = sprintf('%-8s %-16s %-16s %-24s scram-sha-256  # opengraph', $type, $d, $u, $cidr);
        $this->step(6, "Liberando $cidr no pg_hba.conf ($type / scram-sha-256)");
        $hq = escapeshellarg($hbaFile);
        $hl = escapeshellarg($hbaLine);
        $this->mustRoot(
            "set -e; f=$hq; [ -e \"\$f.og-bak\" ] || cp -p \"\$f\" \"\$f.og-bak\"; grep -qxF $hl \"\$f\" || printf '%s\\n' $hl >> \"\$f\"",
            'Falha ao editar pg_hba.conf'
        );
        $this->log('ok', "Regra adicionada: $hbaLine");
        if (!$ssl) {
            $this->log('warn', 'SSL desativado no servidor PostgreSQL; a conexão não será criptografada.');
        }

        // ------------------------------------------------------------- 7
        $this->step(7, 'Verificando firewall (ufw / nftables) para 5432/tcp');
        $family = str_contains($cidr, ':') ? 'ip6' : 'ip';
        $c = escapeshellarg($cidr);
        $nftRule = "$family saddr $cidr tcp dport 5432 accept comment \"opengraph-pg\"";
        $fw = <<<BASH
            if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
              ufw allow proto tcp from $c to any port 5432 comment 'OpenGraph PostgreSQL' >/dev/null && echo FW=ufw
            elif systemctl is-active --quiet nftables 2>/dev/null; then
              if nft list chain inet filter input >/dev/null 2>&1; then
                nft list chain inet filter input | grep -q 'opengraph-pg' || nft insert rule inet filter input $family saddr $cidr tcp dport 5432 accept comment '"opengraph-pg"'
                if [ -f /etc/nftables.conf ] && ! grep -q 'opengraph-pg' /etc/nftables.conf; then
                  printf '\\n# OpenGraph: acesso PostgreSQL somente do servidor web\\ninsert rule inet filter input %s\\n' '$nftRule' >> /etc/nftables.conf
                fi
                echo FW=nftables
              else
                echo FW=nftables-nochain
              fi
            else
              echo FW=none
            fi
            BASH;
        $out = $this->mustRoot($fw, 'Falha ao configurar firewall');
        if (str_contains($out, 'FW=ufw')) {
            $this->log('ok', "ufw ativo: 5432/tcp liberado somente para $cidr.");
        } elseif (str_contains($out, 'FW=nftables-nochain')) {
            $this->log('warn', 'nftables ativo, mas sem chain "inet filter input"; revise manualmente a liberação de 5432/tcp.');
        } elseif (str_contains($out, 'FW=nftables')) {
            $this->log('ok', "nftables ativo: regra 5432/tcp para $cidr inserida e persistida em /etc/nftables.conf.");
        } else {
            $this->log('info', 'Nenhum firewall ativo (ufw/nftables). Recomenda-se restringir 5432/tcp na borda.');
        }

        // ------------------------------------------------------------- 8
        $this->step(8, 'Reiniciando PostgreSQL');
        $this->mustRoot('systemctl restart postgresql', 'Falha ao reiniciar o PostgreSQL');
        $this->mustRoot(
            'for i in $(seq 1 30); do runuser -u postgres -- pg_isready -q && exit 0; sleep 1; done; exit 1',
            'PostgreSQL não ficou pronto após o restart',
            null,
            60
        );
        $this->log('ok', 'PostgreSQL reiniciado e aceitando conexões.');
        $this->ssh->disconnect();

        $this->result = [
            'host'    => $o['host'],
            'port'    => 5432,
            'name'    => $d,
            'user'    => $u,
            'password' => (string) $o['db_password'],
            'sslmode' => $ssl ? 'require' : 'prefer',
        ];
    }
}
