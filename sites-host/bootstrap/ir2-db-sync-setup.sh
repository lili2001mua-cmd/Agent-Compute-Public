#!/usr/bin/env bash
# ==============================================================================
# stylistcrm — AUD-32: ArvanCloud Iran Standby DB Clone + database.local.php +
#              1-Minute change_log Replicator (Primary NetAfraz -> Standby Iran)
#
# Zero secrets in git/chat:
#   - Reads HMAC bridge secret from /var/www/stylist/pwa.stylistcrm.ir/public_html/deploy/config.php
#   - Reads local MariaDB creds from /root/.stylist_db_creds
#   - Pulls live gzipped dbdump directly from https://pwa.redlilium.ir/deploy/sync.php
#   - Writes config/database.local.php for both pwa and hub
#   - Installs 1-minute incremental change_log replicator (/etc/cron.d/stylist-ir2-sync)
# ==============================================================================
set -euo pipefail

BASE_DIR="${STYLIST_BASE_DIR:-/var/www/stylist}"
CREDS_FILE="/root/.stylist_db_creds"
PRIMARY_SYNC_URL="${STYLIST_PRIMARY_SYNC_URL:-https://pwa.redlilium.ir/deploy/sync.php}"

if [[ "$(id -u)" -ne 0 ]]; then
  echo "ERROR: Must run as root." >&2
  exit 1
fi
if [[ ! -f "$CREDS_FILE" ]]; then
  echo "ERROR: Missing $CREDS_FILE (run migrate450.sh --prepare-vhosts first)." >&2
  exit 1
fi
# shellcheck disable=SC1090
source "$CREDS_FILE"

echo "[0/4] Disabling mod_rewrite inside deploy/ and guarding HTTPS redirect behind ArvanCloud CDN..."
for d in \
  "${BASE_DIR}/pwa.stylistcrm.ir/public_html/deploy" \
  "${BASE_DIR}/hub.stylistcrm.ir/public_html/deploy" \
  "${BASE_DIR}/help.stylistcrm.ir/public_html/public/deploy"; do
  mkdir -p "$d"
  printf 'RewriteEngine Off\n' > "${d}/.htaccess"
  chown www-data:www-data "${d}/.htaccess"
done
for hta in "${BASE_DIR}/pwa.stylistcrm.ir/public_html/.htaccess" "${BASE_DIR}/hub.stylistcrm.ir/public_html/.htaccess"; do
  if [[ -f "$hta" ]] && ! grep -q 'X-Forwarded-Proto' "$hta"; then
    sed -i 's/RewriteCond %{HTTPS} off/RewriteCond %{HTTPS} off\nRewriteCond %{HTTP:X-Forwarded-Proto} !https/' "$hta"
  fi
done

echo "[1/4] Writing config/database.local.php and database.php loader for pwa and hub..."
for env_dir in "${BASE_DIR}/pwa.stylistcrm.ir/public_html/config" "${BASE_DIR}/hub.stylistcrm.ir/public_html/config"; do
  mkdir -p "$env_dir"
  umask 027
  cat > "${env_dir}/database.local.php" <<PHP
<?php
return [
    'driver'   => 'mysql',
    'host'     => '127.0.0.1',
    'port'     => '3306',
    'database' => '${DB_NAME}',
    'username' => '${DB_USER}',
    'password' => '${DB_PASS}',
];
PHP
  chown root:www-data "${env_dir}/database.local.php"
  chmod 640 "${env_dir}/database.local.php"
  if [[ ! -f "${env_dir}/database.php" ]]; then
    cat > "${env_dir}/database.php" <<'PHP'
<?php
$local = is_file(__DIR__ . '/database.local.php') ? include __DIR__ . '/database.local.php' : [];
return [
    'driver'   => $local['driver']   ?? 'mysql',
    'host'     => $local['host']     ?? '127.0.0.1',
    'port'     => $local['port']     ?? '3306',
    'database' => $local['database'] ?? 'redliliu_main',
    'username' => $local['username'] ?? '',
    'password' => $local['password'] ?? '',
];
PHP
    chown www-data:www-data "${env_dir}/database.php"
    chmod 644 "${env_dir}/database.php"
  fi
done

echo "[2/4] Pulling live gzipped dbdump from ${PRIMARY_SYNC_URL} and importing into ${DB_NAME}..."
DUMP_GZ="/tmp/redliliu_main_clone.$$.sql.gz"
DUMP_PHP="/tmp/ir2_dbdump_pull.$$.php"
trap 'rm -f "$DUMP_GZ" "$DUMP_PHP"' EXIT

cat > "$DUMP_PHP" <<'PHP'
<?php
define('LILIUM_SYNC', 1);
[$_, $url, $cfgPath, $outGz] = $argv;
$cfg = require $cfgPath;
$secret = (string)($cfg['secret'] ?? '');
if (strlen($secret) < 16) { fwrite(STDERR, "missing secret\n"); exit(1); }
$body = json_encode(['action' => 'dbdump', 'ts' => time(), 'nonce' => bin2hex(random_bytes(8))]);
$sig = hash_hmac('sha256', $body, $secret);
$fp = fopen($outGz, 'wb');
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Signature: sha256=' . $sig],
    CURLOPT_FILE => $fp,
    CURLOPT_TIMEOUT => 300,
    CURLOPT_CONNECTTIMEOUT => 20,
]);
$ok = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);
fclose($fp);
if (!$ok || $code !== 200) {
    fwrite(STDERR, "DBDUMP_FAIL http={$code} err={$err}\n");
    exit(1);
}
$sz = filesize($outGz);
echo "DBDUMP_DOWNLOADED bytes={$sz}\n";
if ($sz < 100000) { fwrite(STDERR, "DBDUMP_TOO_SMALL\n"); exit(1); }
PHP
php "$DUMP_PHP" "$PRIMARY_SYNC_URL" "${BASE_DIR}/pwa.stylistcrm.ir/public_html/deploy/config.php" "$DUMP_GZ"

gunzip -c "$DUMP_GZ" | mariadb "$DB_NAME"
rm -f "$DUMP_GZ"

TBL_CNT="$(mariadb "$DB_NAME" -Nse "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_NAME}';")"
FAC_CNT="$(mariadb "$DB_NAME" -Nse "SELECT COUNT(*) FROM factor;")"
CL_MAX="$(mariadb "$DB_NAME" -Nse "SELECT COALESCE(MAX(seq),0) FROM change_log;")"
echo "DB_IMPORT_OK tables=${TBL_CNT} factors=${FAC_CNT} change_log_max_seq=${CL_MAX}"

echo "[3/4] Installing 1-minute incremental change_log replicator (/usr/local/bin/stylist-ir2-sync.php)..."
cat > /usr/local/bin/stylist-ir2-sync.php <<'PHP'
<?php
// StylistCRM Iran-to-Iran 1-minute change_log replicator (NetAfraz -> ArvanCloud Iran Standby).
// Strictly READ-ONLY on Primary (action=query via HMAC). Applies deltas locally with @change_log_suppress=1.
declare(strict_types=1);
define('LILIUM_SYNC', 1);

$lockFp = fopen('/tmp/stylist-ir2-sync.lock', 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) { exit(0); }

$base = '/var/www/stylist/pwa.stylistcrm.ir/public_html';
$cfg  = require $base . '/deploy/config.php';
$db   = require $base . '/config/database.local.php';
$secret = (string)($cfg['secret'] ?? '');
$primaryUrl = getenv('STYLIST_PRIMARY_SYNC_URL') ?: 'https://pwa.redlilium.ir/deploy/sync.php';

function primary_query(string $url, string $secret, string $sql): array {
    $body = json_encode(['action' => 'query', 'sql' => $sql, 'ts' => time(), 'nonce' => bin2hex(random_bytes(8))]);
    $sig  = hash_hmac('sha256', $body, $secret);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Signature: sha256=' . $sig],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($resp)) throw new RuntimeException("primary http={$code}");
    $j = json_decode($resp, true);
    if (!is_array($j) || empty($j['ok'])) throw new RuntimeException('primary err: ' . substr($resp, 0, 200));
    return is_array($j['rows'] ?? null) ? $j['rows'] : [];
}

$pdo = new PDO(
    "mysql:host={$db['host']};port={$db['port']};dbname={$db['database']};charset=utf8mb4",
    $db['username'], $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$pdo->exec('SET @change_log_suppress = 1');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

// Role-aware direction check from system_cluster_config (never overwrite promoted Server 2!)
$clusterRow = null;
try {
    $clusterRow = $pdo->query("SELECT active_primary, primary_pwa_url FROM system_cluster_config WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $_) {}
$activePrimary = ($clusterRow && ($clusterRow['active_primary'] ?? 'primary') === 'standby') ? 'standby' : 'primary';
if ($clusterRow && !empty($clusterRow['primary_pwa_url'])) {
    $primaryUrl = rtrim((string)$clusterRow['primary_pwa_url'], '/') . '/deploy/sync.php';
}

$localMax = (int)$pdo->query('SELECT COALESCE(MAX(seq),0) FROM change_log')->fetchColumn();
$applied = 0;

if ($activePrimary === 'standby') {
    // Promoted mode: ArvanCloud Iran is active writer -> push local change_log deltas back to NetAfraz!
    $remRows = primary_query($primaryUrl, $secret, 'SELECT COALESCE(MAX(seq),0) AS m FROM change_log');
    $remCursor = (int)($remRows[0]['m'] ?? 0);
    for ($page = 0; $page < 5; $page++) {
        $rows = $pdo->query("SELECT seq, tx_id, table_name, pk_val, op, company_id, before_json, after_json, created_at FROM change_log WHERE seq > {$remCursor} ORDER BY seq ASC LIMIT 200")->fetchAll();
        if (!$rows) break;
        $batchSha = hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $body = json_encode([
            'action' => 'migrate', 'ref' => 'main', 'file' => 'migrations/cluster_ops_14050912.php',
            'cluster_op' => 'apply_changelog_batch', 'rows' => $rows, 'batch_sha256' => $batchSha,
            'ts' => time(), 'nonce' => bin2hex(random_bytes(8)), 'files' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sig = hash_hmac('sha256', $body, $secret);
        $ch = curl_init($primaryUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Signature: sha256=' . $sig],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        ]);
        $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        if ($code !== 200 || empty($j['ok'])) break;
        $applied += count($rows);
        $remCursor = max($remCursor, (int)($rows[count($rows) - 1]['seq'] ?? 0));
        if (count($rows) < 200) break;
    }
    $state = ['ok' => true, 'at' => gmdate('c'), 'direction' => 'standby_to_primary', 'local_max_seq' => $localMax, 'remote_max_seq' => $remCursor, 'applied' => $applied];
    file_put_contents('/var/log/stylist-ir2-sync-state.json', json_encode($state, JSON_UNESCAPED_UNICODE) . "\n");
    echo json_encode($state, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

for ($page = 0; $page < 5; $page++) {
    $rows = primary_query($primaryUrl, $secret, "SELECT seq, tx_id, table_name, pk_val, op, company_id, before_json, after_json, created_at FROM change_log WHERE seq > {$localMax} ORDER BY seq ASC LIMIT 200");
    if (!$rows) break;
    foreach ($rows as $r) {
        $seq = (int)$r['seq'];
        $tbl = (string)$r['table_name'];
        $op  = strtoupper((string)$r['op']);
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $tbl) || $tbl === 'change_log' || $op === 'DDL') {
            $localMax = $seq;
            continue;
        }
        $after  = json_decode((string)($r['after_json'] ?? ''), true);
        $before = json_decode((string)($r['before_json'] ?? ''), true);
        if ($op === 'D' && is_array($before) && $before) {
            $pkCol = array_key_exists('id', $before) ? 'id' : array_key_first($before);
            if ($pkCol && preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)$pkCol)) {
                $st = $pdo->prepare("DELETE FROM `{$tbl}` WHERE `{$pkCol}` = ?");
                $st->execute([$before[$pkCol]]);
            }
        } elseif (($op === 'I' || $op === 'U') && is_array($after) && $after) {
            $cols = []; $phs = []; $vals = []; $upd = [];
            foreach ($after as $k => $v) {
                if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)$k)) continue;
                $cols[] = "`{$k}`";
                $phs[]  = '?';
                $vals[] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
                $upd[]  = "`{$k}`=VALUES(`{$k}`)";
            }
            if ($cols) {
                $sql = "INSERT INTO `{$tbl}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $phs) . ") ON DUPLICATE KEY UPDATE " . implode(',', $upd);
                $pdo->prepare($sql)->execute($vals);
            }
        }
        $pdo->prepare('INSERT IGNORE INTO change_log (seq, tx_id, table_name, pk_val, op, company_id, before_json, after_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$seq, (string)($r['tx_id'] ?? ''), $tbl, (string)($r['pk_val'] ?? ''), $op, $r['company_id'], $r['before_json'], $r['after_json'], (string)($r['created_at'] ?? date('Y-m-d H:i:s'))]);
        $localMax = $seq;
        $applied++;
    }
    if (count($rows) < 200) break;
}

$state = ['ok' => true, 'at' => gmdate('c'), 'direction' => 'primary_to_standby', 'local_max_seq' => $localMax, 'applied' => $applied];
file_put_contents('/var/log/stylist-ir2-sync-state.json', json_encode($state, JSON_UNESCAPED_UNICODE) . "\n");
echo json_encode($state, JSON_UNESCAPED_UNICODE) . "\n";
PHP
chmod 755 /usr/local/bin/stylist-ir2-sync.php

echo "[4/4] Activating 1-minute cron (/etc/cron.d/stylist-ir2-sync) and running first live delta check..."
cat > /etc/cron.d/stylist-ir2-sync <<'CRON'
* * * * * root /usr/bin/php8.2 /usr/local/bin/stylist-ir2-sync.php >> /var/log/stylist-ir2-sync.log 2>&1
CRON
chmod 644 /etc/cron.d/stylist-ir2-sync
/usr/bin/php8.2 /usr/local/bin/stylist-ir2-sync.php
echo "IR2_DB_AND_SYNC_READY"
