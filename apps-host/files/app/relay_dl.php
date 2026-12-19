<?php
// relay_dl.php — تحویلِ یکپارچه و ۲۴ساعتهٔ همهٔ فایل‌های دانلودیِ هلدینگ روی ریلی ایران (relay.liliumesorkh.ir/dl/get.php).
// قفل: all-chat-downloads-served-via-iran-relay-24h
// این فایل زیرِ apps.hohedoc.ir/app/ اجرا می‌شود و از RELAY_SECRET همین هاست برای استقرارِ خودکارِ
// dl/get.php و dl/.htaccess و استیج‌کردنِ فایل‌ها روی ریلی ایران استفاده می‌کند.

const RELAY_DL_BASE    = 'https://relay.liliumesorkh.ir/dl/get.php';
const RELAY_DL_TTL     = 86400; // ۲۴ ساعت دقیق
const RELAY_DL_GC_STEP = 1800;  // هر ۳۰ دقیقه یک‌بار کرونِ tick.php پاک‌سازیِ ریلی ایران را صدا می‌زند
const RELAY_DL_NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(?:pdf|zip|apk|aab|csv|xlsx|docx|png|jpe?g|webp|mp4|txt|json)$/i';

function relay_dl_assets_dir(): string {
    return __DIR__ . '/relay_dl_assets';
}

/** استقرارِ خودکارِ dl/get.php و dl/.htaccess روی ریلی ایران (فقط یک‌بار یا هنگام تغییرِ هش). */
function relay_dl_ensure_endpoint(bool $force = false): void {
    $assets = relay_dl_assets_dir();
    $getSrc = @file_get_contents($assets . '/get.php');
    $htSrc  = @file_get_contents($assets . '/.htaccess');
    if ($getSrc === false || $htSrc === false) {
        throw new RuntimeException('relay_dl_assets missing on apps-host');
    }
    $bundleHash = hash('sha256', $getSrc . "\n---\n" . $htSrc);
    $stampFile  = apps_var('relay-dl-endpoint.sha');
    if (!$force && is_file($stampFile) && trim((string) @file_get_contents($stampFile)) === $bundleHash) {
        return;
    }
    $files = [
        ['repo' => 'relay/public_html/dl/get.php',   'b64' => base64_encode($getSrc), 'sha256' => hash('sha256', $getSrc)],
        ['repo' => 'relay/public_html/dl/.htaccess', 'b64' => base64_encode($htSrc),  'sha256' => hash('sha256', $htSrc)],
    ];
    $r = relay_call(['action' => 'deploy', 'files' => $files]);
    if (empty($r['ok'])) {
        throw new RuntimeException('relay dl endpoint deploy failed: ' . json_encode($r['results'] ?? $r['error'] ?? '?', JSON_UNESCAPED_UNICODE));
    }
    foreach ($r['results'] ?? [] as $row) {
        if (empty($row['ok'])) {
            throw new RuntimeException('relay dl endpoint file failed: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
        }
    }
    @file_put_contents($stampFile, $bundleHash, LOCK_EX);
}

/** آپلودِ یک فایل روی ریلی ایران با توکنِ ۱۲۸بیتی و انقضای ۲۴ساعته. */
function relay_dl_stage_file(string $localPath, string $name, int $ttl = RELAY_DL_TTL): array {
    if (!is_file($localPath)) throw new RuntimeException('local file missing');
    $name = basename($name);
    if (!preg_match(RELAY_DL_NAME_RE, $name)) throw new RuntimeException('bad filename for relay_dl');
    $size = (int) filesize($localPath);
    if ($size <= 0 || $size > 64 * 1024 * 1024) throw new RuntimeException('file size out of range (1B..64MB)');
    if ($ttl < 5 || $ttl > RELAY_DL_TTL) $ttl = RELAY_DL_TTL;

    relay_dl_ensure_endpoint(false);

    $tok = bin2hex(random_bytes(16));
    $md5 = md5_file($localPath);
    $sha = hash_file('sha256', $localPath);
    $repoFile = "relay/public_html/dl/$tok/$name";
    $expVal   = (string) (time() + $ttl);
    $repoExp  = "relay/public_html/dl/$tok/.expires";

    if ($size <= 2 * 1024 * 1024) {
        $raw = file_get_contents($localPath);
        if ($raw === false) throw new RuntimeException('read local file failed');
        $r = relay_call(['action' => 'deploy', 'files' => [
            ['repo' => $repoFile, 'b64' => base64_encode($raw),    'sha256' => $sha],
            ['repo' => $repoExp,  'b64' => base64_encode($expVal), 'sha256' => hash('sha256', $expVal)],
        ]]);
        if (empty($r['ok'])) {
            throw new RuntimeException('relay dl deploy failed: ' . json_encode($r['results'] ?? $r['error'] ?? '?', JSON_UNESCAPED_UNICODE));
        }
    } else {
        relay_send_file($localPath, $repoFile);
        $r = relay_call(['action' => 'deploy', 'files' => [
            ['repo' => $repoExp, 'b64' => base64_encode($expVal), 'sha256' => hash('sha256', $expVal)],
        ]]);
        if (empty($r['ok'])) {
            throw new RuntimeException('relay dl expires write failed: ' . json_encode($r['results'] ?? $r['error'] ?? '?', JSON_UNESCAPED_UNICODE));
        }
    }

    $url = RELAY_DL_BASE . '?t=' . $tok . '&f=' . rawurlencode($name);
    apps_log('relay-dl', "$name ($size bytes, ttl={$ttl}s) -> $tok");
    return [
        'name'             => $name,
        'bytes'            => $size,
        'md5'              => $md5,
        'sha256'           => $sha,
        'token'            => $tok,
        'ttl_seconds'      => $ttl,
        'expires_in_hours' => round($ttl / 3600, 4),
        'expires_at'       => (int) $expVal,
        'url'              => $url,
        'host'             => 'relay.liliumesorkh.ir',
    ];
}

/** جابِ inline برای آپلودِ هر فایلِ مجاز به ریلی ایران (POST multipart: file, name, md5, [ttl]). */
function job_relay_dl_stage(array $a): array {
    $f = $_FILES['file'] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new RuntimeException('no file (POST multipart field "file", <=64MB)');
    }
    $name = basename((string) ($a['name'] ?? ($f['name'] ?? 'file.bin')));
    if (!preg_match(RELAY_DL_NAME_RE, $name)) throw new RuntimeException('bad filename');
    $wantMd5 = strtolower(trim((string) ($a['md5'] ?? '')));
    $gotMd5  = md5_file($f['tmp_name']);
    if ($wantMd5 !== '' && $gotMd5 !== $wantMd5) throw new RuntimeException('md5 mismatch');
    $ttl = isset($a['ttl']) && is_numeric($a['ttl']) ? (int) $a['ttl'] : RELAY_DL_TTL;
    return relay_dl_stage_file($f['tmp_name'], $name, $ttl);
}

/** جابِ inline برای اجرای فوریِ GC روی ریلی ایران (برای پایش و تست). */
function job_relay_dl_gc(array $a): array {
    relay_dl_ensure_endpoint(false);
    [$c, $raw, $e] = relay_get(RELAY_DL_BASE . '?gc=1', 30);
    $j = json_decode($raw, true);
    if ($c !== 200 || !is_array($j)) {
        throw new RuntimeException('relay gc failed: ' . ($e !== '' ? $e : "http-$c"));
    }
    return $j;
}

/** جابِ inline برای راستی‌آزماییِ زندهٔ نشانیِ دانلودِ ریلی ایران از هاستِ آلمان (کد، هدرها، اندازه و md5). */
function job_relay_dl_probe(array $a): array {
    $url = trim((string) ($a['url'] ?? ''));
    if (!preg_match('#^https://relay\.liliumesorkh\.ir/dl/[A-Za-z0-9._/?=&%-]*$#', $url)) {
        throw new RuntimeException('url must be under https://relay.liliumesorkh.ir/dl/');
    }
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT      => 'holding-relay-dl-probe/1',
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $k = strtolower(trim(substr($line, 0, $pos)));
                $headers[$k] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $raw = is_string($body) ? $body : '';
    return [
        'url'                 => $url,
        'http'                => $code,
        'error'               => $err,
        'content_type'        => $headers['content-type'] ?? '',
        'content_disposition' => $headers['content-disposition'] ?? '',
        'bytes'               => strlen($raw),
        'md5'                 => $code === 200 ? md5($raw) : '',
    ];
}

/** کرونِ خودکارِ tick.php: هر ۳۰ دقیقه یک‌بار فایل‌های منقضی‌شدهٔ ریلی ایران را بی‌نیاز به هوش مصنوعی پاک می‌کند. */
function relay_dl_gc_tick(): void {
    $stamp = apps_var('relay-dl-gc.ts');
    $now = time();
    if (is_file($stamp) && ($now - (int) @file_get_contents($stamp)) < RELAY_DL_GC_STEP) {
        return;
    }
    if (apps_secret('RELAY_SECRET') !== '') {
        try { relay_dl_ensure_endpoint(false); } catch (Throwable $e) { apps_log('relay-dl-gc', 'ensure: ' . $e->getMessage()); }
    }
    [$c, $raw, $e] = relay_get(RELAY_DL_BASE . '?gc=1', 30);
    @file_put_contents($stamp, (string) $now, LOCK_EX);
    apps_log('relay-dl-gc', "http=$c " . substr($raw !== '' ? $raw : $e, 0, 120));
}
