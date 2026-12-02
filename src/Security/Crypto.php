<?php
declare(strict_types=1);

namespace OpenGraph\Security;

use OpenGraph\Core\Env;

/**
 * AES-256-GCM authenticated encryption for secrets stored in PostgreSQL
 * (Zabbix tokens/passwords, SMTP password).
 *
 * - Master key: APP_KEY in .env ("base64:<32 random bytes>").
 * - Per-purpose data key derived with HKDF-SHA256 (key separation).
 * - Random 96-bit nonce per message, 128-bit tag, optional AAD binding the
 *   ciphertext to its row/column so values cannot be swapped between records.
 * - Envelope: "v1:" . base64(nonce | tag | ciphertext)
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_LEN = 12;
    private const TAG_LEN = 16;
    private const PREFIX = 'v1:';

    public function __construct(private string $masterKey)
    {
        if (strlen($masterKey) !== 32) {
            throw new \InvalidArgumentException('APP_KEY must decode to exactly 32 bytes.');
        }
    }

    public static function fromEnv(): self
    {
        return new self(self::decodeKey((string) Env::get('APP_KEY', '')));
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public static function decodeKey(string $key): string
    {
        if (str_starts_with($key, 'base64:')) {
            $raw = base64_decode(substr($key, 7), true);
            if ($raw === false) {
                throw new \InvalidArgumentException('APP_KEY is not valid base64.');
            }
            return $raw;
        }
        return $key;
    }

    private function dataKey(string $purpose): string
    {
        return hash_hkdf('sha256', $this->masterKey, 32, 'opengraph:' . $purpose, 'opengraph-v1');
    }

    public function encrypt(string $plaintext, string $purpose = 'secret', string $aad = ''): string
    {
        $nonce = random_bytes(self::NONCE_LEN);
        $tag = '';
        $ct = openssl_encrypt($plaintext, self::CIPHER, $this->dataKey($purpose), OPENSSL_RAW_DATA, $nonce, $tag, $aad, self::TAG_LEN);
        if ($ct === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return self::PREFIX . base64_encode($nonce . $tag . $ct);
    }

    public function decrypt(string $envelope, string $purpose = 'secret', string $aad = ''): string
    {
        if (!str_starts_with($envelope, self::PREFIX)) {
            throw new \RuntimeException('Unknown ciphertext format.');
        }
        $raw = base64_decode(substr($envelope, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < self::NONCE_LEN + self::TAG_LEN) {
            throw new \RuntimeException('Malformed ciphertext.');
        }
        $nonce = substr($raw, 0, self::NONCE_LEN);
        $tag = substr($raw, self::NONCE_LEN, self::TAG_LEN);
        $ct = substr($raw, self::NONCE_LEN + self::TAG_LEN);
        $pt = openssl_decrypt($ct, self::CIPHER, $this->dataKey($purpose), OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if ($pt === false) {
            throw new \RuntimeException('Decryption failed (wrong APP_KEY or tampered data).');
        }
        return $pt;
    }
}
