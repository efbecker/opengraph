<?php
declare(strict_types=1);

namespace OpenGraph\Auth;

use OpenGraph\Core\Database;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Session;

/**
 * Authentication + RBAC helper.
 *
 * Roles:
 *  - super_admin : global access
 *  - client_admin: manages dashboards and noc_viewer users of their tenants
 *  - noc_viewer  : read-only dashboards / kiosk of their tenants
 */
final class Auth
{
    public const ROLES = ['super_admin', 'client_admin', 'noc_viewer'];

    /** @var array<string,mixed>|null */
    private static ?array $user = null;
    private static bool $resolved = false;

    public static function passwordHash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536, // 64 MiB
            'time_cost'   => 4,
            'threads'     => 1,
        ]);
    }

    public static function validatePasswordStrength(string $password): void
    {
        if (mb_strlen($password) < 12) {
            throw new HttpException(422, 'A senha deve ter pelo menos 12 caracteres.');
        }
        $classes = (int) preg_match('/[a-z]/', $password) + (int) preg_match('/[A-Z]/', $password)
            + (int) preg_match('/\d/', $password) + (int) preg_match('/[^a-zA-Z\d]/', $password);
        if ($classes < 3) {
            throw new HttpException(422, 'A senha deve combinar ao menos 3 tipos: minúsculas, maiúsculas, números e símbolos.');
        }
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;
        $id = $_SESSION['uid'] ?? null;
        if (!$id) {
            return null;
        }
        $u = Database::get()->one(
            // to_jsonb(): keeps working before migration 0004 (2FA columns) is applied.
            "SELECT id, email, name, role, is_active, session_version, to_jsonb(users) ->> 'totp_enabled_at' AS totp_enabled_at,
                    to_jsonb(users) ->> 'require_2fa' AS require_2fa, to_jsonb(users) ->> 'must_change_password' AS must_change_password,
                    COALESCE(to_jsonb(users) ->> 'auth_source', 'local') AS auth_source, to_jsonb(users) ->> 'username' AS username
               FROM users WHERE id = :id",
            ['id' => (int) $id]
        );
        // Session invalidated by password change / block / logout-all.
        if (!$u || !$u['is_active'] || (int) $u['session_version'] !== (int) ($_SESSION['sv'] ?? -1)) {
            Session::destroy();
            return null;
        }
        // Idle timeout
        $idle = (int) \OpenGraph\Core\Env::get('SESSION_IDLE', '28800');
        if (isset($_SESSION['last_seen']) && time() - (int) $_SESSION['last_seen'] > $idle) {
            Session::destroy();
            return null;
        }
        $_SESSION['last_seen'] = time();
        $u['tenant_ids'] = $u['role'] === 'super_admin'
            ? array_map('intval', array_column(Database::get()->all('SELECT id FROM tenants'), 'id'))
            : array_map('intval', array_column(Database::get()->all(
                'SELECT ut.tenant_id FROM user_tenants ut JOIN tenants t ON t.id = ut.tenant_id WHERE ut.user_id = :u AND t.is_active',
                ['u' => (int) $u['id']]
            ), 'tenant_id'));
        self::$user = $u;
        return $u;
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        $_SESSION['uid'] = (int) $user['id'];
        $_SESSION['sv'] = (int) $user['session_version'];
        $_SESSION['last_seen'] = time();
        self::$resolved = false;
        self::$user = null;
    }

    public static function logout(): void
    {
        Session::destroy();
        self::$user = null;
        self::$resolved = true;
    }

    /** @return array<string,mixed> */
    public static function require(Request $req): array
    {
        $u = self::user();
        if (!$u) {
            throw new HttpException(401, 'Sessão expirada. Faça login novamente.');
        }
        return $u;
    }

    /** @return array<string,mixed> */
    public static function requireRole(Request $req, string ...$roles): array
    {
        $u = self::require($req);
        if (!in_array($u['role'], $roles, true)) {
            throw new HttpException(403, 'Acesso negado para o seu perfil.');
        }
        return $u;
    }

    public static function isSuper(array $u): bool
    {
        return $u['role'] === 'super_admin';
    }

    public static function canEdit(array $u): bool
    {
        return in_array($u['role'], ['super_admin', 'client_admin'], true);
    }

    public static function hasTenant(array $u, int $tenantId): bool
    {
        return self::isSuper($u) || in_array($tenantId, $u['tenant_ids'], true);
    }

    public static function requireTenant(array $u, int $tenantId): void
    {
        if (!self::hasTenant($u, $tenantId)) {
            throw new HttpException(403, 'Você não tem acesso a este cliente.');
        }
    }

    public static function requireTenantEditor(array $u, int $tenantId): void
    {
        if (!self::canEdit($u)) {
            throw new HttpException(403, 'Seu perfil é somente leitura.');
        }
        self::requireTenant($u, $tenantId);
    }

    /** Public, minimal representation for the frontend. */
    public static function publicUser(array $u): array
    {
        return [
            'id' => (int) $u['id'],
            'email' => $u['email'],
            'name' => $u['name'],
            'role' => $u['role'],
            'tenant_ids' => $u['tenant_ids'] ?? [],
            'mfa_enabled' => !empty($u['totp_enabled_at']),
            'mfa_required' => isset($u['role']) && TwoFactor::requiredForUser($u),
            'auth_source' => $u['auth_source'] ?? 'local',
            'username' => $u['username'] ?? null,
        ];
    }

    /** First access with default credentials: the password must be replaced before anything else. */
    public static function mustChangePassword(array $u): bool
    {
        return TwoFactor::flag($u['must_change_password'] ?? null) && ($u['auth_source'] ?? 'local') === 'local';
    }

    /** Normalises a login name: lower case, "DOMINIO\\usuario" → "usuario". */
    public static function normaliseLogin(string $login): string
    {
        $login = strtolower(trim($login));
        if (str_contains($login, '\\')) {
            $login = substr($login, strrpos($login, '\\') + 1);
        }
        return $login;
    }
}
