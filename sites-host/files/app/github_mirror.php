<?php
// Zero-AI, dual-bridge active-standby GitHub mirror -> LILI / Mirror-GitHub (1I_i4rbOHKHJDVuiwU8vrUJSbGiu9ndt0).
// Runs in a background process (--bg-github-mirror) from tick.php under its own lock (github-mirror.lock).
//
// Strategy (4-specialist council, 1405-09-25):
//   - Bridge 1 (sites.hohedoc.ir, Primary): checks every 6 hours (21600s); uploads ONLY repos whose pushed_at changed.
//   - Bridge 2 (sites.hohe1.ir, Standby): watches shared appProperties on LILI/Mirror-GitHub; takes over automatically
//     if Bridge 1 misses the 6h + 2h (8h) freshness window and no active peer lease (<15 min) exists.
//   - Full git history via `git clone --mirror` + `git bundle create --all` (falls back to GitHub tarball if git CLI is absent).
//   - Verifies Google Drive md5Checksum == local md5 on every uploaded file.
require_once __DIR__ . '/mysites.php';

const GHM_FOLDER_ID         = '1I_i4rbOHKHJDVuiwU8vrUJSbGiu9ndt0';
const GHM_INTERVAL_SEC      = 21600;  // 6 hours on Primary (Bridge 1)
const GHM_FAILOVER_GRACE    = 7200;   // +2 hours (8h total) before Standby (Bridge 2) takes over
const GHM_LEASE_TTL_SEC     = 900;    // 15 min active-run lease
const GHM_PROBE_MIN_SEC     = 300;    // check shared Drive metadata at most every 5 min
const GHM_CHUNK_BYTES       = 8 * 1024 * 1024;

function ghm_shared_meta(): array {
    [$c, $raw] = mys_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode(GHM_FOLDER_ID) . '?fields=id,appProperties', null, [], 30);
    if ($c !== 200) throw new RuntimeException("ghm meta HTTP $c");
    $j = json_decode($raw, true);
    return is_array($j['appProperties'] ?? null) ? $j['appProperties'] : [];
}

function ghm_shared_stamp(array $props): void {
    try {
        mys_drive('PATCH', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode(GHM_FOLDER_ID) . '?fields=id',
            json_encode(['appProperties' => $props]), ['Content-Type: application/json'], 30);
    } catch (Throwable $e) {
        dh_log('ghm stamp warn: ' . substr($e->getMessage(), 0, 140));
    }
}

function ghm_list_drive_bundles(): array {
    $q = "'" . GHM_FOLDER_ID . "' in parents and trashed=false";
    $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
        'q'        => $q,
        'pageSize' => 200,
        'fields'   => 'files(id,name,size,md5Checksum,modifiedTime,appProperties)',
    ]);
    [$c, $raw] = mys_drive('GET', $url, null, [], 60);
    if ($c !== 200) throw new RuntimeException("ghm list HTTP $c");
    $out = [];
    foreach (json_decode($raw, true)['files'] ?? [] as $f) {
        $out[(string) $f['name']] = $f;
    }
    return $out;
}

const GHM_KNOWN_REPOS = [
    'Agent-Project-Backup',
    'Application-Backup',
    'stylistcrm',
    'Agent-Compute-Public',
    'bridge',
    'Gemini-Agent-Backup',
    'Grok-Agent-Backup',
    'ChatGPT-Agent-Backup',
    'Claude-Project-Backup',
    'stylistdirectory',
    'Elina-Color-Center',
    'gold-garden-tales',
];

function ghm_list_github_repos(string $tok): array {
    $hdrs = [
        'Authorization: Bearer ' . $tok,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    $repos = [];
    // Try /user/repos first (discovers future repos automatically when token allows it).
    [$c0, $raw0] = dh_http('GET', 'https://api.github.com/user/repos?per_page=100&sort=pushed', $hdrs, null, 30);
    if ($c0 === 200) {
        $arr = json_decode((string) $raw0, true);
        if (is_array($arr)) {
            foreach ($arr as $r) {
                if (!empty($r['name']) && !empty($r['full_name'])) {
                    $repos[$r['name']] = [
                        'name'           => (string) $r['name'],
                        'full_name'      => (string) $r['full_name'],
                        'pushed_at'      => (string) ($r['pushed_at'] ?? ''),
                        'default_branch' => (string) ($r['default_branch'] ?? 'main'),
                        'size_kb'        => (int) ($r['size'] ?? 0),
                    ];
                }
            }
        }
    }
    // Always ensure every known holding repo (including private `bridge`) is checked via /repos/{owner}/{repo}.
    $owner = function_exists('hv_owner') ? hv_owner(DH_ROOT) : '';
    if ($owner !== '') {
        foreach (GHM_KNOWN_REPOS as $name) {
            if (isset($repos[$name])) continue;
            [$c, $raw] = dh_http('GET', 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($name), $hdrs, null, 30);
            if ($c === 200) {
                $r = json_decode((string) $raw, true);
                if (is_array($r) && !empty($r['full_name'])) {
                    $repos[$name] = [
                        'name'           => (string) $r['name'],
                        'full_name'      => (string) $r['full_name'],
                        'pushed_at'      => (string) ($r['pushed_at'] ?? ''),
                        'default_branch' => (string) ($r['default_branch'] ?? 'main'),
                        'size_kb'        => (int) ($r['size'] ?? 0),
                    ];
                }
            }
        }
    }
    if (empty($repos)) throw new RuntimeException("github repos HTTP $c0 and direct repo queries empty");
    return array_values($repos);
}

function ghm_find_git(): string {
    $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    if (!function_exists('exec') || in_array('exec', $disabled, true)) return '';
    foreach (['/usr/bin/git', '/usr/local/bin/git', '/bin/git'] as $p) {
        if (@is_executable($p)) return $p;
    }
    $out = []; $rc = 1;
    @exec('command -v git 2>/dev/null', $out, $rc);
    return ($rc === 0 && !empty($out[0]) && @is_executable(trim($out[0]))) ? trim($out[0]) : '';
}

function ghm_rmdir_rf(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir() && !$item->isLink()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}

// Resumable upload (create or update) into LILI/Mirror-GitHub with appProperties and md5 verification.
function ghm_upload_resumable(string $localPath, string $name, ?string $existingId, array $ap): array {
    $size = filesize($localPath);
    $tok = mys_drive_token();
    $method = $existingId ? 'PATCH' : 'POST';
    $initUrl = 'https://www.googleapis.com/upload/drive/v3/files'
        . ($existingId ? '/' . rawurlencode($existingId) : '')
        . '?uploadType=resumable&fields=id,name,size,md5Checksum,modifiedTime';
    $meta = $existingId
        ? ['name' => $name, 'appProperties' => $ap]
        : ['name' => $name, 'parents' => [GHM_FOLDER_ID], 'appProperties' => $ap];

    $loc = '';
    $ch = curl_init($initUrl);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_POSTFIELDS     => json_encode($meta, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer $tok",
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Type: application/octet-stream',
            "X-Upload-Content-Length: $size",
        ],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$loc) {
            if (stripos($l, 'location:') === 0) $loc = trim(substr($l, 9));
            return strlen($l);
        },
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || $loc === '') throw new RuntimeException("ghm resumable start HTTP $code");

    $fh = fopen($localPath, 'rb');
    $off = 0; $res = null;
    while ($off < $size || $size === 0) {
        $buf = (string) fread($fh, GHM_CHUNK_BYTES);
        $end = $off + strlen($buf) - 1;
        $range = $size === 0 ? 'bytes */0' : "bytes $off-$end/$size";
        [$c, $raw] = dh_http('PUT', $loc, ["Content-Range: $range"], $buf, 300);
        if ($c === 200 || $c === 201) { $res = json_decode((string) $raw, true); break; }
        if ($c !== 308) { fclose($fh); throw new RuntimeException("ghm chunk HTTP $c"); }
        $off = $end + 1;
    }
    fclose($fh);
    if (!is_array($res) || empty($res['id'])) throw new RuntimeException('ghm upload ended without file id');
    return $res;
}

function dh_github_mirror(): void {
    $lock = fopen(dh_var('github-mirror.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    try {
        $now = time();
        $probeFile = dh_var('github-mirror-probe.json');
        $probe = @json_decode((string) @file_get_contents($probeFile), true);
        if (is_array($probe) && ($now - (int) ($probe['at'] ?? 0)) < GHM_PROBE_MIN_SEC) return;

        $selfHost = mys_self_host() ?: MYS_PRIMARY_HOST;
        $isPrimary = mys_is_primary_writer($selfHost);
        $dueAfter = $isPrimary ? GHM_INTERVAL_SEC : (GHM_INTERVAL_SEC + GHM_FAILOVER_GRACE);

        $meta = ghm_shared_meta();
        $doneAt = (int) ($meta['ghm_done_at'] ?? 0);
        $leaseAt = (int) ($meta['ghm_lease_at'] ?? 0);
        $leaseHost = (string) ($meta['ghm_host'] ?? '');
        @file_put_contents($probeFile, json_encode([
            'at' => $now, 'host' => $selfHost, 'primary' => $isPrimary,
            'done_at' => $doneAt, 'lease_at' => $leaseAt, 'lease_host' => $leaseHost,
        ]));

        if ($leaseAt > 0 && ($now - $leaseAt) < GHM_LEASE_TTL_SEC && $leaseHost !== '' && $leaseHost !== $selfHost) {
            return;
        }
        if ($doneAt > 0 && ($now - $doneAt) < $dueAfter) return;

        $ghTok = trim((string) dh_secret('GITHUB_TOKEN'));
        if ($ghTok === '') throw new RuntimeException('GITHUB_TOKEN missing');

        ghm_shared_stamp(['ghm_host' => $selfHost, 'ghm_lease_at' => (string) $now]);

        $repos = ghm_list_github_repos($ghTok);
        $existing = ghm_list_drive_bundles();
        $gitBin = ghm_find_git();
        $tmpBase = dh_var('ghm-tmp-' . getmypid());
        if (!is_dir($tmpBase)) @mkdir($tmpBase, 0700, true);

        $updated = 0; $skipped = 0; $errors = []; $modeUsed = $gitBin !== '' ? 'git-bundle' : 'tarball';

        foreach ($repos as $repo) {
            $name = $repo['name'];
            $pushedAt = $repo['pushed_at'];
            $pushedTs = strtotime($pushedAt) ?: 0;
            $bname = $gitBin !== '' ? ($name . '.bundle') : ($name . '.tar.gz');
            $ex = $existing[$bname] ?? ($existing[$name . '.bundle'] ?? null);

            // Change-detection: skip repos with zero new commits since last verified mirror.
            if ($ex) {
                $ap = is_array($ex['appProperties'] ?? null) ? $ex['appProperties'] : [];
                $exPushed = (string) ($ap['ghm_pushed_at'] ?? '');
                $exModTs = strtotime((string) ($ex['modifiedTime'] ?? '')) ?: 0;
                if (($exPushed !== '' && $exPushed === $pushedAt) || ($exPushed === '' && $pushedTs > 0 && $exModTs >= $pushedTs)) {
                    if ($exPushed === '' && $pushedAt !== '') {
                        try {
                            mys_drive('PATCH', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($ex['id']) . '?fields=id',
                                json_encode(['appProperties' => ['ghm_repo' => $name, 'ghm_pushed_at' => $pushedAt, 'ghm_host' => $selfHost]]),
                                ['Content-Type: application/json'], 30);
                        } catch (Throwable $e) {}
                    }
                    $skipped++;
                    continue;
                }
            }

            $outFile = $tmpBase . '/' . $bname;
            $bareDir = $tmpBase . '/' . $name . '.git';
            try {
                if ($gitBin !== '') {
                    $cloneUrl = 'https://x-access-token:' . rawurlencode($ghTok) . '@github.com/' . $repo['full_name'] . '.git';
                    $out1 = []; $rc1 = 1;
                    @exec(escapeshellarg($gitBin) . ' clone --quiet --mirror ' . escapeshellarg($cloneUrl) . ' ' . escapeshellarg($bareDir) . ' 2>&1', $out1, $rc1);
                    if ($rc1 !== 0) throw new RuntimeException('git clone failed rc=' . $rc1);
                    $out2 = []; $rc2 = 1;
                    @exec(escapeshellarg($gitBin) . ' -C ' . escapeshellarg($bareDir) . ' bundle create ' . escapeshellarg($outFile) . ' --all 2>&1', $out2, $rc2);
                    if ($rc2 !== 0 || !is_file($outFile)) throw new RuntimeException('git bundle failed rc=' . $rc2);
                } else {
                    $tarUrl = 'https://api.github.com/repos/' . $repo['full_name'] . '/tarball/' . rawurlencode($repo['default_branch']);
                    $fp = fopen($outFile, 'wb');
                    $ch = curl_init($tarUrl);
                    curl_setopt_array($ch, [
                        CURLOPT_FILE           => $fp,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_MAXREDIRS      => 5,
                        CURLOPT_TIMEOUT        => 300,
                        CURLOPT_USERAGENT      => 'sites-host-ghm',
                        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $ghTok, 'Accept: application/vnd.github+json'],
                    ]);
                    curl_exec($ch);
                    $hc = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    fclose($fp);
                    if ($hc !== 200 || !is_file($outFile) || filesize($outFile) === 0) throw new RuntimeException("tarball HTTP $hc");
                }

                $localMd5 = md5_file($outFile);
                $ap = ['ghm_repo' => $name, 'ghm_pushed_at' => $pushedAt, 'ghm_host' => $selfHost, 'ghm_mode' => $modeUsed];
                $res = ghm_upload_resumable($outFile, $bname, $ex['id'] ?? null, $ap);
                if (!empty($res['md5Checksum']) && $res['md5Checksum'] !== $localMd5) {
                    throw new RuntimeException('md5 mismatch after upload');
                }
                $updated++;
                ghm_shared_stamp(['ghm_host' => $selfHost, 'ghm_lease_at' => (string) time()]);
            } catch (Throwable $e) {
                $errors[] = $name . ': ' . substr($e->getMessage(), 0, 140);
            } finally {
                ghm_rmdir_rf($bareDir);
                @unlink($outFile);
            }
        }
        ghm_rmdir_rf($tmpBase);

        $doneTs = time();
        $ok = empty($errors);
        if ($ok) {
            ghm_shared_stamp([
                'ghm_host'     => $selfHost,
                'ghm_done_at'  => (string) $doneTs,
                'ghm_lease_at' => '0',
                'ghm_repos'    => (string) count($repos),
            ]);
        } else {
            ghm_shared_stamp(['ghm_host' => $selfHost, 'ghm_lease_at' => '0']);
        }
        dh_state_set('github_mirror', [
            'ok'               => $ok,
            'utc'              => gmdate('c', $doneTs),
            'host'             => $selfHost,
            'standby_takeover' => !$isPrimary,
            'mode'             => $modeUsed,
            'interval_sec'     => GHM_INTERVAL_SEC,
            'repos_total'      => count($repos),
            'updated'          => $updated,
            'skipped'          => $skipped,
            'errors'           => array_slice($errors, 0, 10),
        ]);
        if ($ok) dh_state_set('github_mirror_error', null);
        dh_log("github_mirror ok=" . ($ok ? '1' : '0') . " total=" . count($repos) . " upd=$updated skip=$skipped mode=$modeUsed");
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
