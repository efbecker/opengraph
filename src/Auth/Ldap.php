<?php
declare(strict_types=1);

namespace OpenGraph\Auth;

use OpenGraph\Core\Database;
use OpenGraph\Security\Crypto;

/**
 * Active Directory / LDAP authentication.
 *
 * Flow for a user marked "Active Directory" in Administração → Usuários:
 *  1. bind with the service account (or with the user's own UPN when none is configured);
 *  2. look the account up by sAMAccountName (the user name stored in OpenGraph, never the
 *     raw login text), reject disabled accounts and, optionally, users outside a group;
 *  3. bind as the user's DN with the typed password: AD itself checks the password,
 *     lockout, expiry and "must change password".
 *
 * The password is never stored. The service account password is encrypted with
 * AES-256-GCM (purpose "ldap").
 */
final class Ldap
{
    public const PURPOSE = 'ldap';
    // userAccountControl: ACCOUNTDISABLE
    private const UAC_DISABLED = 0x2;
    // LDAP_MATCHING_RULE_IN_CHAIN: nested group membership.
    private const IN_CHAIN = '1.2.840.113556.1.4.1941';

    /** @param array<string,mixed> $cfg */
    public function __construct(private array $cfg, private ?string $bindPassword = null)
    {
    }

    public static function available(): bool
    {
        return extension_loaded('ldap');
    }

    /** @return array<string,mixed> settings row ([] before migration 0009) */
    public static function settings(): array
    {
        try {
            return Database::get()->one('SELECT * FROM ldap_settings WHERE id = 1') ?? [];
        } catch (\PDOException) {
            return [];
        }
    }

    public static function enabled(): bool
    {
        $s = self::settings();
        return !empty($s['enabled']) && trim((string) ($s['hosts'] ?? '')) !== '';
    }

    public static function fromSettings(?array $s = null, ?Crypto $crypto = null): self
    {
        $s ??= self::settings();
        $pw = null;
        if (!empty($s['bind_password_enc'])) {
            $pw = ($crypto ?? Crypto::fromEnv())->decrypt((string) $s['bind_password_enc'], self::PURPOSE);
        }
        return new self($s, $pw);
    }

    /**
     * Checks the user's password against the AD.
     *
     * @return array{ok:bool,reason:string,message:string,attrs?:array<string,string>}
     *   reason: ok | bad_credentials | disabled | locked | expired | must_change | not_found | not_in_group | unavailable
     */
    public function authenticate(string $username, string $password): array
    {
        if (!self::available()) {
            return self::fail('unavailable', 'Login pelo Active Directory indisponível: extensão php-ldap não instalada no servidor.');
        }
        // An empty password is an "unauthenticated bind" and AD answers success: never allow it.
        if ($password === '' || $username === '' || strlen($password) > 1024) {
            return self::fail('bad_credentials', 'Usuário ou senha inválidos.');
        }
        try {
            $conn = $this->connect();
        } catch (\RuntimeException $e) {
            return self::fail('unavailable', $e->getMessage());
        }
        try {
            $hasService = trim((string) ($this->cfg['bind_dn'] ?? '')) !== '';
            if ($hasService) {
                if (!@ldap_bind($conn, (string) $this->cfg['bind_dn'], (string) $this->bindPassword)) {
                    error_log('[opengraph] LDAP service bind failed: ' . self::diag($conn));
                    return self::fail('unavailable', 'Não foi possível consultar o Active Directory (conta de serviço recusada). Contate o administrador.');
                }
            } elseif (!@ldap_bind($conn, $this->upn($username), $password)) {
                return self::bindFailure($conn);
            }
            $entry = $this->findUser($conn, $username);
            if ($entry === null) {
                return self::fail('not_found', 'Usuário ou senha inválidos.');
            }
            // Password first: account states are only reported to whoever knows the password.
            if ($hasService && !@ldap_bind($conn, $entry['dn'], $password)) {
                return self::bindFailure($conn);
            }
            if (((int) ($entry['useraccountcontrol'] ?? 0)) & self::UAC_DISABLED) {
                return self::fail('disabled', 'Conta desativada no Active Directory.');
            }
            if ($hasService && !@ldap_bind($conn, (string) $this->cfg['bind_dn'], (string) $this->bindPassword)) {
                return self::fail('unavailable', 'Não foi possível consultar o Active Directory. Contate o administrador.');
            }
            if (!$this->inRequiredGroup($conn, $entry['dn'])) {
                return self::fail('not_in_group', 'Seu usuário do Active Directory não está no grupo autorizado a usar o OpenGraph.');
            }
            return ['ok' => true, 'reason' => 'ok', 'message' => '', 'attrs' => $entry];
        } finally {
            @ldap_unbind($conn);
        }
    }

    /**
     * Admin "Testar conexão": service bind, base DN readable and, optionally, a user lookup
     * (and password check when a test password is given).
     *
     * @return list<array{ok:bool,msg:string}>
     */
    public function test(string $username = '', string $password = ''): array
    {
        $out = [];
        if (!self::available()) {
            return [['ok' => false, 'msg' => 'Extensão php-ldap não instalada. Rode o install.sh atualizado (instala php-ldap).']];
        }
        $t = microtime(true);
        try {
            $conn = $this->connect();
        } catch (\RuntimeException $e) {
            return [['ok' => false, 'msg' => $e->getMessage()]];
        }
        try {
            $hasService = trim((string) ($this->cfg['bind_dn'] ?? '')) !== '';
            if ($hasService) {
                if (!@ldap_bind($conn, (string) $this->cfg['bind_dn'], (string) $this->bindPassword)) {
                    $out[] = ['ok' => false, 'msg' => 'Conta de serviço recusada: ' . self::diag($conn)];
                    return $out;
                }
                $out[] = ['ok' => true, 'msg' => sprintf('Conectado e autenticado com a conta de serviço (%d ms).', (int) ((microtime(true) - $t) * 1000))];
            } else {
                $out[] = ['ok' => true, 'msg' => 'Conexão aberta. Sem conta de serviço: cada usuário faz bind com o próprio UPN (usuario@' . ($this->cfg['domain'] ?: 'dominio') . ').'];
                if ($username === '' || $password === '') {
                    $out[] = ['ok' => true, 'msg' => 'Informe um usuário e senha de teste para validar a busca no AD.'];
                    return $out;
                }
                if (!@ldap_bind($conn, $this->upn($username), $password)) {
                    $out[] = ['ok' => false, 'msg' => 'Bind do usuário de teste falhou: ' . self::bindFailure($conn)['message'] . ' (' . self::diag($conn) . ')'];
                    return $out;
                }
            }
            $base = (string) ($this->cfg['base_dn'] ?? '');
            $r = @ldap_read($conn, $base, '(objectClass=*)', ['dn']);
            $out[] = $r ? ['ok' => true, 'msg' => "Base DN encontrada: $base"] : ['ok' => false, 'msg' => "Base DN não encontrada ou sem permissão de leitura: $base (" . self::diag($conn) . ')'];
            if ($username !== '') {
                $entry = $this->findUser($conn, $username);
                if ($entry === null) {
                    $out[] = ['ok' => false, 'msg' => "Usuário \"$username\" não encontrado (sAMAccountName) em $base."];
                    return $out;
                }
                $out[] = ['ok' => true, 'msg' => 'Usuário encontrado: ' . $entry['dn'] . ($entry['mail'] ? ' · ' . $entry['mail'] : '')];
                if (((int) ($entry['useraccountcontrol'] ?? 0)) & self::UAC_DISABLED) {
                    $out[] = ['ok' => false, 'msg' => 'A conta está desativada no AD.'];
                }
                if (trim((string) ($this->cfg['required_group'] ?? '')) !== '') {
                    $in = $this->inRequiredGroup($conn, $entry['dn']);
                    $out[] = ['ok' => $in, 'msg' => $in ? 'Usuário pertence ao grupo autorizado.' : 'Usuário NÃO pertence ao grupo autorizado.'];
                }
                if ($password !== '' && $hasService) {
                    $ok = @ldap_bind($conn, $entry['dn'], $password);
                    $out[] = $ok ? ['ok' => true, 'msg' => 'Senha do usuário de teste aceita pelo AD.']
                        : ['ok' => false, 'msg' => 'Senha do usuário de teste recusada: ' . self::bindFailure($conn)['message']];
                }
            }
            return $out;
        } finally {
            @ldap_unbind($conn);
        }
    }

    /** @return \LDAP\Connection */
    private function connect()
    {
        $hosts = preg_split('/[\s,;]+/', trim((string) ($this->cfg['hosts'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$hosts) {
            throw new \RuntimeException('Nenhum servidor do Active Directory configurado.');
        }
        $enc = (string) ($this->cfg['encryption'] ?? 'ldaps');
        $port = (int) ($this->cfg['port'] ?? ($enc === 'ldaps' ? 636 : 389));
        $scheme = $enc === 'ldaps' ? 'ldaps' : 'ldap';
        $uris = implode(' ', array_map(static function (string $h) use ($scheme, $port): string {
            if (!preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9A-Fa-f:]+\]$/', $h)) {
                throw new \RuntimeException("Servidor do AD inválido: $h");
            }
            return "$scheme://$h:$port";
        }, $hosts));
        $verify = !empty($this->cfg['verify_tls']);
        // TLS options must be set before the connection (libldap creates the TLS context lazily).
        @ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $verify ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        $conn = @ldap_connect($uris);
        if (!$conn) {
            throw new \RuntimeException('Endereço do Active Directory inválido.');
        }
        $timeout = max(1, min(60, (int) ($this->cfg['timeout_s'] ?? 8)));
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $timeout);
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $timeout);
        @ldap_set_option($conn, LDAP_OPT_X_TLS_REQUIRE_CERT, $verify ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        if (defined('LDAP_OPT_X_TLS_NEWCTX')) {
            // Apply the per-connection TLS option above (constant available in newer PHP builds).
            @ldap_set_option($conn, constant('LDAP_OPT_X_TLS_NEWCTX'), 0);
        }
        if ($enc === 'starttls' && !@ldap_start_tls($conn)) {
            throw new \RuntimeException('STARTTLS falhou no Active Directory: ' . self::diag($conn) . ($verify ? ' (confira o certificado do DC ou desmarque a validação)' : ''));
        }
        return $conn;
    }

    /** @return array<string,string>|null */
    private function findUser($conn, string $username): ?array
    {
        $u = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
        $base = (string) ($this->cfg['base_dn'] ?? '');
        $attrs = ['dn', 'samaccountname', 'mail', 'displayname', 'useraccountcontrol', 'userprincipalname'];
        // objectCategory is AD-specific; plain LDAP servers (Samba tests, OpenLDAP) may not have it.
        $entries = null;
        foreach (["(&(objectCategory=person)(objectClass=user)(sAMAccountName=$u))", "(sAMAccountName=$u)"] as $filter) {
            $res = @ldap_search($conn, $base, $filter, $attrs, 0, 2);
            if ($res) {
                $entries = ldap_get_entries($conn, $res);
                if (($entries['count'] ?? 0) > 0) {
                    break;
                }
            }
        }
        if (($entries['count'] ?? 0) !== 1) {
            return null;
        }
        $e = $entries[0];
        $get = static fn (string $k): string => isset($e[$k][0]) ? (string) $e[$k][0] : '';
        return [
            'dn' => (string) $e['dn'],
            'mail' => $get('mail'),
            'displayname' => $get('displayname'),
            'useraccountcontrol' => $get('useraccountcontrol'),
            'userprincipalname' => $get('userprincipalname'),
        ];
    }

    private function inRequiredGroup($conn, string $userDn): bool
    {
        $group = trim((string) ($this->cfg['required_group'] ?? ''));
        if ($group === '') {
            return true;
        }
        $g = ldap_escape($group, '', LDAP_ESCAPE_FILTER);
        $res = @ldap_read($conn, $userDn, '(memberOf:' . self::IN_CHAIN . ":=$g)", ['dn']);
        if ($res && ldap_count_entries($conn, $res) === 1) {
            return true;
        }
        // Non-AD servers without the in-chain rule: direct membership only.
        $res = @ldap_read($conn, $userDn, "(memberOf=$g)", ['dn']);
        return $res && ldap_count_entries($conn, $res) === 1;
    }

    private function upn(string $username): string
    {
        $domain = trim((string) ($this->cfg['domain'] ?? ''));
        return $domain !== '' ? "$username@$domain" : $username;
    }

    /** @return array{ok:false,reason:string,message:string} */
    private static function bindFailure($conn): array
    {
        $errno = ldap_errno($conn);
        $diag = self::diag($conn);
        // AD puts the reason in the diagnostic message: "... data 52e, v4563".
        if (preg_match('/data ([0-9a-f]{3})/i', $diag, $m)) {
            return match (strtolower($m[1])) {
                '533' => self::fail('disabled', 'Conta desativada no Active Directory.'),
                '775' => self::fail('locked', 'Conta bloqueada no Active Directory. Aguarde ou contate o suporte.'),
                '532', '701' => self::fail('expired', 'Sua senha ou conta do Active Directory expirou. Troque a senha no Windows e tente novamente.'),
                '773' => self::fail('must_change', 'O Active Directory exige que você troque a senha. Troque no Windows e tente novamente.'),
                default => self::fail('bad_credentials', 'Usuário ou senha inválidos.'),
            };
        }
        if ($errno === -1 || $errno === 81 || $errno === 91) {
            error_log('[opengraph] LDAP unavailable: ' . $diag);
            return self::fail('unavailable', 'Active Directory indisponível no momento. Tente novamente ou contate o administrador.');
        }
        return self::fail('bad_credentials', 'Usuário ou senha inválidos.');
    }

    private static function diag($conn): string
    {
        $msg = '';
        @ldap_get_option($conn, LDAP_OPT_DIAGNOSTIC_MESSAGE, $msg);
        $err = ldap_error($conn);
        return trim($err . ($msg ? " — $msg" : ''));
    }

    /** @return array{ok:false,reason:string,message:string} */
    private static function fail(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
