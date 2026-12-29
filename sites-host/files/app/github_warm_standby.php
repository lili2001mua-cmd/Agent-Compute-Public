<?php
// Zero-AI, dual-bridge warm-standby GitHub mirror: LILI / Mirror-GitHub -> Standby GitHub Account.
// Runs in a background process (--bg-github-warm-standby) from tick.php under its own lock.
//
// Security & Anti-Corruption Design (4 mandatory locks, 1405-09-29):
//   1. Indirect Air-Gapped Source: reads verified .bundle files from LILI / Mirror-GitHub (Drive),
//      NEVER forks or clones directly from the primary GitHub account (zero direct GitHub link).
//      Refuses to run if standby owner == primary owner.
//   2. Anti-Corruption (Additive / No-Force / No-Delete + Safety Delay):
//      - Waits min_delay_sec (default 6h) after a bundle lands on LILI before pushing to standby.
//      - Runs `git bundle verify` before touching standby.
//      - Pushes ONLY with `--no-force` (never `--mirror`, never `--force`, never `--prune`, never deletes repos).
//      - If a branch diverges (non-fast-forward), the standby branch is NEVER overwritten; the incoming
//        tip is quarantined under `refs/heads/quarantine/<branch>-<YYYYMMDD>` and reported.
//   3. Actions Hard-Disabled on Standby:
//      Every created or synced standby repo gets `PUT /repos/{owner}/{repo}/actions/permissions`
//      with `{"enabled": false}` so zero workflows ever double-fire on the warm standby account.
//   4. Private-by-Default & Vault-Only Config:
//      Config lives ONLY in `holding-vault/gh-standby.json` (synced 3-way inside encrypted HBV1 capsule
//      by unified_capsule.php; zero secrets or account names in git). New standby repos are created
//      `private: true` unless explicitly listed in `public_repos`.
require_once __DIR__ . '/github_mirror.php';

const GWS_DEFAULT_INTERVAL_SEC  = 43200; // 12 hours on Primary bridge
const GWS_FAILOVER_GRACE_SEC    = 7200;  // +2 hours before Standby bridge takes over
const GWS_LEASE_TTL_SEC         = 900;   // 15 min active-run lease
const GWS_PROBE_MIN_SEC         = 300;   // probe shared Drive metadata at most every 5 min
const GWS_DEFAULT_MIN_DELAY_SEC = 21600; // 6 hours quarantine delay after LILI upload

/** Locate and parse holding-vault/gh-standby.json (returns disabled stub when absent). */
function gws_load_config(?string $vaultDir = null): array {
    if ($vaultDir === null) {
        if (function_exists('hv_vault_dir')) {
            $vaultDir = hv_vault_dir(DH_ROOT) ?? '';
        } elseif (function_exists('hv_find_vault_dir')) {
            $vaultDir = hv_find_vault_dir(DH_ROOT) ?? '';
        } else {
            $vaultDir = '';
        }
    }
    $path = ($vaultDir !== '' ? rtrim($vaultDir, '/') . '/gh-standby.json' : '');
    if ($path === '' || !is_file($path)) {
        return ['enabled' => false, 'reason' => 'not_configured', 'vault_dir' => $vaultDir];
    }
    $raw = @file_get_contents($path);
    $cfg = is_string($raw) ? @json_decode($raw, true) : null;
    if (!is_array($cfg)) {
        return ['enabled' => false, 'reason' => 'invalid_json', 'vault_dir' => $vaultDir];
    }
    $enabled = !empty($cfg['enabled']);
    $owner = trim((string) ($cfg['owner'] ?? ''));
    if ($enabled && (!function_exists('hv_owner_valid') ? !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner) : !hv_owner_valid($owner))) {
        return ['enabled' => false, 'reason' => 'invalid_owner', 'vault_dir' => $vaultDir];
    }
    $authMode = strtolower(trim((string) ($cfg['auth_mode'] ?? 'app')));
    if (!in_array($authMode, ['app', 'token'], true)) $authMode = 'app';
    $publicRepos = [];
    if (is_array($cfg['public_repos'] ?? null)) {
        foreach ($cfg['public_repos'] as $r) {
            if (is_string($r) && trim($r) !== '') $publicRepos[] = trim($r);
        }
    }
    return [
        'enabled'               => $enabled,
        'owner'                 => $owner,
        'auth_mode'             => $authMode,
        'app_id'                => trim((string) ($cfg['app_id'] ?? '')),
        'installation_id'       => trim((string) ($cfg['installation_id'] ?? '')),
        'pem_file'              => basename(trim((string) ($cfg['pem_file'] ?? 'gh-standby.pem'))),
        'token'                 => trim((string) ($cfg['token'] ?? '')),
        'interval_sec'          => max(1800, (int) ($cfg['interval_sec'] ?? GWS_DEFAULT_INTERVAL_SEC)),
        'min_delay_sec'         => max(0, (int) ($cfg['min_delay_sec'] ?? GWS_DEFAULT_MIN_DELAY_SEC)),
        'public_repos'          => $publicRepos,
        'force_disable_actions' => array_key_exists('force_disable_actions', $cfg) ? (bool) $cfg['force_disable_actions'] : true,
        'vault_dir'             => $vaultDir,
    ];
}

/** Guard: standby account must NEVER equal the active primary GitHub account. */
function gws_assert_distinct_owner(string $standbyOwner, string $primaryOwner): void {
    $s = strtolower(trim($standbyOwner));
    $p = strtolower(trim($primaryOwner));
    if ($s === '') throw new RuntimeException('standby_owner_empty');
    if ($p !== '' && $s === $p) {
        throw new RuntimeException('standby_owner_equals_primary');
    }
}

/** Mint or retrieve standby GitHub token (supports isolated GitHub App or vault-stored token). */
function gws_resolve_token(array $cfg, ?callable $mintFn = null, ?int $now = null): string {
    $mode = (string) ($cfg['auth_mode'] ?? 'app');
    if ($mode === 'token') {
        $tok = trim((string) ($cfg['token'] ?? ''));
        if ($tok === '') throw new RuntimeException('standby_token_missing');
        return $tok;
    }
    $vaultDir = (string) ($cfg['vault_dir'] ?? '');
    $appId = trim((string) ($cfg['app_id'] ?? ''));
    $instId = trim((string) ($cfg['installation_id'] ?? ''));
    if ($appId === '' || $instId === '') throw new RuntimeException('standby_app_cfg_incomplete');

    $pemName = (string) ($cfg['pem_file'] ?? 'gh-standby.pem');
    $pemPath = rtrim($vaultDir, '/') . '/' . $pemName;
    if (!is_file($pemPath)) {
        // Optional fallback to holding app PEM when same GitHub App is installed on standby
        $fallback = rtrim($vaultDir, '/') . '/gh-app.pem';
        if (is_file($fallback)) $pemPath = $fallback;
    }
    if (!is_file($pemPath)) throw new RuntimeException('standby_pem_missing');
    $pem = (string) @file_get_contents($pemPath);
    $jwt = hv_app_jwt($appId, $pem, $now);
    if ($jwt === null) throw new RuntimeException('standby_jwt_failed');

    $mintFn = $mintFn ?? 'hv_app_mint_http';
    $res = $mintFn($jwt, $instId);
    $tok = trim((string) ($res['token'] ?? ''));
    if (($res['http'] ?? 0) !== 201 || $tok === '') {
        throw new RuntimeException('standby_app_mint_http_' . (int) ($res['http'] ?? 0));
    }
    return $tok;
}

/** GitHub REST API helper for standby operations (never logs token). */
function gws_gh_api(string $method, string $path, string $token, ?array $payload = null): array {
    $url = 'https://api.github.com' . $path;
    $hdrs = [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: holding-warm-standby/1.0',
    ];
    $body = null;
    if ($payload !== null) {
        $hdrs[] = 'Content-Type: application/json';
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
    [$code, $raw] = dh_http($method, $url, $hdrs, $body, 30);
    $json = is_string($raw) ? @json_decode($raw, true) : null;
    return ['http' => (int) $code, 'json' => is_array($json) ? $json : null, 'raw' => (string) $raw];
}

/** Ensure repository exists on standby (private by default) and enforce GitHub Actions disabled. */
function gws_ensure_repo_and_disable_actions(
    string $owner,
    string $repoName,
    string $token,
    array $publicRepos,
    bool $forceDisableActions,
    ?callable $apiFn = null
): array {
    $api = $apiFn ?? 'gws_gh_api';
    $isPublic = in_array($repoName, $publicRepos, true);
    $created = false;

    $get = $api('GET', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repoName), $token, null);
    if (($get['http'] ?? 0) === 404) {
        $cr = $api('POST', '/user/repos', $token, [
            'name'        => $repoName,
            'private'     => !$isPublic,
            'auto_init'   => false,
            'has_issues'  => false,
            'has_wiki'    => false,
            'description' => 'Warm standby mirror (Actions disabled)',
        ]);
        if (!in_array((int) ($cr['http'] ?? 0), [200, 201], true)) {
            throw new RuntimeException('standby_create_repo_http_' . (int) ($cr['http'] ?? 0));
        }
        $created = true;
    } elseif (($get['http'] ?? 0) !== 200) {
        throw new RuntimeException('standby_get_repo_http_' . (int) ($get['http'] ?? 0));
    }

    $actionsDisabled = false;
    if ($forceDisableActions) {
        $act = $api('PUT', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repoName) . '/actions/permissions', $token, [
            'enabled' => false,
        ]);
        if (!in_array((int) ($act['http'] ?? 0), [200, 204], true)) {
            throw new RuntimeException('standby_disable_actions_http_' . (int) ($act['http'] ?? 0));
        }
        $actionsDisabled = true;
    }

    return ['created' => $created, 'private' => !$isPublic, 'actions_disabled' => $actionsDisabled];
}

/** Download a .bundle file from LILI / Mirror-GitHub and verify its md5Checksum. */
function gws_download_drive_bundle(string $fileId, string $destPath, string $expectedMd5 = ''): void {
    $tok = mys_drive_token();
    $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media';
    $fp = fopen($destPath, 'wb');
    if (!$fp) throw new RuntimeException('cannot_open_bundle_dest');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_USERAGENT      => 'sites-host-gws',
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $tok],
    ]);
    curl_exec($ch);
    $hc = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);
    if ($hc !== 200 || !is_file($destPath) || filesize($destPath) === 0) {
        @unlink($destPath);
        throw new RuntimeException("drive_download_http_$hc");
    }
    if ($expectedMd5 !== '') {
        $actual = md5_file($destPath);
        if ($actual !== $expectedMd5) {
            @unlink($destPath);
            throw new RuntimeException('bundle_md5_mismatch');
        }
    }
}

/** Sanitize any auth token or basic header before recording error strings. */
function gws_sanitize_err(string $s, string $token = ''): string {
    if ($token !== '') {
        $s = str_replace($token, '[REDACTED]', $s);
        $b64 = base64_encode('x-access-token:' . $token);
        $s = str_replace($b64, '[REDACTED]', $s);
    }
    $s = preg_replace('/(gh[spou]_|github_pat_)[A-Za-z0-9_.\-]+/', '[REDACTED]', $s);
    return substr(trim((string) $s), 0, 180);
}

/**
 * Push a verified .bundle to standby repository with strict anti-corruption guarantees:
 *   - Verifies bundle integrity (`git bundle verify`) before pushing.
 *   - Pushes each branch and tag with `--no-force` (never `--force`, never `--mirror`, never `--prune`).
 *   - If a branch rejects as non-fast-forward, the standby branch is preserved untouched and the
 *     incoming ref is safely stored under `refs/heads/quarantine/<branch>-<YYYYMMDD>`.
 */
function gws_push_bundle_safe(
    string $bundlePath,
    string $remoteUrl,
    string $token,
    string $workDir,
    string $gitBin = '',
    ?int $now = null
): array {
    $git = $gitBin !== '' ? $gitBin : ghm_find_git();
    if ($git === '') throw new RuntimeException('git_cli_unavailable');
    if (!is_file($bundlePath) || filesize($bundlePath) === 0) throw new RuntimeException('bundle_missing');

    $now = $now ?? time();
    $dateTag = gmdate('Ymd', $now);
    $bareDir = rtrim($workDir, '/') . '/gws-' . bin2hex(random_bytes(4)) . '.git';
    $authArgs = '';
    if ($token !== '' && preg_match('#^https?://#i', $remoteUrl)) {
        $b64 = base64_encode('x-access-token:' . $token);
        $authArgs = ' -c ' . escapeshellarg('http.extraheader=Authorization: Basic ' . $b64);
    }

    try {
        // 1) Clone bare from bundle (also validates pack/objects)
        $out1 = []; $rc1 = 1;
        @exec(escapeshellarg($git) . ' clone --quiet --bare ' . escapeshellarg($bundlePath) . ' ' . escapeshellarg($bareDir) . ' 2>&1', $out1, $rc1);
        if ($rc1 !== 0) {
            throw new RuntimeException('bundle_clone_failed: ' . gws_sanitize_err(implode(' ', $out1), $token));
        }

        // 2) Verify bundle explicitly inside the cloned repo
        $outV = []; $rcV = 1;
        @exec(escapeshellarg($git) . ' --git-dir=' . escapeshellarg($bareDir) . ' bundle verify ' . escapeshellarg($bundlePath) . ' 2>&1', $outV, $rcV);
        if ($rcV !== 0) {
            throw new RuntimeException('bundle_verify_failed: ' . gws_sanitize_err(implode(' ', $outV), $token));
        }

        // 3) Enumerate heads & tags (never push PR refs or remote-tracking refs)
        $heads = []; $tags = [];
        $outR = []; $rcR = 1;
        @exec(escapeshellarg($git) . ' --git-dir=' . escapeshellarg($bareDir) . ' for-each-ref --format="%(refname)" refs/heads refs/tags 2>&1', $outR, $rcR);
        foreach ($outR as $line) {
            $ref = trim($line);
            if (str_starts_with($ref, 'refs/heads/')) $heads[] = $ref;
            elseif (str_starts_with($ref, 'refs/tags/')) $tags[] = $ref;
        }

        $pushedHeads = 0; $pushedTags = 0; $quarantined = []; $errors = [];

        // 4) Push each branch strictly additive (--no-force)
        foreach ($heads as $ref) {
            $branch = substr($ref, strlen('refs/heads/'));
            $cmd = escapeshellarg($git) . ' --git-dir=' . escapeshellarg($bareDir) . $authArgs
                . ' push --no-force --quiet ' . escapeshellarg($remoteUrl) . ' ' . escapeshellarg($ref . ':' . $ref) . ' 2>&1';
            $outP = []; $rcP = 1;
            @exec($cmd, $outP, $rcP);
            if ($rcP === 0) {
                $pushedHeads++;
                continue;
            }
            $msg = implode("\n", $outP);
            $isPermOrWorkflow = (stripos($msg, 'workflow') !== false && stripos($msg, 'scope') !== false)
                || stripos($msg, 'refusing to allow') !== false
                || stripos($msg, 'permission') !== false
                || stripos($msg, 'denied') !== false;
            if (!$isPermOrWorkflow && (stripos($msg, 'non-fast-forward') !== false || stripos($msg, 'fetch first') !== false || stripos($msg, 'rejected') !== false)) {
                // Quarantine divergent tip without overwriting the standby branch
                $qBranch = 'quarantine/' . preg_replace('/[^A-Za-z0-9._\/-]/', '_', $branch) . '-' . $dateTag;
                $qRef = 'refs/heads/' . $qBranch;
                $cmdQ = escapeshellarg($git) . ' --git-dir=' . escapeshellarg($bareDir) . $authArgs
                    . ' push --no-force --quiet ' . escapeshellarg($remoteUrl) . ' ' . escapeshellarg($ref . ':' . $qRef) . ' 2>&1';
                $outQ = []; $rcQ = 1;
                @exec($cmdQ, $outQ, $rcQ);
                $quarantined[] = ['branch' => $branch, 'quarantine_ref' => $qRef, 'quarantined_ok' => ($rcQ === 0)];
            } else {
                $errors[] = $branch . ': ' . gws_sanitize_err($msg, $token);
            }
        }

        // 5) Push tags strictly additive (--no-force)
        foreach ($tags as $ref) {
            $cmdT = escapeshellarg($git) . ' --git-dir=' . escapeshellarg($bareDir) . $authArgs
                . ' push --no-force --quiet ' . escapeshellarg($remoteUrl) . ' ' . escapeshellarg($ref . ':' . $ref) . ' 2>&1';
            $outT = []; $rcT = 1;
            @exec($cmdT, $outT, $rcT);
            if ($rcT === 0) {
                $pushedTags++;
            } else {
                $msgT = implode("\n", $outT);
                // Ignore already-existing identical/protected tag rejections safely
                if (stripos($msgT, 'already exists') === false) {
                    $errors[] = $ref . ': ' . gws_sanitize_err($msgT, $token);
                }
            }
        }

        return [
            'ok'            => empty($errors),
            'pushed_heads'  => $pushedHeads,
            'pushed_tags'   => $pushedTags,
            'quarantined'   => $quarantined,
            'errors'        => $errors,
        ];
    } finally {
        ghm_rmdir_rf($bareDir);
    }
}

/** Main scheduled runner: syncs eligible LILI / Mirror-GitHub .bundles into the Warm Standby GitHub account. */
function dh_github_warm_standby(bool $force = false, ?array $deps = null): array {
    $lockPath = $deps['lock_path'] ?? dh_var('github-warm-standby.lock');
    $lock = fopen($lockPath, 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'skipped_reason' => 'locked'];
    }
    try {
        $now = (int) ($deps['now'] ?? time());
        $cfg = $deps['cfg'] ?? gws_load_config($deps['vault_dir'] ?? null);
        if (empty($cfg['enabled'])) {
            $res = ['ok' => true, 'enabled' => false, 'reason' => (string) ($cfg['reason'] ?? 'disabled'), 'utc' => gmdate('c', $now)];
            if (empty($deps['no_state'])) dh_state_set('github_warm_standby', $res);
            return $res;
        }

        $primaryOwner = $deps['primary_owner'] ?? (function_exists('hv_owner') ? hv_owner(DH_ROOT) : '');
        $standbyOwner = (string) $cfg['owner'];
        gws_assert_distinct_owner($standbyOwner, $primaryOwner);

        $pushFn = $deps['push_fn'] ?? null;
        $gitBin = array_key_exists('git_bin', $deps ?? []) ? (string) $deps['git_bin'] : ghm_find_git();
        if ($pushFn === null && $gitBin === '') {
            if (empty($deps['no_state'])) {
                dh_state_set('github_warm_standby', null);
                dh_state_set('github_warm_standby_error', null);
            }
            return ['ok' => true, 'skipped_reason' => 'git_cli_unavailable_delegated'];
        }

        $probeFile = $deps['probe_file'] ?? dh_var('github-warm-standby-probe.json');
        if (!$force) {
            $probe = @json_decode((string) @file_get_contents($probeFile), true);
            if (is_array($probe)) {
                if (($now - (int) ($probe['at'] ?? 0)) < GWS_PROBE_MIN_SEC) {
                    return ['ok' => true, 'skipped_reason' => 'probe_cooldown'];
                }
                if (!empty($probe['failed_at']) && ($now - (int) $probe['failed_at']) < 3600) {
                    return ['ok' => true, 'skipped_reason' => 'error_backoff'];
                }
            }
        }

        $selfHost = $deps['self_host'] ?? (mys_self_host() ?: MYS_PRIMARY_HOST);
        $isPrimaryBridge = $deps['is_primary_bridge'] ?? mys_is_primary_writer($selfHost);
        $interval = (int) $cfg['interval_sec'];
        $dueAfter = $isPrimaryBridge ? $interval : ($interval + GWS_FAILOVER_GRACE_SEC);

        $metaFn = $deps['meta_fn'] ?? 'ghm_shared_meta';
        $stampFn = $deps['stamp_fn'] ?? 'ghm_shared_stamp';
        $meta = $metaFn();
        $doneAt = (int) ($meta['gws_done_at'] ?? 0);
        $leaseAt = (int) ($meta['gws_lease_at'] ?? 0);
        $leaseHost = (string) ($meta['gws_host'] ?? '');
        @file_put_contents($probeFile, json_encode([
            'at' => $now, 'host' => $selfHost, 'primary' => $isPrimaryBridge,
            'done_at' => $doneAt, 'lease_at' => $leaseAt, 'lease_host' => $leaseHost,
        ]));

        if (!$force) {
            if ($leaseAt > 0 && ($now - $leaseAt) < GWS_LEASE_TTL_SEC && $leaseHost !== '' && $leaseHost !== $selfHost) {
                return ['ok' => true, 'skipped_reason' => 'peer_lease_active'];
            }
            if ($doneAt > 0 && ($now - $doneAt) < $dueAfter) {
                return ['ok' => true, 'skipped_reason' => 'not_due'];
            }
        }

        $token = $deps['token'] ?? gws_resolve_token($cfg, $deps['mint_fn'] ?? null, $now);
        $stampFn(['gws_host' => $selfHost, 'gws_lease_at' => (string) $now, 'gws_owner' => $standbyOwner]);

        $listBundlesFn = $deps['list_bundles_fn'] ?? 'ghm_list_drive_bundles';
        $downloadFn = $deps['download_fn'] ?? 'gws_download_drive_bundle';
        $apiFn = $deps['api_fn'] ?? 'gws_gh_api';
        $remoteUrlFn = $deps['remote_url_fn'] ?? fn(string $o, string $r): string => 'https://github.com/' . rawurlencode($o) . '/' . rawurlencode($r) . '.git';

        $bundles = $listBundlesFn();
        $stateFile = $deps['sync_state_file'] ?? dh_var('github-warm-standby-synced.json');
        $syncedMap = @json_decode((string) @file_get_contents($stateFile), true);
        if (!is_array($syncedMap)) $syncedMap = [];
        // Reset per-owner md5 cache if standby owner switched (e.g. Lilium Sorkh -> Lili)
        if (($syncedMap['_owner'] ?? '') !== $standbyOwner) {
            $syncedMap = ['_owner' => $standbyOwner, 'repos' => []];
        }
        $prevRepos = is_array($syncedMap['repos'] ?? null) ? $syncedMap['repos'] : [];

        $workDir = $deps['work_dir'] ?? dh_var('gws-tmp-' . getmypid());
        if (!is_dir($workDir)) @mkdir($workDir, 0700, true);

        $minDelay = $force ? 0 : (int) $cfg['min_delay_sec'];
        $synced = 0; $skipped = 0; $delayed = 0; $actionsDisabledCount = 0;
        $quarantinedAll = []; $errors = [];

        foreach ($bundles as $fname => $fmeta) {
            if (!str_ends_with((string) $fname, '.bundle')) continue;
            $repoName = substr((string) $fname, 0, -strlen('.bundle'));
            if ($repoName === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $repoName)) continue;

            $md5 = (string) ($fmeta['md5Checksum'] ?? '');
            $modTs = strtotime((string) ($fmeta['modifiedTime'] ?? '')) ?: 0;

            // Safety delay lock: hold brand-new bundles for min_delay_sec so primary mistakes do not propagate instantly
            if ($minDelay > 0 && $modTs > 0 && ($now - $modTs) < $minDelay) {
                $delayed++;
                continue;
            }
            // Skip unchanged bundle already verified on this standby owner
            if ($md5 !== '' && ($prevRepos[$repoName]['md5'] ?? '') === $md5) {
                $skipped++;
                continue;
            }

            $localBundle = rtrim($workDir, '/') . '/' . $repoName . '.bundle';
            try {
                $downloadFn((string) $fmeta['id'], $localBundle, $md5);
                $repoInfo = gws_ensure_repo_and_disable_actions(
                    $standbyOwner,
                    $repoName,
                    $token,
                    $cfg['public_repos'],
                    (bool) $cfg['force_disable_actions'],
                    $apiFn
                );
                if (!empty($repoInfo['actions_disabled'])) $actionsDisabledCount++;

                $destUrl = $remoteUrlFn($standbyOwner, $repoName);
                $pushRes = $pushFn !== null
                    ? $pushFn($localBundle, $destUrl, $token, $workDir, $now)
                    : gws_push_bundle_safe($localBundle, $destUrl, $token, $workDir, '', $now);

                if (!empty($pushRes['quarantined'])) {
                    foreach ($pushRes['quarantined'] as $q) {
                        $quarantinedAll[] = ['repo' => $repoName] + $q;
                    }
                }
                if (empty($pushRes['ok'])) {
                    throw new RuntimeException('push_errors: ' . implode('; ', $pushRes['errors'] ?? []));
                }

                $prevRepos[$repoName] = [
                    'md5'          => $md5,
                    'synced_at'    => $now,
                    'pushed_heads' => (int) ($pushRes['pushed_heads'] ?? 0),
                    'pushed_tags'  => (int) ($pushRes['pushed_tags'] ?? 0),
                    'private'      => (bool) ($repoInfo['private'] ?? true),
                    'actions_off'  => (bool) ($repoInfo['actions_disabled'] ?? false),
                ];
                $synced++;
                $stampFn(['gws_host' => $selfHost, 'gws_lease_at' => (string) time(), 'gws_owner' => $standbyOwner]);
            } catch (Throwable $e) {
                $errors[] = $repoName . ': ' . gws_sanitize_err($e->getMessage(), $token);
            } finally {
                @unlink($localBundle);
            }
        }
        ghm_rmdir_rf($workDir);

        $syncedMap['repos'] = $prevRepos;
        $syncedMap['updated_at'] = $now;
        @file_put_contents($stateFile . '.tmp', json_encode($syncedMap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($stateFile . '.tmp', $stateFile);

        $ok = empty($errors);
        if ($ok) {
            $stampFn(['gws_host' => $selfHost, 'gws_done_at' => (string) $now, 'gws_lease_at' => '0', 'gws_owner' => $standbyOwner]);
        } else {
            $stampFn(['gws_host' => $selfHost, 'gws_lease_at' => '0', 'gws_owner' => $standbyOwner]);
            @file_put_contents($probeFile, json_encode([
                'at' => $now, 'failed_at' => $now, 'host' => $selfHost, 'primary' => $isPrimaryBridge,
                'done_at' => $doneAt, 'lease_at' => 0, 'lease_host' => $selfHost,
            ]));
        }

        $summary = [
            'ok'                => $ok,
            'enabled'           => true,
            'utc'               => gmdate('c', $now),
            'host'              => $selfHost,
            'standby_takeover'  => !$isPrimaryBridge,
            'owner'             => $standbyOwner,
            'standby_owner'     => $standbyOwner,
            'auth_mode'         => $cfg['auth_mode'],
            'interval_sec'      => $interval,
            'min_delay_sec'     => (int) $cfg['min_delay_sec'],
            'synced'            => $synced,
            'skipped'           => $skipped,
            'delayed'           => $delayed,
            'repos_synced'      => $synced,
            'repos_skipped'     => $skipped,
            'repos_failed'      => count($errors),
            'repos_quarantined' => count($quarantinedAll),
            'actions_disabled'  => $actionsDisabledCount,
            'quarantined'       => array_slice($quarantinedAll, 0, 20),
            'errors'            => array_slice($errors, 0, 10),
            'error'             => !empty($errors) ? $errors[0] : '',
        ];
        if (empty($deps['no_state'])) {
            dh_state_set('github_warm_standby', $summary);
            if ($ok) dh_state_set('github_warm_standby_error', null);
        }
        dh_log("github_warm_standby ok=" . ($ok ? '1' : '0') . " owner=$standbyOwner sync=$synced skip=$skipped delay=$delayed quar=" . count($quarantinedAll));
        return $summary;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
