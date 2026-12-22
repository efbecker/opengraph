<?php
declare(strict_types=1);

namespace OpenGraph\Zabbix;

/**
 * Zabbix JSON-RPC 2.0 client.
 *
 * Supports API tokens (Zabbix 5.4+, sent as "Authorization: Bearer" on 6.4+)
 * and username/password (user.login session, re-login on expiry).
 */
final class ZabbixClient
{
    private int $reqId = 0;
    public ?string $version;
    public ?string $session;
    public bool $sessionChanged = false;
    /** Set once the server can't even be reached: the other calls of this request fail at once. */
    private ?string $unreachable = null;

    public function __construct(
        private string $url,
        private string $authType,       // token | userpass
        private ?string $username,
        private string $secret,
        private bool $verifySsl = true,
        private int $timeout = 10,
        ?string $version = null,
        ?string $session = null,
        private ?float $deadline = null,   // microtime(): no call goes past this moment
    ) {
        $this->version = $version;
        $this->session = $session;
    }

    public function apiVersion(): string
    {
        if ($this->version === null) {
            $this->version = (string) $this->rpc('apiinfo.version', [], null);
        }
        return $this->version;
    }

    private function atLeast(string $v): bool
    {
        return version_compare($this->apiVersion(), $v, '>=');
    }

    /** Authenticated API call. */
    public function call(string $method, array $params = []): mixed
    {
        if ($method === 'apiinfo.version') {
            return $this->apiVersion();
        }
        $token = $this->authToken();
        try {
            return $this->rpc($method, $params, $token);
        } catch (ZabbixException $e) {
            // Expired user.login session: re-login once.
            if ($this->authType === 'userpass' && preg_match('/session|re-?login|not authori[sz]ed/i', $e->getMessage())) {
                $this->session = null;
                return $this->rpc($method, $params, $this->authToken());
            }
            throw $e;
        }
    }

    private function authToken(): string
    {
        if ($this->authType === 'token') {
            return $this->secret;
        }
        if ($this->session === null) {
            $key = $this->atLeast('5.4') ? 'username' : 'user';
            $this->session = (string) $this->rpc('user.login', [$key => $this->username, 'password' => $this->secret], null);
            $this->sessionChanged = true;
        }
        return $this->session;
    }

    private function rpc(string $method, array $params, ?string $auth): mixed
    {
        if ($this->unreachable !== null) {
            throw new ZabbixException($this->unreachable);
        }
        $payload = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params ?: new \stdClass(), 'id' => ++$this->reqId];
        $headers = ['Content-Type: application/json-rpc', 'Accept: application/json', 'User-Agent: OpenGraph/' . (defined('OG_VERSION') ? OG_VERSION : '1')];
        if ($auth !== null) {
            if ($this->atLeast('6.4')) {
                $headers[] = 'Authorization: Bearer ' . $auth;
            } else {
                $payload['auth'] = $auth;
            }
        }
        $timeoutMs = $this->timeout * 1000;
        if ($this->deadline !== null) {
            $timeoutMs = min($timeoutMs, (int) (($this->deadline - microtime(true)) * 1000));
            if ($timeoutMs < 100) {
                throw new ZabbixException('O Zabbix demorou demais para responder; este painel tenta de novo na próxima atualização.');
            }
        }
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
            CURLOPT_TIMEOUT_MS     => $timeoutMs,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_ENCODING       => '',
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $connected = curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
        curl_close($ch);
        if ($body === false) {
            if (!$connected) {
                $this->unreachable = "Falha de comunicação com o Zabbix: $err";
            }
            throw new ZabbixException("Falha de comunicação com o Zabbix: $err");
        }
        if ($status >= 400) {
            throw new ZabbixException("Zabbix respondeu HTTP $status.");
        }
        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            throw new ZabbixException('Resposta inválida (não é JSON-RPC). Verifique se a URL termina em /api_jsonrpc.php.');
        }
        if (isset($data['error'])) {
            $msg = trim(($data['error']['message'] ?? 'Erro') . ' ' . ($data['error']['data'] ?? ''));
            throw new ZabbixException("Zabbix API: $msg", (int) ($data['error']['code'] ?? 0));
        }
        return $data['result'] ?? null;
    }
}
