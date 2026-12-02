<?php
declare(strict_types=1);

namespace OpenGraph\Mail;

/**
 * Small dependency-free SMTP client (RFC 5321) with:
 *  - security: none | ssl (implicit TLS, 465) | starttls (587/25)
 *  - AUTH PLAIN / LOGIN
 *  - full handshake transcript (credentials redacted) for troubleshooting
 */
final class SmtpClient
{
    /** @var resource|null */
    private $sock = null;
    /** @var list<string> */
    public array $transcript = [];

    /**
     * @param array{host:string,port:int,security:string,username:?string,password:?string,timeout_s?:int,verify_ssl?:bool} $cfg
     */
    public function __construct(private array $cfg)
    {
    }

    /**
     * @param list<string> $to
     */
    public function send(string $fromEmail, string $fromName, array $to, string $subject, string $html, string $text = ''): void
    {
        try {
            $this->connect();
            $this->cmd('MAIL FROM:<' . $this->addr($fromEmail) . '>', [250]);
            foreach ($to as $rcpt) {
                $this->cmd('RCPT TO:<' . $this->addr($rcpt) . '>', [250, 251]);
            }
            $this->cmd('DATA', [354]);
            $msg = $this->buildMessage($fromEmail, $fromName, $to, $subject, $html, $text);
            // dot-stuffing
            $msg = preg_replace('/^\./m', '..', $msg);
            $this->write($msg . "\r\n.", '[mensagem ' . strlen($msg) . ' bytes]');
            $this->expect([250]);
            $this->cmd('QUIT', [221], false);
        } finally {
            if ($this->sock) {
                fclose($this->sock);
                $this->sock = null;
            }
        }
    }

    private function connect(): void
    {
        $host = $this->cfg['host'];
        $port = (int) $this->cfg['port'];
        $sec = $this->cfg['security'];
        $timeout = (int) ($this->cfg['timeout_s'] ?? 15);
        $verify = (bool) ($this->cfg['verify_ssl'] ?? true);
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify,
            'peer_name' => $host, 'SNI_enabled' => true,
        ]]);
        $remote = ($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $this->transcript[] = "* Conectando em $remote (timeout {$timeout}s)";
        $sock = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw $this->fail("Falha de conexão: $errstr ($errno)");
        }
        $this->sock = $sock;
        stream_set_timeout($sock, $timeout);
        $this->expect([220]);
        $ehlo = $this->ehlo();
        if ($sec === 'starttls') {
            if (!preg_match('/\bSTARTTLS\b/i', $ehlo)) {
                throw $this->fail('Servidor não anuncia STARTTLS.');
            }
            $this->cmd('STARTTLS', [220]);
            $ok = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if (!$ok) {
                throw $this->fail('Falha no handshake TLS (STARTTLS). Verifique o certificado do servidor.');
            }
            $this->transcript[] = '* TLS negociado';
            $ehlo = $this->ehlo();
        }
        $user = (string) ($this->cfg['username'] ?? '');
        if ($user !== '') {
            $pass = (string) ($this->cfg['password'] ?? '');
            if (preg_match('/AUTH[ =][^\r\n]*\bPLAIN\b/i', $ehlo)) {
                $this->cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), [235], true, 'AUTH PLAIN ********');
            } elseif (preg_match('/AUTH[ =][^\r\n]*\bLOGIN\b/i', $ehlo)) {
                $this->cmd('AUTH LOGIN', [334]);
                $this->cmd(base64_encode($user), [334], true, '[usuário base64]');
                $this->cmd(base64_encode($pass), [235], true, '********');
            } else {
                throw $this->fail('Servidor não oferece AUTH PLAIN/LOGIN' . ($sec === 'none' ? ' (talvez exija TLS).' : '.'));
            }
        }
    }

    private function ehlo(): string
    {
        $name = gethostname() ?: 'opengraph.local';
        return $this->cmd('EHLO ' . preg_replace('/[^A-Za-z0-9.\-]/', '', $name), [250]);
    }

    private function addr(string $e): string
    {
        if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
            throw $this->fail("Endereço inválido: $e");
        }
        return $e;
    }

    /** @param list<int> $codes */
    private function cmd(string $line, array $codes, bool $strict = true, ?string $logAs = null): string
    {
        $this->write($line, $logAs);
        return $this->expect($codes, $strict);
    }

    private function write(string $data, ?string $logAs = null): void
    {
        $this->transcript[] = 'C: ' . ($logAs ?? $data);
        if (@fwrite($this->sock, $data . "\r\n") === false) {
            throw $this->fail('Falha ao escrever no socket.');
        }
    }

    /** @param list<int> $codes */
    private function expect(array $codes, bool $strict = true): string
    {
        $resp = '';
        while (($line = fgets($this->sock, 4096)) !== false) {
            $resp .= $line;
            $this->transcript[] = 'S: ' . rtrim($line);
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $meta = stream_get_meta_data($this->sock);
        if (!empty($meta['timed_out'])) {
            throw $this->fail('Tempo esgotado aguardando o servidor.');
        }
        $code = (int) substr($resp, 0, 3);
        if ($strict && !in_array($code, $codes, true)) {
            throw $this->fail("Resposta inesperada ($code), esperado " . implode('/', $codes) . '.');
        }
        return $resp;
    }

    private function fail(string $msg): SmtpException
    {
        $this->transcript[] = '! ' . $msg;
        return new SmtpException($msg, $this->transcript);
    }

    private static function header(string $v): string
    {
        return preg_match('/[^\x20-\x7e]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v;
    }

    /** @param list<string> $to */
    private function buildMessage(string $fromEmail, string $fromName, array $to, string $subject, string $html, string $text): string
    {
        $boundary = 'og-' . bin2hex(random_bytes(12));
        $domain = substr(strrchr($fromEmail, '@') ?: '@opengraph.local', 1);
        $text = $text !== '' ? $text : trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
        $h = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . self::header(str_replace(['"', "\r", "\n"], '', $fromName)) . " <$fromEmail>",
            'To: ' . implode(', ', $to),
            'Subject: ' . self::header(str_replace(["\r", "\n"], ' ', $subject)),
            'Message-ID: <' . bin2hex(random_bytes(16)) . "@$domain>",
            'MIME-Version: 1.0',
            'X-Mailer: OpenGraph',
            "Content-Type: multipart/alternative; boundary=\"$boundary\"",
        ];
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--$boundary--";
        return implode("\r\n", $h) . "\r\n\r\n" . $body;
    }
}
