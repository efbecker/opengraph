#!/usr/bin/env bash
# =============================================================================
# OpenGraph: instala o PostgreSQL neste mesmo servidor, a pedido do assistente /setup
# (opção "Instalar PostgreSQL neste servidor").
#
# Instalado por install.sh em /usr/local/sbin/opengraph-local-db e executado como root
# por opengraph-localdb.service, que o opengraph-localdb.path dispara quando o PHP
# (www-data) cria __STATE_DIR__/localdb-request/install.request.
#
# O PHP só consegue PEDIR a instalação: este script não lê nada do que o www-data
# escreveu, não aceita parâmetros e só age enquanto o OpenGraph ainda não foi
# instalado (sem config/.env). Ele:
#   - instala postgresql + postgresql-contrib (apt) e ativa o serviço;
#   - cria o role "opengraph_app" (sem privilégios extras) e o banco "opengraph" (UTF8);
#   - gera a senha aqui mesmo (32 caracteres aleatórios) e a entrega ao assistente em
#     __STATE_DIR__/localdb-credentials.json (0640 root:www-data);
#   - mantém o PostgreSQL ouvindo só em localhost (padrão do Debian, nada é exposto).
# Log: __STATE_DIR__/localdb.log   Status: __STATE_DIR__/localdb-status.json
# =============================================================================
set -uo pipefail
umask 022
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8

STATE_DIR="__STATE_DIR__"
APP_DIR="__APP_DIR__"
REQ="$STATE_DIR/localdb-request/install.request"
LOG="$STATE_DIR/localdb.log"
STATUS="$STATE_DIR/localdb-status.json"
CREDS="$STATE_DIR/localdb-credentials.json"
DB_NAME="opengraph"
DB_USER="opengraph_app"

exec 9>/run/opengraph-localdb.lock
flock -n 9 || exit 0
# Consume the request first (rm never follows a symlink), so the .path unit doesn't re-fire.
rm -f -- "$REQ"

now() { date -u +%Y-%m-%dT%H:%M:%SZ; }
json_str() { local s="${1//\\/\\\\}"; s="${s//\"/\\\"}"; printf '"%s"' "$s"; }
START="$(now)"
START_EPOCH="$(date +%s)"
write_status() { # state message [exit]
  local tmp; tmp="$(mktemp "$STATE_DIR/.localdb-status.XXXXXX")"
  printf '{\n  "state": %s,\n  "started_at": %s,\n  "started_epoch": %s,\n  "finished_at": %s,\n  "exit_code": %s,\n  "message": %s\n}\n' \
    "$(json_str "$1")" "$(json_str "$START")" "$START_EPOCH" "$(json_str "${4:-}")" "${3:-null}" "$(json_str "$2")" > "$tmp"
  chmod 0644 "$tmp"; mv -f "$tmp" "$STATUS"
}

[[ -f "$LOG" ]] && mv -f "$LOG" "$LOG.1"
install -m 0640 -o root -g www-data /dev/null "$LOG"
exec >>"$LOG" 2>&1

fail() {
  echo "✖ $*"
  write_status failed "$*" 1 "$(now)"
  exit 1
}

write_status running "Instalando PostgreSQL local…"

if [[ -e "$APP_DIR/config/.env" ]]; then
  fail "O OpenGraph já está instalado (config/.env existe). A instalação automática do banco só roda antes do /setup."
fi

echo "▶ Instalando pacotes (apt-get install postgresql postgresql-contrib)"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q || fail "apt-get update falhou."
apt-get install -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold \
  postgresql postgresql-contrib || fail "Falha na instalação dos pacotes do PostgreSQL."
echo "✔ Pacotes instalados."

echo "▶ Habilitando e iniciando o serviço (systemctl enable --now postgresql)"
systemctl enable --now postgresql >/dev/null 2>&1 9>&- || fail "Falha ao iniciar o PostgreSQL."
ready=0
for _ in $(seq 1 30); do
  if runuser -u postgres -- pg_isready -q; then ready=1; break; fi
  sleep 1
done
[[ $ready -eq 1 ]] || fail "O PostgreSQL não ficou pronto em 30 s (veja: journalctl -u postgresql)."
PG_VERSION="$(runuser -u postgres -- psql -X -tA -d postgres -c 'SHOW server_version' 2>/dev/null | awk 'NR==1{print $1}')"
echo "✔ PostgreSQL ${PG_VERSION:-?} ativo."

echo "▶ Criando o role \"$DB_USER\" e o banco \"$DB_NAME\" (UTF8)"
DB_PASS="$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 32)"
[[ ${#DB_PASS} -eq 32 ]] || fail "Não foi possível gerar a senha do banco."
# SQL goes through stdin: the password never appears in the process list.
runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -d postgres <<SQL || fail "Falha ao criar o role/banco."
SET password_encryption = 'scram-sha-256';
SELECT 'CREATE ROLE $DB_USER LOGIN' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$DB_USER')\gexec
ALTER ROLE $DB_USER WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 100 PASSWORD '$DB_PASS';
SELECT 'CREATE DATABASE $DB_NAME OWNER $DB_USER ENCODING ''UTF8'' LOCALE ''C.UTF-8'' TEMPLATE template0'
 WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = '$DB_NAME')\gexec
ALTER DATABASE $DB_NAME OWNER TO $DB_USER;
REVOKE ALL ON DATABASE $DB_NAME FROM PUBLIC;
GRANT CONNECT, TEMPORARY, CREATE ON DATABASE $DB_NAME TO $DB_USER;
SQL
runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -d "$DB_NAME" \
  -c "REVOKE CREATE ON SCHEMA public FROM PUBLIC; ALTER SCHEMA public OWNER TO $DB_USER;" \
  || fail "Falha ao ajustar o schema public."
echo "✔ Role e banco criados com privilégios restritos ao próprio banco."

echo "▶ Conferindo o acesso local (127.0.0.1:5432, scram-sha-256)"
HBA="$(runuser -u postgres -- psql -X -tA -d postgres -c 'SHOW hba_file' 2>/dev/null)"
LINE="host     $DB_NAME        $DB_USER    127.0.0.1/32             scram-sha-256  # opengraph"
if [[ -n "$HBA" && -f "$HBA" ]] && ! grep -Eq '^[[:space:]]*host[[:space:]]+all[[:space:]]+all[[:space:]]+127\.0\.0\.1/32[[:space:]]+(scram-sha-256|md5)' "$HBA"; then
  grep -qxF "$LINE" "$HBA" || printf '%s\n' "$LINE" >> "$HBA"
  systemctl reload postgresql 9>&- || fail "Falha ao recarregar o PostgreSQL."
  echo "✔ Regra adicionada ao pg_hba.conf: $LINE"
else
  echo "✔ pg_hba.conf já aceita 127.0.0.1 com senha (padrão do Debian)."
fi
if PGPASSWORD="$DB_PASS" psql -X -tA -h 127.0.0.1 -U "$DB_USER" -d "$DB_NAME" -c 'SELECT 1' >/dev/null 2>&1; then
  echo "✔ Login de $DB_USER em 127.0.0.1 confirmado."
else
  fail "O PostgreSQL não aceitou o login de $DB_USER em 127.0.0.1 (revise $HBA)."
fi

# Credentials for the wizard (www-data reads them once to write config/.env).
tmp="$(mktemp "$STATE_DIR/.localdb-credentials.XXXXXX")"
printf '{\n  "host": "127.0.0.1",\n  "port": 5432,\n  "name": "%s",\n  "user": "%s",\n  "password": "%s",\n  "sslmode": "prefer",\n  "created_epoch": %s\n}\n' \
  "$DB_NAME" "$DB_USER" "$DB_PASS" "$START_EPOCH" > "$tmp"
chown root:www-data "$tmp"
chmod 0640 "$tmp"
mv -f "$tmp" "$CREDS"

echo "✔ PostgreSQL local pronto (ouvindo apenas em localhost)."
write_status ok "PostgreSQL ${PG_VERSION:-} instalado neste servidor." 0 "$(now)"
exit 0
