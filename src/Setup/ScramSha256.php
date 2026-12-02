<?php
declare(strict_types=1);

namespace OpenGraph\Setup;

/**
 * Builds a PostgreSQL SCRAM-SHA-256 password verifier locally, so the
 * plaintext database password never travels to (or is logged on) the
 * remote server during provisioning: CREATE ROLE ... PASSWORD '<verifier>'.
 */
final class ScramSha256
{
    public static function verifier(string $password, int $iterations = 4096): string
    {
        $salt = random_bytes(16);
        $salted = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $clientKey = hash_hmac('sha256', 'Client Key', $salted, true);
        $storedKey = hash('sha256', $clientKey, true);
        $serverKey = hash_hmac('sha256', 'Server Key', $salted, true);
        return sprintf(
            'SCRAM-SHA-256$%d:%s$%s:%s',
            $iterations,
            base64_encode($salt),
            base64_encode($storedKey),
            base64_encode($serverKey)
        );
    }
}
