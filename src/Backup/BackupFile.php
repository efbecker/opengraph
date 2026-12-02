<?php
declare(strict_types=1);

namespace OpenGraph\Backup;

/**
 * Backup file container.
 *
 * Plain:      gzip stream of lines (see BackupService for the line format).
 * Encrypted:  "OGBAKENC1\n" + salt(16) + chunks, each chunk =
 *             uint32 length | nonce(12) | AES-256-GCM ciphertext | tag(16)
 *             AAD = "ogbak|<index>|<final>" so chunks cannot be reordered, dropped or truncated.
 *             Key = Argon2id(password, salt) via libsodium.
 */
final class BackupFile
{
    public const MAGIC_ENC = "OGBAKENC1\n";
    private const CHUNK = 1048576;

    public static function isEncrypted(string $file): bool
    {
        $h = @fopen($file, 'rb');
        if (!$h) {
            throw new \RuntimeException('Arquivo de backup ilegível.');
        }
        $head = (string) fread($h, strlen(self::MAGIC_ENC));
        fclose($h);
        if ($head === self::MAGIC_ENC) {
            return true;
        }
        if (strncmp($head, "\x1f\x8b", 2) === 0) {
            return false;
        }
        throw new \RuntimeException('Formato desconhecido: não é um backup do OpenGraph (.ogbak).');
    }

    private static function key(string $password, string $salt): string
    {
        if (!function_exists('sodium_crypto_pwhash')) {
            throw new \RuntimeException('Extensão sodium ausente.');
        }
        return sodium_crypto_pwhash(
            32, $password, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
    }

    public static function encrypt(string $plainFile, string $outFile, string $password): void
    {
        $salt = random_bytes(16);
        $key = self::key($password, $salt);
        $in = fopen($plainFile, 'rb');
        $out = fopen($outFile, 'wb');
        if (!$in || !$out) {
            throw new \RuntimeException('Falha ao abrir arquivos para criptografia.');
        }
        fwrite($out, self::MAGIC_ENC . $salt);
        $i = 0;
        $buf = (string) fread($in, self::CHUNK);
        do {
            $next = feof($in) ? '' : (string) fread($in, self::CHUNK);
            $final = $next === '' ? 1 : 0;
            $nonce = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt($buf, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, "ogbak|$i|$final", 16);
            if ($ct === false) {
                throw new \RuntimeException('Falha na criptografia.');
            }
            fwrite($out, pack('N', strlen($ct)) . $nonce . $ct . $tag);
            $buf = $next;
            $i++;
        } while (!$final);
        fclose($in);
        fclose($out);
        sodium_memzero($key);
    }

    public static function decrypt(string $encFile, string $outFile, string $password): void
    {
        $in = fopen($encFile, 'rb');
        $out = fopen($outFile, 'wb');
        if (!$in || !$out) {
            throw new \RuntimeException('Falha ao abrir arquivos para descriptografia.');
        }
        if (fread($in, strlen(self::MAGIC_ENC)) !== self::MAGIC_ENC) {
            throw new \RuntimeException('Arquivo não está criptografado.');
        }
        $salt = (string) fread($in, 16);
        $key = self::key($password, $salt);
        $i = 0;
        $done = false;
        while (!$done) {
            $len = fread($in, 4);
            if ($len === false || strlen($len) !== 4) {
                throw new \RuntimeException('Arquivo criptografado truncado (incompleto).');
            }
            $n = unpack('N', $len)[1];
            if ($n > self::CHUNK + 64) {
                throw new \RuntimeException('Arquivo criptografado corrompido.');
            }
            $nonce = (string) fread($in, 12);
            $ct = $n > 0 ? (string) fread($in, $n) : '';
            $tag = (string) fread($in, 16);
            $pt = false;
            foreach ([0, 1] as $final) {
                $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, "ogbak|$i|$final");
                if ($pt !== false) {
                    $done = $final === 1;
                    break;
                }
            }
            if ($pt === false) {
                throw new \RuntimeException($i === 0 ? 'Senha do backup incorreta.' : 'Arquivo criptografado corrompido ou alterado.');
            }
            fwrite($out, $pt);
            $i++;
        }
        if (fread($in, 1) !== '') {
            throw new \RuntimeException('Dados extras após o fim do arquivo criptografado.');
        }
        fclose($in);
        fclose($out);
        sodium_memzero($key);
    }
}
