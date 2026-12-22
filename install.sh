#!/usr/bin/env bash
# =============================================================================
# OpenGraph installer for Debian 13 (Trixie) or newer
#
# One-liner (baixa o código do GitHub automaticamente):
#   curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash -s -- --domain noc.example.com
#
# A partir de um clone local:
#   sudo ./install.sh --domain noc.example.com [--with-local-db] [--app-dir /var/www/opengraph]
#                     [--cert /path/fullchain.pem --key /path/privkey.pem] [--ref main] [--force]
#
# Atrás de Cloudflare / proxy reverso / NAT (TLS terminado no proxy, origem em HTTP):
#   ... | sudo bash -s -- --domain noc.example.com --behind-proxy --http-port 8012
#       [--trusted-proxies "CIDR,CIDR"]   (padrão: faixas da Cloudflare + loopback)
#
# Cloudflare "Full (strict)" (recomendado): TLS também entre a Cloudflare e o servidor,
# com o Origin Certificate gerado no painel da Cloudflare:
#   ... | sudo bash -s -- --domain noc.example.com --behind-proxy \
#         --cert /etc/ssl/opengraph/origin.pem --key /etc/ssl/opengraph/origin.key --restrict-origin
#
# Endurecimento do servidor (opcional, recomendado):
#   --harden            = --auto-updates --fail2ban --backup
#   --no-web-update     desliga o botão "Atualizar agora" do painel (ligado por padrão)
#   --restrict-origin   aceita conexões só da Cloudflare/proxy (+ --allow-cidr "192.168.0.0/24")
#
# As opções ficam salvas em /etc/opengraph/install.conf: para atualizar basta
#   curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash
#
# Primeira instalação (padrão): instala o PostgreSQL local, configura tudo sozinho e
# cria o primeiro acesso (login "admin" + senha aleatória, trocada no primeiro login).
# Credenciais exibidas no final e salvas em /root/opengraph-first-access.txt.
#   --admin-email EMAIL   e-mail do primeiro acesso (padrão admin@DOMINIO)
#   --setup-wizard        não configura sozinho: usa o assistente web /setup (banco remoto/SSH)
#
# Installs Apache2 + PHP-FPM 8.4 + extensions, deploys the code to APP_DIR with
# least-privilege permissions, configures the Apache virtual host with security
# headers and creates the first access (or prints the setup token for /setup).
# =============================================================================
set -Eeuo pipefail

APP_DIR="/var/www/opengraph"
DOMAIN="$(hostname -f 2>/dev/null || hostname)"
WITH_LOCAL_DB=0
AUTO_SETUP=1
ADMIN_EMAIL=""
FORCE=0
SSL_CERT="/etc/ssl/certs/ssl-cert-snakeoil.pem"
SSL_KEY="/etc/ssl/private/ssl-cert-snakeoil.key"
REPO="${OPENGRAPH_REPO:-efbecker/opengraph}"
REF="${OPENGRAPH_REF:-main}"
# When piped through `curl | bash` there is no script file: BASH_SOURCE is empty.
if [[ -n "${BASH_SOURCE[0]:-}" && -f "${BASH_SOURCE[0]}" ]]; then
  SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
else
  SRC_DIR=""
fi
TMP_SRC=""
BEHIND_PROXY=0
HTTP_PORT=80
TRUSTED_PROXIES=""
CUSTOM_CERT=0
RESTRICT_ORIGIN=0
ALLOW_CIDRS=""
AUTO_UPDATES=0
FAIL2BAN=0
BACKUP=0
BACKUP_KEEP=14
BACKUP_DIR="/var/backups/opengraph"
WEB_UPDATE=1
STATE_DIR="/var/lib/opengraph"
CONF_FILE="/etc/opengraph/install.conf"
SAVED_KEYS="DOMAIN APP_DIR REPO SSL_CERT SSL_KEY CUSTOM_CERT BEHIND_PROXY HTTP_PORT TRUSTED_PROXIES RESTRICT_ORIGIN ALLOW_CIDRS AUTO_UPDATES FAIL2BAN BACKUP BACKUP_KEEP BACKUP_DIR WEB_UPDATE"

# Settings of the previous run (so that an update is just `curl … | sudo bash`).
# Parsed, never sourced: only known keys with plain values are accepted.
if [[ -r "$CONF_FILE" ]]; then
  while IFS='=' read -r k v; do
    [[ "$k" =~ ^[A-Z0-9_]+$ && " $SAVED_KEYS " == *" $k "* ]] || continue
    v="${v#\"}"; v="${v%\"}"
    [[ "$v" =~ ^[A-Za-z0-9._/:,\ -]*$ ]] || continue
    printf -v "$k" '%s' "$v"
  done < "$CONF_FILE"
  LOADED_CONF=1
else
  LOADED_CONF=0
fi
# Cloudflare published ranges (refreshed from cloudflare.com at install time when reachable).
CF_RANGES="173.245.48.0/20 103.21.244.0/22 103.22.200.0/22 103.31.4.0/22 141.101.64.0/18 108.162.192.0/18 190.93.240.0/20 188.114.96.0/20 197.234.240.0/22 198.41.128.0/17 162.158.0.0/15 104.16.0.0/13 104.24.0.0/14 172.64.0.0/13 131.0.72.0/22 2400:cb00::/32 2606:4700::/32 2803:f800::/32 2405:b500::/32 2405:8100::/32 2a06:98c0::/29 2c0f:f248::/32"

c_ok()   { printf '\033[1;32m✔\033[0m %s\n' "$*"; }
c_info() { printf '\033[1;36m▶\033[0m %s\n' "$*"; }
c_warn() { printf '\033[1;33m⚠\033[0m %s\n' "$*"; }
die()    { printf '\033[1;31m✖ %s\033[0m\n' "$*" >&2; exit 1; }
trap 'die "Falha na linha $LINENO: $BASH_COMMAND"' ERR

usage() {
  cat <<'USAGE'
Uso: install.sh [--domain FQDN] [--admin-email EMAIL] [--setup-wizard] [--with-local-db]
                [--app-dir DIR] [--cert PEM --key PEM]
                [--ref BRANCH|TAG] [--repo OWNER/NAME] [--force]
                [--behind-proxy [--http-port N] [--trusted-proxies "CIDR,CIDR"]] [--no-behind-proxy]
                [--restrict-origin [--allow-cidr "CIDR,CIDR"]] [--no-restrict-origin]
                [--harden] [--auto-updates] [--fail2ban] [--backup [--backup-keep DIAS] [--backup-dir DIR]]
                [--no-auto-updates] [--no-fail2ban] [--no-backup] [--self-signed]
                [--no-web-update]   (desliga o botão "Atualizar agora" do painel)
Primeira instalação: cria o banco local e o primeiro acesso (login "admin", senha em
/root/opengraph-first-access.txt). --setup-wizard usa o assistente /setup no lugar.
As opções ficam salvas em /etc/opengraph/install.conf e valem para as próximas execuções.
One-liner: curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash -s -- --domain noc.example.com
USAGE
  exit 0
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain) DOMAIN="$2"; shift 2 ;;
    --app-dir) APP_DIR="$2"; shift 2 ;;
    --with-local-db) WITH_LOCAL_DB=1; shift ;;
    --setup-wizard) AUTO_SETUP=0; shift ;;
    --admin-email) ADMIN_EMAIL="$2"; shift 2 ;;
    --cert) SSL_CERT="$2"; CUSTOM_CERT=1; shift 2 ;;
    --key) SSL_KEY="$2"; CUSTOM_CERT=1; shift 2 ;;
    --self-signed) SSL_CERT="/etc/ssl/certs/ssl-cert-snakeoil.pem"; SSL_KEY="/etc/ssl/private/ssl-cert-snakeoil.key"; CUSTOM_CERT=0; shift ;;
    --force) FORCE=1; shift ;;
    --ref) REF="$2"; shift 2 ;;
    --behind-proxy) BEHIND_PROXY=1; shift ;;
    --no-behind-proxy) BEHIND_PROXY=0; shift ;;
    --restrict-origin) RESTRICT_ORIGIN=1; shift ;;
    --no-restrict-origin) RESTRICT_ORIGIN=0; shift ;;
    --allow-cidr) ALLOW_CIDRS="$2"; shift 2 ;;
    --auto-updates) AUTO_UPDATES=1; shift ;;
    --no-auto-updates) AUTO_UPDATES=0; shift ;;
    --fail2ban) FAIL2BAN=1; shift ;;
    --no-fail2ban) FAIL2BAN=0; shift ;;
    --backup) BACKUP=1; shift ;;
    --no-backup) BACKUP=0; shift ;;
    --backup-keep) BACKUP_KEEP="$2"; shift 2 ;;
    --backup-dir) BACKUP_DIR="$2"; shift 2 ;;
    --web-update) WEB_UPDATE=1; shift ;;
    --no-web-update) WEB_UPDATE=0; shift ;;
    --harden) AUTO_UPDATES=1; FAIL2BAN=1; BACKUP=1; shift ;;
    --http-port) HTTP_PORT="$2"; shift 2 ;;
    --trusted-proxies) TRUSTED_PROXIES="$2"; shift 2 ;;
    --repo) REPO="$2"; shift 2 ;;
    -h|--help) usage ;;
    *) die "Opção desconhecida: $1" ;;
  esac
done

[[ $EUID -eq 0 ]] || die "Execute como root (sudo ./install.sh)."
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "Domínio inválido: $DOMAIN"
[[ "$APP_DIR" == /* ]] || die "--app-dir deve ser absoluto."
[[ "$HTTP_PORT" =~ ^[0-9]+$ && "$HTTP_PORT" -ge 1 && "$HTTP_PORT" -le 65535 ]] || die "--http-port inválida: $HTTP_PORT"
[[ -z "$TRUSTED_PROXIES" || "$TRUSTED_PROXIES" =~ ^[0-9A-Fa-f:./,\ ]+$ ]] || die "--trusted-proxies inválido."
[[ -z "$ALLOW_CIDRS" || "$ALLOW_CIDRS" =~ ^[0-9A-Fa-f:./,\ ]+$ ]] || die "--allow-cidr inválido."
[[ "$BACKUP_KEEP" =~ ^[0-9]+$ && "$BACKUP_KEEP" -ge 1 && "$BACKUP_KEEP" -le 365 ]] || die "--backup-keep inválido (1-365)."
[[ "$BACKUP_DIR" == /* && "$BACKUP_DIR" =~ ^[A-Za-z0-9._/-]+$ ]] || die "--backup-dir deve ser um caminho absoluto simples."
[[ "$APP_DIR" =~ ^[A-Za-z0-9._/-]+$ ]] || die "--app-dir contém caracteres inválidos."
[[ -z "$ADMIN_EMAIL" || "$ADMIN_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "--admin-email inválido: $ADMIN_EMAIL"
[[ $CUSTOM_CERT -eq 0 || ( -f "$SSL_CERT" && -f "$SSL_KEY" ) ]] || die "Certificado/chave não encontrados: $SSL_CERT / $SSL_KEY"
[[ $LOADED_CONF -eq 1 ]] && c_ok "Opções da instalação anterior carregadas de $CONF_FILE."

# ----------------------------------------------------------------------------- OS
. /etc/os-release
if [[ "${ID:-}" != "debian" ]] || { [[ "${VERSION_ID:-0}" -lt 13 ]] 2>/dev/null && [[ ! "${VERSION_CODENAME:-}" =~ ^(trixie|forky|sid)$ ]]; }; then
  [[ $FORCE -eq 1 ]] || die "Requer Debian 13 (Trixie) ou superior. Detectado: ${PRETTY_NAME:-desconhecido}. Use --force para ignorar."
  c_warn "Sistema não suportado oficialmente (${PRETTY_NAME:-?}); continuando por --force."
fi
c_ok "Sistema: ${PRETTY_NAME}"

# ----------------------------------------------------------------------------- packages
c_info "Instalando pacotes (Apache2, PHP-FPM, extensões)…"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q --no-install-recommends \
  apache2 ssl-cert ca-certificates curl rsync openssl \
  php-fpm php-cli php-pgsql php-curl php-mbstring php-xml php-intl php-opcache php-readline php-ldap \
  postgresql-client
PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
PHP_SOCK="/run/php/php${PHPV}-fpm.sock"
php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || die "PHP >= 8.3 necessário (encontrado $PHPV)."
php -r 'exit(defined("PASSWORD_ARGON2ID") && function_exists("sodium_crypto_secretbox") ? 0 : 1);' \
  || die "PHP sem Argon2id/sodium (pacote php${PHPV}-common do Debian inclui ambos)."
c_ok "PHP ${PHPV} (FPM em ${PHP_SOCK})"

# ----------------------------------------------------------------------------- code
[[ "$REF" =~ ^[A-Za-z0-9._/-]+$ ]] || die "--ref inválido: $REF"
[[ "$REPO" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || die "--repo inválido: $REPO"
if [[ -z "$SRC_DIR" || ! -f "$SRC_DIR/public/index.php" ]]; then
  # Executado via `curl | bash`: baixa o código-fonte do GitHub (HTTPS, sem git).
  TMP_SRC="$(mktemp -d /tmp/opengraph-src.XXXXXX)"
  trap 'rm -rf "$TMP_SRC"' EXIT
  # Pin the exact commit, so the admin panel can tell which version is installed.
  SHA="$(curl -fsS --proto '=https' --tlsv1.2 --max-time 10 -H 'Accept: application/vnd.github.sha' \
          "https://api.github.com/repos/${REPO}/commits/${REF}" 2>/dev/null || true)"
  [[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || SHA=""
  URL="https://codeload.github.com/${REPO}/tar.gz/${SHA:-$REF}"
  c_info "Baixando ${REPO}@${REF} de ${URL}…"
  curl -fsSL --proto '=https' --tlsv1.2 --retry 3 "$URL" | tar -xz -C "$TMP_SRC" --strip-components=1 \
    || die "Falha ao baixar ${URL}. Verifique --ref/--repo e o acesso HTTPS ao GitHub."
  [[ -f "$TMP_SRC/public/index.php" ]] || die "Pacote baixado não parece ser o OpenGraph."
  SRC_DIR="$TMP_SRC"
  c_ok "Código-fonte baixado${SHA:+ (commit ${SHA:0:7})}."
else
  SHA="$(git -C "$SRC_DIR" rev-parse HEAD 2>/dev/null || true)"
  [[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || SHA=""
fi
c_info "Implantando código em ${APP_DIR}…"
mkdir -p "$APP_DIR"
if [[ "$(realpath "$SRC_DIR")" != "$(realpath "$APP_DIR")" ]]; then
  rsync -a --delete \
    --exclude '.git' --exclude 'config/.env' --exclude 'config/setup.token' \
    --exclude 'storage/sessions/*' --exclude 'storage/logs/*' --exclude 'storage/backups' --exclude 'storage/cache' \
    --exclude 'tools/frontend-build/node_modules' \
    "$SRC_DIR"/ "$APP_DIR"/
fi
if [[ ! -f "$APP_DIR/vendor/autoload.php" ]]; then
  c_info "vendor/ ausente — instalando dependências PHP via Composer…"
  apt-get install -y -q composer unzip
  (cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction)
fi
mkdir -p "$APP_DIR/config" "$APP_DIR/storage/sessions" "$APP_DIR/storage/logs"

# Least privilege: code is root-owned and read-only for www-data;
# only config/ (the .env written by /setup) and storage/ are writable.
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -exec chmod 0640 {} +
chmod 0750 "$APP_DIR/install.sh" "$APP_DIR"/bin/*.php 2>/dev/null || true
chown -R www-data:www-data "$APP_DIR/config" "$APP_DIR/storage"
chmod 0750 "$APP_DIR/config" "$APP_DIR/storage" "$APP_DIR/storage/sessions" "$APP_DIR/storage/logs"
[[ -f "$APP_DIR/config/.env" ]] && chmod 0640 "$APP_DIR/config/.env"
c_ok "Permissões aplicadas (código somente leitura para www-data)."

# ----------------------------------------------------------------------------- PHP tuning
cat > "/etc/php/${PHPV}/fpm/conf.d/90-opengraph.ini" <<'INI'
; OpenGraph hardening / tuning
expose_php = Off
display_errors = Off
log_errors = On
memory_limit = 256M
max_execution_time = 60
; Large limits only matter for /api/backups/upload (Apache caps every other URL at 10 MB).
upload_max_filesize = 256M
post_max_size = 260M
allow_url_fopen = Off
allow_url_include = Off
cgi.fix_pathinfo = 0
; The web app never runs shell commands: if an attacker finds a bug, they cannot either.
disable_functions = exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec,proc_nice,dl,show_source,highlight_file,phpinfo,posix_kill,posix_setuid,posix_setgid
; PHP may only touch the application, its state files and temp dirs.
open_basedir = __APP_DIR__/:__STATE_DIR__/:/tmp/:/var/tmp/:/usr/share/zoneinfo/:/dev/urandom
session.use_only_cookies = 1
session.use_strict_mode = 1
session.cookie_httponly = 1
session.cookie_samesite = Strict
opcache.enable = 1
opcache.memory_consumption = 128
opcache.validate_timestamps = 1
opcache.revalidate_freq = 10
INI
sed -i -e "s#__APP_DIR__#${APP_DIR}#g" -e "s#__STATE_DIR__#${STATE_DIR}#g" "/etc/php/${PHPV}/fpm/conf.d/90-opengraph.ini"
# Pool size: Debian's default (5 processes) can't serve a TV wall plus a few users. About 60% of
# the RAM at ~64 MB per process, at most 80 because each one may use a database connection
# (PostgreSQL accepts 100 by default). Loaded after www.conf: only the values below change.
RAM_MB="$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo)"
FPM_MAX=$(( RAM_MB * 60 / 100 / 64 ))
(( FPM_MAX < 10 )) && FPM_MAX=10
(( FPM_MAX > 80 )) && FPM_MAX=80
cat > "/etc/php/${PHPV}/fpm/pool.d/zz-opengraph.conf" <<POOL
; Gerado pelo install.sh do OpenGraph (${RAM_MB} MB de RAM). Não edite: é reescrito a cada atualização.
[www]
pm = dynamic
pm.max_children = ${FPM_MAX}
pm.start_servers = $(( FPM_MAX / 4 ))
pm.min_spare_servers = $(( FPM_MAX / 5 ))
pm.max_spare_servers = $(( FPM_MAX / 2 ))
pm.max_requests = 1000
; Last resort for a stuck process; above the longest legitimate request (backup, /setup).
request_terminate_timeout = 1900s
; Requests that may wait for Zabbix at the same time (src/Dashboard/DashboardData.php).
env[OG_DATA_SLOTS] = $(( FPM_MAX / 3 ))
POOL
systemctl enable --now "php${PHPV}-fpm" >/dev/null
systemctl restart "php${PHPV}-fpm"
c_ok "PHP-FPM configurado (até ${FPM_MAX} processos)."

# ----------------------------------------------------------------------------- Apache
c_info "Configurando Apache2…"
a2dismod -q "php${PHPV}" mpm_prefork >/dev/null 2>&1 || true
a2enmod -q mpm_event rewrite headers ssl proxy proxy_fcgi setenvif reqtimeout >/dev/null
# /server-status would be public through a local tunnel (cloudflared) or proxy on the same host.
a2dismod -q -f status >/dev/null 2>&1 || true
a2disconf -q "php${PHPV}-fpm" >/dev/null 2>&1 || true
USER_TRUSTED_PROXIES="$TRUSTED_PROXIES"
EFFECTIVE_PROXIES=""
if [[ $BEHIND_PROXY -eq 1 ]]; then
  if [[ -z "$TRUSTED_PROXIES" ]]; then
    LIVE="$( { curl -fsS --max-time 8 https://www.cloudflare.com/ips-v4; echo; curl -fsS --max-time 8 https://www.cloudflare.com/ips-v6; } 2>/dev/null | tr -s ' \n' ' ' || true)"
    if [[ "$LIVE" =~ ^[0-9A-Fa-f:./\ ]+$ && ${#LIVE} -gt 50 ]]; then CF_RANGES="$LIVE"; fi
    EFFECTIVE_PROXIES="127.0.0.1/32 ::1/128 ${CF_RANGES}"
  else
    EFFECTIVE_PROXIES="$TRUSTED_PROXIES"
  fi
  EFFECTIVE_PROXIES="$(echo "$EFFECTIVE_PROXIES" | tr ',' ' ' | tr -s ' ' | sed 's/^ //; s/ $//')"
fi
# Origin restriction: only the proxy (and optional LAN ranges) may reach Apache directly.
ORIGIN_BLOCK=""
if [[ $RESTRICT_ORIGIN -eq 1 ]]; then
  ALLOWED="$(echo "${EFFECTIVE_PROXIES:-127.0.0.1/32 ::1/128} ${ALLOW_CIDRS}" | tr ',' ' ' | tr -s ' ' | sed 's/^ //; s/ $//')"
  ORIGIN_BLOCK="SetEnv OG_ORIGIN_RESTRICTED 1
    <Location \"/\">
        AuthMerging And
        Require ip ${ALLOWED}
    </Location>"
fi
if [[ $BEHIND_PROXY -eq 1 && $CUSTOM_CERT -eq 0 ]]; then
  # TLS terminated by Cloudflare/proxy ("Flexible"): plain HTTP vhost, no redirect, trusted proxy list.
  TRUSTED_PROXIES="$EFFECTIVE_PROXIES"
  sed -e "s#__SERVER_NAME__#${DOMAIN}#g" \
      -e "s#__APP_DIR__#${APP_DIR}#g" \
      -e "s#__PHP_SOCK__#${PHP_SOCK}#g" \
      -e "s#__HTTP_PORT__#${HTTP_PORT}#g" \
      -e "s#__TRUSTED_PROXIES__#${TRUSTED_PROXIES}#g" \
      "$APP_DIR/deploy/apache/opengraph-proxy.conf" > /etc/apache2/sites-available/opengraph.conf
  # Port 80 is already declared in ports.conf; a second "Listen 80" would break Apache.
  if grep -Eq "^[[:space:]]*Listen[[:space:]]+(0\.0\.0\.0:)?${HTTP_PORT}\b" /etc/apache2/ports.conf; then
    sed -i "/^Listen ${HTTP_PORT}$/d" /etc/apache2/sites-available/opengraph.conf
  fi
else
  # Direct HTTPS, or behind Cloudflare "Full (strict)" with an Origin Certificate (--cert/--key).
  [[ -f "$SSL_CERT" && -f "$SSL_KEY" ]] || { make-ssl-cert generate-default-snakeoil --force-overwrite; }
  sed -e "s#__SERVER_NAME__#${DOMAIN}#g" \
      -e "s#__APP_DIR__#${APP_DIR}#g" \
      -e "s#__PHP_SOCK__#${PHP_SOCK}#g" \
      -e "s#__SSL_CERT__#${SSL_CERT}#g" \
      -e "s#__SSL_KEY__#${SSL_KEY}#g" \
      -e "s#__TRUSTED_PROXIES__#${EFFECTIVE_PROXIES}#g" \
      "$APP_DIR/deploy/apache/opengraph.conf" > /etc/apache2/sites-available/opengraph.conf
fi
VHOST="$(< /etc/apache2/sites-available/opengraph.conf)"
printf '%s\n' "${VHOST//\#__ORIGIN_ACCESS__/$ORIGIN_BLOCK}" > /etc/apache2/sites-available/opengraph.conf
# Administração → Certificado/HTTPS (bin/tls-agent.php) switches between two versions of
# this virtual host: base.conf is the one just written (this installation's own), and
# https.conf is the direct HTTPS one with the same options, whose ServerName and
# certificate lines the agent replaces with the domain and files sent in the panel.
install -d -m 0700 /etc/opengraph /etc/opengraph/apache
cp /etc/apache2/sites-available/opengraph.conf /etc/opengraph/apache/base.conf
sed -e "s#__SERVER_NAME__#${DOMAIN}#g" \
    -e "s#__APP_DIR__#${APP_DIR}#g" \
    -e "s#__PHP_SOCK__#${PHP_SOCK}#g" \
    -e "s#__SSL_CERT__#${SSL_CERT}#g" \
    -e "s#__SSL_KEY__#${SSL_KEY}#g" \
    -e "s#__TRUSTED_PROXIES__#${EFFECTIVE_PROXIES}#g" \
    "$APP_DIR/deploy/apache/opengraph.conf" > /etc/opengraph/apache/https.conf
VHOST="$(< /etc/opengraph/apache/https.conf)"
printf '%s\n' "${VHOST//\#__ORIGIN_ACCESS__/$ORIGIN_BLOCK}" > /etc/opengraph/apache/https.conf
chmod 0600 /etc/opengraph/apache/base.conf /etc/opengraph/apache/https.conf
TRUSTED_PROXIES="$USER_TRUSTED_PROXIES"   # persist only what the user typed
# "zz-" so it loads after Debian's security.conf (which sets ServerTokens OS).
a2disconf -q opengraph-security >/dev/null 2>&1 || true
rm -f /etc/apache2/conf-available/opengraph-security.conf
cat > /etc/apache2/conf-available/zz-opengraph-security.conf <<'CONF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
CONF
# Default limit is 150 requests at once. A high MaxSpareThreads keeps Apache from ending
# processes right after a peak, which resets connections that browsers are still using.
cat > /etc/apache2/conf-available/zz-opengraph-mpm.conf <<'CONF'
<IfModule mpm_event_module>
    StartServers 4
    MinSpareThreads 75
    MaxSpareThreads 400
    MaxRequestWorkers 400
</IfModule>
CONF
a2enconf -q zz-opengraph-security zz-opengraph-mpm >/dev/null
a2dissite -q 000-default default-ssl >/dev/null 2>&1 || true
a2ensite -q opengraph >/dev/null
apache2ctl configtest
systemctl enable --now apache2 >/dev/null
systemctl reload apache2
if [[ $BEHIND_PROXY -eq 1 && $CUSTOM_CERT -eq 0 ]]; then
  c_ok "Virtual host HTTP na porta ${HTTP_PORT} (atrás de proxy; HTTPS vem de X-Forwarded-Proto/CF-Visitor)."
  c_info "Proxies confiáveis: $(echo "$EFFECTIVE_PROXIES" | wc -w) faixas (Cloudflare + loopback por padrão)."
  c_warn "Cloudflare em modo Flexible: o trecho Cloudflare → servidor vai em HTTP. Prefira Full (strict) com --cert/--key (Origin Certificate)."
elif [[ $BEHIND_PROXY -eq 1 ]]; then
  c_ok "Virtual host HTTPS (443) atrás de proxy com certificado de origem: use Cloudflare SSL \"Full (strict)\"."
else
  c_ok "Virtual host https://${DOMAIN} ativo."
fi
[[ $RESTRICT_ORIGIN -eq 1 ]] && c_ok "Acesso direto à origem restrito ao proxy${ALLOW_CIDRS:+ + ${ALLOW_CIDRS}}."
[[ $BEHIND_PROXY -eq 0 && "$SSL_CERT" == *snakeoil* ]] && c_warn "Usando certificado autoassinado (snakeoil). Substitua com --cert/--key ou certbot --apache."

# ----------------------------------------------------------------------------- optional local DB
DB_SUMMARY=""
FIRST_ACCESS=""
# Fresh server: configure everything here (local PostgreSQL + first access), no wizard.
FRESH_AUTO=0
if [[ $AUTO_SETUP -eq 1 && ! -f "$APP_DIR/config/.env" ]]; then
  FRESH_AUTO=1
  WITH_LOCAL_DB=1
fi
if [[ $WITH_LOCAL_DB -eq 1 && -f "$APP_DIR/config/.env" ]]; then
  WITH_LOCAL_DB=0   # already configured: never touch the database role/password again
fi
if [[ $WITH_LOCAL_DB -eq 1 ]]; then
  c_info "Instalando PostgreSQL local…"
  apt-get install -y -q postgresql postgresql-contrib
  systemctl enable --now postgresql >/dev/null
  DB_PASS="$(openssl rand -base64 36 | tr -dc 'A-Za-z0-9' | head -c 32)"
  runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -d postgres <<SQL
SELECT 'CREATE ROLE opengraph_app LOGIN' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'opengraph_app')\gexec
ALTER ROLE opengraph_app WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD '${DB_PASS}';
SELECT 'CREATE DATABASE opengraph OWNER opengraph_app ENCODING ''UTF8'' LOCALE ''C.UTF-8'' TEMPLATE template0'
 WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'opengraph')\gexec
REVOKE ALL ON DATABASE opengraph FROM PUBLIC;
GRANT CONNECT, TEMPORARY, CREATE ON DATABASE opengraph TO opengraph_app;
SQL
  runuser -u postgres -- psql -X -q -d opengraph -c 'REVOKE CREATE ON SCHEMA public FROM PUBLIC; ALTER SCHEMA public OWNER TO opengraph_app;'
  umask 077
  printf 'host=127.0.0.1\nport=5432\ndatabase=opengraph\nuser=opengraph_app\npassword=%s\n' "$DB_PASS" > /root/opengraph-db-credentials.txt
  DB_SUMMARY="Banco local criado. Credenciais em /root/opengraph-db-credentials.txt (modo 0600)."
  c_ok "$DB_SUMMARY"
fi

# ----------------------------------------------------------------------------- first access (fresh install)
if [[ $FRESH_AUTO -eq 1 ]]; then
  c_info "Configurando o OpenGraph e criando o primeiro acesso…"
  if [[ -z "$ADMIN_EMAIL" ]]; then
    if [[ "$DOMAIN" == *.* ]]; then ADMIN_EMAIL="admin@${DOMAIN}"; else ADMIN_EMAIL="admin@opengraph.local"; fi
  fi
  TZ_NAME="$(timedatectl show -p Timezone --value 2>/dev/null || cat /etc/timezone 2>/dev/null || echo UTC)"
  [[ "$TZ_NAME" =~ ^[A-Za-z0-9_/+-]+$ ]] || TZ_NAME="UTC"
  SETUP_JSON="$(printf '{"db":{"host":"127.0.0.1","port":5432,"name":"opengraph","user":"opengraph_app","password":"%s","sslmode":"prefer"},"app_url":"https://%s","timezone":"%s","admin_email":"%s"}' \
    "$DB_PASS" "$DOMAIN" "$TZ_NAME" "${ADMIN_EMAIL,,}")"
  if SETUP_OUT="$(printf '%s' "$SETUP_JSON" | runuser -u www-data -- php "$APP_DIR/bin/auto-setup.php")"; then
    RESULT="$(printf '%s\n' "$SETUP_OUT" | tail -n 1)"
    ADMIN_PW="$(printf '%s' "$RESULT" | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo $j["password"] ?? "";')"
    if [[ -n "$ADMIN_PW" ]]; then
      ( umask 077
      {
        echo "OpenGraph — primeiro acesso ($(date '+%Y-%m-%d %H:%M'))"
        echo "URL:     https://${DOMAIN}/login"
        echo "Usuário: admin   (ou ${ADMIN_EMAIL,,})"
        echo "Senha:   ${ADMIN_PW}"
        echo
        echo "A senha deve ser trocada no primeiro login. O 2FA é opcional e pode ser ativado depois."
      } > /root/opengraph-first-access.txt )
      FIRST_ACCESS="$ADMIN_PW"
      c_ok "Primeiro acesso criado (login \"admin\")."
    else
      c_ok "Banco já tinha contas de uma instalação anterior; elas foram mantidas."
    fi
  else
    c_warn "Configuração automática falhou (veja acima). Conclua pelo assistente https://${DOMAIN}/setup."
    FRESH_AUTO=0
  fi
  unset SETUP_JSON SETUP_OUT RESULT ADMIN_PW
fi

# ----------------------------------------------------------------------------- state dir, timers
install -d -m 0755 -o root -g root "$STATE_DIR"
install_unit() { # $1 = unit file name
  sed -e "s#__APP_DIR__#${APP_DIR}#g" -e "s#__STATE_DIR__#${STATE_DIR}#g" -e "s#__BACKUP_DIR__#${BACKUP_DIR}#g" -e "s#__BACKUP_KEEP__#${BACKUP_KEEP}#g" \
      "$APP_DIR/deploy/systemd/$1" > "/etc/systemd/system/$1"
}
install_unit opengraph-host-status.service
install_unit opengraph-host-status.timer
install_unit opengraph-app-backup.service
install_unit opengraph-app-backup.timer
install -d -m 0700 -o www-data -g www-data "$APP_DIR/storage/backups"
if [[ $BACKUP -eq 1 ]]; then
  install_unit opengraph-backup.service
  install_unit opengraph-backup.timer
fi
systemctl daemon-reload
systemctl enable --now opengraph-host-status.timer >/dev/null 2>&1 || c_warn "Não foi possível ativar opengraph-host-status.timer."
# Application backups (Admin → Backup): the timer checks the schedule every 5 min.
systemctl enable --now opengraph-app-backup.timer >/dev/null 2>&1 || c_warn "Não foi possível ativar opengraph-app-backup.timer."

# ----------------------------------------------------------------------------- web update (Admin → Atualizar agora)
# PHP (www-data) can only drop a request file; a root path unit runs this same
# install.sh with the saved options. The runner never reads what www-data wrote.
if [[ $WEB_UPDATE -eq 1 ]]; then
  install -d -m 0750 -o www-data -g www-data "$STATE_DIR/update-request"
  sed -e "s#__STATE_DIR__#${STATE_DIR}#g" "$APP_DIR/deploy/opengraph-self-update.sh" > /usr/local/sbin/.opengraph-self-update.new
  chmod 0755 /usr/local/sbin/.opengraph-self-update.new
  mv -f /usr/local/sbin/.opengraph-self-update.new /usr/local/sbin/opengraph-self-update
  install_unit opengraph-update.service
  install_unit opengraph-update.path
  systemctl daemon-reload
  systemctl enable opengraph-update.path >/dev/null 2>&1 && systemctl start opengraph-update.path >/dev/null 2>&1 \
    || c_warn "Não foi possível ativar opengraph-update.path (atualização pelo painel)."
  if [[ ! -f "$STATE_DIR/update-status.json" ]]; then
    printf '{\n  "state": "idle",\n  "web_update": true\n}\n' > "$STATE_DIR/update-status.json"
    chmod 0644 "$STATE_DIR/update-status.json"
  fi
  c_ok "Atualização pelo painel ativada (Administração → Segurança e Atualizações)."
elif [[ -f /etc/systemd/system/opengraph-update.path ]]; then
  systemctl disable --now opengraph-update.path >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/opengraph-update.path /etc/systemd/system/opengraph-update.service /usr/local/sbin/opengraph-self-update
  rm -rf "$STATE_DIR/update-request" "$STATE_DIR/update-status.json"
  systemctl daemon-reload
  c_warn "Atualização pelo painel desativada (--no-web-update)."
fi

# ----------------------------------------------------------------------------- local DB from /setup
# Before the wizard runs, the "Instalar PostgreSQL neste servidor" option needs root:
# PHP (www-data) only drops a request file, a root path unit runs a fixed script that
# takes no input. Once config/.env exists the units are removed again.
if [[ ! -f "$APP_DIR/config/.env" ]]; then
  install -d -m 0750 -o www-data -g www-data "$STATE_DIR/localdb-request"
  sed -e "s#__STATE_DIR__#${STATE_DIR}#g" -e "s#__APP_DIR__#${APP_DIR}#g" \
      "$APP_DIR/deploy/opengraph-local-db.sh" > /usr/local/sbin/.opengraph-local-db.new
  chmod 0755 /usr/local/sbin/.opengraph-local-db.new
  mv -f /usr/local/sbin/.opengraph-local-db.new /usr/local/sbin/opengraph-local-db
  install_unit opengraph-localdb.service
  install_unit opengraph-localdb.path
  systemctl daemon-reload
  systemctl enable opengraph-localdb.path >/dev/null 2>&1 && systemctl start opengraph-localdb.path >/dev/null 2>&1 \
    || c_warn "Não foi possível ativar opengraph-localdb.path (instalação do banco local pelo /setup)."
elif [[ -f /etc/systemd/system/opengraph-localdb.path ]]; then
  systemctl disable --now opengraph-localdb.path >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/opengraph-localdb.path /etc/systemd/system/opengraph-localdb.service /usr/local/sbin/opengraph-local-db
  rm -rf "$STATE_DIR/localdb-request" "$STATE_DIR/localdb-credentials.json"
  systemctl daemon-reload
fi

# ----------------------------------------------------------------------------- automatic security updates
if [[ $AUTO_UPDATES -eq 1 ]]; then
  c_info "Ativando atualizações automáticas de segurança (unattended-upgrades)…"
  apt-get install -y -q unattended-upgrades apt-listchanges >/dev/null
  cat > /etc/apt/apt.conf.d/20auto-upgrades <<'APT'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
APT
  cat > /etc/apt/apt.conf.d/52opengraph-unattended <<'APT'
// OpenGraph: only Debian security updates (default origins), never reboot on its own.
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
Unattended-Upgrade::Remove-Unused-Dependencies "true";
APT
  systemctl enable --now apt-daily.timer apt-daily-upgrade.timer >/dev/null 2>&1 || true
  c_ok "Atualizações automáticas de segurança ativas (sem reboot automático)."
elif [[ -f /etc/apt/apt.conf.d/52opengraph-unattended ]]; then
  sed -i 's/APT::Periodic::Unattended-Upgrade "1"/APT::Periodic::Unattended-Upgrade "0"/' /etc/apt/apt.conf.d/20auto-upgrades 2>/dev/null || true
  rm -f /etc/apt/apt.conf.d/52opengraph-unattended
  c_warn "Atualizações automáticas desativadas (--no-auto-updates)."
fi

# ----------------------------------------------------------------------------- fail2ban
if [[ $FAIL2BAN -eq 1 ]]; then
  c_info "Configurando fail2ban…"
  apt-get install -y -q fail2ban python3-systemd nftables >/dev/null
  install -m 0644 "$APP_DIR/deploy/fail2ban/opengraph.filter.conf" /etc/fail2ban/filter.d/opengraph.conf
  install -m 0644 "$APP_DIR/deploy/fail2ban/opengraph-manual.filter.conf" /etc/fail2ban/filter.d/opengraph-manual.conf
  {
    echo "# Installed by OpenGraph install.sh --fail2ban"
    echo "[DEFAULT]"
    echo "backend = systemd"
    echo "banaction = nftables-multiport"
    echo "banaction_allports = nftables-allports"
    echo "bantime = 1h"
    echo "bantime.increment = true"
    echo "findtime = 10m"
    echo
    if dpkg-query -W -f='${db:Status-Abbrev}' openssh-server 2>/dev/null | grep -q '^ii'; then
      echo "[sshd]"
      echo "enabled = true"
      echo "maxretry = 5"
      echo
    fi
    if [[ $BEHIND_PROXY -eq 0 ]]; then
      # Behind Cloudflare the TCP peer is always a Cloudflare edge: banning the real
      # client IP locally has no effect (the app's own limiter and Cloudflare WAF apply).
      echo "[opengraph]"
      echo "enabled = true"
      echo "filter = opengraph"
      echo "port = http,https"
      echo "maxretry = 10"
      echo
    fi
    # Bans made by hand in Administração → Fail2Ban (all ports). The panel's agent
    # lifts them when the chosen duration ends, so fail2ban itself keeps them forever.
    echo "[opengraph-manual]"
    echo "enabled = true"
    echo "filter = opengraph-manual"
    echo "banaction = %(banaction_allports)s"
    echo "bantime = -1"
    echo "bantime.increment = false"
    echo "maxretry = 1"
  } > /etc/fail2ban/jail.d/opengraph.local
  if fail2ban-client -t >/dev/null 2>&1; then
    systemctl enable fail2ban >/dev/null 2>&1 || true
    systemctl restart fail2ban
    c_ok "fail2ban ativo$( [[ $BEHIND_PROXY -eq 0 ]] && echo ' (SSH + login do OpenGraph)' || echo ' (SSH; login do OpenGraph protegido pelo limitador da aplicação)')."
    # Panel management (Administração → Fail2Ban): PHP drops request files, a root
    # agent validates them and talks to fail2ban-client.
    install -d -m 0750 -o www-data -g www-data "$STATE_DIR/fail2ban-request"
    install_unit opengraph-fail2ban.service
    install_unit opengraph-fail2ban.path
    install_unit opengraph-fail2ban.timer
    systemctl daemon-reload
    systemctl enable --now opengraph-fail2ban.path opengraph-fail2ban.timer >/dev/null 2>&1 \
      || c_warn "Não foi possível ativar opengraph-fail2ban.path/.timer (painel do Fail2Ban)."
    sleep 2 # fail2ban needs a moment to load the jails after the restart
    php "$APP_DIR/bin/fail2ban-agent.php" >/dev/null 2>&1 || true
    c_ok "Gerenciamento pelo painel ativado (Administração → Fail2Ban)."
  else
    rm -f /etc/fail2ban/jail.d/opengraph.local
    c_warn "Configuração do fail2ban inválida; jail do OpenGraph não instalado. Veja: fail2ban-client -t"
  fi
elif [[ -f /etc/fail2ban/jail.d/opengraph.local ]]; then
  rm -f /etc/fail2ban/jail.d/opengraph.local /etc/fail2ban/jail.d/opengraph-ignoreip.local
  systemctl restart fail2ban >/dev/null 2>&1 || true
  c_warn "Jails do OpenGraph removidos do fail2ban (--no-fail2ban)."
fi
if [[ $FAIL2BAN -eq 0 && -f /etc/systemd/system/opengraph-fail2ban.path ]]; then
  systemctl disable --now opengraph-fail2ban.path opengraph-fail2ban.timer >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/opengraph-fail2ban.{path,timer,service}
  rm -rf "$STATE_DIR/fail2ban-request" "$STATE_DIR/fail2ban-status.json"
  systemctl daemon-reload
fi

# ----------------------------------------------------------------------------- backup
if [[ $BACKUP -eq 1 ]]; then
  install -d -m 0700 -o root -g root "$BACKUP_DIR"
  systemctl enable --now opengraph-backup.timer >/dev/null 2>&1 || c_warn "Não foi possível ativar opengraph-backup.timer."
  if [[ -f "$APP_DIR/config/.env" && $FRESH_AUTO -eq 0 ]]; then
    c_info "Backup do banco antes de atualizar…"
    if php "$APP_DIR/bin/backup.php" --dir "$BACKUP_DIR" --keep "$BACKUP_KEEP"; then
      c_ok "Backup em ${BACKUP_DIR} (diário às 02:30, retenção de ${BACKUP_KEEP} dias)."
    else
      c_warn "Backup falhou (veja a mensagem acima). A atualização continua."
    fi
  else
    c_ok "Backup diário agendado (começa depois do /setup)."
  fi
elif [[ -f /etc/systemd/system/opengraph-backup.timer ]]; then
  systemctl disable --now opengraph-backup.timer >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/opengraph-backup.timer /etc/systemd/system/opengraph-backup.service
  systemctl daemon-reload
  printf '{"enabled": false}\n' > "$STATE_DIR/backup-status.json"
  c_warn "Backup automático desativado (--no-backup). Os arquivos em ${BACKUP_DIR} foram mantidos."
fi

# ----------------------------------------------------------------------------- migrations (upgrade)
# Reinstalação/atualização de um OpenGraph já configurado: aplica migrations pendentes.
if [[ -f "$APP_DIR/config/.env" && $FRESH_AUTO -eq 0 ]]; then
  c_info "Aplicando migrations pendentes do banco…"
  if runuser -u www-data -- php "$APP_DIR/bin/migrate.php"; then
    c_ok "Banco de dados atualizado."
  else
    c_warn "Falha ao aplicar migrations. Rode manualmente: sudo -u www-data php ${APP_DIR}/bin/migrate.php"
  fi
fi

# ----------------------------------------------------------------------------- HTTPS certificate (panel)
# Administração → Certificado/HTTPS: PHP drops a request file, a root agent validates it
# again and applies it to Apache. The certificate is kept in the database: after a
# reinstall that uses the same database it is put back here, on its own.
install -d -m 0750 -o www-data -g www-data "$STATE_DIR/tls-request"
install_unit opengraph-tls.service
install_unit opengraph-tls.path
systemctl daemon-reload
systemctl enable opengraph-tls.path >/dev/null 2>&1 && systemctl start opengraph-tls.path >/dev/null 2>&1 \
  || c_warn "Não foi possível ativar opengraph-tls.path (certificado HTTPS pelo painel)."
TLS_JSON="null"
if [[ -f "$APP_DIR/config/.env" ]]; then
  TLS_JSON="$(runuser -u www-data -- php "$APP_DIR/bin/tls-export.php" || echo null)"
fi
if TLS_OUT="$(printf '%s' "$TLS_JSON" | OPENGRAPH_STATE_DIR="$STATE_DIR" php "$APP_DIR/bin/tls-agent.php" --restore)"; then
  [[ -n "$TLS_OUT" ]] && c_ok "Certificado do painel restaurado do banco: $TLS_OUT"
else
  c_warn "Certificado HTTPS salvo no banco não pôde ser aplicado: $TLS_OUT"
fi
unset TLS_JSON TLS_OUT

# ----------------------------------------------------------------------------- setup token
TOKEN=""
if [[ ! -f "$APP_DIR/config/.env" ]]; then
  TOKEN="$(openssl rand -hex 16)"
  umask 027
  printf '%s\n' "$TOKEN" > "$APP_DIR/config/setup.token"
  chown www-data:www-data "$APP_DIR/config/setup.token"
  chmod 0640 "$APP_DIR/config/setup.token"
fi

# ----------------------------------------------------------------------------- release + saved settings
OG_VER="$(sed -n "s/^define('OG_VERSION', '\([^']*\)');/\1/p" "$APP_DIR/src/bootstrap.php" | head -1)"
cat > "$STATE_DIR/release.json" <<JSON
{
  "version": "${OG_VER:-?}",
  "repo": "${REPO}",
  "ref": "${REF}",
  "commit": "${SHA}",
  "installed_at": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "behind_proxy": ${BEHIND_PROXY},
  "origin_tls": $([[ $BEHIND_PROXY -eq 0 || $CUSTOM_CERT -eq 1 ]] && echo true || echo false),
  "restrict_origin": ${RESTRICT_ORIGIN},
  "auto_updates": ${AUTO_UPDATES},
  "fail2ban": ${FAIL2BAN},
  "backup": ${BACKUP},
  "web_update": ${WEB_UPDATE}
}
JSON
chmod 0644 "$STATE_DIR/release.json"
install -d -m 0700 "$(dirname "$CONF_FILE")"
{
  echo "# OpenGraph install.sh — opções da última execução (lidas automaticamente na próxima)."
  for k in $SAVED_KEYS; do printf '%s="%s"\n' "$k" "${!k}"; done
} > "$CONF_FILE"
chmod 0600 "$CONF_FILE"
php "$APP_DIR/bin/host-status.php" --no-apt-update >/dev/null 2>&1 || c_warn "Coleta inicial do status do servidor falhou (php ${APP_DIR}/bin/host-status.php)."

echo
echo "============================================================================="
c_ok "OpenGraph instalado em ${APP_DIR}"
if [[ -n "$FIRST_ACCESS" ]]; then
  echo "   Acesse:            https://${DOMAIN}/login"
  echo "   Primeiro acesso:   usuário admin   senha ${FIRST_ACCESS}"
  echo "                      (troca de senha obrigatória no primeiro login; cópia em /root/opengraph-first-access.txt)"
elif [[ -n "$TOKEN" ]]; then
  echo "   Acesse:            https://${DOMAIN}/setup"
  echo "   Token de instalação: ${TOKEN}   (também em ${APP_DIR}/config/setup.token)"
else
  echo "   Acesse:            https://${DOMAIN}/login"
fi
[[ -n "$DB_SUMMARY" ]] && echo "   ${DB_SUMMARY}"
echo "   IP deste servidor (para o pg_hba remoto): $(hostname -I 2>/dev/null | awk '{print $1}')/32"
echo "   Segurança: Administração → Segurança e Atualizações (checklist completo)."
[[ $AUTO_UPDATES -eq 0 || $FAIL2BAN -eq 0 || $BACKUP -eq 0 ]] && echo "   Recomendado: rode de novo com --harden (atualizações automáticas, fail2ban e backup diário)."
echo "   Próximas atualizações: curl -fsSL https://raw.githubusercontent.com/${REPO}/main/install.sh | sudo bash"
echo "============================================================================="
