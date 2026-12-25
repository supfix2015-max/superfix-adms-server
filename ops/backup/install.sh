#!/usr/bin/env bash
# Installs superfix-backup and its nightly timer on the server that runs the database. Safe to run again.
# Changes nothing in the database, the application or Coolify, and does not start a backup.
set -euo pipefail
umask 077
from=$(cd "$(dirname "$0")" && pwd)
[ "$(id -u)" = 0 ] || { echo "Run this as root"; exit 1; }
sql=$(docker ps -q | xargs -r docker inspect -f '{{.Config.Image}}' | grep -c mssql || true)
[ "$sql" = 1 ] || { echo "NOT INSTALLED: found $sql SQL Server containers on $(hostname), expected 1. Is this the right server?"; exit 1; }
miss=(); for t in gpg:gnupg rclone:rclone python3:python3 openssl:openssl flock:util-linux; do command -v "${t%%:*}" >/dev/null || miss+=("${t##*:}"); done
if [ ${#miss[@]} -gt 0 ]; then echo "installing: ${miss[*]}"; apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "${miss[@]}" >/dev/null; fi
install -m 700 "$from/superfix-backup" /usr/local/sbin/superfix-backup
install -m 644 "$from/superfix-backup.service" "$from/superfix-backup.timer" /etc/systemd/system/
if [ -n "${APP_PREFIX:-}" ] && ! grep -qs '^APP_PREFIX=' /etc/superfix-backup.conf; then echo "APP_PREFIX=$APP_PREFIX" >> /etc/superfix-backup.conf; fi
# Never replaced: every earlier copy opens only with this key.
[ -s /root/.superfix-backup.key ] || openssl rand -base64 33 > /root/.superfix-backup.key
systemctl daemon-reload
systemctl enable --now superfix-backup.timer >/dev/null 2>&1
systemctl is-active --quiet superfix-backup.timer || { echo "NOT INSTALLED: the timer did not start"; exit 1; }
echo "INSTALLED on $(hostname). Next run: $(systemctl show superfix-backup.timer -p NextElapseUSecRealtime --value)"
