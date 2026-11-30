#!/usr/bin/env bash
# =============================================================================
#  IDD Recon — instalação / atualização em Debian 12 (VM dedicada)
#
#  ATENÇÃO: este script ALTERA o sistema:
#    - instala pacotes (nginx, php-fpm, php-sqlite3, php-curl, php-mbstring…)
#    - cria o utilizador de sistema "iddrecon"
#    - copia a aplicação para /var/www/iddrecon (preserva data/ numa atualização)
#    - cria a venv Python /opt/iddrecon-venv com o Holehe (pesquisa por email)
#    - cria um pool PHP-FPM, um site nginx, os workers e 2 timers systemd, e o logrotate do log PHP
#    - opcionalmente pede certificado Let's Encrypt (certbot)
#
#  Uso (a partir da pasta extraída do ZIP):
#    sudo bash install/install.sh --domain recon.exemplo.pt [--email eu@exemplo.pt] [--admin marco]
#
#  Opções:
#    --domain NOME     server_name do nginx (por omissão: _  → responde a qualquer nome/IP)
#    --email EMAIL     se indicado (com --domain), pede certificado Let's Encrypt
#    --admin NOME      utilizador admin a criar na 1.ª instalação (por omissão: admin)
#    --dir CAMINHO     pasta de instalação (por omissão: /var/www/iddrecon)
#    --no-sync         não descarregar as bases de sites no fim
#    --scan-workers N  workers de pesquisa em paralelo (por omissão: 2)
# =============================================================================
set -euo pipefail

DOMAIN="_"
EMAIL=""
ADMIN="admin"
DIR="/var/www/iddrecon"
DO_SYNC=1
SCAN_WORKERS=2
APP_USER="iddrecon"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain) DOMAIN="$2"; shift 2 ;;
        --email)  EMAIL="$2"; shift 2 ;;
        --admin)  ADMIN="$2"; shift 2 ;;
        --dir)    DIR="${2%/}"; shift 2 ;;
        --no-sync) DO_SYNC=0; shift ;;
        --scan-workers) SCAN_WORKERS="$2"; shift 2 ;;
        -h|--help) sed -n '2,25p' "$0"; exit 0 ;;
        *) echo "Opção desconhecida: $1"; exit 1 ;;
    esac
done

[[ $EUID -eq 0 ]] || { echo "Execute como root (sudo)."; exit 1; }
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
[[ -f "$SRC/lib/bootstrap.php" ]] || { echo "Não encontro a aplicação em $SRC"; exit 1; }
VERSION="$(cat "$SRC/VERSION" 2>/dev/null || echo '?')"

c() { echo -e "\n\033[1;32m==> $*\033[0m"; }

if [[ -r /etc/os-release ]]; then
    . /etc/os-release
    [[ "${ID:-}" == "debian" ]] || echo "Aviso: testado em Debian 12; sistema detetado: ${PRETTY_NAME:-desconhecido}"
fi

UPGRADE=0
[[ -f "$DIR/data/iddrecon.sqlite" ]] && UPGRADE=1

# ----------------------------------------------------------------- pacotes
c "A instalar pacotes"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx php-fpm php-cli php-sqlite3 php-curl php-mbstring rsync curl ca-certificates python3 python3-venv

PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
FPM_SVC="php${PHPV}-fpm"
POOL_DIR="/etc/php/${PHPV}/fpm/pool.d"
[[ -d "$POOL_DIR" ]] || { echo "Não encontro $POOL_DIR"; exit 1; }

# -------------------------------------------------------------- utilizador
if ! id "$APP_USER" &>/dev/null; then
    c "A criar o utilizador de sistema $APP_USER"
    useradd --system --home-dir "$DIR" --no-create-home --shell /usr/sbin/nologin "$APP_USER"
fi

# ----------------------------------------------------------------- ficheiros
if [[ $UPGRADE -eq 1 ]]; then
    c "Atualização para v$VERSION (os dados em $DIR/data são mantidos)"
    systemctl stop 'iddrecon-worker@*' 2>/dev/null || true
else
    c "Instalação v$VERSION em $DIR"
fi
mkdir -p "$DIR" "$DIR/data" "$DIR/data/sessions"
rsync -a --delete --exclude 'data/' --exclude '.git' "$SRC/" "$DIR/"
chown -R "$APP_USER":www-data "$DIR"
find "$DIR" -type d -exec chmod 750 {} +
find "$DIR" -type f -exec chmod 640 {} +
chown -R "$APP_USER":"$APP_USER" "$DIR/data"
chmod 700 "$DIR/data"
find "$DIR/data" -type f -exec chmod 600 {} + 2>/dev/null || true

# ------------------------------------------------------------- Holehe (venv)
c "A instalar/atualizar o Holehe em /opt/iddrecon-venv"
VENV=/opt/iddrecon-venv
[[ -x "$VENV/bin/python" ]] || python3 -m venv "$VENV"
"$VENV/bin/pip" install -q --upgrade pip
"$VENV/bin/pip" install -q --upgrade holehe 'httpx[socks]'
chmod -R a+rX "$VENV"
"$VENV/bin/python" "$DIR/cli/holehe_runner.py" --list >/dev/null && echo "  Holehe OK" || echo "Aviso: o Holehe não arrancou; a pesquisa por email fica só com as verificações nativas."

# ------------------------------------------------------------------- PHP-FPM
c "A configurar o pool PHP-FPM ($FPM_SVC)"
cat > "$POOL_DIR/iddrecon.conf" <<EOF
[iddrecon]
user = $APP_USER
group = $APP_USER
listen = /run/php/iddrecon.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 30s
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
php_admin_value[upload_max_filesize] = 2M
php_admin_value[post_max_size] = 4M
php_admin_flag[expose_php] = off
php_admin_value[session.save_path] = $DIR/data/sessions
php_admin_value[session.gc_probability] = 1
php_admin_value[error_log] = /var/log/iddrecon-php.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
EOF
touch /var/log/iddrecon-php.log
chown "$APP_USER":adm /var/log/iddrecon-php.log
cat > /etc/logrotate.d/iddrecon <<EOF
/var/log/iddrecon-php.log {
    weekly
    rotate 8
    compress
    delaycompress
    missingok
    notifempty
    create 0640 $APP_USER adm
}
EOF
systemctl restart "$FPM_SVC"

# --------------------------------------------------------------------- nginx
c "A configurar o nginx"
cat > /etc/nginx/sites-available/iddrecon <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    root $DIR;
    index index.php;

    access_log /var/log/nginx/iddrecon.access.log;
    error_log  /var/log/nginx/iddrecon.error.log;

    client_max_body_size 4m;
    server_tokens off;

    add_header X-Frame-Options SAMEORIGIN always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy no-referrer always;

    # a aplicação é servida a partir da raiz: bloquear tudo o que não é público
    location ~ ^/(data|lib|cli|install)(/|\$) { deny all; return 404; }
    location ~ /\.            { deny all; return 404; }
    location ~ ^/(VERSION|README\.md|LICENSE.*)\$ { deny all; return 404; }

    location /assets/ { expires 7d; access_log off; }

    location ~ ^/[a-z]+\.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param HTTPS \$https if_not_empty;
        fastcgi_pass unix:/run/php/iddrecon.sock;
        fastcgi_read_timeout 120s;
    }
    location ~ \.php\$ { return 404; }

    location / { try_files \$uri \$uri/ =404; }
}
EOF
ln -sf /etc/nginx/sites-available/iddrecon /etc/nginx/sites-enabled/iddrecon
if [[ "$DOMAIN" == "_" && -L /etc/nginx/sites-enabled/default ]]; then
    rm -f /etc/nginx/sites-enabled/default   # evita conflito com o default_server
fi
nginx -t
systemctl reload nginx

# ------------------------------------------------------------------- systemd
c "A criar os serviços e timers systemd"
cat > /etc/systemd/system/iddrecon-worker@.service <<EOF
[Unit]
Description=IDD Recon worker (%i)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=$APP_USER
Group=$APP_USER
WorkingDirectory=$DIR
ExecStart=/usr/bin/php -d memory_limit=1024M $DIR/cli/worker.php --types=%i --name=%i
Restart=always
RestartSec=5
KillSignal=SIGTERM
TimeoutStopSec=20
NoNewPrivileges=true
ProtectSystem=full
ProtectHome=true
PrivateTmp=true
ReadWritePaths=$DIR/data

[Install]
WantedBy=multi-user.target
EOF

for t in sync autotest; do
cat > /etc/systemd/system/iddrecon-$t.service <<EOF
[Unit]
Description=IDD Recon — colocar '$t' na fila

[Service]
Type=oneshot
User=$APP_USER
Group=$APP_USER
ExecStart=/usr/bin/php $DIR/cli/enqueue.php $t
EOF
done

cat > /etc/systemd/system/iddrecon-sync.timer <<EOF
[Unit]
Description=IDD Recon — sincronização semanal das bases de sites

[Timer]
OnCalendar=Sun *-*-* 04:17:00
RandomizedDelaySec=15m
Persistent=true

[Install]
WantedBy=timers.target
EOF

cat > /etc/systemd/system/iddrecon-autotest.timer <<EOF
[Unit]
Description=IDD Recon — autoteste diário das regras

[Timer]
OnCalendar=*-*-* 03:23:00
RandomizedDelaySec=15m
Persistent=true

[Install]
WantedBy=timers.target
EOF

systemctl daemon-reload
# cria a BD (schema) antes de arrancar os workers
runuser -u "$APP_USER" -- php -r "require '$DIR/lib/bootstrap.php'; db();"
runuser -u "$APP_USER" -- php -r "require '$DIR/lib/bootstrap.php'; require '$DIR/lib/EmailScan.php'; EmailScan::refreshModules(function(\$m){ echo '  ', \$m, PHP_EOL; });"
[[ "$SCAN_WORKERS" =~ ^[1-9]$ ]] || SCAN_WORKERS=2
WORKERS=("iddrecon-worker@maint")
for i in $(seq 1 "$SCAN_WORKERS"); do
    [[ $i -eq 1 ]] && WORKERS+=("iddrecon-worker@scan") || WORKERS+=("iddrecon-worker@scan$i")
done
# workers de pesquisa a mais de uma instalação anterior
for u in $(systemctl list-units --all --plain --no-legend 'iddrecon-worker@scan*' | awk '{print $1}'); do
    keep=0; for w in "${WORKERS[@]}"; do [[ "$u" == "$w.service" ]] && keep=1; done
    [[ $keep -eq 0 ]] && systemctl disable --now "$u" || true
done
systemctl enable --now "${WORKERS[@]}" iddrecon-sync.timer iddrecon-autotest.timer
systemctl restart "${WORKERS[@]}"

# --------------------------------------------------------------------- dados
if [[ $UPGRADE -eq 1 ]]; then
    # algumas correções só se aplicam depois de reimportar as bases: sincronização na fila
    c "A colocar uma sincronização na fila (aplica as alterações da importação desta versão)"
    runuser -u "$APP_USER" -- php "$DIR/cli/enqueue.php" sync || true
fi
if [[ $DO_SYNC -eq 1 && $UPGRADE -eq 0 ]]; then
    c "A descarregar as bases WhatsMyName, Sherlock e Maigret"
    runuser -u "$APP_USER" -- php -d memory_limit=1024M "$DIR/cli/sync.php" || echo "Aviso: a sincronização falhou; pode repetir em Sites → Sincronizar agora."
    runuser -u "$APP_USER" -- php "$DIR/cli/enqueue.php" autotest || true
fi

# --------------------------------------------------------------------- admin
USERS=$(runuser -u "$APP_USER" -- php -r "require '$DIR/lib/bootstrap.php'; echo (int)qv('SELECT COUNT(*) FROM users');")
if [[ "$USERS" == "0" ]]; then
    c "A criar o utilizador admin '$ADMIN'"
    runuser -u "$APP_USER" -- php "$DIR/cli/user.php" add "$ADMIN" admin
fi

# ------------------------------------------------------------------- certbot
if [[ -n "$EMAIL" && "$DOMAIN" != "_" ]]; then
    c "A pedir certificado Let's Encrypt para $DOMAIN"
    apt-get install -y -q certbot python3-certbot-nginx
    certbot --nginx -d "$DOMAIN" --email "$EMAIL" --agree-tos --non-interactive --redirect || echo "Aviso: o certbot falhou (DNS a apontar para esta VM? porta 80 aberta?)."
fi

c "Concluído — IDD Recon v$VERSION"
echo "  URL:        http://${DOMAIN/_/<IP-da-VM>}/"
echo "  Workers:    systemctl status 'iddrecon-worker@*'   (${#WORKERS[@]} ativos)"
echo "  Logs:       journalctl -u iddrecon-worker@scan -f"
echo "  Timers:     systemctl list-timers 'iddrecon-*'"
[[ $UPGRADE -eq 0 ]] && echo "  O primeiro autoteste ficou na fila e pode demorar 30–60 min (acompanhe em Trabalhos)."
exit 0
