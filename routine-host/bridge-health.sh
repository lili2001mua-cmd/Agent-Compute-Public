#!/usr/bin/env bash
# bridge-health.sh — سلامت‌سنجیِ پایدارِ دو پل
# هر سشنِ کلاد (از هر اکانتی) این اسکریپت را اجرا می‌کند.
# راهبرد: پلِ اول اصلی‌ست — حداکثر ۵ تلاش با فاصلهٔ ۲ ثانیه؛
#          اگر نشد، وضعیتِ پلِ اول را از پلِ دوم می‌خواند.
# خروجی: یک JSON با وضعیتِ هر دو پل.
set -euo pipefail

BRIDGE1="https://routine.hohe1.ir/status.php"
BRIDGE2="https://routine.hohedoc.ir/status.php"
MAX_ATTEMPTS=5
TIMEOUT=8
RETRY_DELAY=2

fetch_with_retry() {
    local url="$1" attempts="$2"
    for i in $(seq 1 "$attempts"); do
        local body
        body=$(curl -sS --max-time "$TIMEOUT" "$url" 2>/dev/null) || { sleep "$RETRY_DELAY"; continue; }
        if echo "$body" | python3 -I -c "import sys,json; json.load(sys.stdin)" 2>/dev/null; then
            echo "$body"
            return 0
        fi
        sleep "$RETRY_DELAY"
    done
    return 1
}

b1_raw=""
b1_ok=false
b2_raw=""
b2_ok=false

# پلِ اول — ۵ تلاش
if b1_raw=$(fetch_with_retry "$BRIDGE1" "$MAX_ATTEMPTS"); then
    b1_ok=true
fi

# پلِ دوم — ۲ تلاش (پایداره، زیاد لازم نیست)
if b2_raw=$(fetch_with_retry "$BRIDGE2" 2); then
    b2_ok=true
fi

python3 -I - "$b1_ok" "$b2_ok" "$b1_raw" "$b2_raw" <<'PYEOF'
import sys, json

b1_ok = sys.argv[1] == "true"
b2_ok = sys.argv[2] == "true"
b1_raw = sys.argv[3] if b1_ok else ""
b2_raw = sys.argv[4] if b2_ok else ""

def parse(raw):
    try: return json.loads(raw)
    except: return None

b1 = parse(b1_raw)
b2 = parse(b2_raw)

result = {"bridge1": {}, "bridge2": {}, "summary": ""}

if b1:
    dep = b1.get("deployed", {})
    result["bridge1"] = {
        "reachable": True,
        "source": "direct",
        "version": dep.get("version"),
        "deploy_at": dep.get("at"),
        "role": b1.get("standby", {}).get("role"),
        "tick_age_s": b1.get("last_tick_age_s"),
        "armed": b1.get("armed"),
        "halted": b1.get("halted"),
        "keys_present": b1.get("keys_present", {}),
        "keys_health": b1.get("keys_health", {}),
        "recent_fails": {k: v.get("why","")[:60] for k,v in b1.get("recent_runs",{}).items() if v.get("state") == "pack"},
    }
elif b2:
    sb = b2.get("standby", {})
    result["bridge1"] = {
        "reachable": False,
        "source": "via_bridge2",
        "primary_tick_age_s": sb.get("primary_tick_age_s"),
        "primary_alive": sb.get("primary_tick_age_s", 9999) < 900,
        "note": "bridge1 not reachable from this environment; status read from bridge2 standby data"
    }
else:
    result["bridge1"] = {"reachable": False, "source": "none", "note": "could not reach bridge1 at all"}

if b2:
    dep = b2.get("deployed", {})
    sb = b2.get("standby", {})
    result["bridge2"] = {
        "reachable": True,
        "version": dep.get("version"),
        "deploy_at": dep.get("at"),
        "role": sb.get("role"),
        "standby": sb.get("standby"),
        "tick_age_s": b2.get("last_tick_age_s"),
        "armed": b2.get("armed"),
        "halted": b2.get("halted"),
        "keys_present": b2.get("keys_present", {}),
        "keys_health": b2.get("keys_health", {}),
    }
else:
    result["bridge2"] = {"reachable": False}

# خلاصه
if b1 and b2:
    result["summary"] = "both_ok"
elif b1:
    result["summary"] = "bridge1_only"
elif b2:
    if result["bridge1"].get("primary_alive"):
        result["summary"] = "bridge2_ok_bridge1_alive_but_unreachable"
    else:
        result["summary"] = "bridge2_ok_bridge1_down"
else:
    result["summary"] = "both_unreachable"

print(json.dumps(result, indent=2, ensure_ascii=False))
PYEOF
