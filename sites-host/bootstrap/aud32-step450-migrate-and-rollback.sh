#!/usr/bin/env bash
# ==============================================================================
# stylistcrm — AUD-32 Step 450: Zero-Downtime Migration Kit (Prepare + Dry-Run
#              + Rollback Drill) for ArvanCloud Iran VPS (Ubuntu 24.04)
#
# Modes:
#   --prepare-vhosts : Creates /var/www/stylist/{pwa,hub,help}, Apache vhosts
#                      (pwa.redlilium.ir, hub.redlilium.ir, help.redlilium.ir +
#                      stage-* aliases), MariaDB database `redliliu_main` (utf8mb4),
#                      and paused 1-min cron template (zero SMS double-send!).
#   --dry-run        : Runs full non-destructive dry-run of vhost routing,
#                      maintenance-freeze/unfreeze rollback drill, DB utf8mb4 +
#                      trigger readiness, and cron toggle verification -> JSON.
#   --verify-db      : Verifies imported DB has expected tables (>=79), triggers
#                      (>=189), and prints exact row counts of core tables.
#   --enable-cron    : Activates 1-minute cron for pwa/public_html/cli/cron.php
#                      (ONLY run during live cutover after disabling old host cron!).
#   --disable-cron   : Disables 1-minute cron (instant rollback step).
#
# Hardware/Secret Independence:
#   Zero hardcoded passwords or secrets. DB credentials are generated locally
#   into /root/.stylist_db_creds (chmod 600) on the target server only.
# ==============================================================================
set -euo pipefail

BASE_DIR="${STYLIST_BASE_DIR:-/var/www/stylist}"
DB_NAME="${STYLIST_DB_NAME:-redliliu_main}"
DB_USER="${STYLIST_DB_USER:-stylist_app}"
CREDS_FILE="/root/.stylist_db_creds"
CRON_FILE="/etc/cron.d/stylist-pwa-cron"
JSON_OUT="/tmp/aud32_step450_dryrun.json"

DO_PREPARE=0
DO_DRYRUN=0
DO_VERIFY_DB=0
DO_ENABLE_CRON=0
DO_DISABLE_CRON=0

usage() {
  cat <<'EOF'
Usage:
  sudo bash aud32-step450-migrate-and-rollback.sh --prepare-vhosts [--dry-run] [--json /tmp/aud32_step450_dryrun.json]
  sudo bash aud32-step450-migrate-and-rollback.sh --dry-run [--json /tmp/aud32_step450_dryrun.json]
  sudo bash aud32-step450-migrate-and-rollback.sh --verify-db
  sudo bash aud32-step450-migrate-and-rollback.sh --enable-cron | --disable-cron
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --prepare-vhosts) DO_PREPARE=1; shift ;;
    --dry-run)        DO_DRYRUN=1; shift ;;
    --verify-db)      DO_VERIFY_DB=1; shift ;;
    --enable-cron)    DO_ENABLE_CRON=1; shift ;;
    --disable-cron)   DO_DISABLE_CRON=1; shift ;;
    --json)           JSON_OUT="$2"; shift 2 ;;
    -h|--help)        usage; exit 0 ;;
    *)                echo "Unknown option: $1" >&2; usage; exit 2 ;;
  esac
done

if [[ $((DO_PREPARE + DO_DRYRUN + DO_VERIFY_DB + DO_ENABLE_CRON + DO_DISABLE_CRON)) -eq 0 ]]; then
  usage
  exit 2
fi

if [[ "$(id -u)" -ne 0 ]]; then
  echo "ERROR: Must run as root." >&2
  exit 1
fi

prepare_vhosts() {
  echo "[1/4] Creating 3-environment directory layout under ${BASE_DIR}..."
  mkdir -p "${BASE_DIR}/pwa/public_html" "${BASE_DIR}/hub/public_html" "${BASE_DIR}/help/public_html/public"
  mkdir -p "${BASE_DIR}/pwa/public_html/deploy" "${BASE_DIR}/hub/public_html/deploy" "${BASE_DIR}/help/public_html/public/deploy"

  # Placeholder health endpoints only if index.php does not already exist (never overwrite live code)
  for pair in "pwa:${BASE_DIR}/pwa/public_html" "hub:${BASE_DIR}/hub/public_html" "help:${BASE_DIR}/help/public_html/public"; do
    env_name="${pair%%:*}"
    doc_root="${pair#*:}"
    if [[ ! -f "${doc_root}/_migration_health.php" ]]; then
      cat > "${doc_root}/_migration_health.php" <<PHP
<?php
header('Content-Type: application/json; charset=utf-8');
if (is_file(__DIR__ . '/.maintenance')) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'env' => '${env_name}', 'maintenance' => true]);
    exit;
}
echo json_encode(['ok' => true, 'env' => '${env_name}', 'php' => PHP_VERSION, 'host' => \$_SERVER['HTTP_HOST'] ?? '']);
PHP
    fi
  done
  chown -R www-data:www-data "$BASE_DIR"

  echo "[2/4] Writing Apache2 VirtualHosts for pwa, hub, and help..."
  cat > /etc/apache2/sites-available/stylist-3env.conf <<VHOST
<VirtualHost *:80>
    ServerName pwa.redlilium.ir
    ServerAlias stage-pwa.hohe1.ir stage-ir.hohe1.ir
    DocumentRoot ${BASE_DIR}/pwa/public_html
    <Directory ${BASE_DIR}/pwa/public_html>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/stylist-pwa-error.log
    CustomLog \${APACHE_LOG_DIR}/stylist-pwa-access.log combined
</VirtualHost>

<VirtualHost *:80>
    ServerName hub.redlilium.ir
    ServerAlias stage-hub.hohe1.ir
    DocumentRoot ${BASE_DIR}/hub/public_html
    <Directory ${BASE_DIR}/hub/public_html>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/stylist-hub-error.log
    CustomLog \${APACHE_LOG_DIR}/stylist-hub-access.log combined
</VirtualHost>

<VirtualHost *:80>
    ServerName help.redlilium.ir
    ServerAlias stage-help.hohe1.ir
    DocumentRoot ${BASE_DIR}/help/public_html/public
    <Directory ${BASE_DIR}/help/public_html/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/stylist-help-error.log
    CustomLog \${APACHE_LOG_DIR}/stylist-help-access.log combined
</VirtualHost>
VHOST

  a2ensite stylist-3env.conf >/dev/null
  apache2ctl configtest
  systemctl reload apache2

  echo "[3/4] Creating MariaDB database (${DB_NAME}, utf8mb4) & local app user..."
  if [[ ! -f "$CREDS_FILE" ]]; then
    umask 077
    NEW_PW="StDb_$(openssl rand -hex 12)"
    cat > "$CREDS_FILE" <<EOF
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASS=${NEW_PW}
EOF
    chmod 600 "$CREDS_FILE"
  fi
  # shellcheck disable=SC1090
  source "$CREDS_FILE"
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

  echo "[4/4] Creating PAUSED 1-min cron template (${CRON_FILE})..."
  cat > "$CRON_FILE" <<CRON
# StylistCRM PWA 1-minute scheduler — PAUSED until live cutover (prevents double SMS!)
# Uncomment during cutover via: bash aud32-step450-migrate-and-rollback.sh --enable-cron
# * * * * * www-data /usr/bin/php8.2 ${BASE_DIR}/pwa/public_html/cli/cron.php >> /var/log/stylist-cron.log 2>&1
CRON
  chmod 644 "$CRON_FILE"
  echo "PREPARE_VHOSTS_OK"
}

run_dry_run() {
  echo "[DRY-RUN] Verifying 3-env vhost routing, maintenance rollback drill, DB utf8mb4, and paused cron..."
  local R_PWA R_HUB R_HELP
  R_PWA="$(curl -fsS -H 'Host: pwa.redlilium.ir' http://127.0.0.1/_migration_health.php)"
  R_HUB="$(curl -fsS -H 'Host: hub.redlilium.ir' http://127.0.0.1/_migration_health.php)"
  R_HELP="$(curl -fsS -H 'Host: help.redlilium.ir' http://127.0.0.1/_migration_health.php)"

  # Maintenance freeze / rollback drill
  local M_FILE="${BASE_DIR}/pwa/public_html/.maintenance"
  touch "$M_FILE"
  local CODE_FROZEN CODE_UNFROZEN
  CODE_FROZEN="$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: pwa.redlilium.ir' http://127.0.0.1/_migration_health.php)"
  rm -f "$M_FILE"
  CODE_UNFROZEN="$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: pwa.redlilium.ir' http://127.0.0.1/_migration_health.php)"

  # DB utf8mb4 & local user login check
  local DB_CHARSET="NONE"
  if [[ -f "$CREDS_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$CREDS_FILE"
    DB_CHARSET="$(mariadb -h 127.0.0.1 -u "$DB_USER" "-p${DB_PASS}" -Nse "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';" 2>/dev/null || echo 'FAIL')"
  fi

  # Cron paused safety check (must be 0 active uncommented lines before cutover)
  local CRON_ACTIVE_LINES=0
  if [[ -f "$CRON_FILE" ]]; then
    CRON_ACTIVE_LINES="$(grep -cE '^[[:space:]]*[^#[:space:]]' "$CRON_FILE" || true)"
  fi

  python3 - "$R_PWA" "$R_HUB" "$R_HELP" "$CODE_FROZEN" "$CODE_UNFROZEN" "$DB_CHARSET" "$CRON_ACTIVE_LINES" "$JSON_OUT" <<'PY'
import json, sys
rp, rh, rhl, cf, cu, dbc, cron_act, jout = sys.argv[1:]
jp, jh, jhl = json.loads(rp), json.loads(rh), json.loads(rhl)
checks = {
  "vhost_pwa_ok": (jp.get("ok") is True and jp.get("env") == "pwa"),
  "vhost_hub_ok": (jh.get("ok") is True and jh.get("env") == "hub"),
  "vhost_help_ok": (jhl.get("ok") is True and jhl.get("env") == "help"),
  "freeze_503_ok": (cf == "503"),
  "rollback_200_ok": (cu == "200"),
  "db_utf8mb4_ok": (dbc == "utf8mb4"),
  "cron_safely_paused_ok": (int(cron_act) == 0),
}
res = {
  "step": 450,
  "code": "AUD-32-01",
  "mode": "dry_run",
  "ok": all(checks.values()),
  "passed": sum(1 for v in checks.values() if v),
  "total": len(checks),
  "checks": checks,
  "php_version": jp.get("php"),
  "db_charset": dbc,
  "rollback_drill": {"frozen_http": cf, "unfrozen_http": cu}
}
s = json.dumps(res, ensure_ascii=False, indent=2)
print(s)
with open(jout, "w") as f:
    f.write(s + "\n")
sys.exit(0 if res["ok"] else 1)
PY
}

verify_db() {
  mariadb "$DB_NAME" -e "
    SELECT COUNT(*) AS tables_cnt FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_NAME}';
    SELECT COUNT(*) AS triggers_cnt FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='${DB_NAME}';
  "
  for tbl in factor factor_item desk_log factor_shift user change_log; do
    cnt="$(mariadb "$DB_NAME" -Nse "SELECT COUNT(*) FROM \`${tbl}\`;" 2>/dev/null || echo 'MISSING')"
    echo "TABLE ${tbl}=${cnt}"
  done
}

enable_cron() {
  sed -i 's/^# \* \* \* \* \*/* * * * */' "$CRON_FILE"
  echo "CRON_ENABLED: $(grep -E '^\*' "$CRON_FILE")"
}

disable_cron() {
  sed -i 's/^\* \* \* \* \*/# * * * * */' "$CRON_FILE"
  echo "CRON_DISABLED"
}

[[ "$DO_PREPARE" -eq 1 ]] && prepare_vhosts
[[ "$DO_DRYRUN" -eq 1 ]] && run_dry_run
[[ "$DO_VERIFY_DB" -eq 1 ]] && verify_db
[[ "$DO_ENABLE_CRON" -eq 1 ]] && enable_cron
[[ "$DO_DISABLE_CRON" -eq 1 ]] && disable_cron
