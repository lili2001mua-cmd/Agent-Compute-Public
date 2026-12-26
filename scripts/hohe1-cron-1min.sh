#!/usr/bin/env bash
# hohe1-cron-1min.sh — Upgrade ArvanCloud Germany VPS (hohe1.ir) unified cron from 5 min -> 1 min.
# Safe & idempotent:
#   - Uses flock -n so overlapping 1-minute ticks never pile up.
#   - Runs app/tick.php every 1 minute across all subdomains (matching NetAfraz 1-min cadence).
#   - Keeps deploy.php on every 5th minute (minute % 5 == 0) to avoid unnecessary GitHub manifest fetches.
#
# Run as root on the ArvanCloud Frankfurt VPS (185.194.191.175):
#   curl -fsSL https://raw.githubusercontent.com/lili2001mua-cmd/Agent-Compute-Public/main/scripts/hohe1-cron-1min.sh | sudo bash
set -euo pipefail

BASE="/var/www/hohedoc"
RUNNER="$BASE/hohe1-all-tick.sh"

echo "==> 1/3 Writing 1-minute unified www-data runner ($RUNNER)"
cat > "$RUNNER" <<'EOF'
#!/usr/bin/env bash
set -u
BASE="/var/www/hohedoc"
LOG="/var/www/hohedoc/unified-tick.log"
LOCK="/tmp/hohe1-all-tick.lock"
exec 9>"$LOCK"
flock -n 9 || exit 0
PHP_BIN="$(command -v php || echo /usr/bin/php)"
MIN=$((10#$(date +%M)))
DO_DEPLOY=0
if [ $((MIN % 5)) -eq 0 ] || [ "${1:-}" = "--deploy" ]; then
  DO_DEPLOY=1
fi
pids=()
for s in ops sites control apps studio tg trainer routine; do
  d="$BASE/${s}.hohedoc.ir/deploy.php"
  t="$BASE/${s}.hohedoc.ir/app/tick.php"
  [ -f "$d" ] || [ -f "$t" ] || continue
  (
    exec 9>&-
    if [ "$DO_DEPLOY" = "1" ] && [ -f "$d" ]; then
      timeout -k 10 120 "$PHP_BIN" "$d" >> "$LOG" 2>&1 || echo "$(date -u +%FT%TZ) WARN $s-deploy rc=$?" >> "$LOG"
      case "$s" in
        sites|apps|studio|tg|trainer)
          if [ -f "$t" ]; then
            timeout -k 10 120 "$PHP_BIN" "$t" >> "$LOG" 2>&1 || echo "$(date -u +%FT%TZ) WARN $s-tick rc=$?" >> "$LOG"
          fi
          ;;
      esac
    elif [ -f "$t" ]; then
      timeout -k 10 55 "$PHP_BIN" "$t" >> "$LOG" 2>&1 || echo "$(date -u +%FT%TZ) WARN $s-tick rc=$?" >> "$LOG"
    fi
  ) &
  pids+=($!)
done
for pid in "${pids[@]}"; do
  wait "$pid" || true
done
if [ -f "$LOG" ] && [ "$(wc -l < "$LOG")" -gt 1000 ]; then
  tail -n 500 "$LOG" > "${LOG}.tmp" && mv "${LOG}.tmp" "$LOG"
fi
EOF

chmod 0755 "$RUNNER"
chown www-data:www-data "$RUNNER"
touch "$BASE/unified-tick.log"
chown www-data:www-data "$BASE/unified-tick.log"
chmod 0640 "$BASE/unified-tick.log"

echo "==> 2/3 Switching www-data crontab to every 1 minute (* * * * *)"
((crontab -u www-data -l 2>/dev/null || true) | grep -v 'hohe1-all-tick\.sh' || true; echo "* * * * * $RUNNER") | crontab -u www-data -
echo "  [ok] www-data crontab:"
crontab -u www-data -l | grep 'hohe1-all-tick'

echo "==> 3/3 Running immediate verification tick as www-data"
su -s /bin/bash www-data -c "$RUNNER --deploy"

echo ""
echo "=== LIVE CHECK (hohe1.ir) ==="
for s in ops sites control apps studio tg trainer routine; do
  code=$(curl -sS -m 6 -o /dev/null -w "%{http_code}" "https://${s}.hohe1.ir/status.php" || echo "000")
  echo "  ${s}.hohe1.ir/status.php -> HTTP ${code}"
done
echo "Done! ArvanCloud Germany VPS (hohe1.ir) now runs tick.php every 1 minute (deploy.php every 5 minutes) with flock."
