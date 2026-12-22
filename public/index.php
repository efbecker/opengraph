<?php
declare(strict_types=1);

/**
 * OpenGraph front controller. Apache rewrites every non-static request here.
 */

use OpenGraph\Auth\Auth;
use OpenGraph\Auth\TwoFactor;
use OpenGraph\Controllers\AccountController;
use OpenGraph\Controllers\AdminController;
use OpenGraph\Controllers\AuthController;
use OpenGraph\Controllers\BackupController;
use OpenGraph\Controllers\BrandingController;
use OpenGraph\Controllers\DashboardController;
use OpenGraph\Controllers\LdapController;
use OpenGraph\Controllers\TemplateController;
use OpenGraph\Controllers\PlaylistController;
use OpenGraph\Controllers\Fail2banController;
use OpenGraph\Controllers\SecurityController;
use OpenGraph\Controllers\SetupController;
use OpenGraph\Controllers\ShareController;
use OpenGraph\Controllers\ShareLinkController;
use OpenGraph\Controllers\TlsController;
use OpenGraph\Controllers\ZabbixController;
use OpenGraph\Core\Env;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Router;
use OpenGraph\Core\Session;

require dirname(__DIR__) . '/src/bootstrap.php';

// Fallback for versioned assets when the web server has no rewrite for them
// (Apache maps /assets/v/<build>/X to /assets/X itself; see asset()).
if (preg_match('#^/assets/v/[A-Za-z0-9]{1,40}/((?:js|css|img|vendor)/[A-Za-z0-9._/-]+)$#', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), $m)
    && !str_contains($m[1], '..')) {
    $file = __DIR__ . '/assets/' . $m[1];
    $types = ['js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'json' => 'application/json', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'map' => 'application/json'];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (is_file($file) && isset($types[$ext])) {
        header('Content-Type: ' . $types[$ext] . (in_array($ext, ['js', 'mjs', 'css'], true) ? '; charset=utf-8' : ''));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit;
}

$req = Request::fromGlobals();

// Security headers (also set by Apache; duplicated here for other servers).
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header('Cross-Origin-Opener-Policy: same-origin');

$isSandbox = $req->path === '/sandbox/widget';
if ($isSandbox) {
    // Widget runtime: rendered inside <iframe sandbox="allow-scripts"> (opaque origin).
    // User JS may run here, but it has no cookies, no same-origin access and no network.
    // 'self' is spelled out as the real origin because the sandboxed document has an opaque origin.
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    $self = "'self'" . ($host !== '' ? ' ' . ($https ? 'https' : 'http') . '://' . $host : '');
    header("Content-Security-Policy: default-src 'none'; script-src $self 'unsafe-inline' 'unsafe-eval'; style-src $self 'unsafe-inline'; img-src $self data: blob:; font-src $self data:; connect-src 'none'; form-action 'none'; base-uri 'none'");
    header('Cache-Control: public, max-age=300');
    readfile(OG_ROOT . '/templates/sandbox.html');
    exit;
}

// Branding images (logo, favicon, login banner): public, stored in the DB, no session.
if ($req->method === 'GET' && preg_match('#^/branding/([a-z_]+)$#', $req->path, $bm)) {
    BrandingController::serve($bm[1]);
}

header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'none'; object-src 'none'");
header('X-Frame-Options: SAMEORIGIN');

// Public links (/share/…) never use the session: whoever is logged in on that browser doesn't
// matter, and TVs must not create session files nor wait for a session lock.
$isShare = str_starts_with($req->path, '/share/') || str_starts_with($req->path, '/api/share/');
if (!$isShare) {
    Session::start();
}

// First run: everything goes to the installation wizard.
if (!Env::isInstalled() && !str_starts_with($req->path, '/setup')) {
    if ($req->isApi()) {
        Response::json(['error' => 'OpenGraph ainda não foi instalado.', 'redirect' => '/setup'], 503);
    }
    Response::redirect('/setup');
}

// First access (default credentials) and 2FA policy: until done, the user only reaches the account screen.
if (Env::isInstalled() && !$isShare && !str_starts_with($req->path, '/setup') && ($cu = Auth::user())
    && !in_array($req->path, AccountController::ENROLL_ALLOWED, true)) {
    if (Auth::mustChangePassword($cu)) {
        if ($req->isApi()) {
            Response::json(['error' => 'Troque a senha do primeiro acesso para continuar.', 'redirect' => '/account/security?change_password=1'], 403);
        }
        Response::redirect('/account/security?change_password=1&next=' . rawurlencode($req->path));
    }
    if (TwoFactor::mustEnroll($cu)) {
        if ($req->isApi()) {
            Response::json(['error' => 'Configure a verificação em duas etapas para continuar.', 'redirect' => '/account/security?enroll=1'], 403);
        }
        Response::redirect('/account/security?enroll=1&next=' . rawurlencode($req->path));
    }
}

$r = new Router();
$setup = new SetupController();
$auth = new AuthController();
$admin = new AdminController();
$dash = new DashboardController();
$tpl = new TemplateController();
$playlist = new PlaylistController();
$zbx = new ZabbixController();
$brand = new BrandingController();
$account = new AccountController();
$security = new SecurityController();
$backup = new BackupController();
$fail2ban = new Fail2banController();
$ldap = new LdapController();
$tls = new TlsController();
$share = new ShareController();
$shareLinks = new ShareLinkController();

// Setup wizard
$r->get('/setup', [$setup, 'page']);
$r->post('/setup/api/test-db', [$setup, 'testDb']);
$r->post('/setup/api/run', [$setup, 'run']);
$r->post('/setup/api/migrate', [$setup, 'migrate']);
$r->get('/setup/api/status', [$setup, 'status']);
$r->get('/setup/api/generate-password', [$setup, 'generatePassword']);

// Pages
$r->get('/', fn () => Response::redirect(Auth::user() ? '/dashboards' : '/login'));
$r->get('/login', [$auth, 'loginPage']);
$r->get('/forgot-password', [$auth, 'forgotPage']);
$r->get('/reset-password', [$auth, 'resetPage']);
$r->get('/dashboards', [$dash, 'listPage']);
$r->get('/tv', [$playlist, 'page']);
$r->get('/d/{uid}', [$dash, 'viewPage']);
$r->get('/admin', [$admin, 'page']);
$r->get('/account/security', [$account, 'page']);

// Public links (no login): TV player, one dashboard, read-only API
$r->get('/share/{token}', [$share, 'page']);
$r->get('/share/{token}/d/{n}', [$share, 'dashboardPage']);
$r->get('/api/share/{token}', [$share, 'manifest']);
$r->get('/api/share/{token}/d/{n}', [$share, 'dashboard']);
$r->get('/api/share/{token}/d/{n}/data', [$share, 'data']);

// Auth API
$r->post('/api/auth/login', [$auth, 'login']);
$r->post('/api/auth/logout', [$auth, 'logout']);
$r->post('/api/auth/forgot', [$auth, 'forgot']);
$r->post('/api/auth/reset', [$auth, 'reset']);
$r->get('/api/me', [$auth, 'me']);
$r->post('/api/auth/mfa', [$auth, 'mfa']);
$r->post('/api/me/password', [$auth, 'changePassword']);
$r->get('/api/me/2fa', [$account, 'status']);
$r->post('/api/me/2fa/setup', [$account, 'setup']);
$r->post('/api/me/2fa/enable', [$account, 'enable']);
$r->post('/api/me/2fa/recovery-codes', [$account, 'recoveryCodes']);
$r->post('/api/me/2fa/disable', [$account, 'disable']);

// Admin API
$r->get('/api/tenants', [$admin, 'tenants']);
$r->post('/api/tenants', [$admin, 'saveTenant']);
$r->put('/api/tenants/{id}', [$admin, 'saveTenant']);
$r->delete('/api/tenants/{id}', [$admin, 'deleteTenant']);
$r->get('/api/users', [$admin, 'users']);
$r->post('/api/users', [$admin, 'saveUser']);
$r->put('/api/users/{id}', [$admin, 'saveUser']);
$r->delete('/api/users/{id}', [$admin, 'deleteUser']);
$r->post('/api/users/{id}/unlock', [$admin, 'unlockUser']);
$r->get('/api/smtp', [$admin, 'smtp']);
$r->put('/api/smtp', [$admin, 'saveSmtp']);
$r->post('/api/smtp/test', [$admin, 'testSmtp']);
$r->post('/api/users/{id}/reset-2fa', [$admin, 'resetTwoFactor']);
$r->get('/api/audit', [$admin, 'audit']);

// Public links management (Super Admin; Client Admin where the client allows it)
$r->get('/api/share-links', [$shareLinks, 'index']);
$r->post('/api/share-links', [$shareLinks, 'create']);
$r->put('/api/share-links/{id}', [$shareLinks, 'update']);
$r->delete('/api/share-links/{id}', [$shareLinks, 'delete']);
$r->post('/api/share-links/{id}/regenerate', [$shareLinks, 'regenerate']);
$r->post('/api/share-links/{id}/revoke', [$shareLinks, 'revoke']);

// Active Directory (Super Admin)
$r->get('/api/ldap', [$ldap, 'show']);
$r->put('/api/ldap', [$ldap, 'save']);
$r->post('/api/ldap/test', [$ldap, 'test']);

// Security & updates (Super Admin)
$r->get('/api/security/status', [$security, 'status']);
$r->get('/api/security/updates', [$security, 'updates']);
$r->get('/api/security/self-update', [$security, 'selfUpdateStatus']);
$r->post('/api/security/self-update', [$security, 'selfUpdate']);
$r->put('/api/security/settings', [$security, 'saveSettings']);

// Fail2Ban (Super Admin)
$r->get('/api/fail2ban', [$fail2ban, 'status']);
$r->post('/api/fail2ban/ban', [$fail2ban, 'ban']);
$r->post('/api/fail2ban/unban', [$fail2ban, 'unban']);
$r->post('/api/fail2ban/whitelist', [$fail2ban, 'whitelistAdd']);
$r->post('/api/fail2ban/whitelist/remove', [$fail2ban, 'whitelistRemove']);
$r->post('/api/fail2ban/refresh', [$fail2ban, 'refresh']);

// Domínio & HTTPS (Super Admin)
$r->get('/api/tls', [$tls, 'status']);
$r->post('/api/tls', [$tls, 'upload']);
$r->post('/api/tls/apply', [$tls, 'reapply']);
$r->post('/api/tls/remove', [$tls, 'remove']);

// Backups (Super Admin)
$r->get('/api/backups', [$backup, 'index']);
$r->put('/api/backups/settings', [$backup, 'saveSettings']);
$r->post('/api/backups/run', [$backup, 'run']);
$r->post('/api/backups/upload', [$backup, 'upload']);
$r->post('/api/backups/{id}/verify', [$backup, 'verify']);
$r->post('/api/backups/{id}/restore', [$backup, 'restore']);
$r->get('/api/backups/{id}/download', [$backup, 'download']);
$r->delete('/api/backups/{id}', [$backup, 'delete']);

// Branding (Super Admin)
$r->get('/api/branding', [$brand, 'show']);
$r->put('/api/branding', [$brand, 'saveSettings']);
$r->post('/api/branding/{kind}', [$brand, 'upload']);
$r->delete('/api/branding/{kind}', [$brand, 'remove']);

// Zabbix
$r->get('/api/zabbix/connections', [$zbx, 'list']);
$r->post('/api/zabbix/connections', [$zbx, 'save']);
$r->put('/api/zabbix/connections/{id}', [$zbx, 'save']);
$r->delete('/api/zabbix/connections/{id}', [$zbx, 'delete']);
$r->post('/api/zabbix/connections/test', [$zbx, 'test']);
$r->post('/api/zabbix/query', [$zbx, 'query']);
$r->post('/api/zabbix/preview', [$zbx, 'preview']);

// Dashboards & widgets
$r->get('/api/dashboards', [$dash, 'index']);
$r->post('/api/dashboards', [$dash, 'create']);
$r->post('/api/dashboards/import', [$dash, 'import']);
$r->get('/api/playlists', [$playlist, 'index']);
$r->post('/api/playlists', [$playlist, 'save']);
$r->put('/api/playlists/{id}', [$playlist, 'save']);
$r->delete('/api/playlists/{id}', [$playlist, 'delete']);
$r->post('/api/dashboards/grafana-variables', [$dash, 'grafanaVariables']);
$r->get('/api/dashboard-templates', [$dash, 'templates']);
$r->post('/api/dashboards/{id}/template-update', [$dash, 'templateUpdate']);
$r->post('/api/dashboards/{id}/save-as-template', [$tpl, 'fromDashboard']);
$r->post('/api/admin/dashboard-templates', [$tpl, 'create']);
$r->put('/api/admin/dashboard-templates-order', [$tpl, 'order']);
$r->post('/api/admin/dashboard-templates-restore', [$tpl, 'restore']);
$r->get('/api/admin/dashboard-templates/{id}', [$tpl, 'show']);
$r->put('/api/admin/dashboard-templates/{id}', [$tpl, 'update']);
$r->post('/api/admin/dashboard-templates/{id}/duplicate', [$tpl, 'duplicate']);
$r->delete('/api/admin/dashboard-templates/{id}', [$tpl, 'delete']);
$r->get('/api/dashboards/{id}', [$dash, 'show']);
$r->put('/api/dashboards/{id}/favorite', [$dash, 'favorite']);
$r->put('/api/dashboards/{id}', [$dash, 'update']);
$r->delete('/api/dashboards/{id}', [$dash, 'destroy']);
$r->get('/api/dashboards/{id}/export', [$dash, 'export']);
$r->post('/api/dashboards/{id}/data', [$dash, 'data']);
$r->post('/api/dashboards/{id}/widgets', [$dash, 'createWidget']);
$r->put('/api/widgets/{id}', [$dash, 'updateWidget']);
$r->delete('/api/widgets/{id}', [$dash, 'deleteWidget']);

try {
    $r->dispatch($req);
} catch (HttpException $e) {
    if ($e->status === 401 && !$req->isApi()) {
        Response::redirect('/login?next=' . rawurlencode($req->path));
    }
    if ($req->isApi()) {
        Response::json(['error' => $e->getMessage()] + $e->extra, $e->status);
    }
    Response::view('error', ['status' => $e->status, 'message' => $e->getMessage()], $e->status);
} catch (\Throwable $e) {
    error_log('[opengraph] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $msg = Env::bool('APP_DEBUG') ? $e->getMessage() : 'Erro interno. Consulte o log do servidor.';
    if ($req->isApi()) {
        Response::json(['error' => $msg], 500);
    }
    Response::view('error', ['status' => 500, 'message' => $msg], 500);
}
