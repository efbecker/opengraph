<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\Ldap;
use OpenGraph\Auth\TwoFactor;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\SecurityLog;
use OpenGraph\Core\Session;

/**
 * "Segurança da conta": self-service two-factor authentication (TOTP).
 */
final class AccountController extends Controller
{
    /** Paths a user who still has to enrol in 2FA may reach. */
    public const ENROLL_ALLOWED = [
        '/account/security', '/api/me', '/api/me/2fa', '/api/me/2fa/setup', '/api/me/2fa/enable',
        '/api/me/password', '/api/auth/logout',
    ];

    public function page(Request $req): void
    {
        $u = Auth::user();
        if (!$u) {
            Response::redirect('/login?next=/account/security');
        }
        $must = TwoFactor::mustEnroll($u);
        $changePw = Auth::mustChangePassword($u);
        if (!$must && !$changePw && (isset($req->query['enroll']) || isset($req->query['change_password']))) {
            // Sent here by an old redirect, but the policy does not require 2FA for this user.
            $next = AuthController::safeNext((string) ($req->query['next'] ?? ''));
            Response::redirect(str_starts_with($next, '/account/security') ? '/dashboards' : $next);
        }
        Response::view('account', ['user' => $u, 'mustEnroll' => $must && !$changePw, 'mustChangePassword' => $changePw]);
    }

    public function status(Request $req): void
    {
        $u = Auth::require($req);
        $tf = TwoFactor::make();
        Response::json([
            'enabled' => !empty($u['totp_enabled_at']),
            'enabled_at' => $u['totp_enabled_at'] ?? null,
            'required' => TwoFactor::requiredForUser($u),
            'required_by_admin' => TwoFactor::flag($u['require_2fa'] ?? null),
            'must_change_password' => Auth::mustChangePassword($u),
            'auth_source' => $u['auth_source'] ?? 'local',
            'available' => TwoFactor::settings()['available'],
            'recovery_left' => !empty($u['totp_enabled_at']) ? $tf->remainingRecoveryCodes((int) $u['id']) : 0,
        ]);
    }

    public function setup(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        if (!TwoFactor::settings()['available']) {
            throw new HttpException(503, 'Atualização do banco pendente (migration 0004). Aplique as migrations em /setup.');
        }
        if (!empty($u['totp_enabled_at'])) {
            throw new HttpException(409, 'A verificação em duas etapas já está ativa. Desative-a antes de configurar outro aplicativo.');
        }
        Response::json(TwoFactor::make()->beginEnrollment($u));
    }

    public function enable(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        if (!empty($u['totp_enabled_at'])) {
            throw new HttpException(409, 'A verificação em duas etapas já está ativa.');
        }
        try {
            $codes = TwoFactor::make()->confirmEnrollment($u, (string) $req->input('code', ''));
        } catch (\DomainException $e) {
            throw new HttpException(409, $e->getMessage());
        }
        if ($codes === null) {
            throw new HttpException(422, 'Código incorreto. Confira se o relógio do celular está certo e tente o código atual.');
        }
        Audit::log($req, (int) $u['id'], 'auth.2fa_enabled', 'user', $u['id']);
        SecurityLog::event('2fa enabled', $req->ip(), (string) $u['email']);
        Response::json(['ok' => true, 'recovery_codes' => $codes]);
    }

    public function recoveryCodes(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $this->requireSecondFactor($req, $u);
        $codes = TwoFactor::make()->regenerateRecoveryCodes((int) $u['id']);
        Audit::log($req, (int) $u['id'], 'auth.2fa_recovery_regenerated', 'user', $u['id']);
        Response::json(['ok' => true, 'recovery_codes' => $codes]);
    }

    public function disable(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        if (TwoFactor::requiredForUser($u)) {
            throw new HttpException(422, 'A política de segurança exige verificação em duas etapas para o seu perfil. Para trocar de celular, gere novos códigos ou peça a um administrador para resetar o 2FA.');
        }
        $password = (string) $req->input('password', '');
        if (($u['auth_source'] ?? 'local') === 'ldap') {
            // AD account: the current password is checked against the Active Directory.
            if (!Ldap::fromSettings(null, $this->crypto())->authenticate((string) $u['username'], $password)['ok']) {
                throw new HttpException(422, 'Senha atual incorreta.');
            }
        } else {
            $hash = (string) $this->db()->scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $u['id']]);
            if (!password_verify($password, $hash)) {
                throw new HttpException(422, 'Senha atual incorreta.');
            }
        }
        $this->requireSecondFactor($req, $u);
        TwoFactor::make()->disable((int) $u['id'], false);
        Audit::log($req, (int) $u['id'], 'auth.2fa_disabled', 'user', $u['id']);
        SecurityLog::event('2fa disabled', $req->ip(), (string) $u['email']);
        Response::json(['ok' => true]);
    }

    private function requireSecondFactor(Request $req, array $u): void
    {
        if (empty($u['totp_enabled_at'])) {
            throw new HttpException(409, 'A verificação em duas etapas não está ativa.');
        }
        if (TwoFactor::make()->verify((int) $u['id'], (string) $req->input('code', '')) === null) {
            Audit::log($req, (int) $u['id'], 'auth.mfa_failed', 'user', $u['id'], ['context' => 'account']);
            SecurityLog::authFailure($req->ip(), (string) $u['email'], 'bad_2fa_code');
            throw new HttpException(422, 'Código de verificação inválido ou já utilizado.');
        }
    }
}
