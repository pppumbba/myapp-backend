#!/bin/sh
# One-time setup of a fresh Ubuntu 22.04/24.04 server (Oracle Cloud, Hetzner…), run as root (sudo sh setup.sh
# <address>): Docker, swap on a small server (it needs it to build the image), open web ports, the code in
# /opt/myapp-backend, and the settings for an empty start (app:single-setup builds the database).
#   <address>: the API's address, e.g. 140-238-1-2.sslip.io or api.example.com.
set -e
ADDRESS="$1"
[ -n "$ADDRESS" ] || { echo "Usage: sudo sh setup.sh <address>"; exit 1; }

if ! command -v docker >/dev/null; then
    curl -fsSL https://get.docker.com | sh
fi
command -v git >/dev/null || { apt-get update && apt-get install -y git; }

# Swap only where memory is short (Oracle's free ARM servers have plenty).
if [ ! -f /swapfile ] && [ "$(awk '/MemTotal/ {print $2}' /proc/meminfo)" -lt 4000000 ]; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# Oracle's Ubuntu images keep their own iptables rules that reject all but SSH: 80 and 443 go in
# before that reject, and are saved for reboots. Elsewhere (no such rules) ufw opens them.
if [ -f /etc/iptables/rules.v4 ] && grep -q REJECT /etc/iptables/rules.v4; then
    for port in 80 443; do
        iptables -C INPUT -p tcp --dport "$port" -m state --state NEW -j ACCEPT 2>/dev/null \
            || iptables -I INPUT 6 -p tcp --dport "$port" -m state --state NEW -j ACCEPT
    done
    netfilter-persistent save
else
    command -v ufw >/dev/null || { apt-get update && apt-get install -y ufw; }
    ufw allow OpenSSH
    ufw allow 80
    ufw allow 443
    ufw --force enable
fi

if [ ! -d /opt/myapp-backend ]; then
    git clone https://github.com/pppumbba/myapp-backend.git /opt/myapp-backend
fi
cd /opt/myapp-backend/docker/server

# Compose's own .env: the address Caddy serves, the database (one schema "wand" holds the main tables and
# the first customer; customers made later get schemas of their own), and secrets, made here once.
ENVF=.env
touch "$ENVF"
setting() { grep -q "^$1=" "$ENVF" || echo "$1=$2" >> "$ENVF"; }
setting DOMAIN "$ADDRESS"
setting CENTRIFUGO_ALLOWED_ORIGINS "https://wand.chinzorigganbat555.workers.dev"
setting CENTRIFUGO_SECRET "$(openssl rand -hex 32)"
setting CENTRIFUGO_API_KEY "$(openssl rand -hex 32)"
setting MYSQL_ROOT_PASSWORD "$(openssl rand -hex 24)"
setting DB_PASSWORD "$(openssl rand -hex 24)"
setting DB_DATABASE wand
setting DB_MAIN_DATABASE wand
chmod 600 "$ENVF"

# The API's settings: from the example, with its address and a new APP_KEY (nothing encrypted exists yet).
if [ ! -f .env.production ]; then
    sed -e "s#^APP_URL=.*#APP_URL=https://$ADDRESS#" \
        -e "s#^FRONTEND_URL=.*#FRONTEND_URL=https://wand.chinzorigganbat555.workers.dev#" \
        -e "s#^APP_KEY=.*#APP_KEY=base64:$(openssl rand -base64 32)#" \
        .env.production.example > .env.production
    chmod 600 .env.production
fi

echo "Done. Next, in /opt/myapp-backend/docker/server:"
echo "  docker compose up -d --build"
echo "  docker compose exec app php artisan app:single-setup --name='Wand Studio' --admin-email=<you@example.com>"
