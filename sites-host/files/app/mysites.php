<?php
// Daily database backup of each site straight to My-Sites on the BACKUP Drive — never to git.
// Once per Tehran day (after 03:00) it takes the same dump as the dbdump action, encrypts it with the studio host's
// PUBLIC key (format MYS2, same as studio-host/files/app/my_sites.php and Sys.scripts/my_sites_upload.py of
// Agent-Project-Backup), uploads it to My-Sites/<site>/db/<env>/ with appProperties, checks Drive's md5 of the
// encrypted file, appends a row to the site's INDEX.json, deletes the local copy, and prunes old dumps
// (keep 7 daily + 4 weekly + 12 monthly). This host can encrypt but never decrypt: only the studio host holds the
// private key. Result per site in status.php under `mysites`.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/editbus.php';   // hohe_backup_drive(): the BACKUP token from the studio host's var/

const MYS_DRIVE_ACCOUNT = 'LILI';
const MYS_SITE_FOLDERS = ['stylistcrm' => '1JsLqAV4u4Mh3ndeKkF-ub_96OT6SJ68Y'];   // LILI / Mirror-Stylist-DB
const MYS_DB_ENVS = ['stylistcrm' => ['pwa']];
const MYS_CHUNK = 1048576;
const MYS_UP_CHUNK = 8 * 1048576;
const MYS_KEEP = ['daily' => 7, 'weekly' => 4, 'monthly' => 12];
const MYS_PRIMARY_HOST = 'sites.hohedoc.ir';
const MYS_FAILOVER_INC_STALE_SEC  = 1200;   // ۲۰ دقیقه: اگر هاستِ اصلی بیش از ۲۰ دقیقه بکاپِ افزایشی نزده باشد، هاستِ پشتیبان وارد عمل می‌شود
const MYS_FAILOVER_FULL_STALE_SEC = 21600;  // ۶ ساعت: تاخیرِ مجازِ هاستِ اصلی برای بکاپِ کامل پیش از ورودِ هاستِ پشتیبان

/** نامِ دایرکتوریِ هاستِ جاری (مثلِ sites.hohedoc.ir یا sites.hohe1.ir). */
function mys_self_host(?string $root = null): string {
    $envHost = trim((string) getenv('MYS_SELF_HOST'));
    if ($envHost !== '') return strtolower($envHost);
    $r = $root !== null ? $root : (defined('DH_ROOT') ? DH_ROOT : '');
    if ($r === '') return '';
    return strtolower(basename((string) (realpath($r) ?: $r)));
}

/** آیا این هاست نویسندهٔ اصلیِ بکاپِ گوگل‌درایو است؟ (هاست‌های غیرِ اصلی در حالتِ پشتیبانِ آماده می‌مانند). */
function mys_is_primary_writer(?string $selfHost = null): bool {
    $role = strtolower(trim((string) getenv('MYS_WRITER_ROLE')));
    if ($role === 'primary') return true;
    if ($role === 'standby') return false;
    $h = $selfHost !== null ? strtolower(trim($selfHost)) : mys_self_host();
    if ($h === '' || strpos($h, 'sites.') !== 0) return true;   // محیطِ تستِ محلی
    return $h === MYS_PRIMARY_HOST;
}

/**
 * تصمیمِ پس‌افتِ هاستِ پشتیبان از روی فهرستِ شاخصِ درایو:
 * اگر نویسندهٔ اصلی در بازهٔ $staleSec بکاپِ تازه ثبت کرده باشد، takeover = false برمی‌گرداند.
 */
function mys_standby_inspect_index(array $indexFiles, string $kind, string $env, string $dbId, int $nowUtc, int $staleSec): array {
    $latest = null;
    $latestTs = 0;
    foreach ($indexFiles as $f) {
        if (!is_array($f) || ($f['kind'] ?? '') !== $kind) continue;
        if ($kind === 'db-inc') {
            $fDb = (string) ($f['db_id'] ?? '');
            if ($fDb !== '' && $dbId !== '' && $fDb !== $dbId) continue;
            if ($fDb === '' && ($f['env'] ?? '') !== $env) continue;
        } else {
            if (($f['env'] ?? '') !== $env) continue;
        }
        $ts = strtotime((string) ($f['taken_at'] ?? '')) ?: 0;
        if ($ts > $latestTs) {
            $latestTs = $ts;
            $latest = $f;
        }
    }
    if ($latest === null || $latestTs <= 0) {
        return ['takeover' => true, 'age_sec' => null, 'latest' => null];
    }
    $age = max(0, $nowUtc - $latestTs);
    return ['takeover' => $age >= $staleSec, 'age_sec' => $age, 'latest' => $latest];
}

function mys_pubkey(): array {
    $parent = dirname(realpath(DH_ROOT) ?: DH_ROOT);
    $selfDom = basename(realpath(DH_ROOT) ?: DH_ROOT);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var/my-sites-pub.json';
    $cands[] = $parent . '/studio.hohe1.ir/var/my-sites-pub.json';
    $cands[] = $parent . '/studio.hohedoc.ir/var/my-sites-pub.json';
    $p = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file($cand)) { $p = $cand; break; }
    }
    $k = @json_decode((string) @file_get_contents($p), true);
    if (!is_array($k) || empty($k['pk']) || empty($k['id'])) throw new RuntimeException('no My-Sites public key from the studio host');
    return $k;
}

// MYS2: "MYS2" | u16 wrapped length | RSA-OAEP(SHA-1) of a random 32-byte key | u32 chunk size | AES-256-GCM chunks + tag.
function mys_encrypt(string $src, string $dst, string $pem): void {
    $key = random_bytes(32);
    if (!openssl_public_encrypt($key, $wrapped, $pem, OPENSSL_PKCS1_OAEP_PADDING)) throw new RuntimeException('cannot wrap the key');
    $in = fopen($src, 'rb'); $out = fopen($dst, 'wb');
    fwrite($out, 'MYS2' . pack('n', strlen($wrapped)) . $wrapped . pack('N', MYS_CHUNK));
    $cur = (string) fread($in, MYS_CHUNK); $i = 0;
    while (true) {
        $next = strlen($cur) === MYS_CHUNK ? (string) fread($in, MYS_CHUNK) : '';
        $last = ($next === '');
        $ct = openssl_encrypt($cur, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, "\0\0\0\0" . pack('J', $i), $tag, $last ? "\x01" : "\x00", 16);
        if ($ct === false) throw new RuntimeException('encrypt failed');
        fwrite($out, $ct . $tag);
        if ($last) break;
        $cur = $next; $i++;
    }
    fclose($in); fclose($out);
}

function mys_drive_token(bool $force = false): string {
    $parent = dirname(realpath(DH_ROOT) ?: DH_ROOT);
    $selfDom = basename(realpath(DH_ROOT) ?: DH_ROOT);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var';
    $cands[] = $parent . '/studio.hohe1.ir/var';
    $cands[] = $parent . '/studio.hohedoc.ir/var';
    $acc = preg_replace('/[^A-Z0-9_]/', '', MYS_DRIVE_ACCOUNT);
    $sv = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file("$cand/drive-accounts/$acc.json")) { $sv = $cand; break; }
    }
    $cache = "$sv/drive-token-" . strtolower($acc) . '.json';
    $c = @json_decode((string) @file_get_contents($cache), true);
    if (!$force && is_array($c) && ($c['exp'] ?? 0) > time() + 120 && !empty($c['tok'])) return (string) $c['tok'];
    $cl = @json_decode((string) @file_get_contents("$sv/drive-web-client.json"), true);
    $ac = @json_decode((string) @file_get_contents("$sv/drive-accounts/$acc.json"), true);
    if (empty($cl['id']) || empty($cl['secret']) || empty($ac['refresh_token'])) {
        throw new RuntimeException("Drive credentials missing for $acc on studio host");
    }
    [$code, $r] = dh_http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'client_id' => $cl['id'], 'client_secret' => $cl['secret'], 'refresh_token' => $ac['refresh_token'], 'grant_type' => 'refresh_token']));
    $r = is_array($r) ? $r : json_decode((string) $r, true);
    if (empty($r['access_token'])) throw new RuntimeException("Google refused $acc token refresh ($code)");
    $exp = time() + (int) ($r['expires_in'] ?? 3000);
    @file_put_contents("$cache.tmp", json_encode(['tok' => $r['access_token'], 'exp' => $exp]));
    @chmod("$cache.tmp", 0600);
    @rename("$cache.tmp", $cache);
    return (string) $r['access_token'];
}

function mys_drive(string $method, string $url, ?string $body = null, array $h = [], int $timeout = 120): array {
    $tok = mys_drive_token();
    [$c, $raw] = dh_http($method, $url, array_merge(["Authorization: Bearer $tok"], $h), $body, $timeout);
    if ($c === 401) {
        $tok = mys_drive_token(true);
        [$c, $raw] = dh_http($method, $url, array_merge(["Authorization: Bearer $tok"], $h), $body, $timeout);
    }
    return [$c, (string) $raw];
}

function mys_q(string $q, string $fields = 'files(id,name,appProperties)', int $timeout = 120): array {
    [$c, $raw] = mys_drive('GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query(['q' => $q, 'fields' => $fields, 'pageSize' => 1000, 'orderBy' => 'name desc']), null, [], $timeout);
    if ($c !== 200) throw new RuntimeException("drive list HTTP $c");
    return json_decode($raw, true)['files'] ?? [];
}

// Same folder tags as my_sites_upload.py (appProperties.my_sites_folder), so both writers find the same folder.
function mys_folder(string $parent, string $name, string $tag, int $timeout = 120): string {
    $got = mys_q("'$parent' in parents and trashed=false and mimeType='application/vnd.google-apps.folder' and appProperties has { key='my_sites_folder' and value='$tag' }", 'files(id)', $timeout);
    if ($got) return $got[0]['id'];
    [$c, $raw] = mys_drive('POST', 'https://www.googleapis.com/drive/v3/files?fields=id', json_encode(['name' => $name,
        'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent], 'appProperties' => ['my_sites_folder' => $tag, 'owner' => 'drive-steward']]),
        ['Content-Type: application/json'], $timeout);
    if ($c !== 200) throw new RuntimeException("drive mkdir HTTP $c");
    return json_decode($raw, true)['id'];
}

function mys_upload(string $path, string $name, string $parent, array $ap, int $startTimeout = 60, int $chunkTimeout = 300): array {
    $size = filesize($path);
    $tok = mys_drive_token();
    $loc = '';
    $ch = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,size,md5Checksum');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $startTimeout,
        CURLOPT_POSTFIELDS => json_encode(['name' => $name, 'parents' => [$parent], 'appProperties' => $ap]),
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $tok", 'Content-Type: application/json; charset=UTF-8', "X-Upload-Content-Length: $size"],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$loc) { if (stripos($l, 'location:') === 0) $loc = trim(substr($l, 9)); return strlen($l); }]);
    curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 || $loc === '') throw new RuntimeException("resumable start HTTP $code");
    $fh = fopen($path, 'rb'); $off = 0; $res = null;
    while ($off < $size || $size === 0) {
        $buf = (string) fread($fh, MYS_UP_CHUNK); $end = $off + strlen($buf) - 1;
        $range = $size === 0 ? 'bytes */0' : "bytes $off-$end/$size";
        [$c, $raw] = dh_http('PUT', $loc, ["Content-Range: $range"], $buf, $chunkTimeout);
        if ($c === 200 || $c === 201) { $res = json_decode($raw, true); break; }
        if ($c !== 308) { fclose($fh); throw new RuntimeException("upload chunk HTTP $c"); }
        $off = $end + 1;
    }
    fclose($fh);
    if (!$res) throw new RuntimeException('upload ended without a file');
    return $res;
}

/** نامِ شاردِ ماهانهٔ شاخص برای بکاپِ افزایشیِ ۵دقیقه‌ای (مثلاً INDEX-2026-12.json) تا حجمِ هر فایل همیشه زیرِ ۱ مگابایت بماند. */
function mys_inc_index_shard_name(string $takenAt): string {
    $ym = preg_match('/^(\d{4}-\d{2})/', trim($takenAt), $m) ? $m[1] : gmdate('Y-m');
    return "INDEX-$ym.json";
}

/** ادغام و حذفِ تکراریِ ردیف‌های شاخص از INDEX.json پایه و شاردهای ماهانهٔ INDEX-YYYY-MM.json (خالص و قابلِ تستِ واحد). */
function mys_inc_merge_index_lists(array ...$lists): array {
    $seen = [];
    $out = [];
    foreach ($lists as $list) {
        foreach ($list as $row) {
            if (!is_array($row)) continue;
            $key = (string) ($row['id'] ?? ($row['name'] ?? ''));
            if ($key !== '' && isset($seen[$key])) continue;
            if ($key !== '') $seen[$key] = true;
            $out[] = $row;
        }
    }
    return $out;
}

function mys_index_append_named(string $siteFolder, string $indexName, array $row, int $timeout = 120): void {
    $safeName = addslashes($indexName);
    $got = mys_q("'$siteFolder' in parents and trashed=false and name='$safeName'", 'files(id)', $timeout);
    $idx = ['files' => []];
    if ($got) {
        [$c, $raw] = mys_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . $got[0]['id'] . '?alt=media', null, [], $timeout);
        if ($c === 200 && is_array($j = json_decode($raw, true))) $idx = $j;
    }
    $idx['files'][] = $row; $idx['updated'] = $row['taken_at'];
    $body = json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($got) [$c] = mys_drive('PATCH', 'https://www.googleapis.com/upload/drive/v3/files/' . $got[0]['id'] . '?uploadType=media', $body, ['Content-Type: application/json'], $timeout);
    else {
        $tmp = dh_var('mys-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $indexName)); file_put_contents($tmp, $body);
        mys_upload($tmp, $indexName, $siteFolder, ['my_sites_index' => '1', 'owner' => 'drive-steward'], $timeout, $timeout); @unlink($tmp); $c = 200;
    }
    if ($c !== 200) throw new RuntimeException("$indexName HTTP $c");
}

function mys_index_append(string $siteFolder, array $row): void {
    mys_index_append_named($siteFolder, 'INDEX.json', $row, 120);
}

/** بارگیری و ادغامِ INDEX.json پایه + جدیدترین شاردهای ماهانهٔ INDEX-YYYY-MM.json (برای بازیابیِ سرد و مانورِ ماهانه). */
function mys_load_merged_index_files(string $siteFolder, int $maxShards = 6, int $timeout = 25): array {
    $lists = [];
    $gotRoot = mys_q("'$siteFolder' in parents and trashed=false and name='INDEX.json'", 'files(id,name)', $timeout);
    if ($gotRoot) {
        [$c, $raw] = mys_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . $gotRoot[0]['id'] . '?alt=media', null, [], $timeout);
        if ($c === 200 && is_array($j = json_decode($raw, true))) $lists[] = $j['files'] ?? [];
    }
    $shards = mys_q("'$siteFolder' in parents and trashed=false and name contains 'INDEX-' and mimeType != 'application/vnd.google-apps.folder'", 'files(id,name)', $timeout);
    $validShards = array_values(array_filter($shards, fn($f) => (bool) preg_match('/^INDEX-\d{4}-\d{2}\.json$/', (string) ($f['name'] ?? ''))));
    usort($validShards, fn($a, $b) => strcmp((string) $b['name'], (string) $a['name']));
    $picked = array_slice($validShards, 0, max(1, $maxShards));
    // مرتب‌سازیِ صعودیِ شاردهای انتخاب‌شده تا ترتیبِ زمانی حفظ شود
    usort($picked, fn($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
    foreach ($picked as $sh) {
        [$c, $raw] = mys_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . $sh['id'] . '?alt=media', null, [], $timeout);
        if ($c === 200 && is_array($j = json_decode($raw, true))) $lists[] = $j['files'] ?? [];
    }
    return mys_inc_merge_index_lists(...$lists);
}

// Which dated files survive: newest per day for 7 days, per ISO week for 4 weeks, per month for 12 months.
function mys_keep(array $files): array {
    usort($files, fn($a, $b) => strcmp($b['appProperties']['taken_at'] ?? '', $a['appProperties']['taken_at'] ?? ''));
    $keep = []; $seen = ['daily' => [], 'weekly' => [], 'monthly' => []];
    foreach ($files as $f) {
        $t = strtotime($f['appProperties']['taken_at'] ?? '') ?: 0;
        foreach (['daily' => 'Y-m-d', 'weekly' => 'o-W', 'monthly' => 'Y-m'] as $k => $fmt) {
            $b = gmdate($fmt, $t);
            if (!isset($seen[$k][$b]) && count($seen[$k]) < MYS_KEEP[$k]) { $seen[$k][$b] = 1; $keep[$f['id']] = 1; }
        }
    }
    return $keep;
}

function mys_backup_db(string $name, array $site, string $env): array {
    $pk = mys_pubkey();
    $d = dh_dbdump($site, $env, 'mysites');
    if (empty($d['ok'])) throw new RuntimeException('dbdump: ' . ($d['error'] ?? 'failed'));
    if (!preg_match('/[?&]t=([a-f0-9]{40})$/', (string) $d['download'], $m)) throw new RuntimeException('dbdump: no local token');
    $tok = $m[1];
    $gz = dh_var('dumps') . "/$tok.gz";
    $enc = dh_var('dumps') . "/$tok.mys";
    try {
        $plain = hash_file('sha256', $gz);
        mys_encrypt($gz, $enc, $pk['pk']);
        $encSha = hash_file('sha256', $enc); $md5 = md5_file($enc); $size = filesize($enc);
        $taken = gmdate('Y-m-d\TH:i:s\Z');
        $folder = mys_folder(mys_folder(MYS_SITE_FOLDERS[$name], 'db', "$name/db"), $env, "$name/db/$env");
        $fname = sprintf('%s-%s-%s.sql.gz.enc', $name, $env, gmdate('Ymd-His'));
        $ap = ['site' => $name, 'kind' => 'db', 'env' => $env, 'taken_at' => $taken, 'sha256_plain' => $plain,
               'sha256_enc' => $encSha, 'key_id' => $pk['id'], 'owner' => 'drive-steward'];
        $r = mys_upload($enc, $fname, $folder, $ap);
        if ((int) ($r['size'] ?? -1) !== $size || ($r['md5Checksum'] ?? '') !== $md5) throw new RuntimeException('Drive copy differs (size/md5)');
        mys_index_append(MYS_SITE_FOLDERS[$name], ['name' => $fname, 'id' => $r['id'], 'kind' => 'db', 'env' => $env, 'size' => $size,
            'sha256_plain' => $plain, 'sha256_enc' => $encSha, 'key_id' => $pk['id'], 'taken_at' => $taken, 'md5_verified' => true]);
    } finally { @unlink($gz); @unlink($enc); @unlink(dh_var('dumps') . "/$tok.json"); }
    $pruned = 0;
    $all = mys_q("'$folder' in parents and trashed=false and appProperties has { key='kind' and value='db' }");
    $keep = mys_keep($all);
    foreach ($all as $f) if (!isset($keep[$f['id']])) { [$c] = mys_drive('DELETE', 'https://www.googleapis.com/drive/v3/files/' . $f['id']); if ($c === 204) $pruned++; }
    return ['env' => $env, 'file_id' => $r['id'], 'bytes' => $size, 'tables' => $d['tables'] ?? null, 'kept' => count($keep), 'pruned' => $pruned];
}

const MYS_FULL_MODE = 'weekly';        // STY-02 گامِ ۱۰۹: کاملِ هفتگی (جمعه پس از ۰۳:۰۰ تهران یا گذشتِ ۷ روز)؛ در صورتِ ناسالم‌بودنِ افزایشی خودکار به روزانه برمی‌گردد
const MYS_INC_HEALTH_MAX_AGE = 21600;  // حداکثر ۶ ساعت از آخرین بکاپِ افزایشیِ موفق برای مجازبودنِ حالتِ هفتگی

function mys_full_due(array $prevFull, array $prevInc, int $nowUtc, int $tehTs): bool {
    $day = gmdate('Y-m-d', $tehTs);
    if (($prevFull['day'] ?? '') === $day && !empty($prevFull['ok'])) return false;
    if (empty($prevFull['ok'])) return true;
    if (MYS_FULL_MODE !== 'weekly') return true;

    // قفلِ ایمنی: اگر بکاپِ افزایشیِ ۱۵دقیقه‌ای هنوز فعال یا سالم نباشد (بیش از ۶ ساعت از آخرین موفق)، خودکار روزانه می‌گیرد
    $incOk = !empty($prevInc['ok']);
    $incAge = $nowUtc - (strtotime((string) ($prevInc['utc'] ?? '')) ?: 0);
    if (!$incOk || $incAge > MYS_INC_HEALTH_MAX_AGE) return true;

    // در حالتِ سالمِ افزایشی: فقط جمعه‌ها (w == 5) یا اگر بیش از ۷ روز از آخرین کاملِ موفق گذشته باشد
    $lastFullUtc = strtotime((string) ($prevFull['utc'] ?? '')) ?: 0;
    if ($lastFullUtc <= 0 || ($nowUtc - $lastFullUtc) >= 7 * 86400) return true;
    return (int) gmdate('w', $tehTs) === 5;
}

function dh_mysites_daily(): void {
    $now = time();
    $teh = $now + 12600;                                      // Asia/Tehran, UTC+3:30
    if ((int) gmdate('G', $teh) < 3) return;                  // after 03:00 Tehran
    $isPrimary = mys_is_primary_writer();
    if (!$isPrimary && (int) gmdate('G', $teh) < 9) return;   // هاستِ پشتیبان ۶ ساعت پس از موعد (۰۹:۰۰ تهران) فرصت به هاستِ اصلی می‌دهد
    $day = gmdate('Y-m-d', $teh);
    $st = dh_state()['mysites'] ?? [];
    $stInc = dh_state()['mysites_inc'] ?? [];
    $out = [];
    foreach (MYS_DB_ENVS as $name => $envs) {
        $site = dh_sites()[$name] ?? null;
        if (!$site) continue;
        $standbyIdx = null;
        foreach ($envs as $env) {
            $k = "$name/$env";
            $prev = $st[$k] ?? [];
            $prevInc = $stInc[$k] ?? [];
            $targetFolder = MYS_SITE_FOLDERS[$name] ?? '';
            $targetChanged = (($prev['target_folder'] ?? '') !== $targetFolder);
            if (!$targetChanged && !mys_full_due($prev, $prevInc, $now, $teh)) { $out[$k] = $prev; continue; }
            $retryWait = (!$isPrimary && empty($prev['ok'])) ? 300 : 1800;
            $hitMaxTries = $isPrimary && (($prev['tries'] ?? 0) >= 6);
            if (!$targetChanged && ($prev['day'] ?? '') === $day && ($hitMaxTries || $now - strtotime($prev['utc'] ?? '') < $retryWait)) { $out[$k] = $prev; continue; }   // primary retries every 30m up to 6x; standby retries read-only check every 5m until ok
            if (!$isPrimary) {
                try {
                    if ($standbyIdx === null) $standbyIdx = mys_load_merged_index_files(MYS_SITE_FOLDERS[$name], 1, 30);
                    $staleLimit = MYS_FULL_MODE === 'weekly' ? (7 * 86400 + MYS_FAILOVER_FULL_STALE_SEC) : (86400 + MYS_FAILOVER_FULL_STALE_SEC);
                    $insp = mys_standby_inspect_index($standbyIdx, 'db', $env, '', $now, $staleLimit);
                    if (!$insp['takeover']) {
                        $out[$k] = ['day' => $day, 'ok' => true, 'utc' => gmdate('c'), 'mode' => MYS_FULL_MODE,
                                    'target_folder' => $targetFolder, 'standby' => true, 'skipped' => 'primary_active', 'primary_age_s' => $insp['age_sec']];
                        continue;
                    }
                } catch (Throwable $e) {
                    $out[$k] = ['day' => $day, 'ok' => false, 'utc' => gmdate('c'), 'standby' => true,
                                'target_folder' => $targetFolder,
                                'tries' => (($prev['day'] ?? '') === $day ? ($prev['tries'] ?? 0) : 0) + 1,
                                'error' => 'standby-check: ' . substr($e->getMessage(), 0, 180)];
                    continue;
                }
            }
            try { $out[$k] = ['day' => $day, 'ok' => true, 'utc' => gmdate('c'), 'mode' => MYS_FULL_MODE, 'target_folder' => $targetFolder, 'account' => MYS_DRIVE_ACCOUNT, 'standby_takeover' => !$isPrimary] + mys_backup_db($name, $site, $env); }
            catch (Throwable $e) { $out[$k] = ['day' => $day, 'ok' => false, 'utc' => gmdate('c'), 'target_folder' => $targetFolder, 'tries' => (($prev['day'] ?? '') === $day && !$targetChanged ? ($prev['tries'] ?? 0) : 0) + 1,
                                                'error' => substr($e->getMessage(), 0, 200)]; }
            dh_log("mysites $k " . ($out[$k]['ok'] ? 'ok' : 'FAIL ' . $out[$k]['error']));
        }
    }
    if ($out) dh_state_set('mysites', $out);
}

/* ---------- STY-02 (گامِ ۱۰۷ · ارتقای ۵دقیقه‌ای ۱۴۰۵-۰۹-۱۲): بکاپِ افزایشیِ ۵دقیقه‌ای با شاردِ ماهانهٔ شاخص و قفلِ مستقل ---------- */
const MYS_INC_INTERVAL = 300;      // هر ۵ دقیقه یک بار (کاهش از ۱۵ دقیقه پس از تأییدِ شورای ۵ متخصص و کارفرما)
const MYS_INC_PAGE = 500;          // اندازهٔ هر صفحهٔ کوئری روی sync.php
const MYS_INC_MAX_ROWS = 5000;     // سقفِ ردیف در هر بستهٔ ۵دقیقه‌ای
const MYS_INC_SAFE_AGE_SEC = 5;    // حاشیهٔ ۵ ثانیه‌ایِ خواندنِ امن (بی‌شکاف)
const MYS_INC_HTTP_TIMEOUT = 25;   // سقفِ زمانیِ تماس با گوگل‌درایو تا هرگز تیک‌های بعدی عقب نیفتند

function mys_logical_db(string $name, array $site, string $env): string {
    $id = trim((string) ($site['logical_db'][$env] ?? ''));
    return $id !== '' ? $id : "$name/$env";
}

function mys_assert_domain_endpoint(array $site, string $env): void {
    $url = (string) ($site['envs'][$env] ?? '');
    $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
    if ($host === '') throw new RuntimeException("missing bridge endpoint for $env");
    if (filter_var($host, FILTER_VALIDATE_IP) !== false && getenv('DH_ALLOW_IP_ENDPOINT') !== '1') {
        throw new RuntimeException("incremental backup refuses raw IP endpoint ($host); use DNS domain");
    }
}

function mys_inc_resume_chain(array $prev, array $indexFiles, string $env, string $dbId): array {
    $lastSeq = (int) ($prev['last_seq'] ?? 0);
    $prevSha = (string) ($prev['last_sha256'] ?? '');
    if ($lastSeq > 0 && $prevSha !== '' && $prevSha !== 'GENESIS') {
        return ['last_seq' => $lastSeq, 'last_sha256' => $prevSha, 'resumed_from_index' => false];
    }
    $best = null;
    foreach ($indexFiles as $f) {
        if (($f['kind'] ?? '') !== 'db-inc') continue;
        $fDb = (string) ($f['db_id'] ?? '');
        if ($fDb !== '' && $fDb !== $dbId) continue;
        if ($fDb === '' && ($f['env'] ?? '') !== $env) continue;
        if ($best === null || (int) ($f['seq_to'] ?? 0) > (int) ($best['seq_to'] ?? 0)) $best = $f;
    }
    if ($best && (int) ($best['seq_to'] ?? 0) > 0 && !empty($best['sha256_enc'])) {
        return ['last_seq' => (int) $best['seq_to'], 'last_sha256' => (string) $best['sha256_enc'], 'resumed_from_index' => true];
    }
    return ['last_seq' => $lastSeq, 'last_sha256' => $prevSha !== '' ? $prevSha : 'GENESIS', 'resumed_from_index' => false];
}

function mys_inc_build_ndjson(string $site, string $env, array $rows, string $prevSha, string $takenAt, string $dbId = ''): array {
    $seqFrom = (int) $rows[0]['seq'];
    $seqTo   = (int) $rows[count($rows) - 1]['seq'];
    $meta = [
        '_meta'       => 'sty02-inc/v1',
        'site'        => $site,
        'env'         => $env,
        'db_id'       => $dbId !== '' ? $dbId : "$site/$env",
        'seq_from'    => $seqFrom,
        'seq_to'      => $seqTo,
        'row_count'   => count($rows),
        'prev_sha256' => $prevSha,
        'taken_at'    => $takenAt,
    ];
    $buf = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    foreach ($rows as $r) {
        $buf .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    return ['ndjson' => $buf, 'seq_from' => $seqFrom, 'seq_to' => $seqTo, 'row_count' => count($rows)];
}

function mys_inc_resolve_sync_url(array $site, string $env): ?string {
    if (getenv('DH_SITE_BASE')) return null;
    if (($site['repo'] ?? '') === 'stylistcrm' && $env === 'pwa' && function_exists('dh_var')) {
        $dm = @json_decode((string) @file_get_contents(dh_var('de-mirror-state.json')), true);
        $u  = is_array($dm) ? trim((string) ($dm['active_source_sync_url'] ?? '')) : '';
        if ($u !== '' && stripos($u, 'https://') === 0) {
            $h = trim((string) parse_url($u, PHP_URL_HOST), '[]');
            if ($h !== '' && filter_var($h, FILTER_VALIDATE_IP) === false) {
                return $u;
            }
        }
    }
    return null;
}

function mys_inc_query(array $site, string $env, string $sql): array {
    mys_assert_domain_endpoint($site, $env);
    $payload = ['action' => 'query', 'ref' => 'main', 'sql' => $sql, 'files' => []];
    $dynUrl  = mys_inc_resolve_sync_url($site, $env);
    if ($dynUrl !== null) {
        $payload['ts'] = time();
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sig  = hash_hmac('sha256', $body, dh_secret($site['secret']));
        [$code, $raw, $err] = dh_http('POST', $dynUrl, ['Content-Type: application/json', 'X-Signature: sha256=' . $sig], $body, 90);
        $j = $raw === null ? null : json_decode($raw, true);
    } else {
        [$code, $j, $err] = dh_post($site, $env, $payload);
    }
    if ($code !== 200 || !is_array($j) || empty($j['ok'])) {
        throw new RuntimeException('inc query: ' . ($err ?: ($j['error'] ?? "HTTP $code")));
    }
    return $j['rows'] ?? [];
}

function mys_backup_incremental(string $name, array $site, string $env, array $prev): array {
    mys_assert_domain_endpoint($site, $env);
    $dbId = mys_logical_db($name, $site, $env);
    $isPrimary = mys_is_primary_writer();
    $idxFiles = [];
    if (!$isPrimary) {
        // هاستِ پشتیبان فقط وقتی وارد عمل می‌شود که نویسندهٔ اصلی بیش از ۲۰ دقیقه بستهٔ تازه ننوشته باشد
        $idxFiles = mys_load_merged_index_files(MYS_SITE_FOLDERS[$name], 2, MYS_INC_HTTP_TIMEOUT);
        $insp = mys_standby_inspect_index($idxFiles, 'db-inc', $env, $dbId, time(), MYS_FAILOVER_INC_STALE_SEC);
        $chain = mys_inc_resume_chain([], $idxFiles, $env, $dbId);
        if (!$insp['takeover']) {
            return [
                'env'           => $env,
                'db_id'         => $dbId,
                'last_seq'      => $chain['last_seq'],
                'last_sha256'   => $chain['last_sha256'],
                'rows'          => 0,
                'standby'       => true,
                'skipped'       => 'primary_active',
                'primary_age_s' => $insp['age_sec'],
            ];
        }
    } else {
        if ((int) ($prev['last_seq'] ?? 0) <= 0) {
            $idxFiles = mys_load_merged_index_files(MYS_SITE_FOLDERS[$name], 3, MYS_INC_HTTP_TIMEOUT);
        }
        $chain = mys_inc_resume_chain($prev, $idxFiles, $env, $dbId);
    }
    $afterSeq = $chain['last_seq'];
    $prevSha  = $chain['last_sha256'];

    // سقفِ پیوستهٔ امن (contiguous safe watermark): اولین سطرِ جوان‌تر از ۵ ثانیه مرزِ توقف است
    $wmRows = mys_inc_query(
        $site,
        $env,
        "SELECT COALESCE((SELECT MIN(seq) - 1 FROM change_log WHERE seq > $afterSeq AND created_at > (NOW(6) - INTERVAL " . MYS_INC_SAFE_AGE_SEC . " SECOND)), (SELECT COALESCE(MAX(seq), 0) FROM change_log)) AS wm"
    );
    $watermark = (int) ($wmRows[0]['wm'] ?? 0);
    if ($watermark <= $afterSeq) {
        return ['env' => $env, 'db_id' => $dbId, 'last_seq' => $afterSeq, 'last_sha256' => $prevSha, 'rows' => 0, 'skipped' => 'no_changes'];
    }

    // دریافتِ صفحه‌بندی‌شدهٔ سطرهای پیوسته تا سقفِ MYS_INC_MAX_ROWS
    $rows = [];
    $cur = $afterSeq;
    while (count($rows) < MYS_INC_MAX_ROWS && $cur < $watermark) {
        $lim = min(MYS_INC_PAGE, MYS_INC_MAX_ROWS - count($rows));
        $page = mys_inc_query(
            $site,
            $env,
            "SELECT seq, tx_id, table_name, pk_val, op, company_id, before_json, after_json, created_at FROM change_log WHERE seq > $cur AND seq <= $watermark ORDER BY seq ASC LIMIT $lim"
        );
        if (!$page) break;
        foreach ($page as $r) {
            $rows[] = $r;
            $cur = (int) $r['seq'];
        }
        if (count($page) < $lim) break;
    }
    if (!$rows) {
        return ['env' => $env, 'db_id' => $dbId, 'last_seq' => $afterSeq, 'last_sha256' => $prevSha, 'rows' => 0, 'skipped' => 'no_rows'];
    }

    $pk = mys_pubkey();
    $taken = gmdate('Y-m-d\TH:i:s\Z');
    $built = mys_inc_build_ndjson($name, $env, $rows, $prevSha, $taken, $dbId);
    $tok = bin2hex(random_bytes(12));
    $gzPath  = dh_var('dumps') . "/inc-$tok.ndjson.gz";
    $encPath = dh_var('dumps') . "/inc-$tok.mys";
    $shardName = mys_inc_index_shard_name($taken);
    try {
        $gz = gzencode($built['ndjson'], 6);
        if ($gz === false) throw new RuntimeException('inc gzencode failed');
        file_put_contents($gzPath, $gz, LOCK_EX);
        $plainSha = hash_file('sha256', $gzPath);
        mys_encrypt($gzPath, $encPath, $pk['pk']);
        $encSha = hash_file('sha256', $encPath);
        $md5    = md5_file($encPath);
        $size   = filesize($encPath);

        $folder = mys_folder(
            mys_folder(MYS_SITE_FOLDERS[$name], 'db-inc', "$name/db-inc", MYS_INC_HTTP_TIMEOUT),
            $env,
            "$name/db-inc/$env",
            MYS_INC_HTTP_TIMEOUT
        );
        $fname  = sprintf('%s-%s-inc-%s-s%d-%d.ndjson.gz.enc', $name, $env, gmdate('Ymd-His'), $built['seq_from'], $built['seq_to']);
        $ap = [
            'site'         => $name,
            'kind'         => 'db-inc',
            'env'          => $env,
            'db_id'        => $dbId,
            'seq_from'     => (string) $built['seq_from'],
            'seq_to'       => (string) $built['seq_to'],
            'row_count'    => (string) $built['row_count'],
            'prev_sha256'  => $prevSha,
            'taken_at'     => $taken,
            'sha256_plain' => $plainSha,
            'sha256_enc'   => $encSha,
            'key_id'       => $pk['id'],
            'owner'        => 'drive-steward',
        ];
        $r = mys_upload($encPath, $fname, $folder, $ap, MYS_INC_HTTP_TIMEOUT, MYS_INC_HTTP_TIMEOUT);
        if ((int) ($r['size'] ?? -1) !== $size || ($r['md5Checksum'] ?? '') !== $md5) {
            throw new RuntimeException('Drive inc copy differs (size/md5)');
        }
        // ثبت در شاردِ ماهانه (INDEX-YYYY-MM.json) تا با اجرای ۵دقیقه‌ای هرگز فایلِ شاخص سنگین نشود
        mys_index_append_named(MYS_SITE_FOLDERS[$name], $shardName, [
            'name'         => $fname,
            'id'           => $r['id'],
            'kind'         => 'db-inc',
            'env'          => $env,
            'db_id'        => $dbId,
            'seq_from'     => $built['seq_from'],
            'seq_to'       => $built['seq_to'],
            'row_count'    => $built['row_count'],
            'prev_sha256'  => $prevSha,
            'size'         => $size,
            'sha256_plain' => $plainSha,
            'sha256_enc'   => $encSha,
            'key_id'       => $pk['id'],
            'taken_at'     => $taken,
            'index_shard'  => $shardName,
            'md5_verified' => true,
        ], MYS_INC_HTTP_TIMEOUT);
    } finally {
        @unlink($gzPath);
        @unlink($encPath);
    }

    // ⛔ هرسِ خودکارِ فایل‌های افزایشی ممنوع (قیدِ بی‌حذفِ کارفرما ۱۴۰۵/۰۸/۳۰)
    return [
        'env'          => $env,
        'db_id'        => $dbId,
        'file_id'      => $r['id'],
        'name'         => $fname,
        'index_shard'  => $shardName,
        'interval_sec' => MYS_INC_INTERVAL,
        'bytes'        => $size,
        'rows'         => $built['row_count'],
        'seq_from'     => $built['seq_from'],
        'seq_to'       => $built['seq_to'],
        'last_seq'     => $built['seq_to'],
        'last_sha256'  => $encSha,
        'more_behind'  => $built['seq_to'] < $watermark,
    ];
}

function dh_mysites_incremental(): void {
    // قفلِ مستقل از tick.lock تا کندیِ احتمالیِ گوگل‌درایو هرگز تکرارگرِ ۱دقیقه‌ایِ سرورِ دوم را معطل نکند
    $incLock = @fopen(dh_var('mysites-inc.lock'), 'c');
    if (!$incLock || !flock($incLock, LOCK_EX | LOCK_NB)) {
        if ($incLock) @fclose($incLock);
        return;
    }
    try {
        $st = dh_state()['mysites_inc'] ?? [];
        $out = [];
        $changed = false;
        foreach (MYS_DB_ENVS as $name => $envs) {
            $site = dh_sites()[$name] ?? null;
            if (!$site) continue;
            foreach ($envs as $env) {
                $k = "$name/$env";
                $prev = $st[$k] ?? [];
                $lastRun = strtotime((string) ($prev['utc'] ?? '')) ?: 0;
                $interval = !empty($prev['more_behind']) ? 60 : MYS_INC_INTERVAL;   // در عقب‌ماندگیِ بالای ۵۰۰۰ سطر، هر دقیقه ادامه می‌دهد
                if ($lastRun > 0 && (time() - $lastRun) < $interval) {
                    $out[$k] = $prev;
                    continue;
                }
                $changed = true;
                try {
                    $res = mys_backup_incremental($name, $site, $env, $prev);
                    $out[$k] = ['ok' => true, 'utc' => gmdate('c')] + $res;
                } catch (Throwable $e) {
                    $out[$k] = [
                        'ok'          => false,
                        'utc'         => gmdate('c'),
                        'last_seq'    => (int) ($prev['last_seq'] ?? 0),
                        'last_sha256' => (string) ($prev['last_sha256'] ?? 'GENESIS'),
                        'error'       => substr($e->getMessage(), 0, 200),
                    ];
                }
                dh_log("mysites-inc $k " . ($out[$k]['ok'] ? 'ok rows=' . ($out[$k]['rows'] ?? 0) : 'FAIL ' . $out[$k]['error']));
            }
        }
        if ($changed && $out) dh_state_set('mysites_inc', $out);
    } finally {
        @flock($incLock, LOCK_UN);
        @fclose($incLock);
    }
}

/* ---------- STY-02 (گامِ ۱۱۰): گزارشِ خودکارِ ماهانهٔ مانور و سلامتِ زنجیرهٔ بکاپ ---------- */
function mys_monthly_drill_evaluate(array $indexFiles, int $liveMaxSeq, int $nowUtc): array {
    $fulls = array_values(array_filter($indexFiles, fn($f) => ($f['kind'] ?? '') === 'db'));
    $incs  = array_values(array_filter($indexFiles, fn($f) => ($f['kind'] ?? '') === 'db-inc'));
    usort($fulls, fn($a, $b) => strcmp((string) ($a['taken_at'] ?? ''), (string) ($b['taken_at'] ?? '')));
    usort($incs,  function ($a, $b) {
        $c = ((int) ($a['seq_from'] ?? 0)) <=> ((int) ($b['seq_from'] ?? 0));
        if ($c !== 0) return $c;
        $c = ((int) ($a['seq_to'] ?? 0)) <=> ((int) ($b['seq_to'] ?? 0));
        return $c !== 0 ? $c : strcmp((string) ($a['taken_at'] ?? ''), (string) ($b['taken_at'] ?? ''));
    });

    $lastFull = $fulls ? $fulls[count($fulls) - 1] : null;
    $lastInc  = null;
    foreach ($incs as $row) {
        if ($lastInc === null || strcmp((string) ($row['taken_at'] ?? ''), (string) ($lastInc['taken_at'] ?? '')) >= 0) {
            $lastInc = $row;
        }
    }

    $fullAgeH = $lastFull ? round(($nowUtc - (strtotime((string) ($lastFull['taken_at'] ?? '')) ?: 0)) / 3600, 1) : null;
    $incAgeH  = $lastInc  ? round(($nowUtc - (strtotime((string) ($lastInc['taken_at'] ?? '')) ?: 0)) / 3600, 1)  : null;

    $chainBreaks   = 0;
    $seqGaps       = 0;
    $seqOverlaps   = 0;
    $unverified    = 0;
    $totalIncBytes = 0;
    $totalIncRows  = 0;
    $byKey         = [];
    $shaToSeqTo    = [];
    $maxSeqCovered = 0;

    foreach ($incs as $cur) {
        $totalIncBytes += (int) ($cur['size'] ?? 0);
        $totalIncRows  += (int) ($cur['row_count'] ?? 0);
        if (empty($cur['md5_verified'])) $unverified++;
        $kid = (string) ($cur['key_id'] ?? '');
        $byKey[$kid][] = $cur;
        $sha = (string) ($cur['sha256_enc'] ?? '');
        if ($sha !== '') $shaToSeqTo[$sha] = (int) ($cur['seq_to'] ?? 0);
        $st = (int) ($cur['seq_to'] ?? 0);
        if ($st > $maxSeqCovered) $maxSeqCovered = $st;
    }

    // سنجشِ پیوستگیِ هش به تفکیکِ هر نویسنده (key_id)؛ با پذیرشِ تحویلِ سالمِ failover از روی sha256_encِ نویسندهٔ دیگر
    foreach ($byKey as $group) {
        for ($i = 1; $i < count($group); $i++) {
            $cur  = $group[$i];
            $prev = $group[$i - 1];
            $pSha = (string) ($cur['prev_sha256'] ?? '');
            if ($pSha === (string) ($prev['sha256_enc'] ?? '')) continue;
            $sf = (int) ($cur['seq_from'] ?? 0);
            if ($pSha !== '' && isset($shaToSeqTo[$pSha]) && $sf === ($shaToSeqTo[$pSha] + 1)) continue;
            $chainBreaks++;
        }
    }

    // سنجشِ پوششِ ترتیبیِ seq روی اجتماعِ همهٔ بازه‌ها (شکافِ واقعی یعنی seq گم‌شده؛ هم‌پوشانیِ تاریخی جدا شمرده می‌شود)
    if ($incs) {
        $coveredMax = (int) ($incs[0]['seq_to'] ?? 0);
        for ($i = 1; $i < count($incs); $i++) {
            $sf = (int) ($incs[$i]['seq_from'] ?? 0);
            $st = (int) ($incs[$i]['seq_to'] ?? 0);
            if ($sf > ($coveredMax + 1)) {
                $seqGaps++;
            } elseif ($sf <= $coveredMax) {
                $seqOverlaps++;
            }
            if ($st > $coveredMax) $coveredMax = $st;
        }
    }

    $lastIncSeq = $maxSeqCovered;
    $seqLag     = max(0, $liveMaxSeq - $lastIncSeq);

    $alerts = [];
    if (!$lastFull) $alerts[] = 'هیچ بکاپِ کاملی در INDEX.json ثبت نشده است';
    elseif ($fullAgeH > 192) $alerts[] = "آخرین بکاپِ کامل کهنه است ({$fullAgeH} ساعت > ۸ روز)";
    if (!$lastInc) $alerts[] = 'هیچ بستهٔ افزایشی در INDEX.json ثبت نشده است';
    elseif ($incAgeH > 6) $alerts[] = "آخرین بستهٔ افزایشی کهنه است ({$incAgeH} ساعت > ۶ ساعت)";
    if ($chainBreaks > 0) $alerts[] = "گسستِ زنجیرهٔ هش: {$chainBreaks} مورد";
    if ($seqGaps > 0) $alerts[] = "شکافِ شمارهٔ ترتیبی (seq): {$seqGaps} مورد";
    if ($unverified > 0) $alerts[] = "بستهٔ بدونِ تأییدِ MD5: {$unverified} مورد";

    return [
        'ok'              => count($alerts) === 0,
        'verdict'         => count($alerts) === 0 ? 'سالم' : 'نیاز به بررسی',
        'full_count'      => count($fulls),
        'inc_count'       => count($incs),
        'writer_keys'     => count($byKey),
        'total_inc_rows'  => $totalIncRows,
        'total_inc_bytes' => $totalIncBytes,
        'last_full_age_h' => $fullAgeH,
        'last_inc_age_h'  => $incAgeH,
        'live_max_seq'    => $liveMaxSeq,
        'last_inc_seq'    => $lastIncSeq,
        'seq_lag'         => $seqLag,
        'chain_breaks'    => $chainBreaks,
        'seq_gaps'        => $seqGaps,
        'seq_overlaps'    => $seqOverlaps,
        'unverified'      => $unverified,
        'alerts'          => $alerts,
    ];
}

function dh_mysites_monthly_drill(): void {
    if (!mys_is_primary_writer()) return;                                        // فقط نویسندهٔ اصلی گزارشِ مانورِ ماهانه را ثبت می‌کند
    $now = time();
    $teh = $now + 12600;
    if ((int) gmdate('j', $teh) !== 1 || (int) gmdate('G', $teh) < 4) return;   // روزِ اولِ هر ماه پس از ۰۴:۰۰ تهران
    $month = gmdate('Y-m', $teh);
    $st = dh_state()['mysites_drill'] ?? [];
    $out = [];
    $changed = false;
    foreach (MYS_DB_ENVS as $name => $envs) {
        $site = dh_sites()[$name] ?? null;
        if (!$site) continue;
        foreach ($envs as $env) {
            $k = "$name/$env";
            $prev = $st[$k] ?? [];
            if (($prev['month'] ?? '') === $month && !empty($prev['ok'])) { $out[$k] = $prev; continue; }
            $changed = true;
            try {
                $idxFiles = mys_load_merged_index_files(MYS_SITE_FOLDERS[$name], 24, 45);
                $liveRows = mys_inc_query($site, $env, "SELECT COALESCE(MAX(seq), 0) AS max_seq FROM change_log");
                $liveMax  = (int) ($liveRows[0]['max_seq'] ?? 0);
                $ev = mys_monthly_drill_evaluate($idxFiles, $liveMax, $now);
                $out[$k] = ['month' => $month, 'utc' => gmdate('c')] + $ev;

                $md = "# گزارشِ خودکارِ ماهانهٔ مانورِ بکاپ — `$name/$env` ($month)\n\n"
                    . "- **حکم:** {$ev['verdict']}\n"
                    . "- **بکاپِ کامل:** {$ev['full_count']} نسخه (سنِ آخرین نسخه: {$ev['last_full_age_h']} ساعت)\n"
                    . "- **بکاپِ افزایشیِ ۵دقیقه‌ای:** {$ev['inc_count']} بسته · {$ev['total_inc_rows']} سطر · " . round($ev['total_inc_bytes'] / 1024, 1) . " KB (سنِ آخرین بسته: {$ev['last_inc_age_h']} ساعت)\n"
                    . "- **سلامتِ زنجیره:** گسستِ هش = `{$ev['chain_breaks']}` · شکافِ seq = `{$ev['seq_gaps']}` · بی‌تأییدِ MD5 = `{$ev['unverified']}` · عقب‌ماندگی = `{$ev['seq_lag']}` سطر\n"
                    . ($ev['alerts'] ? "- **هشدارها:** " . implode(' · ', $ev['alerts']) . "\n" : "- **هشدار:** هیچ\n");
                dh_gh_put($site['repo'], "deploy-results/backup-drill-$month.md", $md, "chore(STY-02): monthly backup drill report $month ($name/$env)");
            } catch (Throwable $e) {
                $out[$k] = ['month' => $month, 'ok' => false, 'utc' => gmdate('c'), 'error' => substr($e->getMessage(), 0, 200)];
            }
            dh_log("mysites-drill $k " . ($out[$k]['ok'] ? 'ok' : 'ALERT'));
        }
    }
    if ($changed && $out) dh_state_set('mysites_drill', $out);
}

