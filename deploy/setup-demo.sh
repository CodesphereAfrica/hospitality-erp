#!/usr/bin/env bash
# Puts the DEMO online on a new Ubuntu 24.04 server. Not for a live guest house: see "Go live" in README.md.
#   sudo bash deploy/setup-demo.sh demo.example.com you@example.com            first installation, or update the files
#   sudo bash deploy/setup-demo.sh demo.example.com you@example.com --reload   the same, and start again with fresh demo data
# By running it you accept the Let's Encrypt terms for the free HTTPS certificate.
set -Eeuo pipefail
trap 'echo; echo "STOPPED at line $LINENO. Copy the message above to get help. You can run this script again safely." >&2' ERR
DOMAIN=${1:-}; EMAIL=${2:-}; RELOAD=${3:-}
APP=/var/www/guesthouse-demo; DB=guesthouse_demo
SRC=$(cd "$(dirname "$0")/.." && pwd)
[ "$(id -u)" = 0 ] || { echo "Run it with sudo."; exit 1; }
[[ $DOMAIN =~ ^[a-z0-9.-]+\.[a-z]+$ && $EMAIL == *@*.* ]] || { echo "Use: sudo bash deploy/setup-demo.sh demo.example.com you@example.com"; exit 1; }
[[ -z $RELOAD || $RELOAD == --reload ]] || { echo "Unknown option: $RELOAD"; exit 1; }
[ "$SRC" != "$APP" ] || { echo "Run it from the unzipped folder, not from $APP."; exit 1; }
step() { echo; echo "== $*"; }
setenv() { sed -i "/^$1=/d" "$APP/.env"; printf '%s="%s"\n' "$1" "$2" >> "$APP/.env"; }
art() { (cd "$APP" && runuser -u www-data -- php artisan "$@"); }

if [ ! -f "$APP/.env" ]; then
    while :; do
        read -rp "Password for the demo users (10 or more letters, numbers, - or _): " PW
        [[ $PW =~ ^[A-Za-z0-9_-]{10,}$ ]] && break; echo "Not accepted, try again."
    done
fi

step "1/6 Installing the server programs"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq nginx mariadb-server supervisor cron unzip rsync composer certbot python3-certbot-nginx \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath
service mariadb start >/dev/null 2>&1 || true

step "2/6 Copying the system"
mkdir -p "$APP"
rsync -a --delete --exclude=/.env --exclude=/vendor --exclude=/node_modules --exclude='/storage/***' --exclude='/bootstrap/cache/*.php' "$SRC/" "$APP/"
rsync -a --ignore-existing "$SRC/storage" "$APP/"
mkdir -p "$APP"/storage/app/private "$APP"/storage/logs "$APP"/storage/framework/{sessions,views,cache/data}

if [ ! -f "$APP/.env" ]; then
    DBPW=$(openssl rand -hex 16)
    mysql -e "CREATE DATABASE IF NOT EXISTS $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
              CREATE OR REPLACE USER '$DB'@'localhost' IDENTIFIED BY '$DBPW'; GRANT ALL ON $DB.* TO '$DB'@'localhost';
              CREATE OR REPLACE USER '$DB'@'127.0.0.1' IDENTIFIED BY '$DBPW'; GRANT ALL ON $DB.* TO '$DB'@'127.0.0.1';"
    cp "$APP/.env.example" "$APP/.env"
    setenv APP_KEY "base64:$(openssl rand -base64 32)"; setenv BACKUP_KEY "$(openssl rand -base64 32)"
    setenv APP_ENV staging; setenv APP_DEBUG false; setenv LOG_LEVEL warning; setenv MAIL_MAILER log
    setenv DB_HOST 127.0.0.1; setenv DB_PORT 3306; setenv DB_DATABASE $DB; setenv DB_USERNAME $DB; setenv DB_PASSWORD "$DBPW"
    setenv DEMO_PASSWORD "$PW"
fi
if [ -n "${NO_HTTPS:-}" ]; then setenv APP_URL "http://$DOMAIN"; setenv SESSION_SECURE_COOKIE false
else setenv APP_URL "https://$DOMAIN"; setenv SESSION_SECURE_COOKIE true; fi

step "3/6 Installing the PHP packages (a few minutes)"
(cd "$APP" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --no-scripts)
chown -R root:www-data "$APP"; chmod -R u=rwX,g=rX,o= "$APP"; chmod -R g+w "$APP/storage" "$APP/bootstrap/cache"
art optimize:clear >/dev/null 2>&1 || true
rm -f "$APP"/bootstrap/cache/*.php
art package:discover --ansi

step "4/6 Preparing the database"
if [ -n "$RELOAD" ]; then art migrate:fresh --force --seed; else art migrate --force --seed; fi
if [ "$(mysql -N -e "SELECT COUNT(*) FROM $DB.tenants")" = 0 ]; then
    art db:seed --class=DemoSeeder --force | tee /root/guesthouse-demo-passwords.txt; chmod 600 /root/guesthouse-demo-passwords.txt
fi
art optimize

step "5/6 Starting the website and the background work"
if [ ! -f /etc/nginx/sites-available/guesthouse-demo ] || ! grep -q "server_name $DOMAIN;" /etc/nginx/sites-available/guesthouse-demo; then
V6=; [ -e /proc/net/if_inet6 ] && V6='listen [::]:80;'
cat > /etc/nginx/sites-available/guesthouse-demo <<N
server {
    listen 80;
    $V6
    server_name $DOMAIN;
    root $APP/public;
    index index.php;
    client_max_body_size 8m;
    location /build/ { expires 1y; add_header Cache-Control "public, immutable"; }
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ \.php\$ { return 404; }
    location ~ /\. { deny all; }
}
N
fi
ln -sf /etc/nginx/sites-available/guesthouse-demo /etc/nginx/sites-enabled/guesthouse-demo
nginx -t
cat > /etc/supervisor/conf.d/guesthouse-demo.conf <<N
[program:guesthouse-demo]
command=php $APP/artisan queue:work --sleep=2 --tries=5 --timeout=600 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=620
stdout_logfile=/var/log/guesthouse-demo-worker.log
redirect_stderr=true
N
echo "* * * * * www-data cd $APP && php artisan schedule:run >/dev/null 2>&1" > /etc/cron.d/guesthouse-demo
service php8.3-fpm restart; service nginx restart; service cron restart
service supervisor start >/dev/null 2>&1 || true
supervisorctl reread >/dev/null; supervisorctl update >/dev/null; art queue:restart >/dev/null
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then ufw allow "Nginx Full" >/dev/null; fi

step "6/6 Turning on HTTPS"
if [ -z "${NO_HTTPS:-}" ]; then
    certbot --nginx -d "$DOMAIN" -m "$EMAIL" --agree-tos --no-eff-email --non-interactive --redirect --keep-until-expiring || {
        echo; echo "HTTPS did not start. Check that $DOMAIN points to this server's IP address, wait 30 minutes, then run the same command again."; exit 1; }
    URL="https://$DOMAIN"
else URL="http://$DOMAIN"; fi

echo; echo "READY: $URL/login"
[ ! -f /root/guesthouse-demo-passwords.txt ] || { cat /root/guesthouse-demo-passwords.txt; echo "Saved on this server in /root/guesthouse-demo-passwords.txt"; }
