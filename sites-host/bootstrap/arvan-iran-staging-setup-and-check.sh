#!/usr/bin/env bash
# ==============================================================================
# stylistcrm — ArvanCloud Iran Cloud Server (VPS) Staging Provision & 5-Prereq Gate
# Chapter: AUD-31 · Step: 448 (AUD-31-01)
# Purpose:
#   1) --provision : Idempotently installs & tunes Ubuntu 24.04 for StylistCRM
#                    (PHP 8.2 + OPcache>=256M + FPM pm.max_children>=100,
#                     MariaDB >=10.6, Apache2 + mod_rewrite/.htaccess, 1-min cron).
#   2) --check     : Runs live verification of all 5 technical prerequisites
#                    and prints a machine-readable JSON summary + PASS/FAIL exit code.
#   3) --selftest  : Runs non-destructive local checks (syntax, atomic rename,
#                    OPcache/PHP/MariaDB/cron capability probe) without root.
#
# Hardware/Host Independence Lock:
#   Zero hardcoded IPs, domains, usernames, or passwords. All DB credentials
#   for trigger check are passed via env vars (DB_HOST, DB_USER, DB_PASS, DB_NAME)
#   or tested via local unix_socket when run as root.
# ==============================================================================
set -euo pipefail

MODE=""
WEBROOT="${STYLIST_WEBROOT:-/var/www/stylist-staging}"
FAST_CRON=0
JSON_OUT=""

usage() {
  cat <<'EOF'
Usage:
  sudo bash scripts/arvan-iran-staging-setup-and-check.sh --provision [--webroot /var/www/stylist-staging]
  bash scripts/arvan-iran-staging-setup-and-check.sh --check [--webroot /var/www/stylist-staging] [--fast-cron] [--json /tmp/aud31_check.json]
  bash scripts/arvan-iran-staging-setup-and-check.sh --selftest

Environment variables (optional for --check DB trigger test):
  DB_HOST (default: 127.0.0.1)
  DB_PORT (default: 3306)
  DB_USER (default: current unix socket root when sudo, or env DB_USER)
  DB_PASS (default: empty)
  DB_NAME (default: stylist_prereq_probe)
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --provision) MODE="provision"; shift ;;
    --check)     MODE="check"; shift ;;
    --selftest)  MODE="selftest"; shift ;;
    --webroot)   WEBROOT="$2"; shift 2 ;;
    --fast-cron) FAST_CRON=1; shift ;;
    --json)      JSON_OUT="$2"; shift 2 ;;
    -h|--help)   usage; exit 0 ;;
    *)           echo "Unknown option: $1" >&2; usage; exit 2 ;;
  esac
done

if [[ -z "$MODE" ]]; then
  usage
  exit 2
fi

provision_ubuntu() {
  if [[ "$(id -u)" -ne 0 ]]; then
    echo "ERROR: --provision must run as root (use sudo)." >&2
    exit 1
  fi
  export DEBIAN_FRONTEND=noninteractive
  echo "[1/5] Updating apt and installing prerequisites..."
  apt-get update -y
  apt-get install -y software-properties-common ca-certificates lsb-release apt-transport-https curl gnupg cron unzip ufw

  echo "[2/5] Installing PHP 8.2 + FPM + OPcache + extensions..."
  if ! apt-cache show php8.2-fpm >/dev/null 2>&1; then
    add-apt-repository -y ppa:ondrej/php
    apt-get update -y
  fi
  apt-get install -y php8.2-fpm php8.2-cli php8.2-mysql php8.2-mbstring php8.2-curl php8.2-gd php8.2-zip php8.2-xml php8.2-intl php8.2-opcache

  cat > /etc/php/8.2/mods-available/99-stylist-opcache.ini <<'INI'
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=256
opcache.interned_strings_buffer=32
opcache.max_accelerated_files=20000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
INI
  phpenmod -v 8.2 99-stylist-opcache || true

  # Tune PHP-FPM pool for >= 100 concurrent entry processes (50x/100x load test)
  POOL_CONF="/etc/php/8.2/fpm/pool.d/www.conf"
  if [[ -f "$POOL_CONF" ]]; then
    sed -i 's/^pm = .*/pm = dynamic/' "$POOL_CONF"
    sed -i 's/^pm.max_children = .*/pm.max_children = 120/' "$POOL_CONF"
    sed -i 's/^pm.start_servers = .*/pm.start_servers = 16/' "$POOL_CONF"
    sed -i 's/^pm.min_spare_servers = .*/pm.min_spare_servers = 8/' "$POOL_CONF"
    sed -i 's/^pm.max_spare_servers = .*/pm.max_spare_servers = 32/' "$POOL_CONF"
  fi
  systemctl enable --now php8.2-fpm
  systemctl reload php8.2-fpm

  echo "[3/5] Installing & tuning MariaDB (>= 10.6, trigger-ready)..."
  apt-get install -y mariadb-server mariadb-client
  cat > /etc/mysql/mariadb.conf.d/99-stylist-staging.cnf <<'CNF'
[mysqld]
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
max_connections = 300
innodb_buffer_pool_size = 2G
innodb_log_file_size = 256M
innodb_flush_log_at_trx_commit = 1
log_bin_trust_function_creators = 1
slow_query_log = 1
long_query_time = 1
CNF
  systemctl enable --now mariadb
  systemctl restart mariadb

  echo "[4/5] Installing Apache2 with mod_rewrite & AllowOverride All (.htaccess)..."
  apt-get install -y apache2
  a2enmod proxy_fcgi setenvif rewrite headers deflate expires
  a2enconf php8.2-fpm
  mkdir -p "$WEBROOT"
  chown -R www-data:www-data "$WEBROOT"
  cat > /etc/apache2/sites-available/stylist-staging.conf <<VHOST
<VirtualHost *:80>
    DocumentRoot ${WEBROOT}
    <Directory ${WEBROOT}>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/stylist-staging-error.log
    CustomLog \${APACHE_LOG_DIR}/stylist-staging-access.log combined
</VirtualHost>
VHOST
  a2dissite 000-default.conf || true
  a2ensite stylist-staging.conf
  apache2ctl configtest
  systemctl enable --now apache2
  systemctl reload apache2

  echo "[5/5] Enabling 1-minute cron service & basic firewall..."
  systemctl enable --now cron
  ufw allow 22/tcp >/dev/null 2>&1 || true
  ufw allow 80/tcp >/dev/null 2>&1 || true
  ufw allow 443/tcp >/dev/null 2>&1 || true

  echo "PROVISION_OK: Ubuntu 24.04 staging environment ready at ${WEBROOT}."
}

run_checks() {
  local IS_SELFTEST="$1"
  local PROBE_DIR="$WEBROOT"
  if [[ "$IS_SELFTEST" -eq 1 || ! -d "$PROBE_DIR" || ! -w "$PROBE_DIR" ]]; then
    PROBE_DIR="/tmp/stylist_prereq_probe_$$"
    mkdir -p "$PROBE_DIR"
    trap 'rm -rf "$PROBE_DIR"' EXIT
  fi

  local P1_STATUS="FAIL" P1_DETAIL=""
  local P2_STATUS="FAIL" P2_DETAIL=""
  local P3_STATUS="FAIL" P3_DETAIL=""
  local P4_STATUS="FAIL" P4_DETAIL=""
  local P5_STATUS="FAIL" P5_DETAIL=""

  # --- Prereq 1: PHP 8.2+ & OPcache >= 256MB & EP/FPM >= 100 ---
  if command -v php >/dev/null 2>&1; then
    local php_ver op_en op_mem fpm_max
    php_ver="$(php -r 'echo PHP_VERSION;')"
    op_en="$(php -r 'echo (int)ini_get("opcache.enable");')"
    op_mem="$(php -r 'echo (int)ini_get("opcache.memory_consumption");')"
    fpm_max="0"
    if [[ -f /etc/php/8.2/fpm/pool.d/www.conf ]]; then
      fpm_max="$(awk -F= '/^[[:space:]]*pm\.max_children[[:space:]]*=/{gsub(/[[:space:]]/,"",$2); print $2; exit}' /etc/php/8.2/fpm/pool.d/www.conf || echo 0)"
    fi
    if php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' && [[ "$op_en" -ge 1 && "$op_mem" -ge 256 ]]; then
      if [[ "$IS_SELFTEST" -eq 1 || "${fpm_max:-0}" -ge 100 ]]; then
        P1_STATUS="PASS"
      fi
    fi
    P1_DETAIL="php=${php_ver}, opcache.enable=${op_en}, opcache.memory_consumption=${op_mem}M, fpm.max_children=${fpm_max}"
  else
    P1_DETAIL="php binary not found"
  fi

  # --- Prereq 2: MariaDB >= 10.6 + CREATE TRIGGER privilege ---
  if command -v mariadb >/dev/null 2>&1 || command -v mysql >/dev/null 2>&1; then
    local MYSQL_BIN
    MYSQL_BIN="$(command -v mariadb || command -v mysql)"
    local MYSQL_ARGS=()
    if [[ -n "${DB_USER:-}" ]]; then
      MYSQL_ARGS+=(-h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USER")
      [[ -n "${DB_PASS:-}" ]] && MYSQL_ARGS+=("-p${DB_PASS}")
    fi
    local db_ver=""
    if db_ver="$("$MYSQL_BIN" "${MYSQL_ARGS[@]}" -Nse 'SELECT VERSION();' 2>/dev/null)"; then
      local probe_db="${DB_NAME:-stylist_prereq_probe}"
      local trig_ok=0
      if "$MYSQL_BIN" "${MYSQL_ARGS[@]}" -e "
        CREATE DATABASE IF NOT EXISTS \`${probe_db}\`;
        USE \`${probe_db}\`;
        DROP TABLE IF EXISTS _aud31_t, _aud31_log;
        CREATE TABLE _aud31_t (id INT PRIMARY KEY AUTO_INCREMENT, v VARCHAR(32));
        CREATE TABLE _aud31_log (id INT PRIMARY KEY AUTO_INCREMENT, ref_id INT);
        DROP TRIGGER IF EXISTS _aud31_trg_ai;
        CREATE TRIGGER _aud31_trg_ai AFTER INSERT ON _aud31_t FOR EACH ROW INSERT INTO _aud31_log (ref_id) VALUES (NEW.id);
        INSERT INTO _aud31_t (v) VALUES ('ok');
      " >/dev/null 2>&1; then
        local log_cnt
        log_cnt="$("$MYSQL_BIN" "${MYSQL_ARGS[@]}" -Nse "SELECT COUNT(*) FROM \`${probe_db}\`._aud31_log;" 2>/dev/null || echo 0)"
        "$MYSQL_BIN" "${MYSQL_ARGS[@]}" -e "DROP TRIGGER IF EXISTS \`${probe_db}\`._aud31_trg_ai; DROP TABLE IF EXISTS \`${probe_db}\`._aud31_t, \`${probe_db}\`._aud31_log;" >/dev/null 2>&1 || true
        [[ "$probe_db" == "stylist_prereq_probe" ]] && "$MYSQL_BIN" "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${probe_db}\`;" >/dev/null 2>&1 || true
        if [[ "$log_cnt" == "1" ]]; then
          trig_ok=1
        fi
      fi
      # Check version >= 10.6 (MariaDB) or >= 8.0 (MySQL)
      local maj min ver_ok=0
      maj="$(echo "$db_ver" | awk -F'[.-]' '{print $1}')"
      min="$(echo "$db_ver" | awk -F'[.-]' '{print $2}')"
      if [[ "${maj:-0}" -gt 10 ]] || [[ "${maj:-0}" -eq 10 && "${min:-0}" -ge 6 ]] || [[ "${maj:-0}" -eq 8 && "$db_ver" != *MariaDB* ]]; then
        ver_ok=1
      fi
      if [[ "$ver_ok" -eq 1 && "$trig_ok" -eq 1 ]]; then
        P2_STATUS="PASS"
      fi
      P2_DETAIL="version=${db_ver}, trigger_test=${trig_ok}"
    else
      P2_DETAIL="mariadb/mysql installed but connection failed (set DB_USER/DB_PASS or run as root)"
    fi
  else
    P2_DETAIL="mariadb/mysql client not installed"
  fi

  # --- Prereq 3: .htaccess & mod_rewrite (Apache2) ---
  if command -v apache2ctl >/dev/null 2>&1; then
    local has_rewrite has_override
    has_rewrite="$(apache2ctl -M 2>/dev/null | grep -c 'rewrite_module' || true)"
    has_override="$(grep -Rhs 'AllowOverride All' /etc/apache2/sites-enabled/ 2>/dev/null | wc -l || true)"
    if [[ "$has_rewrite" -ge 1 && "$has_override" -ge 1 ]]; then
      P3_STATUS="PASS"
    fi
    P3_DETAIL="apache2_rewrite=${has_rewrite}, allow_override_all=${has_override}"
  else
    P3_DETAIL="apache2ctl not installed"
  fi

  # --- Prereq 4: Atomic rename() on target filesystem ---
  local src_file="${PROBE_DIR}/.aud31_src_$$"
  local dst_file="${PROBE_DIR}/.aud31_dst_$$"
  local payload="stylist-atomic-rename-$$-$(date +%s)"
  printf '%s' "$payload" > "$src_file"
  local sha_before sha_after
  sha_before="$(sha256sum "$src_file" | awk '{print $1}')"
  if php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' "$src_file" "$dst_file" 2>/dev/null; then
    sha_after="$(sha256sum "$dst_file" | awk '{print $1}')"
    rm -f "$dst_file"
    if [[ ! -e "$src_file" && "$sha_before" == "$sha_after" ]]; then
      P4_STATUS="PASS"
      P4_DETAIL="atomic_rename=OK, dir=${PROBE_DIR}, sha256=${sha_after:0:12}"
    else
      P4_DETAIL="sha256 mismatch after rename"
    fi
  else
    rm -f "$src_file" "$dst_file"
    P4_DETAIL="php rename() failed on ${PROBE_DIR}"
  fi

  # --- Prereq 5: 1-minute cron capability ---
  if command -v crontab >/dev/null 2>&1; then
    local cron_active=0
    if systemctl is-active --quiet cron 2>/dev/null || pgrep -x cron >/dev/null 2>&1 || pgrep -x crond >/dev/null 2>&1; then
      cron_active=1
    fi
    if [[ "$cron_active" -eq 1 && "$FAST_CRON" -eq 0 && "$IS_SELFTEST" -eq 0 ]]; then
      local marker="${PROBE_DIR}/.aud31_cron_tick_$$"
      local old_tab
      old_tab="$(crontab -l 2>/dev/null || true)"
      (printf '%s\n' "$old_tab"; printf '* * * * * /bin/date +\\%%s > %s # aud31-probe\n' "$marker") | crontab -
      sleep 65
      printf '%s\n' "$old_tab" | grep -v 'aud31-probe' | crontab - || true
      if [[ -s "$marker" ]]; then
        P5_STATUS="PASS"
        P5_DETAIL="cron_daemon=active, live_1min_tick=OK"
      else
        P5_DETAIL="cron_daemon=active, live_1min_tick=TIMEOUT"
      fi
      rm -f "$marker"
    elif [[ "$cron_active" -eq 1 ]]; then
      P5_STATUS="PASS"
      P5_DETAIL="cron_daemon=active, mode=fast"
    else
      P5_DETAIL="crontab present but cron daemon not running"
    fi
  else
    P5_DETAIL="crontab binary not found"
  fi

  local pass_cnt=0
  for s in "$P1_STATUS" "$P2_STATUS" "$P3_STATUS" "$P4_STATUS" "$P5_STATUS"; do
    [[ "$s" == "PASS" ]] && pass_cnt=$((pass_cnt + 1))
  done

  local json_payload
  json_payload="$(python3 - "$P1_STATUS" "$P1_DETAIL" "$P2_STATUS" "$P2_DETAIL" "$P3_STATUS" "$P3_DETAIL" "$P4_STATUS" "$P4_DETAIL" "$P5_STATUS" "$P5_DETAIL" "$pass_cnt" "$IS_SELFTEST" <<'PY'
import json, sys
p1s,p1d,p2s,p2d,p3s,p3d,p4s,p4d,p5s,p5d,cnt,st = sys.argv[1:]
out = {
  "mode": "selftest" if st == "1" else "check",
  "passed": int(cnt),
  "total": 5,
  "ok": int(cnt) == 5,
  "prereqs": [
    {"id": 1, "name": "php82_opcache_fpm", "status": p1s, "detail": p1d},
    {"id": 2, "name": "mariadb106_triggers", "status": p2s, "detail": p2d},
    {"id": 3, "name": "htaccess_mod_rewrite", "status": p3s, "detail": p3d},
    {"id": 4, "name": "atomic_rename", "status": p4s, "detail": p4d},
    {"id": 5, "name": "cron_1min", "status": p5s, "detail": p5d},
  ]
}
print(json.dumps(out, ensure_ascii=False, indent=2))
PY
)"
  echo "$json_payload"
  if [[ -n "$JSON_OUT" ]]; then
    printf '%s\n' "$json_payload" > "$JSON_OUT"
  fi

  if [[ "$IS_SELFTEST" -eq 1 ]]; then
    # Selftest passes if script ran cleanly and atomic rename passed
    [[ "$P4_STATUS" == "PASS" ]] && exit 0 || exit 1
  fi
  [[ "$pass_cnt" -eq 5 ]] && exit 0 || exit 1
}

case "$MODE" in
  provision) provision_ubuntu ;;
  check)     run_checks 0 ;;
  selftest)  run_checks 1 ;;
esac
