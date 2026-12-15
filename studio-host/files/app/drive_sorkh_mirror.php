<?php
// Server-side idempotent mirror: SORKH (full My Drive root) -> LILI/Mirror-Drive-Sorkh.
// Runs in resumable slices via tick.php (and optional inline step) using Google-side files.copy
// after granting LILI silent read-only (reader) access to SORKH's top-level items.
// SORKH content is never modified or deleted; all writes happen exclusively on LILI.
//
// Door jobs (run.php):
//   drive_sorkh_mirror_start   [dst_root=1-RP7SF0B8GlXo_x4UjTYgPDIwTlg_MJi] [restart=1]
//   drive_sorkh_mirror_status  [detail=1]
//   drive_sorkh_mirror_step    [budget=35]
//   drive_sorkh_mirror_policy  [enabled=1|0] [interval_sec=86400]
require_once __DIR__ . '/drive_migrate.php';

const DSM_STATE  = 'drive-sorkh-mirror.json';
const DSM_POLICY = 'drive-sorkh-mirror-policy.json';
const DSM_LOCK   = 'drive-sorkh-mirror.lock';
const DSM_DEFAULT_DST_ROOT = '1-RP7SF0B8GlXo_x4UjTYgPDIwTlg_MJi';
const DSM_PRIMARY_HOST = 'studio.hohedoc.ir';
const DSM_DEFAULT_INTERVAL_SEC = 21600;   // 6 hours on Primary (Bridge 1)
const DSM_FAILOVER_GRACE_SEC   = 7200;    // +2 hours (8h total) before Standby (Bridge 2) takes over
const DSM_LEASE_TTL_SEC        = 600;     // 10 min active-run lease so both bridges never write concurrently

function dsm_self_host(): string {
    $dir = strtolower(basename(realpath(STUDIO_ROOT) ?: STUDIO_ROOT));
    return in_array($dir, ['studio.hohedoc.ir', 'studio.hohe1.ir'], true) ? $dir : DSM_PRIMARY_HOST;
}

function dsm_is_primary(): bool {
    return dsm_self_host() === DSM_PRIMARY_HOST;
}

function dsm_shared_meta(string $dstRoot): array {
    $r = dsm_call('LILI', 'GET', '/files/' . rawurlencode($dstRoot), ['fields' => 'id,appProperties'], null, 30);
    return is_array($r['appProperties'] ?? null) ? $r['appProperties'] : [];
}

function dsm_shared_stamp(string $dstRoot, array $props): void {
    try {
        dsm_call('LILI', 'PATCH', '/files/' . rawurlencode($dstRoot), ['fields' => 'id'], ['appProperties' => $props], 30);
    } catch (Throwable $e) {
        studio_log('drive-sorkh-mirror', 'stamp warn: ' . substr($e->getMessage(), 0, 160));
    }
}

function dsm_load(): array {
    $s = @json_decode((string) @file_get_contents(studio_var(DSM_STATE)), true);
    return is_array($s) ? $s : [];
}

function dsm_save(array $s): void {
    $s['updated'] = gmdate('c');
    da_write(studio_var(DSM_STATE), $s);
}

// Cached token helper for any named account (SORKH or LILI).
function dsm_token(string $acc, bool $force = false): string {
    static $tok = [];
    if ($force || !isset($tok[$acc]) || $tok[$acc][1] < time() + 60) {
        $tok[$acc] = [da_token($acc), time() + 3000];
    }
    return $tok[$acc][0];
}

// Authenticated Drive v3 call for a specific account with retry/backoff.
function dsm_call(string $acc, string $method, string $path, array $query = [], $json = null, int $timeout = 120): array {
    $url = DRIVE_API . $path . ($query ? '?' . http_build_query($query) : '');
    $body = $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    for ($try = 0; ; $try++) {
        $h = ['Authorization: Bearer ' . dsm_token($acc, $try > 0 && ($code ?? 0) === 401)];
        if ($body !== null) $h[] = 'Content-Type: application/json; charset=UTF-8';
        [$code, $r] = studio_http($method, $url, $h, $body, $timeout);
        if ($code === 401 && $try === 0) continue;
        $rate = $code === 403 && is_array($r) && preg_match('/rateLimitExceeded|userRateLimitExceeded/', json_encode($r));
        if ($try >= 4 || !($code === 429 || $code >= 500 || $rate)) break;
        sleep(min(16, 2 ** $try));
    }
    if ($code >= 400) {
        throw new RuntimeException("$acc $method $path -> $code " . substr(is_array($r) ? json_encode($r) : (string) $r, 0, 300));
    }
    return is_array($r) ? $r : [];
}

// Copy files sequentially reusing a single curl handle (HTTP/2 keep-alive avoids per-file TLS handshakes).
function dsm_copy_batch(string $dstAcc, array $items): array {
    $tok = dsm_token($dstAcc);
    $ch = curl_init();
    $results = [];
    foreach ($items as $idx => $it) {
        $url = DRIVE_API . '/files/' . rawurlencode($it['id']) . '/copy?' . http_build_query([
            'fields' => 'id,size,md5Checksum',
            'supportsAllDrives' => 'true',
        ]);
        $appProps = ['mir_src' => $it['id']];
        if (!empty($it['md5'])) $appProps['mir_md5'] = $it['md5'];
        $payload = json_encode([
            'name' => $it['name'],
            'parents' => [$it['dst']],
            'appProperties' => $appProps,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $tok,
                'Content-Type: application/json; charset=UTF-8',
            ],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'studio-host-sorkh-mirror',
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $results[$idx] = ['code' => $code, 'data' => is_array($data) ? $data : (string) $raw, 'err' => $raw === false ? $err : ''];
    }
    curl_close($ch);
    return $results;
}

function dsm_summary(array $s): array {
    return [
        'stage'           => $s['stage'] ?? 'none',
        'source'          => $s['source'] ?? 'SORKH',
        'target'          => $s['target'] ?? 'LILI',
        'dst_root'        => $s['dst_root'] ?? '',
        'started'         => $s['started'] ?? '',
        'updated'         => $s['updated'] ?? '',
        'finished'        => $s['finished'] ?? '',
        'idx_queue_left'  => count($s['idx_queue'] ?? []),
        'queue_left'      => count($s['queue'] ?? []),
        'indexed_folders' => count($s['dst_folders'] ?? []),
        'indexed_files'   => count($s['dst_files'] ?? []),
        'folders_created' => $s['folders_created'] ?? 0,
        'folders_reused'  => $s['folders_reused'] ?? 0,
        'copied'          => $s['copied'] ?? 0,
        'updated_files'   => $s['updated_files'] ?? 0,
        'skipped'         => $s['skipped'] ?? 0,
        'bytes_copied'    => $s['bytes_copied'] ?? 0,
        'bytes_skipped'   => $s['bytes_skipped'] ?? 0,
        'md5_ok'          => $s['md5_ok'] ?? 0,
        'md5_bad'         => count($s['md5_bad'] ?? []),
        'errors'          => count($s['errors'] ?? []),
        'shortcuts'       => count($s['shortcuts'] ?? []),
        'top_items'       => count($s['top_items'] ?? []),
    ];
}

function job_drive_sorkh_mirror_start(array $a): array {
    $s = dsm_load();
    $stage = (string) ($s['stage'] ?? 'none');
    if (in_array($stage, ['indexing', 'copying'], true) && empty($a['restart'])) {
        return ['already' => true] + dsm_summary($s);
    }
    $dstRoot = trim((string) ($a['dst_root'] ?? ($s['dst_root'] ?? DSM_DEFAULT_DST_ROOT)));
    if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $dstRoot)) {
        throw new RuntimeException('invalid dst_root');
    }
    // Verify destination root exists on LILI and both tokens refresh cleanly.
    dsm_token('SORKH', true);
    $dstMeta = dsm_call('LILI', 'GET', "/files/$dstRoot", ['fields' => 'id,name,mimeType']);
    if (($dstMeta['mimeType'] ?? '') !== FOLDER_MIME) {
        throw new RuntimeException('dst_root is not a folder on LILI');
    }

    $state = [
        'stage'            => 'indexing',
        'source'           => 'SORKH',
        'target'           => 'LILI',
        'dst_root'         => $dstRoot,
        'started'          => gmdate('c'),
        'idx_queue'        => [$dstRoot],
        'dst_folders'      => [],
        'dst_folder_names' => [],
        'dst_files'        => [],
        'dst_file_names'   => [],
        'top_items'        => [],
        'queue'            => [],
        'folders_created'  => 0,
        'folders_reused'   => 0,
        'copied'           => 0,
        'updated_files'    => 0,
        'skipped'          => 0,
        'bytes_copied'     => 0,
        'bytes_skipped'    => 0,
        'md5_ok'           => 0,
        'md5_bad'          => [],
        'errors'           => [],
        'shortcuts'        => [],
    ];
    dsm_save($state);
    studio_log('drive-sorkh-mirror', "start -> LILI/$dstRoot");
    return dsm_summary($state);
}

function job_drive_sorkh_mirror_status(array $a): array {
    $s = dsm_load();
    $out = dsm_summary($s);
    if (!empty($a['detail'])) {
        $out['error_list']    = array_slice($s['errors'] ?? [], 0, 50);
        $out['md5_bad_list']  = array_slice($s['md5_bad'] ?? [], 0, 50);
        $out['shortcut_list'] = array_slice($s['shortcuts'] ?? [], 0, 50);
        $out['top_item_list'] = $s['top_items'] ?? [];
    }
    return $out;
}

function job_drive_sorkh_mirror_policy(array $a): array {
    $path = studio_var(DSM_POLICY);
    $cur = @json_decode((string) @file_get_contents($path), true);
    if (!is_array($cur)) {
        $cur = ['enabled' => false, 'interval_sec' => 86400, 'dst_root' => DSM_DEFAULT_DST_ROOT];
    }
    $changed = false;
    if (isset($a['enabled'])) {
        $cur['enabled'] = in_array(strtolower((string) $a['enabled']), ['1', 'true', 'yes', 'on'], true);
        $changed = true;
    }
    if (isset($a['interval_sec'])) {
        $cur['interval_sec'] = max(3600, min(604800, (int) $a['interval_sec']));
        $changed = true;
    }
    if (!empty($a['dst_root'])) {
        $r = trim((string) $a['dst_root']);
        if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $r)) throw new RuntimeException('invalid dst_root');
        $cur['dst_root'] = $r;
        $changed = true;
    }
    if ($changed) {
        $cur['updated'] = gmdate('c');
        da_write($path, $cur);
        studio_log('drive-sorkh-mirror', 'policy updated: ' . json_encode($cur));
    }
    return ['policy' => $cur, 'mirror' => dsm_summary(dsm_load())];
}

// Phase 1: index existing destination tree in LILI/Mirror-Drive-Sorkh (BFS).
function dsm_index_one(array &$s): bool {
    if (empty($s['idx_queue'])) return false;
    $fid = array_shift($s['idx_queue']);
    $page = null;
    do {
        $q = [
            'q'        => "'$fid' in parents and trashed=false",
            'pageSize' => 1000,
            'fields'   => 'nextPageToken,files(id,name,mimeType,md5Checksum,appProperties)',
        ];
        if ($page) $q['pageToken'] = $page;
        $r = dsm_call('LILI', 'GET', '/files', $q);
        foreach ($r['files'] ?? [] as $f) {
            $ap = is_array($f['appProperties'] ?? null) ? $f['appProperties'] : [];
            $srcId = (string) ($ap['mir_src'] ?? '');
            $nameKey = $fid . '/' . $f['name'];
            if (($f['mimeType'] ?? '') === FOLDER_MIME) {
                if ($srcId !== '') $s['dst_folders'][$srcId] = $f['id'];
                if (!isset($s['dst_folder_names'][$nameKey])) $s['dst_folder_names'][$nameKey] = $f['id'];
                $s['idx_queue'][] = $f['id'];
            } else {
                $md5 = (string) ($ap['mir_md5'] ?? ($f['md5Checksum'] ?? ''));
                if ($srcId !== '') {
                    $s['dst_files'][$srcId] = ['id' => $f['id'], 'md5' => $md5];
                }
                if (!isset($s['dst_file_names'][$nameKey])) {
                    $s['dst_file_names'][$nameKey] = ['id' => $f['id'], 'md5' => $md5];
                }
            }
        }
        $page = $r['nextPageToken'] ?? null;
    } while ($page);
    return true;
}

// Transition from indexing -> copying: list SORKH My Drive root, grant silent reader to LILI, seed queue.
function dsm_seed_from_sorkh_root(array &$s): void {
    $liliEmail = dm_account_email('LILI');
    $page = null;
    $top = [];
    do {
        $q = [
            'q'        => "'root' in parents and trashed=false",
            'pageSize' => 1000,
            'fields'   => 'nextPageToken,files(id,name,mimeType,size,md5Checksum)',
        ];
        if ($page) $q['pageToken'] = $page;
        $r = dsm_call('SORKH', 'GET', '/files', $q);
        foreach ($r['files'] ?? [] as $f) {
            // Grant silent read-only permission on each top-level item of SORKH so LILI can run Google-side files.copy.
            dsm_call('SORKH', 'POST', '/files/' . rawurlencode($f['id']) . '/permissions',
                ['sendNotificationEmail' => 'false', 'supportsAllDrives' => 'true', 'fields' => 'id'],
                ['type' => 'user', 'role' => 'reader', 'emailAddress' => $liliEmail]);
            $top[] = ['id' => $f['id'], 'name' => $f['name'], 'mimeType' => $f['mimeType']];
            $path = '/' . $f['name'];
            if ($f['mimeType'] === FOLDER_MIME) {
                $s['queue'][] = ['kind' => 'folder', 'id' => $f['id'], 'name' => $f['name'], 'dst' => $s['dst_root'], 'path' => $path];
            } elseif ($f['mimeType'] === DM_SHORTCUT) {
                $s['shortcuts'][] = ['id' => $f['id'], 'path' => $path];
            } else {
                $s['queue'][] = [
                    'kind' => 'file', 'id' => $f['id'], 'name' => $f['name'], 'dst' => $s['dst_root'],
                    'path' => $path, 'md5' => (string) ($f['md5Checksum'] ?? ''), 'size' => (int) ($f['size'] ?? 0),
                ];
            }
        }
        $page = $r['nextPageToken'] ?? null;
    } while ($page);
    $s['top_items'] = $top;
    $s['stage'] = 'copying';
    studio_log('drive-sorkh-mirror', 'indexed ' . count($s['dst_folders']) . ' folders / ' . count($s['dst_files']) . ' files; seeded ' . count($top) . ' top items');
}

// Process one non-file item (list or folder) OR a batch of up to 4 files.
function dsm_copy_step(array &$s): bool {
    if (empty($s['queue'])) return false;
    $head = $s['queue'][0];

    // Batch consecutive file items (skipping already-matched ones immediately, copying up to 12 per keep-alive batch).
    if ($head['kind'] === 'file') {
        $batch = [];
        while (!empty($s['queue']) && $s['queue'][0]['kind'] === 'file' && count($batch) < 12) {
            $it = array_shift($s['queue']);
            $existing = $s['dst_files'][$it['id']] ?? null;
            if (!$existing) {
                $nk = $it['dst'] . '/' . $it['name'];
                if (isset($s['dst_file_names'][$nk]) && $it['md5'] !== '' && $s['dst_file_names'][$nk]['md5'] === $it['md5']) {
                    $existing = $s['dst_file_names'][$nk];
                    $s['dst_files'][$it['id']] = $existing;
                }
            }
            if ($existing && $it['md5'] !== '' && $existing['md5'] === $it['md5']) {
                $s['skipped']++;
                $s['bytes_skipped'] += $it['size'];
                continue;
            }
            $it['_old_id'] = $existing['id'] ?? '';
            $batch[] = $it;
        }
        if (empty($batch)) return true;

        $res = dsm_copy_batch('LILI', $batch);
        $hadRate = false;
        foreach ($batch as $idx => $it) {
            $r = $res[$idx];
            $code = $r['code'];
            $data = $r['data'];
            $rate = $code === 403 && is_array($data) && preg_match('/rateLimitExceeded|userRateLimitExceeded/', json_encode($data));
            if ($code >= 200 && $code < 300 && is_array($data) && !empty($data['id'])) {
                $newId = (string) $data['id'];
                $newMd5 = (string) ($data['md5Checksum'] ?? $it['md5']);
                if ($it['md5'] !== '') {
                    if (($data['md5Checksum'] ?? '') === $it['md5']) $s['md5_ok']++;
                    else $s['md5_bad'][] = ['path' => $it['path'], 'old' => $it['id'], 'new' => $newId];
                }
                if (!empty($it['_old_id']) && $it['_old_id'] !== $newId) {
                    try { dsm_call('LILI', 'PATCH', '/files/' . rawurlencode($it['_old_id']), [], ['trashed' => true]); } catch (Throwable $e) {}
                    $s['updated_files']++;
                }
                $s['dst_files'][$it['id']] = ['id' => $newId, 'md5' => $newMd5];
                $s['copied']++;
                $s['bytes_copied'] += (int) ($data['size'] ?? $it['size']);
            } else {
                if ($code === 401) dsm_token('LILI', true);
                if ($code === 429 || $rate) $hadRate = true;
                $it['tries'] = ($it['tries'] ?? 0) + 1;
                unset($it['_old_id']);
                if ($it['tries'] < 4) {
                    $s['queue'][] = $it;
                } else {
                    $msg = $r['err'] ?: ("http $code " . substr(is_array($data) ? json_encode($data) : (string) $data, 0, 220));
                    $s['errors'][] = ['path' => $it['path'], 'id' => $it['id'], 'error' => $msg];
                }
            }
        }
        if ($hadRate) sleep(2);
        return true;
    }

    // Single list or folder item.
    $it = array_shift($s['queue']);
    try {
        if ($it['kind'] === 'list') {
            $page = null;
            do {
                $q = [
                    'q'        => "'" . $it['id'] . "' in parents and trashed=false",
                    'pageSize' => 1000,
                    'fields'   => 'nextPageToken,files(id,name,mimeType,size,md5Checksum)',
                ];
                if ($page) $q['pageToken'] = $page;
                $r = dsm_call('SORKH', 'GET', '/files', $q);
                foreach ($r['files'] ?? [] as $f) {
                    $path = $it['path'] . '/' . $f['name'];
                    if ($f['mimeType'] === FOLDER_MIME) {
                        $s['queue'][] = ['kind' => 'folder', 'id' => $f['id'], 'name' => $f['name'], 'dst' => $it['dst'], 'path' => $path];
                    } elseif ($f['mimeType'] === DM_SHORTCUT) {
                        $s['shortcuts'][] = ['id' => $f['id'], 'path' => $path];
                    } else {
                        $s['queue'][] = [
                            'kind' => 'file', 'id' => $f['id'], 'name' => $f['name'], 'dst' => $it['dst'],
                            'path' => $path, 'md5' => (string) ($f['md5Checksum'] ?? ''), 'size' => (int) ($f['size'] ?? 0),
                        ];
                    }
                }
                $page = $r['nextPageToken'] ?? null;
            } while ($page);
        } elseif ($it['kind'] === 'folder') {
            $dstId = $s['dst_folders'][$it['id']] ?? '';
            if ($dstId === '') {
                $nk = $it['dst'] . '/' . $it['name'];
                if (!empty($s['dst_folder_names'][$nk])) {
                    $dstId = $s['dst_folder_names'][$nk];
                    // Stamp mir_src on reused folder so future syncs match by ID.
                    try { dsm_call('LILI', 'PATCH', '/files/' . rawurlencode($dstId), ['fields' => 'id'], ['appProperties' => ['mir_src' => $it['id']]]); } catch (Throwable $e) {}
                    $s['dst_folders'][$it['id']] = $dstId;
                    $s['folders_reused']++;
                } else {
                    $d = dsm_call('LILI', 'POST', '/files', ['fields' => 'id'], [
                        'name' => $it['name'],
                        'mimeType' => FOLDER_MIME,
                        'parents' => [$it['dst']],
                        'appProperties' => ['mir_src' => $it['id']],
                    ]);
                    $dstId = (string) $d['id'];
                    $s['dst_folders'][$it['id']] = $dstId;
                    $s['dst_folder_names'][$nk] = $dstId;
                    $s['folders_created']++;
                }
            } else {
                $s['folders_reused']++;
            }
            $s['queue'][] = ['kind' => 'list', 'id' => $it['id'], 'dst' => $dstId, 'path' => $it['path']];
        }
    } catch (Throwable $e) {
        $it['tries'] = ($it['tries'] ?? 0) + 1;
        if ($it['tries'] < 4) $s['queue'][] = $it;
        else $s['errors'][] = ['path' => $it['path'], 'id' => $it['id'], 'error' => substr($e->getMessage(), 0, 260)];
    }
    return true;
}

// Run resumable mirror work for up to $budget seconds under an exclusive non-blocking lock.
function drive_sorkh_mirror_step(int $budget): array {
    $lock = fopen(studio_var(DSM_LOCK), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['locked' => true] + dsm_summary(dsm_load());
    }
    try {
        $s = dsm_load();
        $stage = (string) ($s['stage'] ?? 'none');
        if (!in_array($stage, ['indexing', 'copying'], true)) {
            return dsm_summary($s);
        }
        $t0 = time();
        $lastSave = $t0;
        $dstRoot = (string) ($s['dst_root'] ?? DSM_DEFAULT_DST_ROOT);
        if (($t0 - (int) ($s['_lease_stamped'] ?? 0)) >= 180) {
            dsm_shared_stamp($dstRoot, ['dsm_host' => dsm_self_host(), 'dsm_lease_at' => (string) $t0]);
            $s['_lease_stamped'] = $t0;
        }
        while (time() - $t0 < $budget) {
            if ($s['stage'] === 'indexing') {
                if (!dsm_index_one($s)) {
                    dsm_seed_from_sorkh_root($s);
                    dsm_save($s);
                    $lastSave = time();
                }
            } elseif ($s['stage'] === 'copying') {
                if (!dsm_copy_step($s)) {
                    $s['stage'] = 'done';
                    $s['finished'] = gmdate('c');
                    $nowTs = time();
                    unset($s['dst_folder_names'], $s['dst_file_names'], $s['_lease_stamped']);
                    dsm_shared_stamp($dstRoot, [
                        'dsm_host'     => dsm_self_host(),
                        'dsm_done_at'  => (string) $nowTs,
                        'dsm_lease_at' => '0',
                        'dsm_files'    => (string) (($s['copied'] ?? 0) + ($s['skipped'] ?? 0)),
                    ]);
                    dsm_save($s);
                    studio_log('drive-sorkh-mirror', 'DONE ' . json_encode(dsm_summary($s)));
                    break;
                }
            } else {
                break;
            }
            if (time() - $lastSave >= 5) {
                dsm_save($s);
                $lastSave = time();
            }
        }
        dsm_save($s);
        return dsm_summary($s);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function job_drive_sorkh_mirror_step(array $a): array {
    $budget = max(5, min(50, (int) ($a['budget'] ?? 35)));
    return drive_sorkh_mirror_step($budget);
}

// Called by tick.php on BOTH studio.hohedoc.ir (Primary) and studio.hohe1.ir (Standby).
// Uses shared appProperties on LILI/Mirror-Drive-Sorkh so only one bridge runs at a time,
// and Bridge 2 automatically takes over if Bridge 1 misses the 6h + 2h failover window.
function drive_sorkh_mirror_cron(): void {
    $pol = @json_decode((string) @file_get_contents(studio_var(DSM_POLICY)), true);
    if (!is_array($pol)) {
        // Default active-standby policy on both bridges (zero manual seeding required on Bridge 2).
        $pol = ['enabled' => true, 'interval_sec' => DSM_DEFAULT_INTERVAL_SEC, 'dst_root' => DSM_DEFAULT_DST_ROOT];
    }
    if (empty($pol['enabled'])) return;
    $s = dsm_load();
    $stage = (string) ($s['stage'] ?? 'none');
    if (in_array($stage, ['indexing', 'copying'], true)) return;

    // Poll shared Drive metadata at most once every 5 minutes to keep tick.php lightweight.
    $probeFile = studio_var('drive-sorkh-mirror-probe.json');
    $probe = @json_decode((string) @file_get_contents($probeFile), true);
    $now = time();
    if (is_array($probe) && ($now - (int) ($probe['at'] ?? 0)) < 300) return;

    $dstRoot = (string) ($pol['dst_root'] ?? DSM_DEFAULT_DST_ROOT);
    $interval = max(3600, (int) ($pol['interval_sec'] ?? DSM_DEFAULT_INTERVAL_SEC));
    $isPrimary = dsm_is_primary();
    $dueAfter = $isPrimary ? $interval : ($interval + DSM_FAILOVER_GRACE_SEC);

    $meta = dsm_shared_meta($dstRoot);
    $doneAt = (int) ($meta['dsm_done_at'] ?? 0);
    if ($doneAt <= 0 && $stage === 'done') {
        $doneAt = strtotime((string) ($s['finished'] ?? '')) ?: 0;
        if ($doneAt > 0) {
            dsm_shared_stamp($dstRoot, ['dsm_host' => dsm_self_host(), 'dsm_done_at' => (string) $doneAt, 'dsm_lease_at' => '0']);
        }
    }
    $leaseAt = (int) ($meta['dsm_lease_at'] ?? 0);
    $leaseHost = (string) ($meta['dsm_host'] ?? '');
    da_write($probeFile, ['at' => $now, 'host' => dsm_self_host(), 'primary' => $isPrimary, 'done_at' => $doneAt, 'lease_at' => $leaseAt, 'lease_host' => $leaseHost]);

    // Respect active lease held by the peer bridge.
    if ($leaseAt > 0 && ($now - $leaseAt) < DSM_LEASE_TTL_SEC && $leaseHost !== '' && $leaseHost !== dsm_self_host()) {
        return;
    }
    if ($doneAt > 0 && ($now - $doneAt) < $dueAfter) return;

    studio_log('drive-sorkh-mirror', ($isPrimary ? 'primary' : 'standby-takeover') . ' triggering incremental sync');
    dsm_shared_stamp($dstRoot, ['dsm_host' => dsm_self_host(), 'dsm_lease_at' => (string) $now]);
    job_drive_sorkh_mirror_start(['dst_root' => $dstRoot]);
}

// Walk an account tree fresh and return counts, total bytes, SHA-256 digest of sorted "relpath|md5|size", and sample MD5s.
function dsm_tree_census(string $acc, string $root): array {
    $lines = []; $folders = 0; $bytes = 0; $native = 0; $samples = [];
    $stack = [[$root, '']];
    while ($stack) {
        [$id, $rel] = array_pop($stack);
        $page = null;
        do {
            $q = [
                'q'        => "'$id' in parents and trashed=false",
                'pageSize' => 1000,
                'fields'   => 'nextPageToken,files(id,name,mimeType,size,md5Checksum)',
            ];
            if ($page) $q['pageToken'] = $page;
            $r = dsm_call($acc, 'GET', '/files', $q);
            foreach ($r['files'] ?? [] as $f) {
                $p = $rel . '/' . $f['name'];
                if ($f['mimeType'] === FOLDER_MIME) {
                    $folders++;
                    $stack[] = [$f['id'], $p];
                    continue;
                }
                if ($f['mimeType'] === DM_SHORTCUT) continue;
                $md5 = (string) ($f['md5Checksum'] ?? '');
                if ($md5 === '') $native++;
                $sz = (int) ($f['size'] ?? 0);
                $bytes += $sz;
                $lines[] = $p . '|' . ($md5 !== '' ? $md5 : $f['mimeType']) . '|' . $sz;
            }
            $page = $r['nextPageToken'] ?? null;
        } while ($page);
    }
    sort($lines, SORT_STRING);
    $n = count($lines);
    if ($n > 0) {
        foreach ([0, intdiv($n, 4), intdiv($n, 2), intdiv(3 * $n, 4), $n - 1] as $i) {
            $samples[$i] = $lines[$i];
        }
    }
    return [
        'folders'     => $folders,
        'files'       => $n,
        'native_docs' => $native,
        'bytes'       => $bytes,
        'digest'      => hash('sha256', implode("\n", $lines)),
        'samples'     => array_values(array_unique($samples)),
    ];
}

function job_drive_sorkh_mirror_verify(array $a): array {
    $s = dsm_load();
    $dstRoot = trim((string) ($a['dst_root'] ?? ($s['dst_root'] ?? DSM_DEFAULT_DST_ROOT)));
    $src = dsm_tree_census('SORKH', 'root');
    $dst = dsm_tree_census('LILI', $dstRoot);
    return [
        'match'       => ($src['folders'] === $dst['folders'] && $src['files'] === $dst['files'] && $src['bytes'] === $dst['bytes'] && $src['digest'] === $dst['digest']),
        'digest_eq'   => ($src['digest'] === $dst['digest']),
        'src'         => $src,
        'dst'         => $dst,
    ];
}

