#!/usr/bin/env bash
# =============================================================================
#  IDD Recon — instalação / atualização em Debian 12 ou 13 (VM dedicada)
#
#  ATENÇÃO: este script ALTERA o sistema:
#    - instala pacotes (nginx, php-fpm, php-sqlite3, php-curl, php-mbstring…)
#    - cria o utilizador de sistema "iddrecon"
#    - copia a aplicação para /var/www/iddrecon (preserva data/ numa atualização)
#    - cria a venv Python /opt/iddrecon-venv com o Holehe e o user-scanner (pesquisa por email)
#    - cria um pool PHP-FPM, um site nginx, os workers e 2 timers systemd, e o logrotate do log PHP
#    - opcionalmente pede certificado Let's Encrypt (certbot)
#    - cria o serviço de atualização a partir do GitHub (iddrecon-update.path/.service)
#    - guarda as opções em /etc/iddrecon/install.conf (reutilizadas nas atualizações)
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
#    --rewrite-nginx   numa atualização, volta a escrever o site nginx (perde as alterações do certbot)
#
#  Numa atualização, as opções não indicadas vêm de /etc/iddrecon/install.conf.
# =============================================================================
set -euo pipefail

DOMAIN="_"
EMAIL=""
ADMIN="admin"
DIR="/var/www/iddrecon"
DO_SYNC=1
SCAN_WORKERS=2
APP_USER="iddrecon"
REWRITE_NGINX=0
EMAIL_CLI=0
CONF=/etc/iddrecon/install.conf
# opções da instalação anterior como valores por omissão
if [[ -r "$CONF" ]]; then
    # shellcheck disable=SC1090
    . "$CONF"
fi

while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain) DOMAIN="$2"; shift 2 ;;
        --email)  EMAIL="$2"; EMAIL_CLI=1; shift 2 ;;
        --admin)  ADMIN="$2"; shift 2 ;;
        --dir)    DIR="${2%/}"; shift 2 ;;
        --no-sync) DO_SYNC=0; shift ;;
        --scan-workers) SCAN_WORKERS="$2"; shift 2 ;;
        --rewrite-nginx) REWRITE_NGINX=1; shift ;;
        -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
        *) echo "Opção desconhecida: $1"; exit 1 ;;
    esac
done

[[ $EUID -eq 0 ]] || { echo "Execute como root (sudo)."; exit 1; }
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
[[ -f "$SRC/lib/bootstrap.php" ]] || { echo "Não encontro a aplicação em $SRC"; exit 1; }
APP_VER="$(cat "$SRC/VERSION" 2>/dev/null || echo '?')"

c() { echo -e "\n\033[1;32m==> $*\033[0m"; }

# lido numa subshell: o /etc/os-release define variáveis (ex.: VERSION) que não podem sobrepor as nossas
if [[ -r /etc/os-release ]]; then
    OS_ID="$(. /etc/os-release; echo "${ID:-}")"
    OS_NAME="$(. /etc/os-release; echo "${PRETTY_NAME:-desconhecido}")"
    [[ "$OS_ID" == "debian" ]] || echo "Aviso: testado em Debian 12 e 13; sistema detetado: $OS_NAME"
fi

UPGRADE=0
[[ -f "$DIR/data/iddrecon.sqlite" ]] && UPGRADE=1
# atualização sem --domain nem install.conf: recupera o nome do site nginx existente
if [[ $UPGRADE -eq 1 && "$DOMAIN" == "_" && -f /etc/nginx/sites-available/iddrecon ]]; then
    d="$(awk '$1=="server_name"{gsub(";","",$2); print $2; exit}' /etc/nginx/sites-available/iddrecon)"
    [[ -n "$d" ]] && DOMAIN="$d"
fi

# ----------------------------------------------------------------- pacotes
c "A instalar pacotes"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx php-fpm php-cli php-sqlite3 php-curl php-mbstring php-zip php-gd rsync curl unzip ca-certificates python3 python3-venv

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
    c "Atualização para v$APP_VER (os dados em $DIR/data são mantidos)"
    systemctl stop 'iddrecon-worker@*' 2>/dev/null || true
else
    c "Instalação v$APP_VER em $DIR"
fi
mkdir -p "$DIR" "$DIR/data" "$DIR/data/sessions"
rsync -a --delete --exclude 'data/' --exclude '.git' "$SRC/" "$DIR/"
chown -R "$APP_USER":www-data "$DIR"
find "$DIR" -type d -exec chmod 750 {} +
find "$DIR" -type f -exec chmod 640 {} +
chown -R "$APP_USER":"$APP_USER" "$DIR/data"
chmod 700 "$DIR/data"
find "$DIR/data" -type f -exec chmod 600 {} + 2>/dev/null || true

# --------------------------------------------- Holehe + user-scanner (venv)
c "A instalar/atualizar o Holehe e o user-scanner em /opt/iddrecon-venv"
VENV=/opt/iddrecon-venv
[[ -x "$VENV/bin/python" ]] || python3 -m venv "$VENV"
"$VENV/bin/pip" install -q --upgrade pip
"$VENV/bin/pip" install -q --upgrade holehe 'httpx[socks]'
"$VENV/bin/pip" install -q --upgrade 'user-scanner>=1.5.2,<2' || echo "Aviso: não consegui instalar o user-scanner (a pesquisa por email continua com o Holehe)."
chmod -R a+rX "$VENV"
"$VENV/bin/python" "$DIR/cli/holehe_runner.py" --list >/dev/null && echo "  Holehe OK" || echo "Aviso: o Holehe não arrancou."
"$VENV/bin/python" "$DIR/cli/userscanner_runner.py" --list >/dev/null 2>&1 && echo "  user-scanner OK" || echo "Aviso: o user-scanner não arrancou."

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
php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 24M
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
NGINX_SITE=/etc/nginx/sites-available/iddrecon
if [[ $UPGRADE -eq 1 && -f "$NGINX_SITE" && $REWRITE_NGINX -eq 0 ]]; then
    c "nginx: mantém-se a configuração atual (use --rewrite-nginx para a voltar a escrever)"
    # única alteração ao ficheiro existente: limite de carregamento para o módulo de imagens (v1.3.0)
    sed -i 's/client_max_body_size 4m;/client_max_body_size 24m;/' "$NGINX_SITE"
else
c "A configurar o nginx"
cat > "$NGINX_SITE" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    root $DIR;
    index index.php;

    access_log /var/log/nginx/iddrecon.access.log;
    error_log  /var/log/nginx/iddrecon.error.log;

    client_max_body_size 24m;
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
fi
ln -sf "$NGINX_SITE" /etc/nginx/sites-enabled/iddrecon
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

cat > /etc/systemd/system/iddrecon-update.service <<EOF
[Unit]
Description=IDD Recon — atualização a partir do GitHub
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/bin/bash $DIR/install/update.sh
TimeoutStartSec=45min
EOF

cat > /etc/systemd/system/iddrecon-update.path <<EOF
[Unit]
Description=IDD Recon — vigia pedidos de atualização feitos na página Atualizações

[Path]
PathExists=$DIR/data/update.request
Unit=iddrecon-update.service

[Install]
WantedBy=multi-user.target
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
systemctl enable --now "${WORKERS[@]}" iddrecon-sync.timer iddrecon-autotest.timer iddrecon-update.path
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
# na 1.ª instalação, ou numa atualização só se --email for indicado (o certificado atual mantém-se)
if [[ -n "$EMAIL" && "$DOMAIN" != "_" && ( $UPGRADE -eq 0 || $EMAIL_CLI -eq 1 ) ]]; then
    c "A pedir certificado Let's Encrypt para $DOMAIN"
    apt-get install -y -q certbot python3-certbot-nginx
    certbot --nginx -d "$DOMAIN" --email "$EMAIL" --agree-tos --non-interactive --redirect || echo "Aviso: o certbot falhou (DNS a apontar para esta VM? porta 80 aberta?)."
fi

# opções usadas, para as atualizações automáticas (só root lê)
mkdir -p /etc/iddrecon
cat > "$CONF" <<EOF
# IDD Recon — opções da instalação (escrito pelo install.sh v$APP_VER)
DOMAIN=$(printf '%q' "$DOMAIN")
EMAIL=$(printf '%q' "$EMAIL")
ADMIN=$(printf '%q' "$ADMIN")
DIR=$(printf '%q' "$DIR")
SCAN_WORKERS=$(printf '%q' "$SCAN_WORKERS")
APP_USER=$(printf '%q' "$APP_USER")
EOF
chmod 600 "$CONF"

c "Concluído — IDD Recon v$APP_VER"
echo "  URL:        http://${DOMAIN/_/<IP-da-VM>}/"
echo "  Workers:    systemctl status 'iddrecon-worker@*'   (${#WORKERS[@]} ativos)"
echo "  Logs:       journalctl -u iddrecon-worker@scan -f"
echo "  Timers:     systemctl list-timers 'iddrecon-*'"
[[ $UPGRADE -eq 0 ]] && echo "  O primeiro autoteste ficou na fila e pode demorar 30–60 min (acompanhe em Trabalhos)."
exit 0
