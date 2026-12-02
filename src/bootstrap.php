<?php
declare(strict_types=1);

use OpenGraph\Core\Env;

define('OG_ROOT', dirname(__DIR__));
define('OG_VERSION', '1.0.0');

require OG_ROOT . '/vendor/autoload.php';

// Location of the generated environment file (created by the /setup wizard).
// It lives outside the web root, in a directory writable only by www-data.
define('OG_ENV_FILE', getenv('OPENGRAPH_ENV_FILE') ?: OG_ROOT . '/config/.env');

Env::load(OG_ENV_FILE);

// Root-owned state written by install.sh and the host timers (release.json,
// host-status.json, backup-status.json). Read-only for the web server.
define('OG_STATE_DIR', getenv('OPENGRAPH_STATE_DIR') ?: '/var/lib/opengraph');

// Behind Cloudflare / a reverse proxy: trust X-Forwarded-Proto / CF-Visitor / client IP
// only from configured proxies (see install.sh --behind-proxy).
\OpenGraph\Core\ProxyTrust::apply();

date_default_timezone_set(Env::get('APP_TIMEZONE', 'UTC'));
error_reporting(E_ALL);
ini_set('display_errors', Env::bool('APP_DEBUG') ? '1' : '0');
ini_set('log_errors', '1');
