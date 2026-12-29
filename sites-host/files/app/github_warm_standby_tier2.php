<?php
// Zero-AI, independent Tier-2 warm-standby GitHub mirror: Tier-1 Standby (e.g. liliumesorkh-art) -> Tier-2 Standby (e.g. lili2026mua-create).
// Runs in its own background process (--bg-github-warm-standby-tier2) from tick.php under its own lock (gws-tier2.lock).
//
// 5-Specialist Security, Isolation & Anti-Corruption Design (1405-10-05):
//   1. Strict 3-Way Owner Isolation:
//      Refuses to run if target owner == source owner OR target owner == primary owner.
//      No forks, no shared collaborators, distinct vault config (holding-vault/gh-standby-tier2.json, 0600).
//   2. Staggered, Calm, Delta-Only Cadence (Anti-Correlation):
//      - Independent 24-hour interval (decoupled from Tier-1's 12-hour cycle).
//      - Anti-burst cooldown: defers if Tier-1 ran within the last 30 minutes (min_gap_after_tier1_sec).
//      - Delta-only cache (var/github-warm-standby-tier2-synced.json): skips unchanged repos (zero clone/push traffic).
//      - Calm pacing (3-7s jitter between repos; strictly sequential, never parallel bursts).
//   3. Anti-Corruption (Bundle Verify + Safety Delay + No-Force + Quarantine):
//      - Waits min_delay_sec (default 6h) after a repo's pushed_at on source before mirroring to Tier-2.
//      - Clones bare from source -> creates & verifies a git bundle (`git bundle verify`) -> pushes ONLY `--no-force`.
//      - Never `--mirror`, never `--force`, never `--prune`, never deletes repos or branches.
//      - Divergent branches are quarantined under `refs/heads/quarantine/<branch>-<YYYYMMDD>`.
//   4. Actions Hard-Disabled & Private-by-Default:
//      - Every created repo on Tier-2 is `private: true` (unless explicitly listed in `public_repos`).
//      - Every created or synced repo gets `PUT /repos/{owner}/{repo}/actions/permissions {"enabled": false}`.
//   5. Zero Secret Leakage:
//      - Both source and target tokens (raw + base64) are redacted from all error strings and state.json.
declare(strict_types=1);

require_once __DIR__ . '/github_warm_standby.php';

const GWS2_DEFAULT_INTERVAL_SEC  = 86400; // 24 hours (independent from Tier-1's 12h cycle)
const GWS2_ERROR_BACKOFF_SEC     = 3600;  // 1 hour retry backoff when previous run had failed repos
const GWS2_FAILOVER_GRACE_SEC    = 7200;  // +2 hours before Bridge 2 takes over
const GWS2_DEFAULT_MIN_DELAY_SEC = 21600; // 6 hours anti-corruption delay after source pushed_at
const GWS2_DEFAULT_TIER1_GAP_SEC = 1800;  // 30 min anti-burst gap after Tier-1 run
const GWS2_DEFAULT_PACE_MIN_SEC  = 3;
const GWS2_DEFAULT_PACE_MAX_SEC  = 7;

/** Locate and parse holding-vault/gh-standby-tier2.json (returns disabled stub when absent). */
function gws2_load_config(?string $vaultDir = null): array {
    if ($vaultDir === null) {
        if (function_exists('hv_vault_dir')) {
            $vaultDir = hv_vault_dir(DH_ROOT) ?? '';
        } elseif (function_exists('hv_find_vault_dir')) {
            $vaultDir = hv_find_vault_dir(DH_ROOT) ?? '';
        } else {
            $vaultDir = '';
        }
    }
    $path = ($vaultDir !== '' ? rtrim($vaultDir, '/') . '/gh-standby-tier2.json' : '');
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
    $ownerOk = function_exists('hv_owner_valid')
        ? hv_owner_valid($owner)
        : (bool) preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner);
    if ($enabled && !$ownerOk) {
        return ['enabled' => false, 'reason' => 'invalid_owner', 'vault_dir' => $vaultDir];
    }
    $sourceFrom = strtolower(trim((string) ($cfg['source_from'] ?? 'tier1')));
    if (!in_array($sourceFrom, ['tier1', 'primary', 'explicit'], true)) {
        $sourceFrom = 'tier1';
    }
    $publicRepos = [];
    if (is_array($cfg['public_repos'] ?? null)) {
        foreach ($cfg['public_repos'] as $r) {
            if (is_string($r) && trim($r) !== '') $publicRepos[] = trim($r);
        }
    }
    return [
        'enabled'                 => $enabled,
        'owner'                   => $owner,
        'token'                   => trim((string) ($cfg['token'] ?? '')),
        'source_from'             => $sourceFrom,
        'source_owner'            => trim((string) ($cfg['source_owner'] ?? '')),
        'source_token'            => trim((string) ($cfg['source_token'] ?? '')),
        'interval_sec'            => max(3600, (int) ($cfg['interval_sec'] ?? GWS2_DEFAULT_INTERVAL_SEC)),
        'min_delay_sec'           => max(0, (int) ($cfg['min_delay_sec'] ?? GWS2_DEFAULT_MIN_DELAY_SEC)),
        'min_gap_after_tier1_sec' => max(0, (int) ($cfg['min_gap_after_tier1_sec'] ?? GWS2_DEFAULT_TIER1_GAP_SEC)),
        'pace_min_sec'            => max(0, (int) ($cfg['pace_min_sec'] ?? GWS2_DEFAULT_PACE_MIN_SEC)),
        'pace_max_sec'            => max(0, (int) ($cfg['pace_max_sec'] ?? GWS2_DEFAULT_PACE_MAX_SEC)),
        'public_repos'            => $publicRepos,
        'force_disable_actions'   => array_key_exists('force_disable_actions', $cfg) ? (bool) $cfg['force_disable_actions'] : true,
        'vault_dir'               => $vaultDir,
    ];
}

/** Strict 3-way owner isolation: target must differ from both source and primary. */
function gws2_assert_distinct_owners(string $targetOwner, string $sourceOwner, string $primaryOwner): void {
    $t = strtolower(trim($targetOwner));
    $s = strtolower(trim($sourceOwner));
    $p = strtolower(trim($primaryOwner));
    if ($t === '') throw new RuntimeException('tier2_target_owner_empty');
    if ($s === '') throw new RuntimeException('tier2_source_owner_empty');
    if ($t === $s) throw new RuntimeException('tier2_target_equals_source');
    if ($p !== '' && $t === $p) throw new RuntimeException('tier2_target_equals_primary');
}

/** Resolve source owner + source token based on source_from (tier1 | primary | explicit). */
function gws2_resolve_source(array $cfg): array {
    $vdir = (string) ($cfg['vault_dir'] ?? '');
    $from = (string) ($cfg['source_from'] ?? 'tier1');
    if ($from === 'explicit') {
        $so = trim((string) ($cfg['source_owner'] ?? ''));
        $st = trim((string) ($cfg['source_token'] ?? ''));
        if ($so === '' || $st === '') throw new RuntimeException('tier2_explicit_source_incomplete');
        return ['owner' => $so, 'token' => $st];
    }
    if ($from === 'primary') {
        $so = function_exists('hv_owner') ? hv_owner(DH_ROOT) : 'lili2001mua-cmd';
        $st = function_exists('dh_secret') ? trim((string) dh_secret('GITHUB_TOKEN')) : '';
        if ($st === '' && $vdir !== '' && is_file($vdir . '/gh-read-host.php')) {
            $v = @include $vdir . '/gh-read-host.php';
            if (is_string($v)) $st = trim($v);
        }
        if ($so === '' || $st === '') throw new RuntimeException('tier2_primary_source_unavailable');
        return ['owner' => $so, 'token' => $st];
    }
    // Default: tier1 (reads holding-vault/gh-standby.json)
    $t1 = gws_load_config($vdir !== '' ? $vdir : null);
    if (empty($t1['enabled'])) throw new RuntimeException('tier2_source_tier1_disabled');
    $so = trim((string) ($t1['owner'] ?? ''));
    $st = gws_resolve_token($t1);
    if ($so === '' || $st === '') throw new RuntimeException('tier2_source_tier1_incomplete');
    return ['owner' => $so, 'token' => $st];
}

/** Redact both source and target tokens (raw + base64) from any error text. */
function gws2_sanitize_err(string $msg, string $srcToken, string $dstToken): string {
    $out = $msg;
    foreach ([$srcToken, $dstToken] as $tok) {
        if ($tok !== '') {
            $out = gws_sanitize_err($out, $tok);
        }
    }
    return $out;
}

/** Independent HTTP call to GitHub REST API with distinct User-Agent. */
function gws2_gh_api(string $method, string $path, string $token, ?array $payload = null): array {
    $url = 'https://api.github.com' . $path;
    $ch = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . $token,
        'User-Agent: git-archive-sync/1.0',
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    $opts = [
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = $raw === false ? curl_error($ch) : null;
    curl_close($ch);
    $json = is_string($raw) ? @json_decode($raw, true) : null;
    return [
        'http' => $code,
        'json' => is_array($json) ? $json : null,
        'err'  => $err ? gws_sanitize_err($err, $token) : null,
    ];
}

/** List all owner-affiliated repositories on the source account. */
function gws2_list_source_repos(string $sourceOwner, string $sourceToken, ?callable $apiFn = null): array {
    $apiFn = $apiFn ?? 'gws2_gh_api';
    $res = $apiFn('GET', '/user/repos?affiliation=owner&per_page=100&sort=updated', $sourceToken, null);
    if (($res['http'] ?? 0) !== 200 || !is_array($res['json'])) {
        throw new RuntimeException('tier2_source_list_failed: HTTP ' . (int) ($res['http'] ?? 0));
    }
    $repos = [];
    foreach ($res['json'] as $r) {
        if (!is_array($r)) continue;
        $owner = (string) ($r['owner']['login'] ?? '');
        $name = trim((string) ($r['name'] ?? ''));
        if ($name === '' || strcasecmp($owner, $sourceOwner) !== 0) continue;
        $repos[] = [
            'name'           => $name,
            'pushed_at'      => (string) ($r['pushed_at'] ?? ''),
            'default_branch' => (string) ($r['default_branch'] ?? 'main'),
            'size'           => (int) ($r['size'] ?? 0),
        ];
    }
    usort($repos, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $repos;
}

/** Ensure repository exists on Tier-2 (private by default) and Actions are disabled. */
function gws2_ensure_target_repo(
    string $owner,
    string $repo,
    string $token,
    bool $isPrivate,
    bool $forceDisableActions,
    ?callable $apiFn = null
): array {
    $apiFn = $apiFn ?? 'gws2_gh_api';
    $created = false;
    $check = $apiFn('GET', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo), $token, null);
    if (($check['http'] ?? 0) === 404) {
        $cr = $apiFn('POST', '/user/repos', $token, [
            'name'        => $repo,
            'private'     => $isPrivate,
            'auto_init'   => false,
            'has_issues'  => false,
            'has_wiki'    => false,
            'description' => 'Private archive copy',
        ]);
        $cHttp = (int) ($cr['http'] ?? 0);
        if ($cHttp !== 201 && $cHttp !== 200) {
            return ['ok' => false, 'created' => false, 'actions_disabled' => false, 'error' => "create_http_$cHttp"];
        }
        $created = true;
    } elseif (($check['http'] ?? 0) !== 200) {
        return ['ok' => false, 'created' => false, 'actions_disabled' => false, 'error' => 'check_http_' . (int) ($check['http'] ?? 0)];
    }

    $actionsDisabled = false;
    if ($forceDisableActions) {
        $act = $apiFn('PUT', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/actions/permissions', $token, [
            'enabled' => false,
        ]);
        $aHttp = (int) ($act['http'] ?? 0);
        $actionsDisabled = ($aHttp === 204 || $aHttp === 200);
    }
    return ['ok' => true, 'created' => $created, 'actions_disabled' => $actionsDisabled, 'error' => null];
}

/**
 * Clone bare from source -> pack & verify git bundle -> push additive (--no-force) to target.
 * Divergent branches are quarantined under refs/heads/quarantine/<branch>-<YYYYMMDD>.
 */
function gws2_mirror_repo_via_bundle(
    string $sourceUrl,
    string $sourceToken,
    string $targetUrl,
    string $targetToken,
    ?string $gitBin = null,
    ?string $dateTag = null
): array {
    $git = $gitBin ?? ghm_find_git();
    if ($git === null || $git === '') {
        throw new RuntimeException('git_binary_unavailable');
    }
    $dateTag = $dateTag ?? gmdate('Ymd');
    $work = rtrim(sys_get_temp_dir(), '/') . '/gws2-' . bin2hex(random_bytes(6));
    $srcBare = $work . '/src.git';
    $bundlePath = $work . '/verified.bundle';
    if (!@mkdir($work, 0700, true)) {
        throw new RuntimeException('gws2_tempdir_failed');
    }

    $srcAuth = '';
    if ($sourceToken !== '' && str_starts_with($sourceUrl, 'https://')) {
        $b64 = base64_encode('x-access-token:' . $sourceToken);
        $srcAuth = ' -c ' . escapeshellarg('http.extraheader=AUTHORIZATION: basic ' . $b64);
    }

    try {
        // 1) Bare clone from source (liliumesorkh-art)
        $outC = []; $rcC = 1;
        @exec(escapeshellarg($git) . $srcAuth . ' clone --quiet --bare ' . escapeshellarg($sourceUrl) . ' ' . escapeshellarg($srcBare) . ' 2>&1', $outC, $rcC);
        if ($rcC !== 0) {
            throw new RuntimeException('source_clone_failed: ' . gws2_sanitize_err(implode(' ', $outC), $sourceToken, $targetToken));
        }

        // 2) Check if source repo has any refs (skip empty repos safely)
        $outRefs = []; $rcRefs = 1;
        @exec(escapeshellarg($git) . ' --git-dir=' . escapeshellarg($srcBare) . ' for-each-ref --format="%(refname)" refs/heads refs/tags 2>&1', $outRefs, $rcRefs);
        $hasRefs = false;
        foreach ($outRefs as $l) {
            if (trim($l) !== '') { $hasRefs = true; break; }
        }
        if (!$hasRefs) {
            return ['ok' => true, 'empty' => true, 'pushed_heads' => 0, 'pushed_tags' => 0, 'quarantined' => [], 'errors' => []];
        }

        // 3) Create self-contained bundle (strips remote config & enforces pack integrity)
        $outB = []; $rcB = 1;
        @exec(escapeshellarg($git) . ' --git-dir=' . escapeshellarg($srcBare) . ' bundle create ' . escapeshellarg($bundlePath) . ' --branches --tags 2>&1', $outB, $rcB);
        if ($rcB !== 0 || !is_file($bundlePath)) {
            throw new RuntimeException('bundle_create_failed: ' . gws2_sanitize_err(implode(' ', $outB), $sourceToken, $targetToken));
        }

        // 4) Reuse Tier-1's verified additive push (--no-force + quarantine on non-fast-forward)
        $pushNow = preg_match('/^\d{8}$/', $dateTag) ? (strtotime($dateTag . 'T00:00:00Z') ?: null) : null;
        return gws_push_bundle_safe($bundlePath, $targetUrl, $targetToken, $work, $git, $pushNow);
    } finally {
        ghm_rmdir_rf($work);
    }
}

/**
 * Main Tier-2 warm-standby entrypoint (called by tick.php --bg-github-warm-standby-tier2).
 * Completely independent from Tier-1 with its own lock, state key, cache, and 24h staggered cadence.
 */
function dh_github_warm_standby_tier2(bool $force = false, array $deps = []): array {
    $now = (int) ($deps['now'] ?? time());
    $vaultDir = $deps['vault_dir'] ?? null;
    $cfg = $deps['config'] ?? gws2_load_config($vaultDir);
    $isTest = !empty($deps);

    if (empty($cfg['enabled'])) {
        $stub = [
            'ok'     => true,
            'enabled'=> false,
            'reason' => (string) ($cfg['reason'] ?? 'not_configured'),
            'utc'    => gmdate('c', $now),
        ];
        if (!$isTest) dh_state_set('github_warm_standby_tier2', $stub);
        return $stub;
    }

    $lockFh = null;
    if (!$isTest) {
        $lockFh = @fopen(dh_var('gws-tier2.lock'), 'c');
        if (!$lockFh || !@flock($lockFh, LOCK_EX | LOCK_NB)) {
            return ['ok' => true, 'skipped' => 'locked'];
        }
    }

    try {
        $primaryOwner = (string) ($deps['primary_owner'] ?? (function_exists('hv_owner') ? hv_owner(DH_ROOT) : 'lili2001mua-cmd'));
        $targetOwner = (string) $cfg['owner'];
        $targetToken = (string) ($deps['target_token'] ?? $cfg['token']);
        if ($targetToken === '') throw new RuntimeException('tier2_target_token_missing');

        $src = $deps['source'] ?? gws2_resolve_source($cfg);
        $sourceOwner = (string) ($src['owner'] ?? '');
        $sourceToken = (string) ($src['token'] ?? '');
        gws2_assert_distinct_owners($targetOwner, $sourceOwner, $primaryOwner);

        $mirrorFnCheck = $deps['mirror_fn'] ?? null;
        $gitBinCheck = array_key_exists('git_bin', $deps) ? (string) ($deps['git_bin'] ?? '') : ghm_find_git();
        if ($mirrorFnCheck === null && $gitBinCheck === '') {
            if (!$isTest) {
                dh_state_set('github_warm_standby_tier2', null);
                dh_state_set('github_warm_standby_tier2_error', null);
            }
            return ['ok' => true, 'skipped' => 'git_cli_unavailable_delegated'];
        }

        // Dual-bridge active/standby check (unless forced or test)
        $hostName = $deps['host'] ?? (function_exists('dh_bridge_host') ? dh_bridge_host() : 'sites.hohe1.ir');
        if (!$force && !$isTest && function_exists('dh_is_standby_bridge') && dh_is_standby_bridge()) {
            // Bridge 2 stays in silent standby while Bridge 1 is healthy
            $prev2 = dh_state()['github_warm_standby_tier2'] ?? [];
            $lastRun = !empty($prev2['utc']) ? (strtotime((string) $prev2['utc']) ?: 0) : 0;
            if ($lastRun > 0 && ($now - $lastRun) < ((int) $cfg['interval_sec'] + GWS2_FAILOVER_GRACE_SEC)) {
                return ['ok' => true, 'skipped' => 'standby_bridge_idle'];
            }
        }

        // Anti-burst cooldown: never fire within min_gap_after_tier1_sec of a Tier-1 sync
        $tier1State = $deps['tier1_state'] ?? (dh_state()['github_warm_standby'] ?? null);
        $tier1Utc = is_array($tier1State) ? (string) ($tier1State['utc'] ?? '') : '';
        $tier1Ts = $tier1Utc !== '' ? (strtotime($tier1Utc) ?: 0) : 0;
        $gapSec = (int) ($cfg['min_gap_after_tier1_sec'] ?? GWS2_DEFAULT_TIER1_GAP_SEC);
        if (!$force && $gapSec > 0 && $tier1Ts > 0 && ($now - $tier1Ts) < $gapSec) {
            return ['ok' => true, 'skipped' => 'tier1_cooldown', 'wait_s' => $gapSec - ($now - $tier1Ts)];
        }

        // Cadence check (24h default; 1h failure retry backoff when previous run had failed repos)
        $cachePath = (string) ($deps['cache_path'] ?? dh_var('github-warm-standby-tier2-synced.json'));
        $cache = @json_decode((string) @file_get_contents($cachePath), true);
        if (!is_array($cache)) $cache = [];
        $pairKey = strtolower($sourceOwner . '->' . $targetOwner);
        if (($cache['pair'] ?? '') !== $pairKey) {
            $cache = ['pair' => $pairKey, 'last_run_at' => 0, 'last_failed' => 0, 'repos' => []];
        }
        $prevState = $deps['prev_state'] ?? (!$isTest && function_exists('dh_state') ? (dh_state()['github_warm_standby_tier2'] ?? null) : null);
        $prevFailed = max(
            (int) ($cache['last_failed'] ?? 0),
            is_array($prevState) ? (int) ($prevState['repos_failed'] ?? 0) : 0
        );
        $effectiveInterval = $prevFailed > 0
            ? min((int) $cfg['interval_sec'], GWS2_ERROR_BACKOFF_SEC)
            : (int) $cfg['interval_sec'];
        $lastRunAt = (int) ($cache['last_run_at'] ?? 0);
        if (!$force && $lastRunAt > 0 && ($now - $lastRunAt) < $effectiveInterval) {
            return [
                'ok'        => true,
                'skipped'   => $prevFailed > 0 ? 'error_backoff' : 'fresh',
                'next_in_s' => $effectiveInterval - ($now - $lastRunAt),
            ];
        }

        $apiFn = $deps['api_fn'] ?? null;
        $listFn = $deps['list_fn'] ?? null;
        $mirrorFn = $deps['mirror_fn'] ?? null;
        $sleepFn = $deps['sleep_fn'] ?? null;
        $gitBin = $deps['git_bin'] ?? null;

        $sourceRepos = $listFn !== null
            ? $listFn($sourceOwner, $sourceToken)
            : gws2_list_source_repos($sourceOwner, $sourceToken, $apiFn);

        $publicSet = array_flip(array_map('strtolower', $cfg['public_repos'] ?? []));
        $minDelay = (int) ($cfg['min_delay_sec'] ?? GWS2_DEFAULT_MIN_DELAY_SEC);
        $paceMin = (int) ($cfg['pace_min_sec'] ?? GWS2_DEFAULT_PACE_MIN_SEC);
        $paceMax = max($paceMin, (int) ($cfg['pace_max_sec'] ?? GWS2_DEFAULT_PACE_MAX_SEC));

        $synced = 0; $skipped = 0; $delayed = 0; $quarantinedTotal = 0; $failed = 0;
        $errors = []; $quarantinedRepos = [];
        $repoCache = is_array($cache['repos'] ?? null) ? $cache['repos'] : [];
        $touchedAny = false;

        foreach ($sourceRepos as $r) {
            $name = (string) ($r['name'] ?? '');
            $pushedAt = (string) ($r['pushed_at'] ?? '');
            if ($name === '') continue;

            // Delta-only skip: if pushed_at matches last synced stamp, zero GitHub clone/push traffic
            if ($pushedAt !== '' && ($repoCache[$name] ?? '') === $pushedAt) {
                $skipped++;
                continue;
            }

            // Anti-corruption safety delay (6h after source pushed_at unless ignore_delay)
            $pushedTs = $pushedAt !== '' ? (strtotime($pushedAt) ?: 0) : 0;
            $ignoreDelay = !empty($deps['ignore_delay']);
            if (!$ignoreDelay && $minDelay > 0 && $pushedTs > 0 && ($now - $pushedTs) < $minDelay) {
                $delayed++;
                continue;
            }

            // Calm sequential pacing between repos (anti-burst)
            if ($touchedAny && $paceMax > 0) {
                $pause = $paceMin === $paceMax ? $paceMin : random_int($paceMin, $paceMax);
                if ($pause > 0) {
                    if ($sleepFn !== null) $sleepFn($pause);
                    else sleep($pause);
                }
            }
            $touchedAny = true;

            $isPrivate = !isset($publicSet[strtolower($name)]);
            $ens = gws2_ensure_target_repo($targetOwner, $name, $targetToken, $isPrivate, (bool) $cfg['force_disable_actions'], $apiFn);
            if (empty($ens['ok'])) {
                $failed++;
                $errors[] = $name . ': ' . (string) ($ens['error'] ?? 'ensure_failed');
                continue;
            }

            $srcUrl = 'https://github.com/' . rawurlencode($sourceOwner) . '/' . rawurlencode($name) . '.git';
            $dstUrl = 'https://github.com/' . rawurlencode($targetOwner) . '/' . rawurlencode($name) . '.git';
            try {
                $res = $mirrorFn !== null
                    ? $mirrorFn($srcUrl, $sourceToken, $dstUrl, $targetToken, $name)
                    : gws2_mirror_repo_via_bundle($srcUrl, $sourceToken, $dstUrl, $targetToken, $gitBin, gmdate('Ymd', $now));
                if (!empty($res['ok'])) {
                    $synced++;
                    if ($pushedAt !== '') $repoCache[$name] = $pushedAt;
                    if (!empty($res['quarantined'])) {
                        $quarantinedTotal++;
                        $quarantinedRepos[$name] = $res['quarantined'];
                    }
                } else {
                    $failed++;
                    $errors[] = $name . ': ' . gws2_sanitize_err(implode('; ', $res['errors'] ?? ['push_failed']), $sourceToken, $targetToken);
                }
            } catch (Throwable $e) {
                $failed++;
                $errors[] = $name . ': ' . gws2_sanitize_err($e->getMessage(), $sourceToken, $targetToken);
            }
        }

        $cache['last_run_at'] = $now;
        $cache['last_failed'] = $failed;
        $cache['repos'] = $repoCache;
        @file_put_contents($cachePath . '.tmp', json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($cachePath . '.tmp', 0600);
        @rename($cachePath . '.tmp', $cachePath);

        $summary = [
            'ok'                => ($failed === 0),
            'enabled'           => true,
            'utc'               => gmdate('c', $now),
            'host'              => $hostName,
            'source_owner'      => $sourceOwner,
            'owner'             => $targetOwner,
            'repos_total'       => count($sourceRepos),
            'repos_synced'      => $synced,
            'repos_skipped'     => $skipped,
            'repos_delayed'     => $delayed,
            'repos_quarantined' => $quarantinedTotal,
            'repos_failed'      => $failed,
            'quarantined'       => $quarantinedRepos,
            'errors'            => array_slice($errors, 0, 10),
        ];
        if (!$isTest) {
            dh_state_set('github_warm_standby_tier2', $summary);
            dh_state_set('github_warm_standby_tier2_error', $failed > 0 ? implode(' | ', array_slice($errors, 0, 3)) : null);
        }
        return $summary;
    } finally {
        if ($lockFh) { @flock($lockFh, LOCK_UN); @fclose($lockFh); }
    }
}
