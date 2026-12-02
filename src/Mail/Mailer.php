<?php
declare(strict_types=1);

namespace OpenGraph\Mail;

use OpenGraph\Core\Database;
use OpenGraph\Security\Crypto;

final class Mailer
{
    public const PURPOSE = 'smtp-password';

    public function __construct(private Database $db, private Crypto $crypto)
    {
    }

    /** @return array<string,mixed> */
    public function settings(): array
    {
        return $this->db->one('SELECT * FROM smtp_settings WHERE id = 1') ?? [];
    }

    public function isConfigured(): bool
    {
        $s = $this->settings();
        return ($s['host'] ?? '') !== '' && ($s['from_email'] ?? '') !== '';
    }

    /**
     * @param array<string,mixed>|null $override unsaved settings (admin "test" button)
     * @return list<string> transcript
     */
    public function send(string $to, string $subject, string $html, ?array $override = null): array
    {
        $s = $override ?? $this->settings();
        if (($s['host'] ?? '') === '') {
            throw new SmtpException('Servidor SMTP não configurado.', []);
        }
        $password = $s['password'] ?? null;
        if ($password === null && !empty($s['password_enc'])) {
            $password = $this->crypto->decrypt($s['password_enc'], self::PURPOSE);
        }
        $client = new SmtpClient([
            'host' => (string) $s['host'],
            'port' => (int) $s['port'],
            'security' => (string) $s['security'],
            'username' => $s['username'] ?? null,
            'password' => $password,
            'timeout_s' => (int) ($s['timeout_s'] ?? 15),
            'verify_ssl' => (bool) ($s['verify_ssl'] ?? true),
        ]);
        $client->send((string) $s['from_email'], (string) ($s['from_name'] ?? 'OpenGraph'), [$to], $subject, $html);
        return $client->transcript;
    }

    public static function layout(string $title, string $bodyHtml): string
    {
        $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        return <<<HTML
            <!doctype html><html><body style="margin:0;background:#0b1220;font-family:Segoe UI,Arial,sans-serif;color:#dbe4f0">
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">
            <table width="560" cellpadding="0" cellspacing="0" style="background:#111a2e;border:1px solid #1f2b45;border-radius:12px">
            <tr><td style="padding:24px 28px;border-bottom:1px solid #1f2b45;font-size:18px;font-weight:600;color:#4fd1c5">◆ OpenGraph</td></tr>
            <tr><td style="padding:24px 28px;font-size:15px;line-height:1.6"><h2 style="margin:0 0 12px;font-size:18px;color:#fff">$t</h2>$bodyHtml</td></tr>
            <tr><td style="padding:16px 28px;border-top:1px solid #1f2b45;font-size:12px;color:#7d8aa5">Mensagem automática — não responda.</td></tr>
            </table></td></tr></table></body></html>
            HTML;
    }
}
