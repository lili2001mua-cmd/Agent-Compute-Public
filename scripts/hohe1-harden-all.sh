#!/usr/bin/env bash
# One-shot hardener + unified www-data cron installer for all 8 holding subdomains on ArvanCloud VPS (hohe1.ir).
# Run ONCE as root on the VPS:
#   curl -fsSL "https://raw.githubusercontent.com/lili2001mua-cmd/Agent-Compute-Public/main/scripts/hohe1-harden-all.sh" | bash
set -euo pipefail

BASE="/var/www/hohedoc"
RAW_BASE="https://raw.githubusercontent.com/lili2001mua-cmd/Agent-Compute-Public/main"
RUNNER="/usr/local/bin/hohe1-all-tick.sh"
SUBS=(ops sites control apps studio tg trainer routine)

if [ "$(id -u)" -ne 0 ]; then
  echo "ERROR: run as root (e.g. sudo bash ...)" >&2
  exit 1
fi

if [ ! -d "$BASE" ]; then
  echo "ERROR: $BASE not found on this host" >&2
  exit 1
fi

echo "==> 1/5 Fixing ownership to www-data:www-data across $BASE and holding-vault"
chown -R www-data:www-data "$BASE"
for vd in /var/www/holding-vault "$BASE/holding-vault" /home/*/holding-vault; do
  if [ -d "$vd" ]; then
    chown -R www-data:www-data "$vd"
    chmod 0750 "$vd"
    find "$vd" -maxdepth 1 -type f -exec chmod 0640 {} +
  fi
done

echo "==> 2/5 Updating bootstrap/deploy.php for all 8 subdomains"
for s in "${SUBS[@]}"; do
  dir="$BASE/${s}.hohedoc.ir"
  if [ ! -d "$dir" ]; then
    echo "  [skip] $dir missing"
    continue
  fi
  url="$RAW_BASE/${s}-host/bootstrap/deploy.php"
  if curl -fsSL "$url" -o "$dir/deploy.php.tmp"; then
    mv "$dir/deploy.php.tmp" "$dir/deploy.php"
    chown www-data:www-data "$dir/deploy.php"
    chmod 0644 "$dir/deploy.php"
    echo "  [ok] updated $s/deploy.php"
  else
    rm -f "$dir/deploy.php.tmp"
    echo "  [warn] could not download $url"
  fi
  mkdir -p "$dir/var"
  chown -R www-data:www-data "$dir/var"
  chmod 0750 "$dir/var"
  find "$dir/var" -maxdepth 1 -type f -exec chmod 0640 {} + 2>/dev/null || true
done

echo "==> 3/5 Installing unified www-data runner ($RUNNER)"
cat > "$RUNNER" <<'EOF'
#!/usr/bin/env bash
set -u
BASE="/var/www/hohedoc"
LOG="/var/www/hohedoc/unified-tick.log"
LOCK="/tmp/hohe1-all-tick.lock"
exec 9>"$LOCK"
flock -n 9 || exit 0
PHP_BIN="$(command -v php || echo /usr/bin/php)"
pids=()
for s in ops sites control apps studio tg trainer routine; do
  d="$BASE/${s}.hohedoc.ir/deploy.php"
  t="$BASE/${s}.hohedoc.ir/app/tick.php"
  [ -f "$d" ] || continue
  (
    timeout 120 "$PHP_BIN" "$d" >> "$LOG" 2>&1 || echo "$(date -u +%FT%TZ) WARN $s-deploy rc=$?" >> "$LOG"
    case "$s" in
      sites|apps|studio|tg|trainer)
        if [ -f "$t" ]; then
          timeout 120 "$PHP_BIN" "$t" >> "$LOG" 2>&1 || echo "$(date -u +%FT%TZ) WARN $s-tick rc=$?" >> "$LOG"
        fi
        ;;
    esac
  ) &
  pids+=($!)
done
for pid in "${pids[@]}"; do
  wait "$pid" || true
done
# Keep log bounded to last 500 lines
if [ -f "$LOG" ] && [ "$(wc -l < "$LOG")" -gt 1000 ]; then
  tail -n 500 "$LOG" > "${LOG}.tmp" && mv "${LOG}.tmp" "$LOG"
fi
EOF
chmod 0755 "$RUNNER"
chown www-data:www-data "$RUNNER"
touch "$BASE/unified-tick.log"
chown www-data:www-data "$BASE/unified-tick.log"
chmod 0640 "$BASE/unified-tick.log"

echo "==> 4/5 Replacing fragmented root hohedoc crons with ONE www-data cron (every 5 min)"
# Remove old root cron entries that ran /var/www/hohedoc/*/deploy.php (keep everything else intact)
if crontab -l >/dev/null 2>&1; then
  (crontab -l 2>/dev/null | grep -v '/var/www/hohedoc/.*deploy\.php' || true) | crontab - || true
fi
# Install single www-data cron
((crontab -u www-data -l 2>/dev/null || true) | grep -v 'hohe1-all-tick\.sh' || true; echo "*/5 * * * * $RUNNER") | crontab -u www-data -
echo "  [ok] www-data crontab installed:"
crontab -u www-data -l | grep 'hohe1-all-tick'

echo "==> 5/5 Running first full deploy + tick as www-data right now"
su -s /bin/bash www-data -c "$RUNNER"

echo ""
echo "=== LIVE CHECK AFTER HARDENING ==="
for s in "${SUBS[@]}"; do
  code=$(curl -sS -m 6 -o /dev/null -w "%{http_code}" "https://${s}.hohe1.ir/status.php" || echo "000")
  echo "  ${s}.hohe1.ir/status.php -> HTTP ${code}"
done
echo "Done! All 8 subdomains now run under www-data with a single unified 5-minute cron."
