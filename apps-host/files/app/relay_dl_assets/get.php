<?php
// dl/get.php — تحویلِ مستقیمِ ۲۴ساعته روی ریلی ایران (relay.liliumesorkh.ir) + پاک‌سازیِ خودکار بدون هوش مصنوعی.
// قفل: all-chat-downloads-served-via-iran-relay-24h
// امنیت:
//   - کلیدِ دسترسی فقط توکنِ تصادفیِ ۱۲۸بیتی (32 hex) است؛ هیچ فهرستی نمایش داده نمی‌شود.
//   - دسترسی مستقیم به پوشه‌های dl/<token>/ با .htaccess بسته است و دانلود فقط از همین get.php است.
//   - هر فایل پس از ۲۴ ساعت (86400s) منقضی می‌شود: هم در زمانِ درخواستِ همان لینک و هم با GC خودکارِ
//     دوره‌ای (و کرونِ apps.hohedoc.ir/app/tick.php که ?gc=1 را صدا می‌زند) از دیسک پاک می‌شود.

const DL_MAX_TTL = 86400;           // ۲۴ ساعت دقیق
const DL_GRACE_TTL = 90000;         // ۲۵ ساعت برای پوشه‌های بی‌فایل .expires
const DL_GC_INTERVAL = 300;         // حداقل فاصلهٔ GC خودکار در درخواست‌های عادی (۵ دقیقه)
const DL_FILE_RE = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(?:pdf|zip|apk|aab|csv|xlsx|docx|png|jpe?g|webp|mp4|txt|json)$/i';
const DL_TOK_RE  = '/^[a-f0-9]{32}$/';

$DL_ROOT = __DIR__;

function dl_rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $x) {
        if ($x === '.' || $x === '..') continue;
        $p = $dir . '/' . $x;
        if (is_dir($p) && !is_link($p)) dl_rrmdir($p);
        else @unlink($p);
    }
    @rmdir($dir);
}

function dl_run_gc(string $root, bool $force = false): array {
    $now = time();
    $stamp = $root . '/.gc-last';
    if (!$force && is_file($stamp) && ($now - (int) @file_get_contents($stamp)) < DL_GC_INTERVAL) {
        return ['ran' => false, 'removed' => 0, 'kept' => 0];
    }
    $lk = @fopen($root . '/.gc.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) {
        if ($lk) fclose($lk);
        return ['ran' => false, 'busy' => true, 'removed' => 0, 'kept' => 0];
    }
    $removed = 0; $kept = 0;
    try {
        foreach (scandir($root) ?: [] as $entry) {
            if (!preg_match(DL_TOK_RE, $entry)) continue;
            $dir = $root . '/' . $entry;
            if (!is_dir($dir)) continue;
            $expFile = $dir . '/.expires';
            $exp = is_file($expFile) ? (int) trim((string) @file_get_contents($expFile)) : 0;
            $expired = ($exp > 0) ? ($exp <= $now) : ((@filemtime($dir) ?: 0) < ($now - DL_GRACE_TTL));
            if ($expired) {
                dl_rrmdir($dir);
                $removed++;
            } else {
                $kept++;
            }
        }
        @file_put_contents($stamp, (string) $now, LOCK_EX);
    } finally {
        flock($lk, LOCK_UN);
        fclose($lk);
    }
    return ['ran' => true, 'removed' => $removed, 'kept' => $kept, 'at' => $now];
}

function dl_mime_for(string $file): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $map = [
        'pdf'  => 'application/pdf',
        'zip'  => 'application/zip',
        'apk'  => 'application/vnd.android.package-archive',
        'aab'  => 'application/octet-stream',
        'csv'  => 'text/csv; charset=utf-8',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'mp4'  => 'video/mp4',
        'txt'  => 'text/plain; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

// مسیرِ پاک‌سازیِ خودکارِ ۲۴ساعته (کرونِ apps.hohedoc.ir/app/tick.php بدون هیچ راز و بدون افشای نامِ فایل‌ها)
if (isset($_GET['gc']) && (string) $_GET['gc'] === '1') {
    $res = dl_run_gc($DL_ROOT, true);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'gc' => true] + $res, JSON_UNESCAPED_SLASHES);
    exit;
}

// GC سبکِ پس‌زمینه روی درخواست‌های عادی (حداکثر هر ۵ دقیقه)
dl_run_gc($DL_ROOT, false);

$t = (string) ($_GET['t'] ?? '');
$f = (string) ($_GET['f'] ?? '');
if (!preg_match(DL_TOK_RE, $t) || !preg_match(DL_FILE_RE, $f)) {
    http_response_code(404);
    exit;
}

$dir = $DL_ROOT . '/' . $t;
$p   = $dir . '/' . $f;
$exp = @file_get_contents($dir . '/.expires');
if (!is_file($p) || $exp === false || (int) trim((string) $exp) <= time()) {
    if (is_dir($dir) && ($exp === false || (int) trim((string) $exp) <= time())) {
        dl_rrmdir($dir);
    }
    http_response_code(404);
    exit;
}

$size = filesize($p);
header('Content-Type: ' . dl_mime_for($f));
header('Content-Disposition: attachment; filename="' . $f . '"');
header('Content-Length: ' . (string) $size);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
readfile($p);
