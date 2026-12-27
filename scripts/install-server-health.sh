#!/bin/bash
set -euo pipefail
cd /var/www/vpn-panel
test "$(id -u)" = 0
for tool in php ssh sshpass ping flock runuser; do command -v "$tool" >/dev/null; done
for file in scripts/server-health.php src/Services/{ServerMonitor,SshRemoteZip,SslBackupService}.php src/View/{Layout,ServerPage}.php public/index.php; do php -l "$file"; done
install -d -o www-data -g www-data -m 0700 storage/server-health
runuser -u www-data -- /usr/bin/php -r 'require "vendor/autoload.php"; if (!class_exists("App\\Services\\ServerMonitor") || !class_exists("App\\View\\ServerPage")) exit(1);'
tmp=$(mktemp)
trap 'rm -f "$tmp"' EXIT
cat > "$tmp" <<'CRON'
PATH=/usr/local/bin:/usr/bin:/bin
15 3 * * * www-data cd /var/www/vpn-panel && /usr/bin/flock -n storage/server-health/daily.lock /usr/bin/php scripts/server-health.php
CRON
install -m 0644 "$tmp" /etc/cron.d/jaysub-server-health
systemctl enable --now cron
echo "Daily check scheduled at 03:15 server time"
