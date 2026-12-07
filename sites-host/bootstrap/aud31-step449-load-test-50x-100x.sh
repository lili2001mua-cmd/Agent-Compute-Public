#!/usr/bin/env bash
# ==============================================================================
# stylistcrm — AUD-31 Step 449: 50x & 100x Load Test with change_log Triggers
#              and Live Atomic Two-Part Router Switch
# Target: ArvanCloud Iran Cloud Server (Ubuntu 24.04, PHP 8.2-FPM, MariaDB 10.11, Apache2)
# Safety: Uses isolated DB `stylist_loadtest_449` and `/var/www/stylist-staging/loadtest`,
#         and cleans up 100% of test artifacts upon completion.
# ==============================================================================
set -euo pipefail

WEBROOT="${STYLIST_WEBROOT:-/var/www/stylist-staging}"
LT_DIR="${WEBROOT}/loadtest"
DB_NAME="stylist_loadtest_449"
DB_USER="stylist_lt"
DB_PASS="StLt_$(openssl rand -hex 8)"
JSON_OUT="${1:-/tmp/aud31_loadtest_449.json}"

if [[ "$(id -u)" -ne 0 ]]; then
  echo "ERROR: Run as root (sudo bash $0)." >&2
  exit 1
fi

cleanup() {
  rm -rf "$LT_DIR"
  mariadb -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`; DROP USER IF EXISTS '${DB_USER}'@'127.0.0.1'; DROP USER IF EXISTS '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "[1/5] Preparing isolated MariaDB schema + change_log triggers + 100k baseline rows..."
mariadb <<SQL
DROP DATABASE IF EXISTS \`${DB_NAME}\`;
CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
DROP USER IF EXISTS '${DB_USER}'@'127.0.0.1';
CREATE USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;

USE \`${DB_NAME}\`;

CREATE TABLE factor (
  id INT AUTO_INCREMENT PRIMARY KEY,
  company_id INT NOT NULL,
  staff_id INT NOT NULL,
  customer_id INT NOT NULL,
  status TINYINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  INDEX ix_f_company_created (company_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE factor_item (
  id INT AUTO_INCREMENT PRIMARY KEY,
  factor_id INT NOT NULL,
  service_id INT NOT NULL,
  personnel_id INT NOT NULL,
  price INT NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX ix_fi_factor_id (factor_id),
  INDEX ix_fi_personnel_created (personnel_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE desk_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  company_id INT NOT NULL,
  desk_id INT NOT NULL,
  factor_id INT NOT NULL,
  price INT NOT NULL,
  action TINYINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  INDEX ix_dl_company_created (company_id, created_at),
  INDEX ix_dl_factor (factor_id)
) ENGINE=InnoDB;

CREATE TABLE change_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  tbl VARCHAR(32) NOT NULL,
  op VARCHAR(8) NOT NULL,
  row_id INT NOT NULL,
  company_id INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX ix_cl_created (created_at)
) ENGINE=InnoDB;
SQL

# Seed 100,000 realistic rows across 100 salons BEFORE attaching triggers (fast ~2-4s)
python3 - "$DB_USER" "$DB_PASS" "$DB_NAME" <<'PY'
import subprocess, sys, time
t0 = time.time()
user, pw, db = sys.argv[1:4]
sql_lines = [f"USE `{db}`;", "SET autocommit=0; SET unique_checks=0;"]
batch = 2000
total = 35000  # 35k factor + 35k factor_item + 35k desk_log = 105,000 rows
for start in range(1, total + 1, batch):
    end = min(start + batch - 1, total)
    f_vals = []
    fi_vals = []
    dl_vals = []
    for i in range(start, end + 1):
        c = (i % 100) + 1
        day = (i % 28) + 1
        dt = f"2026-11-{day:02d} {(i%12)+9:02d}:{i%60:02d}:00"
        f_vals.append(f"({i},{c},{(i%10)+1},{(i%5000)+1},1,'{dt}')")
        fi_vals.append(f"({i},{(i%30)+1},{(i%40)+1},{150000 + (i%20)*25000},'{dt}')")
        dl_vals.append(f"({c},{(i%5)+1},{i},{150000 + (i%20)*25000},{1 if i%20 else 0},'{dt}')")
    sql_lines.append("INSERT INTO factor (id,company_id,staff_id,customer_id,status,created_at) VALUES " + ",".join(f_vals) + ";")
    sql_lines.append("INSERT INTO factor_item (factor_id,service_id,personnel_id,price,created_at) VALUES " + ",".join(fi_vals) + ";")
    sql_lines.append("INSERT INTO desk_log (company_id,desk_id,factor_id,price,action,created_at) VALUES " + ",".join(dl_vals) + ";")
sql_lines.append("COMMIT; SET unique_checks=1;")
subprocess.run(["mariadb", "-h", "127.0.0.1", "-u", user, f"-p{pw}"], input="\n".join(sql_lines), text=True, check=True)
print(f"SEED_OK rows=105000 elapsed={time.time()-t0:.2f}s")
PY

# Attach production-style change_log triggers (INSERT/UPDATE/DELETE)
mariadb "$DB_NAME" <<'SQL'
DELIMITER //
CREATE TRIGGER trg_factor_ai AFTER INSERT ON factor FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor', 'I', NEW.id, NEW.company_id); END//
CREATE TRIGGER trg_factor_au AFTER UPDATE ON factor FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor', 'U', NEW.id, NEW.company_id); END//
CREATE TRIGGER trg_factor_ad AFTER DELETE ON factor FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor', 'D', OLD.id, OLD.company_id); END//

CREATE TRIGGER trg_fi_ai AFTER INSERT ON factor_item FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor_item', 'I', NEW.id, 0); END//
CREATE TRIGGER trg_fi_au AFTER UPDATE ON factor_item FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor_item', 'U', NEW.id, 0); END//
CREATE TRIGGER trg_fi_ad AFTER DELETE ON factor_item FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('factor_item', 'D', OLD.id, 0); END//

CREATE TRIGGER trg_dl_ai AFTER INSERT ON desk_log FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('desk_log', 'I', NEW.id, NEW.company_id); END//
CREATE TRIGGER trg_dl_au AFTER UPDATE ON desk_log FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('desk_log', 'U', NEW.id, NEW.company_id); END//
CREATE TRIGGER trg_dl_ad AFTER DELETE ON desk_log FOR EACH ROW
BEGIN INSERT INTO change_log (tbl, op, row_id, company_id) VALUES ('desk_log', 'D', OLD.id, OLD.company_id); END//
DELIMITER ;
SQL

echo "[2/5] Deploying two-part .htaccess router (releases A/B + atomic pointer) on Apache2 + PHP 8.2-FPM..."
rm -rf "$LT_DIR"
mkdir -p "${LT_DIR}/releases/A" "${LT_DIR}/releases/B"

cat > "${LT_DIR}/.htaccess" <<'HTA'
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^(.*)$ router.php?path=$1 [QSA,L]
HTA

cat > "${LT_DIR}/active.php" <<'PHP'
<?php return 'A';
PHP

cat > "${LT_DIR}/router.php" <<'PHP'
<?php
$slot = @include __DIR__ . '/active.php';
if ($slot !== 'A' && $slot !== 'B') $slot = 'A';
require __DIR__ . '/releases/' . $slot . '/app.php';
PHP

for SLOT in A B; do
  cat > "${LT_DIR}/releases/${SLOT}/app.php" <<PHP
<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Release-Slot: ${SLOT}');
static \$pdo = null;
if (\$pdo === null) {
    \$pdo = new PDO('mysql:host=127.0.0.1;dbname=${DB_NAME};charset=utf8mb4', '${DB_USER}', '${DB_PASS}', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_PERSISTENT => false,
    ]);
}
\$op = \$_GET['op'] ?? 'read';
\$c = max(1, min(100, (int)(\$_GET['c'] ?? 1)));
if (\$op === 'write') {
    \$pdo->beginTransaction();
    try {
        \$now = date('Y-m-d H:i:s');
        \$st = \$pdo->prepare('INSERT INTO factor (company_id, staff_id, customer_id, status, created_at) VALUES (?, 1, 100, 1, ?)');
        \$st->execute([\$c, \$now]);
        \$fid = (int)\$pdo->lastInsertId();
        \$st2 = \$pdo->prepare('INSERT INTO factor_item (factor_id, service_id, personnel_id, price, created_at) VALUES (?, 5, 10, 250000, ?)');
        \$st2->execute([\$fid, \$now]);
        \$st3 = \$pdo->prepare('INSERT INTO desk_log (company_id, desk_id, factor_id, price, action, created_at) VALUES (?, 1, ?, 250000, 1, ?)');
        \$st3->execute([\$c, \$fid, \$now]);
        \$pdo->commit();
        echo json_encode(['ok' => true, 'op' => 'write', 'slot' => '${SLOT}', 'fid' => \$fid]);
    } catch (Throwable \$e) {
        if (\$pdo->inTransaction()) \$pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'err' => \$e->getMessage()]);
    }
} else {
    \$st = \$pdo->prepare("
        SELECT
            COUNT(DISTINCT f.id) AS f_cnt,
            COALESCE(SUM(dl.price * CASE WHEN dl.action > 0 THEN 1 ELSE -1 END), 0) AS net_desk
        FROM factor f
        LEFT JOIN desk_log dl ON dl.factor_id = f.id
        WHERE f.company_id = ? AND f.created_at >= '2026-11-20 00:00:00'
    ");
    \$st->execute([\$c]);
    \$row = \$st->fetch();
    echo json_encode(['ok' => true, 'op' => 'read', 'slot' => '${SLOT}', 'data' => \$row]);
}
PHP
done

chown -R www-data:www-data "$LT_DIR"

# Smoke test both read and write through Apache + .htaccess
SMOKE_R="$(curl -fsS 'http://127.0.0.1/loadtest/api/v1/day?op=read&c=5')"
SMOKE_W="$(curl -fsS 'http://127.0.0.1/loadtest/api/v1/pay?op=write&c=5')"
echo "SMOKE_READ=${SMOKE_R}"
echo "SMOKE_WRITE=${SMOKE_W}"

echo "[3/5] Running 50x (50 concurrent x 30s) & 100x (100 concurrent x 30s + live atomic A<->B router switch)..."
python3 - "$LT_DIR" "$DB_NAME" "$JSON_OUT" <<'PY'
import concurrent.futures, json, os, random, subprocess, sys, threading, time, urllib.request

lt_dir, db_name, json_out = sys.argv[1:4]

def get_sys_stats():
    with open("/proc/loadavg") as f:
        load1 = float(f.read().split()[0])
    mem = {}
    with open("/proc/meminfo") as f:
        for line in f:
            k, v = line.split(":", 1)
            mem[k] = int(v.strip().split()[0])
    used_mb = int((mem["MemTotal"] - mem["MemAvailable"]) / 1024)
    total_mb = int(mem["MemTotal"] / 1024)
    return load1, used_mb, total_mb

def atomic_switch_loop(stop_evt, switches):
    slot = "A"
    while not stop_evt.is_set():
        time.sleep(3.0)
        if stop_evt.is_set():
            break
        slot = "B" if slot == "A" else "A"
        tmp = os.path.join(lt_dir, f".active.{os.getpid()}.tmp")
        dst = os.path.join(lt_dir, "active.php")
        with open(tmp, "w") as f:
            f.write(f"<?php return '{slot}';\n")
        os.replace(tmp, dst)
        switches.append(slot)

def run_tier(label, concurrency, duration_s, max_salon, do_switch=False):
    # Reset change_log count baseline
    base_cl = int(subprocess.check_output(["mariadb", db_name, "-Nse", "SELECT COUNT(*) FROM change_log;"], text=True).strip())
    latencies = []
    ok_read = 0
    ok_write = 0
    errors = 0
    slots_seen = set()
    lock = threading.Lock()
    stop_at = time.time() + duration_s
    peak_load = 0.0
    peak_ram = 0

    stop_evt = threading.Event()
    switches = []
    if do_switch:
        sw_t = threading.Thread(target=atomic_switch_loop, args=(stop_evt, switches), daemon=True)
        sw_t.start()

    def worker(wid):
        nonlocal ok_read, ok_write, errors
        rng = random.Random(wid * 1337 + int(time.time()))
        local_lat = []
        lr = lw = le = 0
        lslots = set()
        while time.time() < stop_at:
            is_write = rng.random() < 0.30
            salon = rng.randint(1, max_salon)
            url = f"http://127.0.0.1/loadtest/api/v1/{'pay?op=write' if is_write else 'day?op=read'}&c={salon}"
            t0 = time.perf_counter()
            try:
                with urllib.request.urlopen(url, timeout=10) as r:
                    body = r.read()
                    ms = (time.perf_counter() - t0) * 1000.0
                    if r.status == 200 and b'"ok":true' in body:
                        local_lat.append(ms)
                        if is_write: lw += 1
                        else: lr += 1
                        sl = r.headers.get("X-Release-Slot", "")
                        if sl: lslots.add(sl)
                    else:
                        le += 1
            except Exception:
                le += 1
        with lock:
            latencies.extend(local_lat)
            ok_read += lr
            ok_write += lw
            errors += le
            slots_seen.update(lslots)

    t_start = time.time()
    with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as ex:
        futs = [ex.submit(worker, i) for i in range(concurrency)]
        while time.time() < stop_at:
            l1, umb, _ = get_sys_stats()
            peak_load = max(peak_load, l1)
            peak_ram = max(peak_ram, umb)
            time.sleep(1.0)
        for f in futs:
            f.result()
    elapsed = time.time() - t_start
    stop_evt.set()

    after_cl = int(subprocess.check_output(["mariadb", db_name, "-Nse", "SELECT COUNT(*) FROM change_log;"], text=True).strip())
    actual_cl_delta = after_cl - base_cl
    expected_cl_delta = ok_write * 3  # 3 triggers per write (factor + factor_item + desk_log)

    latencies.sort()
    n = len(latencies)
    def pct(p):
        if not n: return 0.0
        idx = min(n - 1, int(round((p / 100.0) * (n - 1))))
        return round(latencies[idx], 1)

    total_ok = ok_read + ok_write
    rps = round(total_ok / elapsed, 1)
    _, _, total_mb = get_sys_stats()

    return {
        "tier": label,
        "concurrency": concurrency,
        "duration_s": round(elapsed, 1),
        "total_ok": total_ok,
        "ok_read": ok_read,
        "ok_write": ok_write,
        "errors": errors,
        "rps": rps,
        "p50_ms": pct(50),
        "p95_ms": pct(95),
        "p99_ms": pct(99),
        "change_log_expected": expected_cl_delta,
        "change_log_actual": actual_cl_delta,
        "trigger_integrity_ok": (actual_cl_delta == expected_cl_delta and ok_write > 0),
        "router_switches": len(switches),
        "router_slots_seen": sorted(list(slots_seen)),
        "peak_load1": round(peak_load, 2),
        "peak_ram_mb": peak_ram,
        "total_ram_mb": total_mb,
        "pass": (errors == 0 and actual_cl_delta == expected_cl_delta and rps >= (45.0 if concurrency == 50 else 90.0))
    }

t50 = run_tier("50x", 50, 30, 50, do_switch=False)
t100 = run_tier("100x", 100, 30, 100, do_switch=True)

summary = {
    "step": 449,
    "code": "AUD-31-02",
    "host": os.uname().nodename,
    "ok": bool(t50["pass"] and t100["pass"]),
    "tiers": [t50, t100]
}
out = json.dumps(summary, ensure_ascii=False, indent=2)
print(out)
with open(json_out, "w") as f:
    f.write(out + "\n")
sys.exit(0 if summary["ok"] else 1)
PY
echo "[5/5] Load test finished and isolated DB/files cleaned up."
