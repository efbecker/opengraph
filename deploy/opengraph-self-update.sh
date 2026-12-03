#!/usr/bin/env bash
# =============================================================================
# OpenGraph: atualização pedida pelo painel (Administração → Segurança e Atualizações).
#
# Instalado por install.sh em /usr/local/sbin/opengraph-self-update e executado como
# root por opengraph-update.service, que o opengraph-update.path dispara quando o PHP
# (www-data) cria __STATE_DIR__/update-request/update.request.
#
# O PHP só consegue PEDIR a atualização: este script não lê nada do que o www-data
# escreveu (nem o conteúdo do pedido), não aceita parâmetros e roda exatamente o mesmo
# install.sh oficial que o comando `curl … | sudo bash`, com as opções salvas em
# /etc/opengraph/install.conf.
# =============================================================================
set -uo pipefail
umask 022
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8

STATE_DIR="__STATE_DIR__"
REQ="$STATE_DIR/update-request/update.request"
LOG="$STATE_DIR/update.log"
STATUS="$STATE_DIR/update-status.json"
CONF="/etc/opengraph/install.conf"

exec 9>/run/opengraph-update.lock
flock -n 9 || exit 0
# Consume the request first (rm never follows a symlink), so the .path unit doesn't re-fire.
rm -f -- "$REQ"

json_str() { local s="${1//\\/\\\\}"; s="${s//\"/\\\"}"; printf '"%s"' "$s"; }
release_commit() { grep -o '"commit": *"[0-9a-f]\{40\}"' "$STATE_DIR/release.json" 2>/dev/null | grep -o '[0-9a-f]\{40\}' | head -1; }
write_status() { # state started finished exit from to message
  local tmp; tmp="$(mktemp "$STATE_DIR/.update-status.XXXXXX")"
  printf '{\n  "state": %s,\n  "started_at": %s,\n  "finished_at": %s,\n  "exit_code": %s,\n  "from_commit": %s,\n  "to_commit": %s,\n  "message": %s,\n  "web_update": true\n}\n' \
    "$(json_str "$1")" "$(json_str "$2")" "$(json_str "$3")" "${4:-null}" "$(json_str "$5")" "$(json_str "$6")" "$(json_str "$7")" > "$tmp"
  chmod 0644 "$tmp"; mv -f "$tmp" "$STATUS"
}

REPO="efbecker/opengraph"
if [[ -r "$CONF" ]]; then
  v="$(sed -n 's/^REPO="\{0,1\}\([A-Za-z0-9._-]*\/[A-Za-z0-9._-]*\)"\{0,1\}$/\1/p' "$CONF" | head -1)"
  [[ -n "$v" ]] && REPO="$v"
fi
REF="$(grep -o '"ref": *"[A-Za-z0-9._/-]*"' "$STATE_DIR/release.json" 2>/dev/null | head -1 | sed 's/.*"\([^"]*\)"$/\1/')"
[[ "$REF" =~ ^[A-Za-z0-9._/-]+$ ]] || REF="main"

FROM="$(release_commit)"
START="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
[[ -f "$LOG" ]] && mv -f "$LOG" "$LOG.1"
install -m 0640 -o root -g www-data /dev/null "$LOG"
write_status running "$START" "" null "$FROM" "" "Atualizando a partir de ${REPO}@${REF}…"

WORK="$(mktemp -d /tmp/opengraph-update.XXXXXX)"
trap 'rm -rf "$WORK"' EXIT
rc=0
{
  echo "== Atualização pedida pelo painel em $START (UTC) — ${REPO}@${REF}"
  SHA="$(curl -fsS --proto '=https' --tlsv1.2 --max-time 15 -H 'Accept: application/vnd.github.sha' \
          "https://api.github.com/repos/${REPO}/commits/${REF}" 2>/dev/null || true)"
  [[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || SHA=""
  URL="https://raw.githubusercontent.com/${REPO}/${SHA:-$REF}/install.sh"
  echo "== Baixando $URL"
  if curl -fsSL --proto '=https' --tlsv1.2 --retry 3 --max-time 60 "$URL" -o "$WORK/install.sh" && head -1 "$WORK/install.sh" | grep -q '^#!.*bash'; then
    # Same as `curl … | sudo bash`: the saved options in install.conf are reused.
    OPENGRAPH_REPO="$REPO" OPENGRAPH_REF="$REF" bash "$WORK/install.sh" < /dev/null
    rc=$?
  else
    echo "✖ Não foi possível baixar o install.sh."
    rc=2
  fi
  echo "== Fim: código $rc em $(date -u +%Y-%m-%dT%H:%M:%SZ) (UTC)"
} >> "$LOG" 2>&1

TO="$(release_commit)"
if [[ $rc -eq 0 ]]; then
  write_status ok "$START" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" 0 "$FROM" "$TO" "Atualização concluída."
else
  write_status failed "$START" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$rc" "$FROM" "$TO" "A atualização falhou (código $rc). Veja o log."
fi
exit "$rc"
