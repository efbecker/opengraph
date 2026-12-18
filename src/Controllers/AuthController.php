<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\Ldap;
use OpenGraph\Auth\TwoFactor;
use OpenGraph\Core\Audit;
use OpenGraph\Core\Env;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\SecurityLog;
use OpenGraph\Core\Session;
use OpenGraph\Mail\Mailer;
use OpenGraph\Security\RateLimiter;

final class AuthController extends Controller
{
    // Used to keep timing constant when the e-mail does not exist.
    private const MFA_TTL = 300;
    private const MFA_MAX_TRIES = 5;
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$RElaNUhrb1FNYzR0eWF5eA$+HgAUgettejeoCYSBLkKohEgUBvC2SU38MIHsoubKkQ';

    public function loginPage(Request $req): void
    {
        if (Auth::user()) {
            Response::redirect('/dashboards');
        }
        Response::view('login', ['next' => self::safeNext((string) ($req->query['next'] ?? ''))]);
    }

    /**
     * Where to go right after a successful login. The 2FA set-up page is only a landing
     * page when the policy really requires it for this user's role: a stale
     * ?next=/account/security (expired session, shared browser, old bookmark) must never
     * push an optional-2FA user (e.g. a NOC Viewer TV) into the enrolment screen.
     */
    public static function landing(array $user, string $next): string
    {
        $next = self::safeNext($next);
        if (Auth::mustChangePassword($user)) {
            $after = str_starts_with($next, '/account/security') ? '/dashboards' : $next;
            return '/account/security?change_password=1&next=' . rawurlencode($after);
        }
        if (TwoFactor::mustEnroll($user)) {
            $after = str_starts_with($next, '/account/security') ? '/dashboards' : $next;
            return '/account/security?enroll=1&next=' . rawurlencode($after);
        }
        return str_starts_with($next, '/account/security') ? '/dashboards' : $next;
    }

    public static function safeNext(string $next): string
    {
        return preg_match('#^/(?!/)[A-Za-z0-9/_\-?=&.%]*$#', $next) ? $next : '/dashboards';
    }

    public function login(Request $req): void
    {
        Session::verifyCsrf($req);
        $limiter = new RateLimiter($this->db());
        $ip = $req->ip();
        if (($wait = $limiter->ipBlockedFor($ip)) > 0) {
            SecurityLog::authFailure($ip, (string) $req->input('login', $req->input('email', '')), 'ip_blocked');
            throw new HttpException(429, 'Muitas tentativas a partir deste IP. Tente novamente em ' . (int) ceil($wait / 60) . ' min.');
        }
        $login = Auth::normaliseLogin((string) $req->input('login', $req->input('email', '')));
        $password = (string) $req->input('password', '');
        if ($login === '' || $password === '' || strlen($password) > 1024 || strlen($login) > 254) {
            throw new HttpException(422, 'Informe usuário (ou e-mail) e senha.');
        }
        $user = $this->findLoginUser($login);
        // Rate limiting and audit always use the account e-mail when the account exists.
        $email = $user ? (string) $user['email'] : $login;
        $isLdap = $user && $user['auth_source'] === 'ldap';
        $ldapResult = null;
        if ($user && $user['locked']) {
            $limiter->record($ip, $email, false);
            Audit::log($req, (int) $user['id'], 'auth.login_locked', 'user', $user['id']);
            SecurityLog::authFailure($ip, $email, 'account_locked');
            throw new HttpException(423, 'Conta temporariamente bloqueada por excesso de tentativas. Tente em ' . max(1, (int) ceil($user['lock_secs'] / 60)) . ' min.');
        }
        if ($isLdap) {
            if (!Ldap::enabled()) {
                $limiter->record($ip, $email, false);
                throw new HttpException(503, 'O login pelo Active Directory está desativado. Contate o administrador.');
            }
            $ldapResult = Ldap::fromSettings(null, $this->crypto())->authenticate((string) $user['username'], $password);
            $valid = $ldapResult['ok'];
            if ($ldapResult['reason'] === 'unavailable') {
                Audit::log($req, (int) $user['id'], 'auth.ldap_unavailable', 'user', $user['id'], ['error' => $ldapResult['message']]);
                throw new HttpException(503, $ldapResult['message']);
            }
        } else {
            $valid = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);
        }
        if (!$user || !$valid) {
            $limiter->record($ip, $email, false);
            if ($user) {
                $limiter->accountFailure((int) $user['id']);
            }
            $reason = $user ? ($isLdap ? 'ldap_' . $ldapResult['reason'] : 'bad_password') : 'unknown_user';
            Audit::log($req, $user ? (int) $user['id'] : null, 'auth.login_failed', 'user', $user['id'] ?? null, ['login' => $login] + ($isLdap ? ['ldap' => $ldapResult['reason']] : []));
            SecurityLog::authFailure($ip, $email, $reason);
            // AD-specific states (expired, disabled, must change…) are only reported after a correct password.
            $msg = $isLdap && !in_array($ldapResult['reason'], ['bad_credentials', 'not_found'], true)
                ? $ldapResult['message'] : 'Usuário ou senha inválidos.';
            throw new HttpException(401, $msg);
        }
        if (!$user['is_active']) {
            $limiter->record($ip, $email, false);
            throw new HttpException(403, 'Conta desativada. Contate o administrador.');
        }
        if (!$isLdap && password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1])) {
            $this->db()->run('UPDATE users SET password_hash = :h WHERE id = :id', ['h' => Auth::passwordHash($password), 'id' => $user['id']]);
        }
        $next = self::safeNext((string) $req->input('next', ''));
        if (!empty($user['totp_enabled_at'])) {
            // Password OK, second factor still missing: keep a short-lived "pending" state
            // in a fresh session id; the user is NOT logged in yet.
            Session::regenerate();
            $_SESSION['mfa_pending'] = [
                'uid' => (int) $user['id'], 'sv' => (int) $user['session_version'], 'email' => $email,
                'at' => time(), 'tries' => 0, 'next' => $next,
            ];
            Response::json(['ok' => true, 'mfa_required' => true, 'csrf' => Session::csrfToken()]);
        }
        $this->completeLogin($req, $user, $ip, $email, 'password');
        Response::json(['ok' => true, 'redirect' => self::landing($user, $next)]);
    }

    /**
     * Account for the typed login: e-mail, user name, "DOMINIO\\usuario" (already
     * normalised) or "usuario@dominio-do-ad" for AD accounts.
     *
     * @return array<string,mixed>|null
     */
    private function findLoginUser(string $login): ?array
    {
        $cols = "id, email, name, role, password_hash, is_active, session_version, locked_until,
                 to_jsonb(users) ->> 'totp_enabled_at' AS totp_enabled_at,
                 to_jsonb(users) ->> 'require_2fa' AS require_2fa,
                 to_jsonb(users) ->> 'must_change_password' AS must_change_password,
                 COALESCE(to_jsonb(users) ->> 'auth_source', 'local') AS auth_source,
                 to_jsonb(users) ->> 'username' AS username,
                 (locked_until IS NOT NULL AND locked_until > now()) AS locked,
                 GREATEST(0, EXTRACT(EPOCH FROM (locked_until - now())))::int AS lock_secs";
        $user = $this->db()->one("SELECT $cols FROM users WHERE email = :e", ['e' => $login]);
        if ($user || !$this->hasUsernames()) {
            return $user;
        }
        $user = $this->db()->one("SELECT $cols FROM users WHERE username = :u", ['u' => $login]);
        if (!$user && str_contains($login, '@')) {
            // UPN typed (joao.silva@empresa.local) for an AD account.
            $user = $this->db()->one(
                "SELECT $cols FROM users WHERE username = :u AND auth_source = 'ldap'",
                ['u' => substr($login, 0, strpos($login, '@'))]
            );
        }
        return $user;
    }

    /** False before migration 0009 (no users.username column yet). */
    private function hasUsernames(): bool
    {
        return (bool) $this->db()->scalar(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'username' AND table_schema = current_schema()"
        );
    }

    /** Second step of the login: TOTP code or a recovery code. */
    public function mfa(Request $req): void
    {
        Session::verifyCsrf($req);
        $ip = $req->ip();
        $p = $_SESSION['mfa_pending'] ?? null;
        if (!is_array($p) || time() - (int) $p['at'] > self::MFA_TTL) {
            unset($_SESSION['mfa_pending']);
            throw new HttpException(409, 'O tempo para informar o código expirou. Entre novamente.', ['restart' => true]);
        }
        $limiter = new RateLimiter($this->db());
        if (($wait = $limiter->ipBlockedFor($ip)) > 0) {
            throw new HttpException(429, 'Muitas tentativas a partir deste IP. Tente novamente em ' . (int) ceil($wait / 60) . ' min.');
        }
        $code = (string) $req->input('code', '');
        if (strlen($code) > 64) {
            throw new HttpException(422, 'Código inválido.');
        }
        $user = $this->db()->one(
            "SELECT id, email, name, role, is_active, session_version, (locked_until IS NOT NULL AND locked_until > now()) AS locked,
                    to_jsonb(users) ->> 'totp_enabled_at' AS totp_enabled_at, to_jsonb(users) ->> 'require_2fa' AS require_2fa,
                    to_jsonb(users) ->> 'must_change_password' AS must_change_password,
                    COALESCE(to_jsonb(users) ->> 'auth_source', 'local') AS auth_source
               FROM users WHERE id = :id",
            ['id' => $p['uid']]
        );
        if (!$user || !$user['is_active'] || $user['locked'] || (int) $user['session_version'] !== (int) $p['sv']) {
            unset($_SESSION['mfa_pending']);
            throw new HttpException(409, 'Não foi possível concluir o login. Entre novamente.', ['restart' => true]);
        }
        $method = TwoFactor::make()->verify((int) $user['id'], $code);
        if ($method === null) {
            $limiter->record($ip, (string) $p['email'], false);
            $limiter->accountFailure((int) $user['id']);
            Audit::log($req, (int) $user['id'], 'auth.mfa_failed', 'user', $user['id']);
            SecurityLog::authFailure($ip, (string) $p['email'], 'bad_2fa_code');
            $_SESSION['mfa_pending']['tries'] = (int) $p['tries'] + 1;
            if ($_SESSION['mfa_pending']['tries'] >= self::MFA_MAX_TRIES) {
                unset($_SESSION['mfa_pending']);
                throw new HttpException(409, 'Código incorreto várias vezes. Entre novamente.', ['restart' => true]);
            }
            throw new HttpException(401, 'Código inválido ou já utilizado.');
        }
        unset($_SESSION['mfa_pending']);
        $this->completeLogin($req, $user, $ip, (string) $p['email'], $method);
        $out = ['ok' => true, 'redirect' => self::landing($user, (string) $p['next'])];
        if ($method === 'recovery') {
            $left = TwoFactor::make()->remainingRecoveryCodes((int) $user['id']);
            $out['message'] = "Código de recuperação usado. Restam $left.";
            if ($left <= 3) {
                $out['redirect'] = '/account/security?low_codes=1';
            }
        }
        Response::json($out);
    }

    private function completeLogin(Request $req, array $user, string $ip, string $email, string $method): void
    {
        $limiter = new RateLimiter($this->db());
        $limiter->record($ip, $email, true);
        $limiter->accountSuccess((int) $user['id'], $ip);
        Auth::login($user);
        Audit::log($req, (int) $user['id'], 'auth.login', 'user', $user['id'], ['method' => $method]);
        SecurityLog::event('login success', $ip, $email);
    }

    public function logout(Request $req): void
    {
        Session::verifyCsrf($req);
        $u = Auth::user();
        if ($u) {
            Audit::log($req, (int) $u['id'], 'auth.logout', 'user', $u['id']);
        }
        Auth::logout();
        Response::json(['ok' => true, 'redirect' => '/login']);
    }

    public function forgotPage(Request $req): void
    {
        Response::view('forgot-password', []);
    }

    public function forgot(Request $req): void
    {
        Session::verifyCsrf($req);
        $email = $this->email($req);
        $generic = ['ok' => true, 'message' => 'Se o e-mail estiver cadastrado, você receberá um link de redefinição válido por 30 minutos.'];
        $limiter = new RateLimiter($this->db());
        if ($limiter->ipBlockedFor($req->ip()) > 0 || $limiter->tooMany($req->ip(), $email, 3, 15)) {
            throw new HttpException(429, 'Muitas solicitações. Aguarde alguns minutos.');
        }
        $user = $this->db()->one(
            "SELECT id, name, email, is_active, COALESCE(to_jsonb(users) ->> 'auth_source', 'local') AS auth_source FROM users WHERE email = :e",
            ['e' => $email]
        );
        // AD accounts: the password lives in the Active Directory, there is nothing to reset here.
        if (!$user || !$user['is_active'] || $user['auth_source'] !== 'local') {
            usleep(random_int(150000, 400000));
            Response::json($generic);
        }
        $token = bin2hex(random_bytes(32));
        $this->db()->transaction(function ($db) use ($user, $token, $req) {
            $db->run('UPDATE password_resets SET used_at = now() WHERE user_id = :u AND used_at IS NULL', ['u' => $user['id']]);
            $db->run(
                "INSERT INTO password_resets (user_id, token_hash, expires_at, request_ip)
                 VALUES (:u, :h, now() + interval '30 minutes', :ip)",
                ['u' => $user['id'], 'h' => hash('sha256', $token), 'ip' => $req->ip()]
            );
        });
        $url = rtrim((string) Env::get('APP_URL', ''), '/') . '/reset-password?token=' . $token;
        $name = htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $html = Mailer::layout('Redefinição de senha', "<p>Olá, $name.</p><p>Recebemos um pedido para redefinir sua senha. O link abaixo é válido por <b>30 minutos</b> e pode ser usado uma única vez:</p>"
            . "<p><a href=\"$safeUrl\" style=\"display:inline-block;background:#4fd1c5;color:#06121f;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600\">Redefinir senha</a></p>"
            . "<p style=\"font-size:12px;color:#7d8aa5;word-break:break-all\">$safeUrl</p><p>Se não foi você, ignore este e-mail.</p>");
        try {
            (new Mailer($this->db(), $this->crypto()))->send($user['email'], 'OpenGraph — redefinição de senha', $html);
            Audit::log($req, (int) $user['id'], 'auth.reset_requested', 'user', $user['id']);
        } catch (\Throwable $e) {
            error_log('[opengraph] reset mail failed: ' . $e->getMessage());
            Audit::log($req, (int) $user['id'], 'auth.reset_mail_failed', 'user', $user['id'], ['error' => $e->getMessage()]);
        }
        Response::json($generic);
    }

    /** @return array<string,mixed>|null */
    private function findReset(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return $this->db()->one(
            "SELECT pr.id, pr.user_id, u.email FROM password_resets pr JOIN users u ON u.id = pr.user_id
              WHERE pr.token_hash = :h AND pr.used_at IS NULL AND pr.expires_at > now() AND u.is_active
                AND COALESCE(to_jsonb(u) ->> 'auth_source', 'local') = 'local'",
            ['h' => hash('sha256', $token)]
        );
    }

    public function resetPage(Request $req): void
    {
        $token = (string) ($req->query['token'] ?? '');
        Response::view('reset-password', ['token' => $token, 'valid' => $this->findReset($token) !== null]);
    }

    public function reset(Request $req): void
    {
        Session::verifyCsrf($req);
        $token = (string) $req->input('token', '');
        $password = (string) $req->input('password', '');
        if ($password !== (string) $req->input('password_confirm', '')) {
            throw new HttpException(422, 'As senhas não conferem.');
        }
        Auth::validatePasswordStrength($password);
        $row = $this->findReset($token);
        if (!$row) {
            throw new HttpException(410, 'Link inválido ou expirado. Solicite um novo.');
        }
        $this->db()->transaction(function ($db) use ($row, $password) {
            $db->run('UPDATE password_resets SET used_at = now() WHERE user_id = :u AND used_at IS NULL', ['u' => $row['user_id']]);
            // session_version++ invalidates every active session of this user.
            $db->run(
                'UPDATE users SET password_hash = :h, session_version = session_version + 1, failed_logins = 0,
                        locked_until = NULL, password_changed_at = now()' . self::clearMustChange() . ' WHERE id = :id',
                ['h' => Auth::passwordHash($password), 'id' => $row['user_id']]
            );
        });
        Audit::log($req, (int) $row['user_id'], 'auth.password_reset', 'user', $row['user_id']);
        Response::json(['ok' => true, 'message' => 'Senha redefinida. Todas as sessões anteriores foram encerradas.', 'redirect' => '/login']);
    }

    /** SQL fragment that clears the "change on first access" flag (column from migration 0009). */
    private static function clearMustChange(): string
    {
        static $has = null;
        $has ??= (bool) \OpenGraph\Core\Database::get()->scalar(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'must_change_password' AND table_schema = current_schema()"
        );
        return $has ? ', must_change_password = false' : '';
    }

    public function me(Request $req): void
    {
        $u = Auth::require($req);
        Response::json(['user' => Auth::publicUser($u)]);
    }

    public function changePassword(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        if (($u['auth_source'] ?? 'local') !== 'local') {
            throw new HttpException(422, 'Sua senha é a do Active Directory (Windows). Troque-a pelo Windows ou com o suporte de TI.');
        }
        $current = (string) $req->input('current_password', '');
        $new = (string) $req->input('password', '');
        $hash = (string) $this->db()->scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $u['id']]);
        if (!password_verify($current, $hash)) {
            throw new HttpException(422, 'Senha atual incorreta.');
        }
        Auth::validatePasswordStrength($new);
        if (hash_equals($current, $new)) {
            throw new HttpException(422, 'A nova senha deve ser diferente da atual.');
        }
        $row = $this->db()->one(
            'UPDATE users SET password_hash = :h, session_version = session_version + 1, password_changed_at = now()'
            . self::clearMustChange() . ' WHERE id = :id RETURNING id, session_version',
            ['h' => Auth::passwordHash($new), 'id' => $u['id']]
        );
        Auth::login($row); // keep this session, drop all others
        Audit::log($req, (int) $u['id'], 'auth.password_changed', 'user', $u['id']);
        Response::json(['ok' => true, 'message' => 'Senha alterada. Outras sessões foram encerradas.']);
    }
}
