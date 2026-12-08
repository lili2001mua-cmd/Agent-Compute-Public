#!/usr/bin/env bash
# ==============================================================================
# Installs StylistCRM HMAC bridge (deploy/sync.php v7 + deploy/config.php)
# into all 3 ArvanCloud Iran standby roots:
#   /var/www/stylist/pwa.stylistcrm.ir/public_html/deploy/
#   /var/www/stylist/hub.stylistcrm.ir/public_html/deploy/
#   /var/www/stylist/help.stylistcrm.ir/public_html/public/deploy/
#
# Secret is read from STDIN (or DEPLOY_SECRET env var) and NEVER printed.
# Usage (from Termux):
#   cat ~/.lilium-secret | ssh root@95.38.187.29 'curl -fsSL https://raw.githubusercontent.com/lili2001mua-cmd/Agent-Compute-Public/main/sites-host/bootstrap/install-sync-bridge.sh | bash'
# ==============================================================================
set -euo pipefail

BASE_DIR="${STYLIST_BASE_DIR:-/var/www/stylist}"
SYNC_URL="https://raw.githubusercontent.com/lili2001mua-cmd/Agent-Compute-Public/main/sites-host/bootstrap/sync-v7.php"

SECRET="${DEPLOY_SECRET:-}"
if [[ -z "$SECRET" ]]; then
  IFS= read -r SECRET || true
fi
SECRET="$(printf '%s' "$SECRET" | tr -d '\r\n ')"
if [[ "${#SECRET}" -lt 16 ]]; then
  echo "ERROR: Bridge secret missing or too short (pipe ~/.lilium-secret via stdin or set DEPLOY_SECRET)." >&2
  exit 1
fi

TMP_SYNC="/tmp/sync-v7.$$.php"
trap 'rm -f "$TMP_SYNC"' EXIT
curl -fsSL "$SYNC_URL" -o "$TMP_SYNC"
php -l "$TMP_SYNC" >/dev/null

for d in \
  "${BASE_DIR}/pwa.stylistcrm.ir/public_html/deploy" \
  "${BASE_DIR}/hub.stylistcrm.ir/public_html/deploy" \
  "${BASE_DIR}/help.stylistcrm.ir/public_html/public/deploy"; do
  mkdir -p "$d"
  cp "$TMP_SYNC" "${d}/sync.php"
  umask 077
  cat > "${d}/config.php" <<PHP
<?php
if (!defined('LILIUM_SYNC')) { http_response_code(403); exit; }
return [
    'secret' => '${SECRET}',
];
PHP
  chmod 600 "${d}/config.php"
  chmod 644 "${d}/sync.php"
  chown -R www-data:www-data "$d"
done

echo "BRIDGE_INSTALLED_OK (3/3 envs: pwa-ir2, hub-ir2, help-ir2; secret length=${#SECRET})"
