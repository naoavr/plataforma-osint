#!/usr/bin/env bash
# =============================================================================
#  IDD Recon — atualização a partir do GitHub (corre como root).
#
#  Arrancado pelo systemd (iddrecon-update.path → iddrecon-update.service) quando a
#  página Atualizações cria data/update.request. Também se pode correr à mão:
#    sudo bash /var/www/iddrecon/install/update.sh
#
#  ALTERA O SISTEMA: descarrega a última release e corre o install.sh dessa versão
#  em modo atualização, com as opções guardadas em /etc/iddrecon/install.conf.
# =============================================================================
set -uo pipefail

CONF=/etc/iddrecon/install.conf
[[ -r "$CONF" ]] || { echo "Falta $CONF (corra o install.sh uma vez à mão)."; exit 1; }
# shellcheck disable=SC1090
. "$CONF"
DIR="${DIR:-/var/www/iddrecon}"
APP_USER="${APP_USER:-iddrecon}"
LOG="$DIR/data/update.log"
REQ="$DIR/data/update.request"

exec 9>/run/iddrecon-update.lock
flock -n 9 || { echo "Já há uma atualização a correr."; exit 0; }

rm -f "$REQ"
: > "$LOG"; chown "$APP_USER":"$APP_USER" "$LOG"; chmod 600 "$LOG"
exec > >(tee -a "$LOG") 2>&1

app() { runuser -u "$APP_USER" -- php "$DIR/cli/update.php" "$@"; }
fail() { echo "ERRO: $1"; app status error "$1"; chown "$APP_USER":"$APP_USER" "$LOG"; exit 1; }

echo "== $(date '+%d/%m/%Y %H:%M:%S') — atualização do IDD Recon (instalada: v$(cat "$DIR/VERSION"))"

# wait e download já gravam o estado de erro com a mensagem certa
stop() { echo "Atualização interrompida."; chown "$APP_USER":"$APP_USER" "$LOG"; exit 1; }
app wait || stop
ZIP="$(app download)" || stop
ZIP="$(echo "$ZIP" | tail -n 1)"
[[ -f "$ZIP" ]] || fail "ZIP descarregado não encontrado."

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
unzip -q "$ZIP" -d "$TMP" || fail "Não consegui extrair o ZIP."
NEW="$(cat "$TMP/iddrecon/VERSION")"
[[ -f "$TMP/iddrecon/install/install.sh" ]] || fail "O ZIP não tem install/install.sh."

app status installing "A instalar a v$NEW…"
echo "== A instalar a v$NEW"
ARGS=(--dir "$DIR" --no-sync)
[[ -n "${DOMAIN:-}" ]] && ARGS+=(--domain "$DOMAIN")
[[ -n "${ADMIN:-}" ]] && ARGS+=(--admin "$ADMIN")
[[ -n "${SCAN_WORKERS:-}" ]] && ARGS+=(--scan-workers "$SCAN_WORKERS")
if ! bash "$TMP/iddrecon/install/install.sh" "${ARGS[@]}" < /dev/null; then
    fail "O install.sh da v$NEW terminou com erro (ver o registo)."
fi

rm -f "$ZIP"
chown "$APP_USER":"$APP_USER" "$LOG"
app status done "Atualizado para a v$NEW"
echo "== $(date '+%d/%m/%Y %H:%M:%S') — concluído: v$NEW"
exit 0
