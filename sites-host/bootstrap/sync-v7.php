<?php
// @lilium-version: deploy/sync.php v7 — پل استقرار مستقل از گیت‌هاب (محتوا داخل خودِ درخواستِ امضاشده)
// تغییرِ v6→v7 (۱۴۰۵/۰۷/۱۵): هر اجرای migrate در جدولِ schema_migration_log همین دیتابیس ثبت می‌شود
// (نام، هش، موفق/ناموفق، زمان) تا معلوم باشد کدام مایگریشن روی کدام سایت اجرا شده.
// تغییرِ v5→v6: هاست دیگر به هیچ حسابِ گیت‌هابی وصل نمی‌شود. محتوای فایل در بدنهٔ امضاشده می‌آید
// و اسنپ‌شات هم محتوا را در پاسخ برمی‌گرداند تا خودِ Actions در مخزن بنویسد.
// امنیت: HMAC-SHA256 روی بدنهٔ خام + پنجرهٔ ۵ دقیقه + قفل به public_html همین زیردامنه + کنترلِ sha256 هر فایل.
define('LILIUM_SYNC', 1);
$cfg = require __DIR__ . '/config.php';

// محیط جاری از مسیر: .../<sub>.<domain>/public_html/deploy
$dir = str_replace('\\', '/', __DIR__);
if (!preg_match('#/([a-z0-9\-]+)\.[a-z0-9.\-]+/public_html#', $dir, $mSub)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'env-detect']);
    exit;
}
$SELF = preg_replace('/-de$/', '', $mSub[1]); // pwa | hub | help (pwa-de -> pwa)
$pubRoot = substr($dir, 0, strpos($dir, '/public_html') + strlen('/public_html'));

define('LILIUM_MAX_FILE_BYTES', 3145728);    // ۳ مگابایت برای هر فایل
define('LILIUM_MAX_SNAP_BYTES', 8388608);    // ۸ مگابایت مجموع در یک پاسخِ اسنپ‌شات

function out($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function logline($s) {
    @file_put_contents(__DIR__ . '/log.txt', '[' . date('Y-m-d H:i:s') . '] ' . $s . "\n", FILE_APPEND | LOCK_EX);
}
// دفترِ مایگریشن (v7): هر migrate یک ردیف در همین دیتابیس. شکستِ ثبت مایگریشن را شکست نمی‌دهد ولی
// در پاسخ می‌آید (ledger) — بی‌صدا نیست.
function ledger_record($pubRoot, $file, $sha, $ok, $note) {
    $p = $pubRoot . '/config/database.php';
    if (!is_file($p)) return 'no-db-config';
    try {
        $db = require $p;
        $pdo = new PDO(
            'mysql:host=' . $db['host'] . ';port=' . ($db['port'] ?? '3306') . ';dbname=' . $db['database'] . ';charset=utf8mb4',
            $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->exec("CREATE TABLE IF NOT EXISTS `schema_migration_log` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `file` VARCHAR(190) NOT NULL,
            `sha256` CHAR(64) NOT NULL,
            `ok` TINYINT(1) NOT NULL,
            `ran_at` DATETIME NOT NULL,
            `note` VARCHAR(255) NOT NULL DEFAULT '',
            KEY `file_idx` (`file`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->prepare("INSERT INTO `schema_migration_log` (`file`, `sha256`, `ok`, `ran_at`, `note`) VALUES (?, ?, ?, NOW(), ?)")
            ->execute([$file, $sha, $ok ? 1 : 0, mb_substr((string)$note, 0, 255)]);
        return 'ok';
    } catch (Throwable $e) {
        return 'ledger-error: ' . $e->getMessage();
    }
}
// نگاشت مسیر مخزن -> مسیر واقعی؛ فقط public_html همین محیط، بدون .. ، بدون دست‌زدن به deploy/ خودش
function mapPath($repoPath, $pubRoot, $self) {
    if (!is_string($repoPath) || strpos($repoPath, "\0") !== false) return null;
    if (!preg_match('#^([a-z]+)/public_html/([A-Za-z0-9_\-./]+)$#', $repoPath, $m)) return null;
    if ($m[1] !== $self) return null;                       // فقط محیط خودش
    foreach (explode('/', $m[2]) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') return null;
    }
    if ($m[2] === 'deploy' || strpos($m[2], 'deploy/') === 0) return null;
    return $pubRoot . '/' . $m[2];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['ok' => false, 'error' => 'method'], 405);

$body = file_get_contents('php://input');
$sig  = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $body, $cfg['secret']);
if (!is_string($sig) || !hash_equals($expected, $sig)) {
    logline('BAD-SIG from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    out(['ok' => false, 'error' => 'signature'], 403);
}

$req = json_decode($body, true);
if (!is_array($req)) out(['ok' => false, 'error' => 'json'], 400);

$ts = (int)($req['ts'] ?? 0);
if (abs(time() - $ts) > 300) {
    logline('STALE-TS');
    out(['ok' => false, 'error' => 'timestamp'], 403);
}

$action = $req['action'] ?? '';
$files  = is_array($req['files'] ?? null) ? $req['files'] : [];
if (count($files) > 200) out(['ok' => false, 'error' => 'too-many-files'], 400);

$results = [];

if ($action === 'ping') {
    logline('PING ok');
    out(['ok' => true, 'pong' => time(), 'php' => PHP_VERSION, 'self' => $SELF, 'bridge' => 6]);

} elseif ($action === 'deploy') {
    foreach ($files as $f) {
        $rp   = is_array($f) ? ($f['repo'] ?? '') : $f;
        $b64  = is_array($f) ? ($f['b64'] ?? null) : null;
        $want = is_array($f) ? strtolower((string)($f['sha256'] ?? '')) : '';
        $dest = mapPath($rp, $pubRoot, $SELF);
        if (!$dest) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'bad-path']; continue; }
        if (!is_string($b64) || $b64 === '') { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'no-content']; continue; }
        $data = base64_decode($b64, true);
        if ($data === false) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'bad-base64']; continue; }
        if (strlen($data) > LILIUM_MAX_FILE_BYTES) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'too-big']; continue; }
        if ($want === '' || !hash_equals($want, hash('sha256', $data))) {
            $results[] = ['file' => $rp, 'ok' => false, 'error' => 'sha-mismatch']; continue;
        }
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'mkdir']; continue; }
        // ۱۴۰۵-۰۷-۱۲ deploy-backups-served-as-source-on-hub: پشتیبانِ پیش از بازنویسی بیرونِ وب‌روت (کنارِ deploy-trash)،
        // نه «.bak» کنارِ فایل در پوشهٔ سایت. هر فایل فقط آخرین نسخهٔ پیشینش را نگه می‌دارد.
        if (is_file($dest)) {
            $bkDir = dirname($pubRoot) . '/deploy-backup';
            if (is_dir($bkDir) || @mkdir($bkDir, 0755, true)) @copy($dest, $bkDir . '/' . str_replace('/', '__', $rp));
        }
        if (@file_put_contents($dest, $data) === false) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'write']; continue; }
        $results[] = ['file' => $rp, 'ok' => true, 'bytes' => strlen($data), 'sha256' => hash_file('sha256', $dest)];
    }

} elseif ($action === 'delete') {
    foreach ($files as $f) {
        $rp = is_array($f) ? ($f['repo'] ?? '') : $f;
        $dest = mapPath($rp, $pubRoot, $SELF);
        if (!$dest) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'bad-path']; continue; }
        if (!is_file($dest)) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'not-found']; continue; }
        $trashDir = dirname($pubRoot) . '/deploy-trash'; // hardened 14050519 (بندِ ۰-ه): بیرونِ وب‌روت
        if (!is_dir($trashDir) && !@mkdir($trashDir, 0755, true)) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'mkdir-trash']; continue; }
        $trash = $trashDir . '/' . str_replace('/', '__', $rp) . '.' . date('Ymd-His');
        if (!@rename($dest, $trash)) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'rename']; continue; }
        $results[] = ['file' => $rp, 'ok' => true, 'trashed' => basename($trash)];
    }

} elseif ($action === 'snapshot') {
    $budget = LILIUM_MAX_SNAP_BYTES;
    foreach ($files as $f) {
        $rp = is_array($f) ? ($f['repo'] ?? '') : $f;
        $src = mapPath($rp, $pubRoot, $SELF);
        if (!$src) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'bad-path']; continue; }
        if (!is_file($src)) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'not-found']; continue; }
        $size = filesize($src);
        if ($size > LILIUM_MAX_FILE_BYTES) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'too-big']; continue; }
        if ($size > $budget) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'budget-exhausted']; continue; }
        $raw = @file_get_contents($src);
        if ($raw === false) { $results[] = ['file' => $rp, 'ok' => false, 'error' => 'read']; continue; }
        $budget -= strlen($raw);
        $results[] = ['file' => $rp, 'ok' => true, 'bytes' => strlen($raw),
            'sha256' => hash('sha256', $raw), 'b64' => base64_encode($raw)];
    }

} elseif ($action === 'manifest') {
    // فهرست کامل + هش هر فایل زیر public_html همین محیط (به‌جز backup) — صفحه‌بندی‌شده
    $start = (int)($req['start'] ?? 0);
    $limit = (int)($req['limit'] ?? 400);
    $all = [];
    try {
        $rii = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pubRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($rii as $file) {
            if (!$file->isFile() || $file->isLink()) continue;
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($pubRoot) + 1));
            if (strpos($rel, 'backup/') === 0) continue;
            if (strpos($rel, 'deploy/') === 0) continue;
            $all[] = $rel;
        }
    } catch (Exception $e) { out(['ok' => false, 'error' => 'iterate: ' . $e->getMessage()], 500); }
    sort($all);
    $total = count($all);
    $slice = array_slice($all, $start, $limit);
    $lines = [];
    $t0 = time(); $done = 0;
    foreach ($slice as $rel) {
        $h = @hash_file('sha256', $pubRoot . '/' . $rel);
        if ($h === false) $h = 'READERR' . str_repeat('0', 57);
        $lines[] = $h . '  ./' . $SELF . '/public_html/' . $rel;
        $done++;
        if ((time() - $t0) > 20) break;
    }
    out(['ok' => true, 'action' => 'manifest', 'self' => $SELF, 'total' => $total,
        'start' => $start, 'count' => $done, 'next' => $start + $done, 'done' => ($start + $done >= $total), 'lines' => $lines]);

} elseif ($action === 'dbdump') {
    // بکاپ کامل دیتابیس اصلی — جدول‌به‌جدول با PDO، خروجی gzip استریم‌شده.
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    $dbcfgPath = $pubRoot . '/config/database.php';
    if (!is_file($dbcfgPath)) out(['ok' => false, 'error' => 'no-db-config'], 500);
    $db = require $dbcfgPath;
    try {
        $pdo = new PDO(
            'mysql:host=' . $db['host'] . ';port=' . ($db['port'] ?? '3306') . ';dbname=' . $db['database'] . ';charset=utf8mb4',
            $db['username'], $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Exception $e) {
        logline('DBDUMP connect-fail');
        out(['ok' => false, 'error' => 'db-connect'], 500);
    }
    $fname = $db['database'] . '-' . date('Ymd-His') . '.sql.gz';
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $gz = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
    $emit = function ($s) use ($gz) { echo deflate_add($gz, $s, ZLIB_NO_FLUSH); };
    $emit("-- Lilium dbdump {$db['database']} " . date('Y-m-d H:i:s') . "\n");
    $emit("SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n");
    $tables = [];
    foreach ($pdo->query('SHOW TABLES') as $row) { $tables[] = array_values($row)[0]; }
    foreach ($tables as $t) {
        $qt = '`' . str_replace('`', '``', $t) . '`';
        $emit("DROP TABLE IF EXISTS {$qt};\n");
        $cr = $pdo->query("SHOW CREATE TABLE {$qt}")->fetch();
        $ddl = $cr['Create Table'] ?? ($cr['Create View'] ?? '');
        $emit($ddl . ";\n\n");
        $stmt = $pdo->prepare("SELECT * FROM {$qt}");
        $stmt->execute();
        $cols = null; $buf = ''; $n = 0;
        while ($r = $stmt->fetch()) {
            if ($cols === null) {
                $cols = '(`' . implode('`,`', array_keys($r)) . '`)';
            }
            $vals = [];
            foreach ($r as $v) {
                if ($v === null) { $vals[] = 'NULL'; }
                else { $vals[] = $pdo->quote($v); }
            }
            $buf .= ($buf === '' ? "INSERT INTO {$qt} {$cols} VALUES\n" : ",\n") . '(' . implode(',', $vals) . ')';
            $n++;
            if ($n >= 500) { $emit($buf . ";\n"); $buf = ''; $n = 0; }
        }
        if ($buf !== '') { $emit($buf . ";\n"); }
        $emit("\n");
    }
    $emit("SET FOREIGN_KEY_CHECKS=1;\n");
    echo deflate_add($gz, '', ZLIB_FINISH);
    logline('DBDUMP ' . $db['database'] . ' tables=' . count($tables));
    exit;

} elseif ($action === 'query') {
    // فقط خواندن: SELECT / SHOW / EXPLAIN / DESCRIBE. هر چیز نویسنده رد می‌شود.
    $sql = trim((string)($req['sql'] ?? ''));
    if ($sql === '') out(['ok' => false, 'error' => 'no-sql'], 400);
    $probe = rtrim($sql, "; \t\r\n");
    if (strpos($probe, ';') !== false) out(['ok' => false, 'error' => 'multi-statement'], 400);
    if (!preg_match('/^\s*(SELECT|SHOW|EXPLAIN|DESCRIBE|DESC)\b/i', $probe)) {
        logline('QUERY refused (write?) ');
        out(['ok' => false, 'error' => 'read-only: only SELECT/SHOW/EXPLAIN/DESCRIBE'], 403);
    }
    $dbcfgPath = $pubRoot . '/config/database.php';
    if (!is_file($dbcfgPath)) out(['ok' => false, 'error' => 'no-db-config'], 500);
    $db = require $dbcfgPath;
    try {
        $pdo = new PDO(
            'mysql:host=' . $db['host'] . ';port=' . ($db['port'] ?? '3306') . ';dbname=' . $db['database'] . ';charset=utf8mb4',
            $db['username'], $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $stmt = $pdo->query($probe);
        $rows = $stmt->fetchAll();
        if (count($rows) > 2000) $rows = array_slice($rows, 0, 2000);
        logline('QUERY ok rows=' . count($rows));
        out(['ok' => true, 'action' => 'query', 'rows' => $rows, 'count' => count($rows)]);
    } catch (Exception $e) {
        out(['ok' => false, 'error' => 'sql: ' . $e->getMessage()], 400);
    }

} elseif ($action === 'migrate') {
    // فقط فایل‌های داخل migrations/ همین محیط (پروتکل ۷.۳). خارج از migrations رد می‌شود.
    $mig = (string)($req['file'] ?? '');
    if (!preg_match('#^migrations/[A-Za-z0-9_\-.]+\.php$#', $mig)) {
        out(['ok' => false, 'error' => 'bad-migration-name (must be migrations/<name>.php)'], 400);
    }
    if (strpos($mig, '..') !== false) out(['ok' => false, 'error' => 'traversal'], 400);
    $path = $pubRoot . '/' . $mig;
    if (!is_file($path)) out(['ok' => false, 'error' => 'not-found: ' . $mig], 404);
    $migSha = (string)@hash_file('sha256', $path);
    ob_start();
    try {
        $__ret = require $path;
    } catch (Throwable $e) {
        $o = ob_get_clean();
        logline('MIGRATE fail ' . $mig);
        $lg = ledger_record($pubRoot, $mig, $migSha, false, $e->getMessage());
        out(['ok' => false, 'error' => 'exec: ' . $e->getMessage(), 'output' => $o, 'ledger' => $lg], 500);
    }
    $o = ob_get_clean();
    logline('MIGRATE ok ' . $mig);
    $lg = ledger_record($pubRoot, $mig, $migSha, true, '');
    out(['ok' => true, 'action' => 'migrate', 'file' => $mig, 'sha256' => $migSha, 'output' => $o, 'ledger' => $lg]);

} elseif ($action === 'release') {
    // @lilium-version: deploy/sync.php v8 (STY-14 گامِ ۱۵۰) — فرمان‌های نسخه‌دارِ دوپارچه
    $op = (string)($req['op'] ?? '');
    if (!in_array($op, ['status', 'stage', 'verify', 'assign', 'unassign', 'promote', 'rollback', 'prune'], true)) {
        out(['ok' => false, 'error' => 'bad-release-op'], 400);
    }
    $dbcfgPath = $pubRoot . '/config/database.php';
    if (!is_file($dbcfgPath)) out(['ok' => false, 'error' => 'no-db-config'], 500);
    require_once $pubRoot . '/core/ReleaseRouter.php';
    require_once $pubRoot . '/core/ReleaseManager.php';
    $db = require $dbcfgPath;
    try {
        $pdo = new PDO(
            'mysql:host=' . $db['host'] . ';port=' . ($db['port'] ?? '3306') . ';dbname=' . $db['database'] . ';charset=utf8mb4',
            $db['username'], $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $baseDir = dirname($pubRoot);
        $router = new ReleaseRouter($baseDir);
        $mgr = new ReleaseManager($pdo, $router);

        if ($op === 'status') {
            $rels = $pdo->query("SELECT release_id, status, git_sha, manifest_sha256, staged_at, promoted_at FROM app_releases ORDER BY id DESC LIMIT 20")->fetchAll();
            $assigns = $pdo->query("SELECT scope_type, company_id, user_id, release_id, active, reason FROM branch_release_assignments WHERE active = 1 ORDER BY id DESC")->fetchAll();
            out(['ok' => true, 'action' => 'release', 'op' => 'status', 'state' => $router->loadState(), 'releases' => $rels, 'assignments' => $assigns]);
        } elseif ($op === 'verify') {
            $rid = (string)($req['release_id'] ?? '');
            out(['ok' => true, 'action' => 'release', 'op' => 'verify', 'verify' => $mgr->verifyRelease($rid)]);
        } elseif ($op === 'stage') {
            $rid = (string)($req['release_id'] ?? '');
            if (!ReleaseRouter::isValidReleaseId($rid)) out(['ok' => false, 'error' => 'bad-release-id'], 400);
            $dst = $router->getReleasesDir() . '/' . $rid;
            if (!is_dir($dst)) {
                $fromRel = (string)($req['from_release'] ?? '');
                $src = ($fromRel !== '' && $router->releaseDir($fromRel) !== null) ? $router->releaseDir($fromRel) : $pubRoot;
                @mkdir($dst, 0755, true);
                $skipTop = ['download', 'uploads', 'storage', 'vendor', 'libraries', '_probe_rel', 'backup', 'log'];
                $dirIt = new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS);
                $flt = new RecursiveCallbackFilterIterator($dirIt, function ($c) use ($skipTop): bool {
                    if ($c->isLink()) return false;
                    if ($c->isDir() && in_array($c->getFilename(), $skipTop, true)) return false;
                    return strpos($c->getFilename(), '.tmp_') !== 0;
                });
                foreach (new RecursiveIteratorIterator($flt, RecursiveIteratorIterator::SELF_FIRST) as $item) {
                    $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($src) + 1));
                    $t = $dst . '/' . $rel;
                    if ($item->isDir()) { @mkdir($t, 0755, true); }
                    else { @mkdir(dirname($t), 0755, true); @copy($item->getPathname(), $t); }
                }
                foreach (['vendor', 'libraries', 'uploads', 'storage'] as $ld) {
                    if (is_dir($pubRoot . '/' . $ld) && !file_exists($dst . '/' . $ld)) {
                        @symlink($pubRoot . '/' . $ld, $dst . '/' . $ld);
                    }
                }
            }
            $applied = 0;
            foreach ($files as $f) {
                $rp = is_array($f) ? (string)($f['repo'] ?? '') : '';
                $b64 = is_array($f) ? ($f['b64'] ?? null) : null;
                $want = is_array($f) ? strtolower((string)($f['sha256'] ?? '')) : '';
                if (!preg_match('#^' . preg_quote($SELF, '#') . '/public_html/([A-Za-z0-9_\-./]+)$#', $rp, $fm)) continue;
                if (strpos($fm[1], '..') !== false || strpos($fm[1], 'deploy/') === 0) continue;
                $data = is_string($b64) ? base64_decode($b64, true) : false;
                if ($data === false || $want === '' || !hash_equals($want, hash('sha256', $data))) {
                    out(['ok' => false, 'error' => 'sha-mismatch', 'file' => $rp], 400);
                }
                $dest = $dst . '/' . $fm[1];
                @mkdir(dirname($dest), 0755, true);
                @file_put_contents($dest, $data);
                $applied++;
            }
            $meta = $mgr->registerRelease($rid, (string)($req['git_sha'] ?? ''), 'staged', (string)($req['notes'] ?? ''), 1, 'door_php');
            logline('RELEASE stage ' . $rid . ' files=' . $applied);
            out(['ok' => true, 'action' => 'release', 'op' => 'stage', 'applied_files' => $applied, 'release' => $meta]);
        } elseif ($op === 'assign') {
            $cid = (int)($req['company_id'] ?? 0);
            $rid = (string)($req['release_id'] ?? '');
            $st = $mgr->assignBranch($cid, $rid, 1, (string)($req['reason'] ?? ''), 'door_php');
            logline("RELEASE assign company={$cid} -> {$rid}");
            out(['ok' => true, 'action' => 'release', 'op' => 'assign', 'state' => $st]);
        } elseif ($op === 'unassign') {
            $cid = (int)($req['company_id'] ?? 0);
            $st = $mgr->unassignBranch($cid, 1, (string)($req['reason'] ?? ''), 'door_php');
            logline("RELEASE unassign company={$cid}");
            out(['ok' => true, 'action' => 'release', 'op' => 'unassign', 'state' => $st]);
        } elseif ($op === 'promote') {
            $rid = (string)($req['release_id'] ?? '');
            $st = $mgr->promote($rid, 1, 'door_php');
            logline("RELEASE promote -> {$rid}");
            out(['ok' => true, 'action' => 'release', 'op' => 'promote', 'state' => $st]);
        } elseif ($op === 'rollback') {
            $st = $mgr->rollback(1, 'door_php', (string)($req['reason'] ?? 'emergency rollback'));
            logline('RELEASE rollback -> ' . ($st['default_stable'] ?? ''));
            out(['ok' => true, 'action' => 'release', 'op' => 'rollback', 'state' => $st]);
        } elseif ($op === 'prune') {
            $keep = (int)($req['keep'] ?? 5);
            $res = $mgr->pruneOldReleases($keep, 1, 'door_php');
            logline('RELEASE prune keep=' . $keep . ' pruned=' . count($res['pruned']));
            out(['ok' => true, 'action' => 'release', 'op' => 'prune', 'result' => $res]);
        }
    } catch (Throwable $e) {
        logline('RELEASE fail ' . $op . ': ' . $e->getMessage());
        out(['ok' => false, 'action' => 'release', 'op' => $op, 'error' => $e->getMessage()], 500);
    }

} else {
    out(['ok' => false, 'error' => 'action'], 400);
}

$okAll = true;
foreach ($results as $r) { if (empty($r['ok'])) { $okAll = false; break; } }
logline(strtoupper($action) . ' ' . count($results) . ' file(s) ok=' . ($okAll ? '1' : '0'));
out(['ok' => $okAll, 'action' => $action, 'results' => $results]);
