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
# Installs Apache2 + PHP-FPM 8.4 + extensions, deploys the code to APP_DIR with
# least-privilege permissions, configures the Apache virtual host with security
# headers and prints the one-time setup token for the web wizard (/setup).
# =============================================================================
set -Eeuo pipefail

APP_DIR="/var/www/opengraph"
DOMAIN="$(hostname -f 2>/dev/null || hostname)"
WITH_LOCAL_DB=0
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
# Cloudflare published ranges (refreshed from cloudflare.com at install time when reachable).
CF_RANGES="173.245.48.0/20 103.21.244.0/22 103.22.200.0/22 103.31.4.0/22 141.101.64.0/18 108.162.192.0/18 190.93.240.0/20 188.114.96.0/20 197.234.240.0/22 198.41.128.0/17 162.158.0.0/15 104.16.0.0/13 104.24.0.0/14 172.64.0.0/13 131.0.72.0/22 2400:cb00::/32 2606:4700::/32 2803:f800::/32 2405:b500::/32 2405:8100::/32 2a06:98c0::/29 2c0f:f248::/32"

c_ok()   { printf '\033[1;32m✔\033[0m %s\n' "$*"; }
c_info() { printf '\033[1;36m▶\033[0m %s\n' "$*"; }
c_warn() { printf '\033[1;33m⚠\033[0m %s\n' "$*"; }
die()    { printf '\033[1;31m✖ %s\033[0m\n' "$*" >&2; exit 1; }
trap 'die "Falha na linha $LINENO: $BASH_COMMAND"' ERR

usage() {
  cat <<'USAGE'
Uso: install.sh [--domain FQDN] [--with-local-db] [--app-dir DIR] [--cert PEM --key PEM]
                [--ref BRANCH|TAG] [--repo OWNER/NAME] [--force]
                [--behind-proxy [--http-port N] [--trusted-proxies "CIDR,CIDR"]]
One-liner: curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash -s -- --domain noc.example.com
USAGE
  exit 0
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain) DOMAIN="$2"; shift 2 ;;
    --app-dir) APP_DIR="$2"; shift 2 ;;
    --with-local-db) WITH_LOCAL_DB=1; shift ;;
    --cert) SSL_CERT="$2"; shift 2 ;;
    --key) SSL_KEY="$2"; shift 2 ;;
    --force) FORCE=1; shift ;;
    --ref) REF="$2"; shift 2 ;;
    --behind-proxy) BEHIND_PROXY=1; shift ;;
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
  php-fpm php-cli php-pgsql php-curl php-mbstring php-xml php-intl php-opcache php-readline \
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
  URL="https://codeload.github.com/${REPO}/tar.gz/${REF}"
  c_info "Baixando ${REPO}@${REF} de ${URL}…"
  curl -fsSL --proto '=https' --tlsv1.2 --retry 3 "$URL" | tar -xz -C "$TMP_SRC" --strip-components=1 \
    || die "Falha ao baixar ${URL}. Verifique --ref/--repo e o acesso HTTPS ao GitHub."
  [[ -f "$TMP_SRC/public/index.php" ]] || die "Pacote baixado não parece ser o OpenGraph."
  SRC_DIR="$TMP_SRC"
  c_ok "Código-fonte baixado."
fi
c_info "Implantando código em ${APP_DIR}…"
mkdir -p "$APP_DIR"
if [[ "$(realpath "$SRC_DIR")" != "$(realpath "$APP_DIR")" ]]; then
  rsync -a --delete \
    --exclude '.git' --exclude 'config/.env' --exclude 'config/setup.token' \
    --exclude 'storage/sessions/*' --exclude 'storage/logs/*' \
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
upload_max_filesize = 8M
post_max_size = 10M
allow_url_fopen = Off
session.use_strict_mode = 1
session.cookie_httponly = 1
session.cookie_samesite = Strict
opcache.enable = 1
opcache.memory_consumption = 128
opcache.validate_timestamps = 1
opcache.revalidate_freq = 10
INI
systemctl enable --now "php${PHPV}-fpm" >/dev/null
systemctl restart "php${PHPV}-fpm"
c_ok "PHP-FPM configurado."

# ----------------------------------------------------------------------------- Apache
c_info "Configurando Apache2…"
a2dismod -q "php${PHPV}" mpm_prefork >/dev/null 2>&1 || true
a2enmod -q mpm_event rewrite headers ssl proxy proxy_fcgi setenvif >/dev/null
a2disconf -q "php${PHPV}-fpm" >/dev/null 2>&1 || true
if [[ $BEHIND_PROXY -eq 1 ]]; then
  # TLS terminated by Cloudflare/proxy: plain HTTP vhost, no redirect, trusted proxy list.
  if [[ -z "$TRUSTED_PROXIES" ]]; then
    LIVE="$( { curl -fsS --max-time 8 https://www.cloudflare.com/ips-v4; echo; curl -fsS --max-time 8 https://www.cloudflare.com/ips-v6; } 2>/dev/null | tr -s ' \n' ' ' || true)"
    if [[ "$LIVE" =~ ^[0-9A-Fa-f:./\ ]+$ && ${#LIVE} -gt 50 ]]; then CF_RANGES="$LIVE"; fi
    TRUSTED_PROXIES="127.0.0.1/32 ::1/128 ${CF_RANGES}"
  fi
  TRUSTED_PROXIES="$(echo "$TRUSTED_PROXIES" | tr ',' ' ' | tr -s ' ' | sed 's/^ //; s/ $//')"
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
  [[ -f "$SSL_CERT" && -f "$SSL_KEY" ]] || { make-ssl-cert generate-default-snakeoil --force-overwrite; }
  sed -e "s#__SERVER_NAME__#${DOMAIN}#g" \
      -e "s#__APP_DIR__#${APP_DIR}#g" \
      -e "s#__PHP_SOCK__#${PHP_SOCK}#g" \
      -e "s#__SSL_CERT__#${SSL_CERT}#g" \
      -e "s#__SSL_KEY__#${SSL_KEY}#g" \
      "$APP_DIR/deploy/apache/opengraph.conf" > /etc/apache2/sites-available/opengraph.conf
fi
cat > /etc/apache2/conf-available/opengraph-security.conf <<'CONF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
CONF
a2enconf -q opengraph-security >/dev/null
a2dissite -q 000-default default-ssl >/dev/null 2>&1 || true
a2ensite -q opengraph >/dev/null
apache2ctl configtest
systemctl enable --now apache2 >/dev/null
systemctl reload apache2
if [[ $BEHIND_PROXY -eq 1 ]]; then
  c_ok "Virtual host HTTP na porta ${HTTP_PORT} (atrás de proxy; HTTPS vem de X-Forwarded-Proto/CF-Visitor)."
  c_info "Proxies confiáveis: $(echo "$TRUSTED_PROXIES" | wc -w) faixas (Cloudflare + loopback por padrão)."
else
  c_ok "Virtual host https://${DOMAIN} ativo."
fi
[[ $BEHIND_PROXY -eq 0 && "$SSL_CERT" == *snakeoil* ]] && c_warn "Usando certificado autoassinado (snakeoil). Substitua com --cert/--key ou certbot --apache."

# ----------------------------------------------------------------------------- optional local DB
DB_SUMMARY=""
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

# ----------------------------------------------------------------------------- migrations (upgrade)
# Reinstalação/atualização de um OpenGraph já configurado: aplica migrations pendentes.
if [[ -f "$APP_DIR/config/.env" ]]; then
  c_info "Aplicando migrations pendentes do banco…"
  if runuser -u www-data -- php "$APP_DIR/bin/migrate.php"; then
    c_ok "Banco de dados atualizado."
  else
    c_warn "Falha ao aplicar migrations. Rode manualmente: sudo -u www-data php ${APP_DIR}/bin/migrate.php"
  fi
fi

# ----------------------------------------------------------------------------- setup token
TOKEN=""
if [[ ! -f "$APP_DIR/config/.env" ]]; then
  TOKEN="$(openssl rand -hex 16)"
  umask 027
  printf '%s\n' "$TOKEN" > "$APP_DIR/config/setup.token"
  chown www-data:www-data "$APP_DIR/config/setup.token"
  chmod 0640 "$APP_DIR/config/setup.token"
fi

echo
echo "============================================================================="
c_ok "OpenGraph instalado em ${APP_DIR}"
echo "   Acesse:            https://${DOMAIN}/setup"
[[ -n "$TOKEN" ]] && echo "   Token de instalação: ${TOKEN}   (também em ${APP_DIR}/config/setup.token)"
[[ -n "$DB_SUMMARY" ]] && echo "   ${DB_SUMMARY}"
echo "   IP deste servidor (para o pg_hba remoto): $(hostname -I 2>/dev/null | awk '{print $1}')/32"
echo "============================================================================="
