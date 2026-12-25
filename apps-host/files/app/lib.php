<?php
// Shared helpers for apps.hohedoc.ir — the holding's host for installable apps and workout documents.
// Its own subdomain by the user's rule (1405-08-07, «هر موضوعِ اصلی یک زیردامنهٔ جدا»): own ADMIN_KEY, own code, own cron.
// Secrets in ../secrets.php (outside public_html, chmod 600) + optional ../secrets-extra.php merged on top.
// Keys here: ADMIN_KEY. Drive is the holding's single account (BACKUP), read from studio.hohedoc.ir/var by the
// cron (hohe_backup_drive) — the web side cannot see sibling folders (open_basedir, 1405-08-07).
// No Telegram session, no GitHub token, no Higgsfield key.
const APPS_ROOT = __DIR__ . '/..';

function apps_secrets(): array {
    static $s = null;
    if ($s === null) {
        $s = [];
        foreach ([APPS_ROOT . '/secrets.php', APPS_ROOT . '/secrets-extra.php', APPS_ROOT . '/secrets-extra-vault.php'] as $p) {
            if (is_file($p)) {
                $part = include $p;
                if (is_array($part)) $s = array_merge($s, array_filter($part, fn($v) => $v !== '' && $v !== null));
            }
        }
    }
    return $s;
}

function apps_secret(string $key): string {
    return (string) (apps_secrets()[$key] ?? '');
}

// Door check. Two ways in, both header-only, 20 failures per 10 minutes close the door:
//  1) X-Apps-Key = ADMIN_KEY (operator / phone).
//  2) Repo-native, no stored key at all: the caller picks a random nonce, pushes apps-auth/<sha256(nonce)>.json
//     ({"exp": unix-time, ≤26 h ahead}) to any branch of the public compute repo, then sends X-Apps-Nonce + X-Apps-Ref.
//     Only someone who can push to the holding's GitHub repo can create that file, and only the hash is public —
//     so access follows GitHub access, not any Claude account or environment secret.
require_once __DIR__ . '/vault-sync.php';
if (!defined('APPS_AUTH_REPO')) define('APPS_AUTH_REPO', hv_repo('Agent-Compute-Public', __DIR__ . '/..'));

function apps_key_ok(): bool {
    $f = apps_var('door-fail.json');
    $st = @json_decode((string) @file_get_contents($f), true) ?: ['n' => 0, 't' => 0];
    if (time() - $st['t'] > 600) $st = ['n' => 0, 't' => time()];
    if ($st['n'] >= 20) return false;
    $want = apps_secret('ADMIN_KEY');
    if (strlen($want) >= 32 && hash_equals($want, (string) ($_SERVER['HTTP_X_APPS_KEY'] ?? ''))) return true;
    if (apps_repo_auth_ok((string) ($_SERVER['HTTP_X_APPS_NONCE'] ?? ''), (string) ($_SERVER['HTTP_X_APPS_REF'] ?? ''))) return true;
    $st['n']++;
    file_put_contents($f, json_encode($st), LOCK_EX);
    return false;
}

function apps_repo_auth_ok(string $nonce, string $ref): bool {
    if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) return false;
    if (!apps_ref_is_branch($ref)) return false;
    $h = hash('sha256', $nonce);
    $dir = apps_var('auth'); if (!is_dir($dir)) mkdir($dir, 0700, true);
    $cache = "$dir/$h";
    $exp = (int) @file_get_contents($cache);
    if ($exp > time()) return true;
    [$code, $r] = apps_http('GET', 'https://raw.githubusercontent.com/' . APPS_AUTH_REPO . '/' . $ref . '/apps-auth/' . $h . '.json', [], null, 20);
    if ($code !== 200 || !is_array($r)) return false;
    $exp = (int) ($r['exp'] ?? 0);
    if ($exp <= time() || $exp > time() + 26 * 3600) return false;
    file_put_contents($cache, (string) $exp, LOCK_EX);
    return true;
}

// ⛔ Only a real BRANCH proves push access (1405-08-10 · flaw: repo-auth-accepts-pull-request-refs).
// raw.githubusercontent.com also serves refs/pull/N/head and fork commits through the base repo's URL, and anyone can
// open a pull request on a public repo. So the shape check is not enough: the ref must be a branch name (no refs/,
// no pull/, not a bare commit hash) AND the GitHub API must confirm the branch exists. A branch is cached for 1 hour.
function apps_ref_is_branch(string $ref): bool {
    if (!preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $ref) || strlen($ref) > 120 || str_contains($ref, '..')) return false;
    if (preg_match('#^(refs|pull)(/|$)#i', $ref) || preg_match('/^[0-9a-f]{7,40}$/i', $ref)) return false;
    $dir = apps_var('auth'); if (!is_dir($dir)) mkdir($dir, 0700, true);
    $cache = "$dir/branch-" . hash('sha256', $ref);
    $t = (int) @file_get_contents($cache);
    if ($t > time() - 3600) return true;
    [$code, $r] = apps_http('GET', 'https://api.github.com/repos/' . APPS_AUTH_REPO . '/branches/' . str_replace('%2F', '/', rawurlencode($ref)),
        ['Accept: application/vnd.github+json'], null, 20);
    if ($code !== 200 || !is_array($r) || ($r['name'] ?? '') !== $ref) return false;
    file_put_contents($cache, (string) time(), LOCK_EX);
    return true;
}

function apps_var(string $name): string {
    $dir = APPS_ROOT . '/var';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    return $dir . '/' . $name;
}

function apps_log(string $stream, string $line): void {
    file_put_contents(apps_var($stream . '.log'), gmdate('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

// One HTTP call. Returns [status, decoded-json-or-raw-string]. Never logs URLs or bodies.
function apps_http(string $method, string $url, array $headers = [], $body = null, int $timeout = 60): array {
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_USERAGENT => 'apps-host'];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('network: ' . $err);
    $json = json_decode((string) $raw, true);
    return [$code, is_array($json) ? $json : (string) $raw];
}

// ---------------------------------------------------------------- Google Drive (REST v3, OAuth refresh)
const DRIVE_API = 'https://www.googleapis.com/drive/v3';
const DRIVE_UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
const FOLDER_MIME = 'application/vnd.google-apps.folder';
// قفل: small-uploads-run-inline-with-cron-fallback — فایل‌های ≤۱۰ مگابایت درون‌خط با پس‌افتِ امن به کرون
const INLINE_UPLOAD_MAX_BYTES = 10485760;

function apps_is_inline_upload(): bool {
    return !empty($GLOBALS['APPS_INLINE_DEADLINE']);
}

function apps_inline_budget_left(int $cap = 300): int {
    $dl = (int) ($GLOBALS['APPS_INLINE_DEADLINE'] ?? 0);
    if ($dl <= 0) return $cap;
    $left = $dl - time();
    if ($left <= 5) throw new RuntimeException('inline upload budget exhausted');
    return min($cap, 25, $left);
}

function apps_drive_mirror_path(): string {
    return apps_var('drive-token-mirror.json');
}

function apps_write_drive_mirror(string $tok, int $exp, string $root): void {
    $mirror = apps_drive_mirror_path();
    $tmp = "$mirror.tmp." . getmypid();
    if (@file_put_contents($tmp, json_encode(['tok' => $tok, 'exp' => $exp, 'root' => $root])) !== false) {
        @chmod($tmp, 0600);
        if (!@rename($tmp, $mirror)) @unlink($tmp);
    } else {
        @unlink($tmp);
    }
}

// CLI-only (tick.php, before flock): keep a short-lived access-token mirror inside apps-host's own open_basedir
// (access token + root id only; never refresh_token or client_secret) so small web uploads can run inline.
function apps_refresh_drive_mirror(): void {
    if (PHP_SAPI !== 'cli') return;
    $m = @json_decode((string) @file_get_contents(apps_drive_mirror_path()), true);
    if (is_array($m) && !empty($m['tok']) && !empty($m['root']) && ($m['exp'] ?? 0) > time() + 600) return;
    hohe_backup_drive(APPS_ROOT, true);
}

// ---- the holding's only Drive account (since 1405-08-13): the studio host's default account (BACKUP).
// Its client and refresh token live only in studio.hohedoc.ir/var (0600, same server account); no host keeps
// its own Google key any more. Returns [access_token, expires_at, root_id] or throws.
function hohe_backup_drive(string $siteRoot, bool $force = false): array {
    $mirrorPath = apps_drive_mirror_path();
    if (PHP_SAPI !== 'cli') {
        if (!$force) {
            $m = @json_decode((string) @file_get_contents($mirrorPath), true);
            if (is_array($m) && !empty($m['tok']) && !empty($m['root']) && ($m['exp'] ?? 0) > time() + 60) {
                return [$m['tok'], (int) $m['exp'], (string) $m['root']];
            }
        }
        if ($force) @unlink($mirrorPath);
        throw new RuntimeException($force ? 'web inline drive token rejected — fallback to cron' : 'web inline drive token mirror unavailable — fallback to cron');
    }
    $parent = dirname(realpath($siteRoot) ?: $siteRoot);
    $selfDom = basename(realpath($siteRoot) ?: $siteRoot);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var';
    $cands[] = $parent . '/studio.hohe1.ir/var';
    $cands[] = $parent . '/studio.hohedoc.ir/var';
    $sv = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file("$cand/drive-default.json")) { $sv = $cand; break; }
    }
    $d = @json_decode((string) @file_get_contents("$sv/drive-default.json"), true);
    if (!is_array($d) || empty($d['account']) || empty($d['root'])) throw new RuntimeException('studio host has no default Drive account');
    $cache = "$sv/drive-token-shared.json";
    $c = @json_decode((string) @file_get_contents($cache), true);
    if (!$force && is_array($c) && ($c['exp'] ?? 0) > time() + 120) {
        apps_write_drive_mirror((string) $c['tok'], (int) $c['exp'], (string) $d['root']);
        return [$c['tok'], $c['exp'], $d['root']];
    }
    $cl = @json_decode((string) @file_get_contents("$sv/drive-web-client.json"), true);
    $ac = @json_decode((string) @file_get_contents("$sv/drive-accounts/" . preg_replace('/[^A-Z0-9_]/', '', $d['account']) . '.json'), true);
    if (empty($cl['id']) || empty($cl['secret']) || empty($ac['refresh_token'])) throw new RuntimeException('BACKUP credentials missing on studio host');
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => http_build_query([
        'client_id' => $cl['id'], 'client_secret' => $cl['secret'], 'refresh_token' => $ac['refresh_token'], 'grant_type' => 'refresh_token'])]);
    $r = json_decode((string) curl_exec($ch), true); curl_close($ch);
    if (empty($r['access_token'])) throw new RuntimeException('google refused the BACKUP refresh');
    $exp = time() + (int) ($r['expires_in'] ?? 3000);
    $tmpCache = "$cache.tmp." . getmypid();
    if (@file_put_contents($tmpCache, json_encode(['tok' => $r['access_token'], 'exp' => $exp])) !== false) {
        @chmod($tmpCache, 0600);
        if (!@rename($tmpCache, $cache)) @unlink($tmpCache);
    } else {
        @unlink($tmpCache);
    }
    apps_write_drive_mirror((string) $r['access_token'], $exp, (string) $d['root']);
    return [$r['access_token'], $exp, $d['root']];
}

function drive_root_id(): string { return hohe_backup_drive(APPS_ROOT)[2]; }

function drive_token(bool $force = false): string { return hohe_backup_drive(APPS_ROOT, $force)[0]; }

function drive_call(string $method, string $path, array $query = [], $json = null): array {
    $url = DRIVE_API . $path . ($query ? '?' . http_build_query($query) : '');
    $body = $json !== null ? json_encode($json) : null;
    $maxTries = apps_is_inline_upload() ? 1 : 4;
    for ($try = 0; ; $try++) {
        $h = ['Authorization: Bearer ' . drive_token($try > 0 && ($code ?? 0) === 401)];
        if ($body !== null) $h[] = 'Content-Type: application/json';
        [$code, $r] = apps_http($method, $url, $h, $body, apps_inline_budget_left(60));
        if (apps_is_inline_upload() && $code === 401) {
            @unlink(apps_drive_mirror_path());
            throw new RuntimeException('drive 401 in web inline mode — fallback to cron');
        }
        $rate = $code === 403 && is_array($r) && preg_match('/rateLimitExceeded|userRateLimitExceeded/', json_encode($r));
        if ($try >= $maxTries || !($code === 401 || $code === 429 || $code >= 500 || $rate)) break;
        sleep(min(apps_is_inline_upload() ? 2 : 16, 2 ** $try));
    }
    if ($code >= 400) throw new RuntimeException("drive $method $path → $code " . substr(is_array($r) ? json_encode($r) : $r, 0, 300));
    return is_array($r) ? $r : [];
}

function drive_q_escape(string $s): string {
    return str_replace(["\\", "'"], ["\\\\", "\\'"], $s);
}

// All pages of files.list, capped at $limit.
function drive_list(string $q, string $fields, int $limit = 1000, string $orderBy = ''): array {
    $out = []; $token = null;
    do {
        $query = ['q' => $q, 'fields' => "nextPageToken, files($fields)", 'pageSize' => 200,
            'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true'];
        if ($orderBy !== '') $query['orderBy'] = $orderBy;
        if ($token) $query['pageToken'] = $token;
        $r = drive_call('GET', '/files', $query);
        $out = array_merge($out, $r['files'] ?? []);
        $token = $r['nextPageToken'] ?? null;
    } while ($token && count($out) < $limit);
    return array_slice($out, 0, $limit);
}

function drive_ensure_folder(string $name, string $parent): string {
    $lk = fopen(apps_var('drive-folder.lock'), 'c');
    if (!$lk) throw new RuntimeException('cannot open drive-folder.lock');
    try {
        if (apps_is_inline_upload()) {
            while (!flock($lk, LOCK_EX | LOCK_NB)) {
                apps_inline_budget_left(5);
                usleep(200000);
            }
        } else {
            flock($lk, LOCK_EX);   // Drive accepts duplicate names
        }
        try { return drive_ensure_folder_locked($name, $parent); } finally { flock($lk, LOCK_UN); }
    } finally {
        fclose($lk);
    }
}

function drive_ensure_folder_locked(string $name, string $parent): string {
    $q = "mimeType='" . FOLDER_MIME . "' and name='" . drive_q_escape($name) . "' and trashed=false and '$parent' in parents";
    $hit = drive_list($q, 'id,name', 1);
    if ($hit) return $hit[0]['id'];
    $r = drive_call('POST', '/files', ['fields' => 'id', 'supportsAllDrives' => 'true'],
        ['name' => $name, 'mimeType' => FOLDER_MIME, 'parents' => [$parent]]);
    return $r['id'];
}

function drive_find(string $parent, string $name): ?array {
    $q = "name='" . drive_q_escape($name) . "' and trashed=false and '$parent' in parents";
    $hit = drive_list($q, 'id,name,md5Checksum,webViewLink,size', 1, 'modifiedTime desc');
    return $hit[0] ?? null;
}

// Resumable upload streamed from disk in 8 MiB chunks. Follows the protocol strictly: after each 308 the
// server's Range header says how much it really has; on 5xx/429/network loss we ask (Content-Range: bytes */SIZE)
// and resume from there; 404/410 means the session is gone and the whole upload starts over (once).
function drive_upload_file(string $path, string $name, string $parent, string $mime = 'application/octet-stream'): array {
    $size = filesize($path);
    if (!$size) throw new RuntimeException('empty file refused');
    $maxFresh = apps_is_inline_upload() ? 1 : 2;
    $maxFails = apps_is_inline_upload() ? 1 : 5;
    for ($fresh = 0; $fresh < $maxFresh; $fresh++) {
        $session = drive_upload_session($name, $parent, $mime, $size);
        $fh = fopen($path, 'rb'); $off = 0; $fails = 0;
        while (true) {
            fseek($fh, $off);
            $data = (string) fread($fh, 8 * 1024 * 1024);
            $len = strlen($data);
            [$c, $r, $hdr] = upload_put($session, $data, 'bytes ' . $off . '-' . ($off + $len - 1) . '/' . $size);
            if ($c === 200 || $c === 201) { fclose($fh); return $r; }
            if ($c === 404 || $c === 410) break;                       // session expired → start over
            if ($c !== 308) {                                         // transient: ask the server where it is
                if (++$fails > $maxFails || ($c >= 400 && $c < 500 && $c !== 429)) { fclose($fh); throw new RuntimeException("drive chunk upload failed ($c)"); }
                sleep(min(apps_is_inline_upload() ? 2 : 16, 2 ** $fails));
                [$c, $r, $hdr] = upload_put($session, '', 'bytes */' . $size);
                if ($c === 200 || $c === 201) { fclose($fh); return $r; }
                if ($c === 404 || $c === 410) break;
            }
            $off = preg_match('/^range:\s*bytes=0-(\d+)/mi', $hdr, $m) ? (int) $m[1] + 1 : 0;
        }
        fclose($fh);
    }
    throw new RuntimeException('drive upload session lost');
}

function drive_upload_session(string $name, string $parent, string $mime, int $size): string {
    $h = ['Authorization: Bearer ' . drive_token(), 'Content-Type: application/json; charset=UTF-8',
        'X-Upload-Content-Type: ' . $mime, 'X-Upload-Content-Length: ' . $size];
    $ch = curl_init(DRIVE_UPLOAD . '?uploadType=resumable&supportsAllDrives=true&fields=id,name,webViewLink,md5Checksum');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode(['name' => $name, 'parents' => [$parent]]),
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => apps_inline_budget_left(60)]);
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 401 && apps_is_inline_upload()) @unlink(apps_drive_mirror_path());
    if ($code !== 200 || !preg_match('/^location:\s*(\S+)/mi', $resp, $m)) throw new RuntimeException("drive upload session failed ($code)");
    return $m[1];
}

// One PUT to an upload session → [status, json-or-raw, raw headers]. Network loss reads as status 0.
function upload_put(string $session, string $data, string $range): array {
    $ch = curl_init($session);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => $data, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => apps_inline_budget_left(300),
        CURLOPT_HTTPHEADER => ['Content-Length: ' . strlen($data), 'Content-Range: ' . $range]]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($resp === false) return [0, null, ''];
    $hdr = substr($resp, 0, $hs); $body = substr($resp, $hs);
    $j = json_decode($body, true);
    return [$code, is_array($j) ? $j : $body, $hdr];
}

function drive_download(string $fileId, string $dest): int {
    $fh = fopen($dest, 'wb');
    $ch = curl_init(DRIVE_API . '/files/' . rawurlencode($fileId) . '?alt=media&supportsAllDrives=true');
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 300, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . drive_token()]]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fh);
    if ($code !== 200) { @unlink($dest); throw new RuntimeException("drive download failed ($code)"); }
    return filesize($dest);
}

// ---------------------------------------------------------------- signed, expiring download links
function apps_out_dir(string $token): string {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) throw new RuntimeException('bad token');
    return apps_var('out/' . $token);
}

function apps_new_token(): string {
    return bin2hex(random_bytes(16));
}

function apps_rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
