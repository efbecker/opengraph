<?php
declare(strict_types=1);

namespace OpenGraph\Tls;

/**
 * HTTPS certificate sent in Admin → "Domínio & HTTPS".
 *
 * Pure functions on top of ext-openssl, with no database or environment access, so
 * that the web app (www-data) and the root agent (bin/tls-agent.php) validate the
 * same way: the agent includes this file directly and checks everything again.
 */
final class Certificate
{
    public const DOMAIN_RE = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';
    public const MAX_FILE_BYTES = 262144;

    public static function normalizeDomain(string $domain): string
    {
        $d = strtolower(trim($domain));
        $d = (string) preg_replace('#^https?://#', '', $d);
        $d = rtrim(explode('/', $d, 2)[0], '.');
        if (!preg_match(self::DOMAIN_RE, $d) || filter_var($d, FILTER_VALIDATE_IP)) {
            throw new CertificateError('Domínio inválido. Use apenas o nome, ex.: noc.empresa.com.');
        }
        return $d;
    }

    /**
     * Validates the files and returns what is stored: the full chain (leaf first) and the
     * key, both as PEM, plus the public details.
     *
     * @return array{domain:string,fullchain:string,key:string,info:array<string,mixed>}
     */
    public static function prepare(string $domain, string $certData, string $keyData, ?string $chainData = null, bool $checkDates = true): array
    {
        $domain = self::normalizeDomain($domain);
        if (trim($certData) === '') {
            throw new CertificateError('Envie o arquivo do certificado.');
        }
        if (trim($keyData) === '') {
            throw new CertificateError('Envie o arquivo da chave privada.');
        }
        $pems = self::certPems($certData, 'do certificado');
        if ($chainData !== null && trim($chainData) !== '') {
            $pems = array_merge($pems, self::certPems($chainData, 'da cadeia intermediária'));
        }
        $key = self::loadKey($keyData);

        $leaf = null;
        foreach ($pems as $pem) {
            // The key must belong to the server certificate, never to an intermediate CA.
            $bc = (string) ((openssl_x509_parse($pem) ?: [])['extensions']['basicConstraints'] ?? '');
            if (!str_contains($bc, 'CA:TRUE') && @openssl_x509_check_private_key($pem, $key)) {
                $leaf = $pem;
                break;
            }
        }
        if ($leaf === null) {
            throw new CertificateError('A chave privada não corresponde ao certificado enviado.');
        }
        $p = openssl_x509_parse($leaf) ?: [];
        $now = time();
        if ($checkDates && (int) ($p['validTo_time_t'] ?? 0) <= $now) {
            throw new CertificateError('Certificado vencido em ' . date('d/m/Y', (int) ($p['validTo_time_t'] ?? 0)) . '.');
        }
        if ($checkDates && (int) ($p['validFrom_time_t'] ?? 0) > $now) {
            throw new CertificateError('O certificado só passa a valer em ' . date('d/m/Y', (int) $p['validFrom_time_t']) . '.');
        }
        $names = self::dnsNames($p);
        $covered = false;
        foreach ($names as $n) {
            $covered = $covered || self::covers($n, $domain);
        }
        if (!$covered) {
            throw new CertificateError("O certificado não cobre $domain. Nomes no certificado: " . ($names ? implode(', ', $names) : 'nenhum') . '.');
        }

        // Leaf first, then the intermediates in the order given, without duplicates or self-signed roots.
        $chain = [$leaf];
        $seen = [self::fingerprint($leaf) => true];
        foreach ($pems as $pem) {
            $fp = self::fingerprint($pem);
            $c = openssl_x509_parse($pem) ?: [];
            if (isset($seen[$fp]) || ($c['subject'] ?? null) == ($c['issuer'] ?? 0)) {
                continue;
            }
            $seen[$fp] = true;
            $chain[] = $pem;
        }
        $fullchain = implode('', $chain);
        $keyPem = '';
        if (!openssl_pkey_export($key, $keyPem)) {
            throw new CertificateError('Não foi possível ler a chave privada.');
        }
        return ['domain' => $domain, 'fullchain' => $fullchain, 'key' => $keyPem, 'info' => self::describe($fullchain)];
    }

    /**
     * Public details of a stored full chain (never the key).
     *
     * @return array<string,mixed>
     */
    public static function describe(string $fullchain): array
    {
        $pems = self::certPems($fullchain, 'do certificado');
        $p = openssl_x509_parse($pems[0]) ?: [];
        $to = (int) ($p['validTo_time_t'] ?? 0);
        return [
            'subject' => self::name($p['subject'] ?? []),
            'issuer' => self::name($p['issuer'] ?? []),
            'names' => self::dnsNames($p),
            'not_before' => gmdate('c', (int) ($p['validFrom_time_t'] ?? 0)),
            'not_after' => gmdate('c', $to),
            'days_left' => (int) floor(($to - time()) / 86400),
            'chain_length' => count($pems),
            'fingerprint_sha256' => self::fingerprint($pems[0]),
        ];
    }

    public static function fingerprint(string $pem): string
    {
        return implode(':', str_split(strtoupper((string) openssl_x509_fingerprint($pem, 'sha256')), 2));
    }

    public static function covers(string $name, string $domain): bool
    {
        if ($name === $domain) {
            return true;
        }
        if (str_starts_with($name, '*.')) {
            $dot = strpos($domain, '.');
            return $dot !== false && $dot > 0 && substr($domain, $dot + 1) === substr($name, 2);
        }
        return false;
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<string> normalised PEM blocks */
    private static function certPems(string $data, string $label): array
    {
        if (strlen($data) > self::MAX_FILE_BYTES) {
            throw new CertificateError("Arquivo $label grande demais para um certificado.");
        }
        $out = [];
        if (str_contains($data, '-----BEGIN')) {
            if (preg_match('/-----BEGIN (ENCRYPTED |RSA |EC )?PRIVATE KEY-----/', $data) && !str_contains($data, 'CERTIFICATE-----')) {
                throw new CertificateError("O arquivo $label contém uma chave privada, não um certificado.");
            }
            preg_match_all('/-----BEGIN (?:X509 |TRUSTED )?CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END (?:X509 |TRUSTED )?CERTIFICATE-----/', $data, $m);
            foreach ($m[0] as $block) {
                $body = preg_replace('/-----[A-Z0-9 ]+-----|\s+/', '', $block);
                $out[] = self::pem((string) base64_decode((string) $body, true));
            }
            if (!$out) {
                throw new CertificateError("O arquivo $label não tem nenhum certificado PEM.");
            }
        } else {
            $out[] = self::pem($data); // DER (.cer/.der)
        }
        foreach ($out as $pem) {
            if (@openssl_x509_read($pem) === false) {
                throw new CertificateError("O arquivo $label não é um certificado PEM, CRT ou DER válido.");
            }
        }
        return $out;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    private static function loadKey(string $data): \OpenSSLAsymmetricKey
    {
        if (strlen($data) > self::MAX_FILE_BYTES) {
            throw new CertificateError('Arquivo da chave privada grande demais.');
        }
        if (str_contains($data, 'ENCRYPTED') || str_contains($data, 'Proc-Type: 4,ENCRYPTED')) {
            throw new CertificateError('A chave privada está protegida por senha. Envie a chave sem senha.');
        }
        if (str_contains($data, 'CERTIFICATE-----') && !str_contains($data, 'PRIVATE KEY-----')) {
            throw new CertificateError('O arquivo da chave privada contém um certificado, não a chave.');
        }
        $candidates = [$data];
        if (!str_contains($data, '-----BEGIN')) { // DER: PKCS#8, PKCS#1 (RSA) or SEC1 (EC)
            foreach (['PRIVATE KEY', 'RSA PRIVATE KEY', 'EC PRIVATE KEY'] as $t) {
                $candidates[] = "-----BEGIN $t-----\n" . chunk_split(base64_encode($data), 64, "\n") . "-----END $t-----\n";
            }
        } elseif (preg_match('/-----BEGIN ((?:RSA |EC )?PRIVATE KEY)-----.*?-----END \1-----/s', $data, $m)) {
            $candidates = [$m[0]];
        }
        foreach ($candidates as $c) {
            $k = @openssl_pkey_get_private($c, '');
            if ($k !== false) {
                return $k;
            }
        }
        while (openssl_error_string() !== false) {
            // drain the OpenSSL error queue
        }
        throw new CertificateError('Chave privada inválida ou em formato não suportado (use PEM/KEY sem senha).');
    }

    /** @param array<string,mixed> $p @return list<string> */
    private static function dnsNames(array $p): array
    {
        $names = [];
        foreach (explode(',', (string) ($p['extensions']['subjectAltName'] ?? '')) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 'DNS:')) {
                $names[] = strtolower(substr($part, 4));
            }
        }
        if (!$names && isset($p['subject']['CN'])) {
            $names = array_map('strtolower', (array) $p['subject']['CN']);
        }
        return array_values(array_unique($names));
    }

    /** @param array<string,mixed> $n */
    private static function name(array $n): string
    {
        foreach (['CN', 'O'] as $k) {
            if (!empty($n[$k])) {
                return is_array($n[$k]) ? (string) end($n[$k]) : (string) $n[$k];
            }
        }
        return '—';
    }
}
