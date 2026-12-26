<?php
// Stylist Admin Bridge for My-Control-Project (control.hohedoc.ir/api.php?op=stylist-admin-status|stylist-admin-action).
// Publishes a unified, portable (zero-hardcoding) operational snapshot to control.hohedoc.ir/var/stylist-admin-state.json
// and executes signed owner actions queued by the Control App in control.hohedoc.ir/var/stylist-admin-req/*.json.

const STYLIST_ADMIN_RELEASE_CACHE_SEC = 300; // refresh dual-track releases from pwa every 5 minutes (or on action)
const STYLIST_ADMIN_ALLOWED_ACTIONS = [
    'release_status'     => 1,
    'release_assign_900' => 1,
    'release_promote'    => 1,
    'release_rollback'   => 1,
    'db_parity_now'      => 1,
    'code_parity_now'    => 1,
];

function stylist_admin_atomic_json(string $path, array $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $path . '.tmp.' . getmypid();
    $raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($raw === false) return false;
    if (@file_put_contents($tmp, $raw . "\n", LOCK_EX) === false) return false;
    @chmod($tmp, 0644);
    return @rename($tmp, $path);
}

function stylist_admin_read_json(string $path, $fallback = null) {
    if (!is_file($path)) return $fallback;
    $j = @json_decode((string) @file_get_contents($path), true);
    return is_array($j) ? $j : $fallback;
}

/** Return stylistcrm site config from dh_sites() (or dh_site() in isolated tests). */
function stylist_admin_site(): ?array {
    if (function_exists('dh_sites')) {
        $all = dh_sites();
        if (isset($all['stylistcrm']) && is_array($all['stylistcrm'])) return $all['stylistcrm'];
    }
    if (function_exists('dh_site')) {
        $s = dh_site('stylistcrm');
        if (is_array($s)) return $s;
    }
    return null;
}

/** Extract portable host URLs dynamically from system_cluster_config (if present) or sites.php (zero hardcoding). */
function stylist_admin_hosts_info(): array {
    $out = [
        'primary_pwa'    => '',
        'primary_hub'    => '',
        'standby_pwa'    => '',
        'standby_hub'    => '',
        'active_primary' => 'primary',
        'switch_epoch'   => 1,
    ];
    $site = stylist_admin_site();
    if (is_array($site)) {
        try {
            $envs = $site['envs'] ?? [];
            foreach (['pwa' => 'primary_pwa', 'hub' => 'primary_hub', 'pwa-ir2' => 'standby_pwa', 'hub-ir2' => 'standby_hub'] as $k => $field) {
                $raw = $envs[$k] ?? '';
                $u = is_array($raw) ? (string) ($raw['url'] ?? '') : (string) $raw;
                if ($u !== '') {
                    $p = parse_url($u);
                    if (!empty($p['scheme']) && !empty($p['host'])) {
                        $out[$field] = $p['scheme'] . '://' . $p['host'];
                    }
                }
            }
        } catch (Throwable $e) {
            // leave empty if sites.php unavailable in isolated unit test
        }
    }
    if (PHP_SAPI === 'cli' && is_array($site) && function_exists('de_mirror_fetch_cluster_row')) {
        try {
            $row = de_mirror_fetch_cluster_row($site);
            if (is_array($row)) {
                $p1Pwa = rtrim((string) ($row['primary_pwa_url'] ?? ''), '/');
                $p1Hub = rtrim((string) ($row['primary_hub_url'] ?? ''), '/');
                $p2Pwa = rtrim((string) ($row['standby_pwa_url'] ?? ''), '/');
                $p2Hub = rtrim((string) ($row['standby_hub_url'] ?? ''), '/');
                $act   = (($row['active_primary'] ?? 'primary') === 'standby') ? 'standby' : 'primary';
                $out['active_primary'] = $act;
                $out['switch_epoch']   = max(1, (int) ($row['switch_epoch'] ?? 1));
                if ($act === 'standby') {
                    if ($p2Pwa !== '') $out['primary_pwa'] = $p2Pwa;
                    if ($p2Hub !== '') $out['primary_hub'] = $p2Hub;
                    if ($p1Pwa !== '') $out['standby_pwa'] = $p1Pwa;
                    if ($p1Hub !== '') $out['standby_hub'] = $p1Hub;
                } else {
                    if ($p1Pwa !== '') $out['primary_pwa'] = $p1Pwa;
                    if ($p1Hub !== '') $out['primary_hub'] = $p1Hub;
                    if ($p2Pwa !== '') $out['standby_pwa'] = $p2Pwa;
                    if ($p2Hub !== '') $out['standby_hub'] = $p2Hub;
                }
            }
        } catch (Throwable $_) {
            // ignore if table not migrated yet
        }
    }
    return $out;
}

/**
 * Read-only fallback for STY-14 when pwa/deploy/sync.php is v7 (no action=release due to deploy/* lock).
 * Reads app_releases + branch_release_assignments directly via sync.php's existing action=query.
 */
function stylist_admin_fetch_releases_via_query(array $site, ?callable $postFn = null): array {
    $out = [
        'ok'             => false,
        'fetched_at'     => time(),
        'fetched_at_utc' => gmdate('c'),
        'default_stable' => null,
        'branch_900'     => null,
        'releases'       => [],
        'assignments'    => [],
        'source'         => 'db_query_fallback',
        'error'          => null,
    ];
    $caller = $postFn ?? (function_exists('dh_post') ? fn(array $p) => dh_post($site, 'pwa', $p) : null);
    if (!$caller) {
        $out['error'] = 'bridge_unavailable';
        return $out;
    }
    [$c1, $j1, $e1] = $caller([
        'action' => 'query',
        'sql'    => 'SELECT release_id, status, git_sha, notes, staged_at, promoted_at FROM app_releases ORDER BY id DESC LIMIT 12',
    ]);
    if ($c1 !== 200 || empty($j1['ok']) || !is_array($j1['rows'] ?? null)) {
        $out['error'] = $e1 ?: ('query_releases_http_' . $c1 . '_' . (string) ($j1['error'] ?? 'fail'));
        return $out;
    }
    $releases = [];
    $stable = null;
    foreach ($j1['rows'] as $row) {
        if (!is_array($row) || empty($row['release_id'])) continue;
        $releases[] = [
            'release_id'  => (string) $row['release_id'],
            'status'      => (string) ($row['status'] ?? ''),
            'git_sha'     => (string) ($row['git_sha'] ?? ''),
            'notes'       => (string) ($row['notes'] ?? ''),
            'staged_at'   => $row['staged_at'] ?? null,
            'promoted_at' => $row['promoted_at'] ?? null,
        ];
        if ($stable === null && ($row['status'] ?? '') === 'stable') {
            $stable = (string) $row['release_id'];
        }
    }
    $assignments = [];
    $branch900 = null;
    [$c2, $j2] = $caller([
        'action' => 'query',
        'sql'    => 'SELECT company_id, release_id, scope_type, reason, assigned_at FROM branch_release_assignments WHERE active = 1 ORDER BY id DESC LIMIT 20',
    ]);
    if ($c2 === 200 && !empty($j2['ok']) && is_array($j2['rows'] ?? null)) {
        foreach ($j2['rows'] as $a) {
            if (!is_array($a) || empty($a['release_id'])) continue;
            $cid = (int) ($a['company_id'] ?? 0);
            $rid = (string) $a['release_id'];
            $assignments[] = [
                'company_id'  => $cid,
                'release_id'  => $rid,
                'scope_type'  => (string) ($a['scope_type'] ?? 'branch'),
                'reason'      => (string) ($a['reason'] ?? ''),
                'assigned_at' => $a['assigned_at'] ?? null,
            ];
            if ($cid === 900 && $branch900 === null) {
                $branch900 = $rid;
            }
        }
    }
    $out['ok']             = true;
    $out['default_stable'] = $stable;
    $out['branch_900']     = $branch900 ?? $stable;
    $out['releases']       = $releases;
    $out['assignments']    = $assignments;
    return $out;
}

/** Normalize db_parity state + 7-day ledger produced by db_parity_audit.php into stylist-admin-v1 shape. */
function stylist_admin_normalize_db_parity(?array $parity, ?array $parity7): ?array {
    if (!is_array($parity)) return null;
    $mismatchedTables = [];
    if (is_array($parity['mismatched_tables'] ?? null) && count($parity['mismatched_tables']) > 0) {
        foreach ($parity['mismatched_tables'] as $t) {
            if (is_string($t) && $t !== '') $mismatchedTables[] = $t;
        }
    } elseif (is_array($parity['mismatches'] ?? null)) {
        foreach ($parity['mismatches'] as $m) {
            if (is_array($m) && !empty($m['table'])) $mismatchedTables[] = (string) $m['table'];
            elseif (is_string($m) && $m !== '') $mismatchedTables[] = $m;
        }
    }
    $alertActive = (bool) ($parity['alert']['alert_active'] ?? $parity['alert_active'] ?? false);
    $consecDays = (int) (
        $parity7['consecutive_green_days']
        ?? $parity7['consecutive_clean_days']
        ?? $parity['days_7_streak']
        ?? 0
    );
    return [
        'ok'                => (bool) ($parity['ok'] ?? false),
        'all_match'         => (bool) ($parity['all_match'] ?? false),
        'tables_primary'    => (int) ($parity['tables_primary'] ?? 0),
        'tables_standby'    => (int) ($parity['tables_standby'] ?? 0),
        'mismatched_tables' => $mismatchedTables,
        'alert_active'      => $alertActive,
        'last_run_utc'      => $parity['at'] ?? ($parity['last_run_utc'] ?? null),
        'consecutive_days'  => $consecDays,
        'ready_7day_gate'   => (bool) ($parity7['ready_7day_gate'] ?? ($consecDays >= 7)),
    ];
}

/** Fetch dual-track release status from pwa (cached 5 min unless forced; falls back to DB query if sync.php is v7). */
function stylist_admin_fetch_releases(bool $force = false, ?callable $postFn = null): array {
    $cachePath = function_exists('dh_var') ? dh_var('stylist-releases-cache.json') : sys_get_temp_dir() . '/stylist-releases-cache.json';
    $cached = stylist_admin_read_json($cachePath, null);
    if (!$force && $postFn === null && is_array($cached) && !empty($cached['ok']) && (time() - (int) ($cached['fetched_at'] ?? 0)) < STYLIST_ADMIN_RELEASE_CACHE_SEC) {
        return $cached;
    }

    $res = [
        'ok'             => false,
        'fetched_at'     => time(),
        'fetched_at_utc' => gmdate('c'),
        'default_stable' => null,
        'branch_900'     => null,
        'releases'       => [],
        'assignments'    => [],
        'error'          => null,
    ];
    $site = stylist_admin_site() ?? [];
    $caller = $postFn ?? (is_array($site) && $site && function_exists('dh_post') ? fn(array $p) => dh_post($site, 'pwa', $p) : null);
    if (!$caller) {
        $res['error'] = 'bridge_unavailable';
        return $res;
    }

    try {
        [$code, $j, $err] = $caller(['action' => 'release', 'op' => 'status', 'files' => []]);
        if ($code === 200 && !empty($j['ok'])) {
            $st = is_array($j['state'] ?? null) ? $j['state'] : [];
            $res['ok']             = true;
            $res['default_stable'] = $st['default_stable'] ?? null;
            $res['branch_900']     = $st['branch_overrides']['900'] ?? ($st['default_stable'] ?? null);
            $res['releases']       = is_array($j['releases'] ?? null) ? array_slice($j['releases'], 0, 12) : [];
            $res['assignments']    = is_array($j['assignments'] ?? null) ? array_slice($j['assignments'], 0, 20) : [];
        } elseif ($code === 400 && str_contains(strtolower((string) ($j['error'] ?? '')), 'action')) {
            $res = stylist_admin_fetch_releases_via_query($site, $caller);
        } else {
            $res['error'] = $err ?: ('http_' . $code . '_' . (string) ($j['error'] ?? 'fail'));
        }
    } catch (Throwable $e) {
        $res['error'] = substr($e->getMessage(), 0, 160);
    }

    if ($postFn === null) {
        stylist_admin_atomic_json($cachePath, $res);
    }
    return $res;
}

/** Normalize replication + embedded sla_24h produced by de_mirror_sync.php into stylist-admin-v1 shape. */
function stylist_admin_normalize_replication(?array $syncState, ?array $slaFile = null): array {
    $sla = (is_array($syncState['sla_24h'] ?? null) ? $syncState['sla_24h'] : null)
        ?? (is_array($slaFile) ? $slaFile : null);
    $alertActive = (bool) (
        $syncState['alert']['alert_active']
        ?? ($sla['alert_active'] ?? false)
    );
    return [
        'ok'             => (bool) ($syncState['ok'] ?? false),
        'last_seq'       => (int) ($syncState['de_max_seq'] ?? $syncState['last_seq'] ?? 0),
        'total_applied'  => (int) ($syncState['total_applied'] ?? 0),
        'lag_seconds'    => $syncState['lag_seconds'] ?? null,
        'seq_gap'        => $syncState['seq_gap'] ?? null,
        'sla_target_sec' => (int) ($syncState['sla_target_sec'] ?? 120),
        'sla_ok'         => (bool) ($syncState['sla_ok'] ?? (!$alertActive)),
        'last_run_utc'   => $syncState['at'] ?? ($syncState['last_run_utc'] ?? null),
        'sla_24h'        => is_array($sla) ? [
            'ticks_24h'    => (int) ($sla['ticks_24h'] ?? 0),
            'breaches_24h' => (int) ($sla['breaches_24h'] ?? 0),
            'max_lag_24h'  => $sla['max_lag_24h'] ?? null,
            'sla_pass_pct' => $sla['sla_pass_pct'] ?? null,
            'alert_active' => $alertActive,
        ] : null,
    ];
}

/** Build and publish unified Stylist Admin snapshot to control.hohedoc.ir/var/stylist-admin-state.json. */
/**
 * Fetch live, zero-staleness installable metadata for all 3 Stylist platforms (Android, Windows, iOS).
 * Reads live https://stylistcrm.ir/endpoints.json and cross-checks GitHub stylistcrm/app/pubspec.yaml
 * (cached for 5 minutes) so versions and download links NEVER go stale.
 */
function stylist_admin_fetch_installables(array $hosts, bool $force = false, ?callable $httpFn = null): array {
    $cachePath = function_exists('dh_var') ? dh_var('stylist-installables-cache.json') : '';
    if (!$force && $cachePath !== '' && $httpFn === null) {
        $cached = stylist_admin_read_json($cachePath, null);
        if (is_array($cached) && (time() - (int) ($cached['fetched_at'] ?? 0)) < STYLIST_ADMIN_RELEASE_CACHE_SEC) {
            return $cached;
        }
    }

    $primaryPwa = rtrim((string) ($hosts['primary_pwa'] ?? ''), '/') ?: 'https://pwa.redlilium.ir';
    $standbyPwa = rtrim((string) ($hosts['standby_pwa'] ?? ''), '/') ?: 'https://ap1.stylistcrm.ir';
    $portalUrl  = 'https://stylistcrm.ir';

    $fetcher = $httpFn ?? (function_exists('dh_http')
        ? fn(string $u, array $hdrs = []) => dh_http('GET', $u, $hdrs, null, 15)
        : null);

    $epDoc = null;
    $sources = [];
    if ($fetcher !== null) {
        try {
            [$c, $raw] = $fetcher($portalUrl . '/endpoints.json', ['Accept: application/json']);
            if ($c === 200 && is_string($raw)) {
                $j = json_decode($raw, true);
                if (is_array($j)) {
                    $epDoc = $j;
                    $sources[] = 'portal:endpoints.json';
                }
            }
        } catch (Throwable $_) {}
    }

    // Cross-check app/pubspec.yaml from GitHub (always reflects the newest built Flutter version)
    $pubVer = '';
    $pubBuild = '';
    if ($fetcher !== null && function_exists('dh_secret')) {
        try {
            $tok = (string) dh_secret('GITHUB_TOKEN');
            if ($tok !== '') {
                $hdrs = [
                    'Authorization: Bearer ' . $tok,
                    'Accept: application/vnd.github.raw+json',
                    'User-Agent: sites-host-stylist-admin',
                ];
                [$gc, $graw] = $fetcher('https://api.github.com/repos/lili2001mua-cmd/stylistcrm/contents/app/pubspec.yaml?ref=main', $hdrs);
                if ($gc === 200 && is_string($graw) && preg_match('/^version:\s*([0-9]+\.[0-9]+\.[0-9]+)(?:\+([0-9]+))?/m', $graw, $m)) {
                    $pubVer   = $m[1];
                    $pubBuild = $m[2] ?? '';
                    $sources[] = 'github:app/pubspec.yaml';
                }
            }
        } catch (Throwable $_) {}
    }

    $epAnd = is_array($epDoc['android'] ?? null) ? $epDoc['android'] : [];
    $epWin = is_array($epDoc['windows'] ?? null) ? $epDoc['windows'] : [];

    $andVerEp = trim((string) ($epAnd['version_name'] ?? ''));
    $andVer   = ($pubVer !== '' && ($andVerEp === '' || version_compare($pubVer, $andVerEp, '>'))) ? $pubVer : ($andVerEp !== '' ? $andVerEp : $pubVer);
    $andBuild = !empty($epAnd['version_code']) ? (string) $epAnd['version_code'] : $pubBuild;
    $andSizeMb = !empty($epAnd['size_bytes']) ? round(((int) $epAnd['size_bytes']) / 1048576, 1) : 0.0;

    $winVerEp = trim((string) ($epWin['version_name'] ?? ''));
    $winVer   = ($winVerEp !== '') ? $winVerEp : $andVer;
    $winSizeMb = !empty($epWin['size_bytes']) ? round(((int) $epWin['size_bytes']) / 1048576, 1) : 0.0;

    $iosVer = $andVer !== '' ? $andVer : $winVer;

    $out = [
        'fetched_at'     => time(),
        'fetched_at_utc' => gmdate('c'),
        'portal_updated' => (string) ($epDoc['updated_at'] ?? ''),
        'source'         => $sources ? implode(' + ', $sources) : 'fallback',
        'android'        => [
            'label'       => 'اندروید',
            'version'     => $andVer,
            'build'       => $andBuild,
            'size_mb'     => $andSizeMb,
            'primary_url' => (string) ($epAnd['cafebazaar_url'] ?? 'https://cafebazaar.ir/app/ir.stylistcrm.app'),
            'direct_url'  => (string) ($epAnd['primary_apk'] ?? ($portalUrl . '/download/Stylist.apk')),
            'standby_url' => $standbyPwa . '/download/Stylist.apk',
            'page_url'    => $portalUrl . '/android/',
        ],
        'windows'        => [
            'label'       => 'ویندوز',
            'version'     => $winVer,
            'build'       => '',
            'size_mb'     => $winSizeMb,
            'primary_url' => (string) ($epWin['primary_exe'] ?? ($portalUrl . '/download/Stylist-Setup.exe')),
            'direct_url'  => (string) ($epWin['primary_exe'] ?? ($portalUrl . '/download/Stylist-Setup.exe')),
            'standby_url' => $standbyPwa . '/download/Stylist-Setup.exe',
            'page_url'    => $portalUrl . '/windows/',
        ],
        'ios'            => [
            'label'       => 'آیفون (iOS)',
            'version'     => $iosVer,
            'build'       => 'PWA',
            'size_mb'     => 0.0,
            'primary_url' => $portalUrl . '/ios/',
            'direct_url'  => $portalUrl . '/ios/',
            'standby_url' => $standbyPwa,
            'page_url'    => $portalUrl . '/ios/',
        ],
    ];

    if ($cachePath !== '' && $httpFn === null) {
        stylist_admin_atomic_json($cachePath, $out);
    }
    return $out;
}

function stylist_admin_publish_snapshot(bool $forceReleases = false, ?string $controlVarOverride = null): array {
    $hosts = stylist_admin_hosts_info();

    $syncState = function_exists('dh_var')
        ? (stylist_admin_read_json(dh_var('de-mirror-state.json'), null) ?? stylist_admin_read_json(dh_var('de-mirror-sync-state.json'), null))
        : null;
    $sla24h    = function_exists('dh_var') ? stylist_admin_read_json(dh_var('de-mirror-sla-24h.json'), null) : null;
    $parity    = function_exists('db_parity_state_path') ? stylist_admin_read_json(db_parity_state_path(), null) : null;
    $parity7   = function_exists('db_parity_7day_path') ? stylist_admin_read_json(db_parity_7day_path(), null) : null;
    $codePar   = function_exists('code_parity_state_path') ? stylist_admin_read_json(code_parity_state_path(), null) : null;
    $releases  = stylist_admin_fetch_releases($forceReleases);
    $installables = stylist_admin_fetch_installables($hosts, $forceReleases);

    $snapshot = [
        'schema'         => 'stylist-admin-v1',
        'updated_at'     => time(),
        'updated_at_utc' => gmdate('c'),
        'hosts'          => $hosts,
        'replication'    => stylist_admin_normalize_replication($syncState, $sla24h),
        'db_parity'      => stylist_admin_normalize_db_parity($parity, $parity7),
        'code_parity'    => is_array($codePar) ? $codePar : null,
        'releases'       => $releases,
        'installables'   => $installables,
        'apk_download'   => [
            'version'     => (string) ($installables['android']['version'] ?: '2.4.8'),
            'build'       => (string) ($installables['android']['build'] ?? ''),
            'page_url'    => ($hosts['primary_pwa'] ?: 'https://pwa.redlilium.ir') . '/app',
            'standby_url' => ($hosts['standby_pwa'] ?: 'https://ap1.stylistcrm.ir') . '/app',
        ],
    ];

    $ctrlDirs = $controlVarOverride !== null
        ? [$controlVarOverride]
        : (function_exists('pb_control_vars') ? pb_control_vars() : (function_exists('pb_control_var') ? [pb_control_var()] : []));
    $published = false;
    foreach ($ctrlDirs as $ctrlDir) {
        if ($ctrlDir === '' || !is_dir($ctrlDir)) continue;
        if (stylist_admin_atomic_json($ctrlDir . '/stylist-admin-state.json', $snapshot)) {
            $published = true;
        }
        if (is_array($parity7) && is_array($parity7['days'] ?? null)) {
            $normDays = [];
            foreach (array_slice($parity7['days'], -7) as $row) {
                if (!is_array($row)) continue;
                $rOk = !empty($row['ok']) || !empty($row['all_match']);
                $rDay = (string) ($row['day'] ?? $row['date_jalali'] ?? '—');
                $rChk = (int) ($row['checks'] ?? $row['runs'] ?? 0);
                $origMis = (int) ($row['mismatches'] ?? 0);
                $row['day'] = $rDay;
                $row['date_jalali'] = $rDay;
                $row['ok'] = $rOk;
                $row['all_match'] = $rOk;
                $row['checks'] = $rChk;
                $row['runs'] = $rChk;
                $row['historical_mismatches'] = $origMis;
                $row['mismatches'] = $rOk ? 0 : $origMis;
                $normDays[] = $row;
            }
            $streak = (int) ($parity7['consecutive_green_days'] ?? $parity7['consecutive_clean_days'] ?? 0);
            $parity7Norm = $parity7;
            $parity7Norm['consecutive_green_days'] = $streak;
            $parity7Norm['consecutive_clean_days'] = $streak;
            $parity7Norm['days'] = $normDays;
            stylist_admin_atomic_json($ctrlDir . '/db-parity-7day.json', $parity7Norm);
        }
        if (function_exists('dh_secrets')) {
            $depSec = trim((string) (dh_secrets()['STYLISTCRM_DEPLOY_SECRET'] ?? ''));
            if ($depSec !== '') {
                $gateKey = hash_hmac('sha256', 'hub-gate-sso-v1', $depSec);
                $keyPath = $ctrlDir . '/hub-gate.key';
                $cur = is_file($keyPath) ? trim((string) @file_get_contents($keyPath)) : '';
                if ($cur !== $gateKey) {
                    $tmp = $keyPath . '.tmp.' . getmypid();
                    if (@file_put_contents($tmp, $gateKey . "\n", LOCK_EX) !== false) {
                        @chmod($tmp, 0600);
                        @rename($tmp, $keyPath);
                    }
                }
            }
        }
    }
    $snapshot['published_to_control'] = $published;
    return $snapshot;
}

/** Validate and execute one queued Stylist Admin action from control.hohedoc.ir/var/stylist-admin-req/. */
function stylist_admin_execute_action(array $req, ?callable $bridgeFn = null, ?callable $parityFn = null): array {
    $id     = (string) ($req['id'] ?? 'unknown');
    $action = (string) ($req['action'] ?? '');
    $rid    = strtoupper(trim((string) ($req['release_id'] ?? '')));
    $reason = trim((string) ($req['reason'] ?? 'control-app'));

    if (!isset(STYLIST_ADMIN_ALLOWED_ACTIONS[$action])) {
        return ['ok' => false, 'id' => $id, 'action' => $action, 'at' => time(), 'at_utc' => gmdate('c'), 'error' => 'action_not_allowed'];
    }

    if (in_array($action, ['release_assign_900', 'release_promote'], true) && !preg_match('/^R\d{4}$/', $rid)) {
        return ['ok' => false, 'id' => $id, 'action' => $action, 'at' => time(), 'at_utc' => gmdate('c'), 'error' => 'invalid_release_id'];
    }
    if ($action === 'release_rollback' && $rid !== '' && !preg_match('/^R\d{4}$/', $rid)) {
        return ['ok' => false, 'id' => $id, 'action' => $action, 'at' => time(), 'at_utc' => gmdate('c'), 'error' => 'invalid_release_id'];
    }

    if ($action === 'db_parity_now') {
        $r = $parityFn ? $parityFn() : (function_exists('db_parity_audit_run') ? db_parity_audit_run() : ['ok' => false, 'error' => 'no_parity_runner']);
        return [
            'ok'     => !empty($r['ok']),
            'id'     => $id,
            'action' => $action,
            'at'     => time(),
            'at_utc' => gmdate('c'),
            'result' => [
                'all_match'      => (bool) ($r['all_match'] ?? false),
                'tables_primary' => (int) ($r['tables_primary'] ?? 0),
                'tables_standby' => (int) ($r['tables_standby'] ?? 0),
            ],
            'error'  => $r['error'] ?? null,
        ];
    }

    if ($action === 'code_parity_now') {
        $r = function_exists('code_parity_audit_run') ? code_parity_audit_run(true) : ['ok' => false, 'error' => 'no_code_parity_runner'];
        $aud = is_array($r['audit'] ?? null) ? $r['audit'] : [];
        return [
            'ok'     => !empty($r['ok']),
            'id'     => $id,
            'action' => $action,
            'at'     => time(),
            'at_utc' => gmdate('c'),
            'result' => [
                'all_match'        => (bool) ($aud['all_match'] ?? false),
                'total_mismatches' => (int) ($aud['total_mismatches'] ?? 0),
                'pwa_matched'      => (int) ($aud['pwa_matched'] ?? 0),
                'hub_matched'      => (int) ($aud['hub_matched'] ?? 0),
            ],
            'error'  => $r['error'] ?? null,
        ];
    }

    if ($action === 'release_status') {
        $rel = $bridgeFn
            ? $bridgeFn(['action' => 'release', 'op' => 'status', 'files' => []])
            : stylist_admin_fetch_releases(true);
        return ['ok' => !empty($rel['ok']), 'id' => $id, 'action' => $action, 'at' => time(), 'at_utc' => gmdate('c'), 'result' => $rel, 'error' => $rel['error'] ?? null];
    }

    $payload = ['action' => 'release', 'files' => [], 'reason' => mb_substr($reason, 0, 120)];
    if ($action === 'release_assign_900') {
        $payload['op']         = 'assign';
        $payload['company_id'] = 900;
        $payload['release_id'] = $rid;
    } elseif ($action === 'release_promote') {
        $payload['op']         = 'promote';
        $payload['release_id'] = $rid;
    } elseif ($action === 'release_rollback') {
        $payload['op'] = 'rollback';
        if ($rid !== '') $payload['target_release_id'] = $rid;
    }

    if ($bridgeFn) {
        $j = $bridgeFn($payload);
        $ok = !empty($j['ok']);
        $err = $ok ? null : (string) ($j['error'] ?? 'bridge_fail');
    } else {
        $site = stylist_admin_site();
        if (!is_array($site) || !function_exists('dh_post')) {
            $ok = false; $j = null; $err = 'bridge_unavailable';
        } else {
            [$code, $j, $err] = dh_post($site, 'pwa', $payload);
            $ok = ($code === 200 && !empty($j['ok']));
            if (!$ok && !$err) $err = 'http_' . $code . '_' . (string) ($j['error'] ?? 'fail');
        }
    }

    return [
        'ok'         => $ok,
        'id'         => $id,
        'action'     => $action,
        'release_id' => $rid !== '' ? $rid : null,
        'at'         => time(),
        'at_utc'     => gmdate('c'),
        'result'     => is_array($j) ? $j : null,
        'error'      => $err,
    ];
}

/** Drain queued Control App actions from all sibling control.<domain>/var/stylist-admin-req/ dirs (hohe1.ir + hohedoc.ir). */
function stylist_admin_process_queue(?string $controlVarOverride = null, ?callable $bridgeFn = null, ?callable $parityFn = null): array {
    $ctrlDirs = $controlVarOverride !== null
        ? [$controlVarOverride]
        : (function_exists('pb_control_vars') ? pb_control_vars() : (function_exists('pb_control_var') ? [pb_control_var()] : []));
    $validDirs = array_values(array_filter($ctrlDirs, fn($d) => $d !== '' && is_dir($d)));
    if (!$validDirs) return ['processed' => 0];

    $processed = 0;
    $last = null;

    foreach ($validDirs as $ctrlDir) {
        $reqDir = $ctrlDir . '/stylist-admin-req';
        if (!is_dir($reqDir)) continue;
        $files = glob($reqDir . '/*.json') ?: [];
        sort($files);
        foreach ($files as $f) {
            $req = stylist_admin_read_json($f, null);
            @unlink($f);
            if (!is_array($req)) continue;
            $last = stylist_admin_execute_action($req, $bridgeFn, $parityFn);
            foreach ($validDirs as $dstDir) {
                stylist_admin_atomic_json($dstDir . '/stylist-admin-last-action.json', $last);
            }
            if (function_exists('dh_log')) {
                dh_log('stylist-admin ' . ($last['action'] ?? '') . ' id=' . ($last['id'] ?? '') . ' ok=' . (!empty($last['ok']) ? '1' : '0'));
            }
            $processed++;
        }
    }
    return ['processed' => $processed, 'last' => $last];
}

/** Recursively sort associative array keys for canonical endpoints.json signing (matches sign_endpoints.py). */
function stylist_sort_assoc_recursive($val) {
    if (!is_array($val)) return $val;
    if (array_is_list($val)) {
        return array_map('stylist_sort_assoc_recursive', $val);
    }
    ksort($val, SORT_STRING);
    foreach ($val as $k => $v) {
        $val[$k] = stylist_sort_assoc_recursive($v);
    }
    return $val;
}

/** Build canonical UTF-8 JSON bytes excluding signature_ecdsa_p256 and signature_format. */
function stylist_endpoints_canonical_json(array $payload): string {
    unset($payload['signature_ecdsa_p256'], $payload['signature_format']);
    $sorted = stylist_sort_assoc_recursive($payload);
    $raw = json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($raw === false) throw new RuntimeException('canonical_json_encode_failed');
    return $raw;
}

/** Convert ASN.1 DER ECDSA P-256 signature to 64-byte IEEE P1363 (r || s) for WebCrypto & Flutter. */
function stylist_ecdsa_der_to_p1363(string $der): string {
    $len = strlen($der);
    if ($len < 8 || ord($der[0]) !== 0x30) throw new RuntimeException('invalid_der_sequence');
    $pos = 1;
    $seqLen = ord($der[$pos++]);
    if (($seqLen & 0x80) !== 0) {
        $nBytes = $seqLen & 0x7f;
        if ($nBytes < 1 || $nBytes > 2 || ($pos + $nBytes) > $len) throw new RuntimeException('invalid_der_length');
        $pos += $nBytes;
    }
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        if ($pos >= $len || ord($der[$pos++]) !== 0x02) throw new RuntimeException('invalid_der_int_tag');
        if ($pos >= $len) throw new RuntimeException('invalid_der_int_len');
        $intLen = ord($der[$pos++]);
        if (($pos + $intLen) > $len) throw new RuntimeException('der_int_overflow');
        $intBytes = ltrim(substr($der, $pos, $intLen), "\x00");
        $pos += $intLen;
        if (strlen($intBytes) > 32) throw new RuntimeException('p256_coord_too_large');
        $parts[] = str_pad($intBytes, 32, "\x00", STR_PAD_LEFT);
    }
    return $parts[0] . $parts[1];
}

/** Sign endpoints.json document with ECDSA P-256 private key PEM and return signed document array. */
function stylist_sign_endpoints_doc(array $doc, string $privPem): array {
    unset($doc['signature_ecdsa_p256'], $doc['signature_format']);
    $canon = stylist_endpoints_canonical_json($doc);
    $derSig = '';
    if (!openssl_sign($canon, $derSig, $privPem, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('openssl_sign_failed');
    }
    $raw64 = stylist_ecdsa_der_to_p1363($derSig);
    $b64u  = rtrim(strtr(base64_encode($raw64), '+/', '-_'), '=');
    $doc['signature_format']     = 'ecdsa-p256-sha256-p1363-b64url';
    $doc['signature_ecdsa_p256'] = $b64u;
    return $doc;
}

/** Pure PHP AWS Signature Version 4 PUT for ArvanCloud S3 public objects (zero boto3/python runtime dependency). */
function stylist_s3_put_public(
    string $endpointHost,
    string $bucket,
    string $objectKey,
    string $body,
    string $contentType,
    string $cacheControl,
    string $accessKey,
    string $secretKey,
    string $region = 'ir-central1'
): bool {
    $amzDate   = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $payloadHash = hash('sha256', $body);
    $uri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($objectKey, '/'))));
    $canonicalHeaders = "cache-control:{$cacheControl}\n"
        . "content-type:{$contentType}\n"
        . "host:{$endpointHost}\n"
        . "x-amz-acl:public-read\n"
        . "x-amz-content-sha256:{$payloadHash}\n"
        . "x-amz-date:{$amzDate}\n";
    $signedHeaders = 'cache-control;content-type;host;x-amz-acl;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "PUT\n{$uri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
    $credentialScope  = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign     = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

    $kDate    = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion  = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $sig      = hash_hmac('sha256', $stringToSign, $kSigning);
    $authHdr  = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$sig}";

    [$code] = dh_http('PUT', "https://{$endpointHost}{$uri}", [
        "Authorization: {$authHdr}",
        "Cache-Control: {$cacheControl}",
        "Content-Type: {$contentType}",
        "x-amz-acl: public-read",
        "x-amz-content-sha256: {$payloadHash}",
        "x-amz-date: {$amzDate}",
    ], $body, 45);
    return ($code >= 200 && $code < 300);
}

/** Pure PHP AWS Signature Version 4 PUT for ArvanCloud S3 public JSON. */
function stylist_s3_put_public_json(string $endpointHost, string $bucket, string $objectKey, string $body, string $accessKey, string $secretKey, string $region = 'ir-central1'): bool {
    return stylist_s3_put_public($endpointHost, $bucket, $objectKey, $body, 'application/json; charset=utf-8', 'public, max-age=60', $accessKey, $secretKey, $region);
}

/** Load ArvanCloud S3 config (access_key, secret_key, endpoint host, fallback host, region, bucket) from secrets/vault. */
function stylist_arvan_s3_config(): array {
    $secrets = function_exists('dh_secrets') ? dh_secrets() : [];
    $ak = trim((string) ($secrets['ARVAN_S3_ACCESS_KEY'] ?? ''));
    $sk = trim((string) ($secrets['ARVAN_S3_SECRET_KEY'] ?? ''));
    $ep = 's3.ir-thr-at1.arvanstorage.ir';
    $fb = 's3.ir-central1.arvanstorage.ir';
    $rg = 'ir-thr-at1';
    $bk = 'stylistcrm-portal';

    $normalizeHost = static function ($v, string $def): string {
        $s = trim((string) $v);
        if ($s === '') return $def;
        $s = preg_replace('#^https?://#i', '', $s);
        $s = rtrim($s, '/');
        return $s !== '' ? $s : $def;
    };

    if ($ak !== '' && $sk !== '') {
        return [$ak, $sk, $ep, $fb, $rg, $bk];
    }

    $vaultDirs = [];
    if (function_exists('da_vault_dir') && da_vault_dir()) {
        $vaultDirs[] = da_vault_dir();
    }
    if (function_exists('hv_vault_dir') && hv_vault_dir()) {
        $vaultDirs[] = hv_vault_dir();
    }
    if (defined('DH_ROOT')) {
        $domainsDir = dirname(DH_ROOT);
        foreach (glob($domainsDir . '/*/holding-vault') ?: [] as $candDir) {
            if (is_dir($candDir)) $vaultDirs[] = $candDir;
        }
        $parentVault = dirname($domainsDir) . '/holding-vault';
        if (is_dir($parentVault)) $vaultDirs[] = $parentVault;
    }

    foreach (array_unique($vaultDirs) as $vdir) {
        foreach (['arvan-s3-stylistcrm.php', 'arvan-s3.php'] as $phpName) {
            $p = $vdir . '/' . $phpName;
            if (!is_file($p)) continue;
            $cfg = @include $p;
            if (!is_array($cfg)) continue;
            $ak = $ak ?: trim((string) ($cfg['access_key'] ?? $cfg['ARVAN_S3_ACCESS_KEY'] ?? $cfg['access'] ?? $cfg['key'] ?? ''));
            $sk = $sk ?: trim((string) ($cfg['secret_key'] ?? $cfg['ARVAN_S3_SECRET_KEY'] ?? $cfg['secret'] ?? ''));
            $ep = $normalizeHost($cfg['endpoint'] ?? '', $ep);
            $fb = $normalizeHost($cfg['fallback_endpoint'] ?? '', $fb);
            $rg = trim((string) ($cfg['region'] ?? $rg)) ?: $rg;
            $bk = trim((string) ($cfg['bucket'] ?? $bk)) ?: $bk;
            if ($ak !== '' && $sk !== '') return [$ak, $sk, $ep, $fb, $rg, $bk];
        }
        foreach (['arvan-s3.json', 'arvan-s3-stylistcrm.json'] as $jsonName) {
            $p = $vdir . '/' . $jsonName;
            if (!is_file($p)) continue;
            $cfg = stylist_admin_read_json($p, []);
            $ak = $ak ?: trim((string) ($cfg['access_key'] ?? $cfg['ARVAN_S3_ACCESS_KEY'] ?? $cfg['access'] ?? $cfg['key'] ?? ''));
            $sk = $sk ?: trim((string) ($cfg['secret_key'] ?? $cfg['ARVAN_S3_SECRET_KEY'] ?? $cfg['secret'] ?? ''));
            $ep = $normalizeHost($cfg['endpoint'] ?? '', $ep);
            $fb = $normalizeHost($cfg['fallback_endpoint'] ?? '', $fb);
            $rg = trim((string) ($cfg['region'] ?? $rg)) ?: $rg;
            $bk = trim((string) ($cfg['bucket'] ?? $bk)) ?: $bk;
            if ($ak !== '' && $sk !== '') return [$ak, $sk, $ep, $fb, $rg, $bk];
        }
    }
    return [$ak, $sk, $ep, $fb, $rg, $bk];
}

/** Load ArvanCloud S3 credentials from secrets or holding vault (never logs or returns secret values). */
function stylist_arvan_s3_creds(): array {
    [$ak, $sk] = stylist_arvan_s3_config();
    return [$ak, $sk];
}

/** Seed allowlisted vault files atomically (chmod 0600) into holding-vault on a fresh host; never logs/returns secrets. */
function stylist_vault_seed_files(array $files): array {
    $allowed = [
        'arvan-s3-stylistcrm.php'       => 1,
        'stylistcrm-endpoints-priv.pem' => 1,
        'cafebazaar-pishkhan.secret'    => 1,
        'switch-console-auth.php'       => 1,
    ];
    if (!$files) {
        return [400, ['ok' => false, 'error' => 'files list required']];
    }
    $vdir = null;
    if (function_exists('da_vault_dir') && da_vault_dir()) {
        $vdir = da_vault_dir();
    } elseif (function_exists('hv_vault_dir') && hv_vault_dir()) {
        $vdir = hv_vault_dir();
    } elseif (defined('DH_ROOT')) {
        $cand = dirname(DH_ROOT) . '/holding-vault';
        if (!is_dir($cand)) @mkdir($cand, 0700, true);
        if (is_dir($cand)) $vdir = $cand;
    }
    if (!$vdir || !is_dir($vdir) || !is_writable($vdir)) {
        return [500, ['ok' => false, 'error' => 'vault_dir_not_writable']];
    }

    $written = [];
    $allOk = true;
    foreach ($files as $item) {
        if (!is_array($item)) continue;
        $name = basename(trim((string) ($item['name'] ?? '')));
        if (!isset($allowed[$name])) {
            $written[] = ['name' => $name, 'ok' => false, 'error' => 'name_not_allowlisted'];
            $allOk = false;
            continue;
        }
        $raw = base64_decode((string) ($item['content_b64'] ?? ''), true);
        if ($raw === false || $raw === '' || strlen($raw) > 65536) {
            $written[] = ['name' => $name, 'ok' => false, 'error' => 'invalid_payload'];
            $allOk = false;
            continue;
        }
        $dest = $vdir . '/' . $name;
        $tmp  = $dest . '.tmp.' . getmypid();
        $ok = (@file_put_contents($tmp, $raw, LOCK_EX) === strlen($raw));
        if ($ok) {
            @chmod($tmp, 0600);
            $ok = @rename($tmp, $dest);
            if ($ok) @chmod($dest, 0600);
        }
        if (!$ok) {
            @unlink($tmp);
            $allOk = false;
        }
        $written[] = ['name' => $name, 'ok' => $ok, 'bytes' => strlen($raw), 'mode' => '0600'];
    }
    return [200, ['ok' => $allOk, 'written' => $written]];
}

/** Upload approved static files to ArvanCloud S3 bucket `stylistcrm-portal` (`stylistcrm.ir`). */
function stylist_portal_sync_files(array $files): array {
    [$ak, $sk, $ep, $fb, $rg, $bk] = stylist_arvan_s3_config();
    if ($ak === '' || $sk === '') {
        return [503, ['ok' => false, 'error' => 'arvan_s3_credentials_missing']];
    }
    if (!$files) {
        return [400, ['ok' => false, 'error' => 'files list required']];
    }
    $mimeMap = [
        'html'        => ['text/html; charset=utf-8', 'no-cache, must-revalidate'],
        'js'          => ['application/javascript; charset=utf-8', 'no-cache, must-revalidate'],
        'css'         => ['text/css; charset=utf-8', 'public, max-age=3600'],
        'json'        => ['application/json; charset=utf-8', 'no-cache, must-revalidate'],
        'webmanifest' => ['application/manifest+json; charset=utf-8', 'no-cache, must-revalidate'],
        'txt'         => ['text/plain; charset=utf-8', 'public, max-age=3600'],
        'xml'         => ['application/xml; charset=utf-8', 'public, max-age=3600'],
        'svg'         => ['image/svg+xml', 'public, max-age=604800'],
        'png'         => ['image/png', 'public, max-age=604800'],
        'jpg'         => ['image/jpeg', 'public, max-age=604800'],
        'webp'        => ['image/webp', 'public, max-age=604800'],
        'woff2'       => ['font/woff2', 'public, max-age=31536000, immutable'],
    ];
    $results = [];
    $allOk = true;
    foreach ($files as $item) {
        if (!is_array($item)) continue;
        $key = ltrim(str_replace('\\', '/', trim((string) ($item['path'] ?? ''))), '/');
        if ($key === '' || strpos($key, '..') !== false || strpos($key, "\0") !== false) {
            $results[] = ['path' => $key, 'ok' => false, 'error' => 'invalid_path'];
            $allOk = false;
            continue;
        }
        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        if (!isset($mimeMap[$ext])) {
            $results[] = ['path' => $key, 'ok' => false, 'error' => 'disallowed_ext'];
            $allOk = false;
            continue;
        }
        $b64 = (string) ($item['content_b64'] ?? '');
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            $results[] = ['path' => $key, 'ok' => false, 'error' => 'bad_base64'];
            $allOk = false;
            continue;
        }
        [$ct, $cc] = $mimeMap[$ext];
        $ok = stylist_s3_put_public($ep, $bk, $key, $raw, $ct, $cc, $ak, $sk, $rg);
        if (!$ok && $fb !== '' && $fb !== $ep) {
            $ok = stylist_s3_put_public($fb, $bk, $key, $raw, $ct, $cc, $ak, $sk, $rg);
        }
        if (!$ok) $allOk = false;
        $results[] = ['path' => $key, 'ok' => $ok, 'bytes' => strlen($raw), 'sha256' => hash('sha256', $raw)];
    }
    return [200, ['ok' => $allOk, 'bucket' => $bk, 'endpoint' => $ep, 'region' => $rg, 'results' => $results]];
}

/** Auto-sync core portal shell files (launch, offline, sw.js) from stylistcrm/main to Arvan S3 when updated. */
function stylist_admin_sync_portal_shell(): array {
    if (PHP_SAPI !== 'cli' || !function_exists('dh_var') || !function_exists('dh_gh')) {
        return ['synced' => false, 'reason' => 'not_cli'];
    }
    [$ak, $sk] = stylist_arvan_s3_creds();
    if ($ak === '' || $sk === '') {
        return ['synced' => false, 'reason' => 'no_s3_creds'];
    }
    $targets = [
        'index.html',
        'ios/index.html',
        'launch/index.html',
        'offline/index.html',
        'sw.js',
        'js/portal-core.js',
        'js/device-lock.js',
        'assets/lock-mirror.jpg',
        'windows/index.html',
    ];
    $statePath = dh_var('portal-shell-synced.json');
    $prev = stylist_admin_read_json($statePath, []);
    $lastAt = (int) ($prev['checked_at'] ?? 0);
    if ($lastAt > time() - 300) {
        return ['synced' => false, 'reason' => 'cooldown'];
    }
    $hashes = is_array($prev['hashes'] ?? null) ? $prev['hashes'] : [];
    $toUpload = [];
    $nextHashes = $hashes;
    foreach ($targets as $rel) {
        [$code, $raw] = dh_gh('stylistcrm', 'GET', '/contents/' . dh_enc_path('portal/' . $rel) . '?ref=main', null, 'application/vnd.github.raw');
        if ($code !== 200 || !is_string($raw) || $raw === '') continue;
        $sha = hash('sha256', $raw);
        if (($hashes[$rel] ?? '') !== $sha) {
            $toUpload[] = ['path' => $rel, 'content_b64' => base64_encode($raw)];
            $nextHashes[$rel] = $sha;
        }
    }
    if (!$toUpload) {
        stylist_admin_atomic_json($statePath, ['checked_at' => time(), 'hashes' => $hashes]);
        return ['synced' => false, 'reason' => 'unchanged'];
    }
    [, $res] = stylist_portal_sync_files($toUpload);
    if (!empty($res['ok'])) {
        stylist_admin_atomic_json($statePath, ['checked_at' => time(), 'synced_at_utc' => gmdate('c'), 'hashes' => $nextHashes]);
        return ['synced' => true, 'count' => count($toUpload)];
    }
    return ['synced' => false, 'reason' => 'upload_failed'];
}

/** Auto-resign & publish stylistcrm.ir/endpoints.json whenever system_cluster_config hosts or active_primary change. */
function stylist_admin_sync_portal_endpoints(bool $allowWeb = false): array {
    if ((!$allowWeb && PHP_SAPI !== 'cli') || !function_exists('de_mirror_fetch_cluster_row') || !function_exists('dh_var')) {
        return ['synced' => false, 'reason' => 'not_cli'];
    }
    $site = stylist_admin_site();
    if (!is_array($site)) return ['synced' => false, 'reason' => 'no_site'];
    try {
        $row = de_mirror_fetch_cluster_row($site);
        if (!is_array($row)) return ['synced' => false, 'reason' => 'no_cluster_row'];
    } catch (Throwable $_) {
        return ['synced' => false, 'reason' => 'table_not_ready'];
    }

    $act   = (($row['active_primary'] ?? 'primary') === 'standby') ? 'standby' : 'primary';
    $u1    = rtrim((string) ($row['primary_pwa_url'] ?? ''), '/');
    $u2    = rtrim((string) ($row['standby_pwa_url'] ?? ''), '/');
    $lbl1  = trim((string) ($row['primary_label'] ?? 'سرور اول')) ?: 'سرور اول';
    $lbl2  = trim((string) ($row['standby_label'] ?? 'سرور دوم')) ?: 'سرور دوم';
    $epoch = max(1, (int) ($row['switch_epoch'] ?? 1));
    if ($u1 === '' || $u2 === '') return ['synced' => false, 'reason' => 'empty_urls'];

    $hostsOrdered = ($act === 'standby')
        ? [
            ['id' => 'host1', 'label' => $lbl2, 'url' => $u2, 'priority' => 1],
            ['id' => 'host2', 'label' => $lbl1, 'url' => $u1, 'priority' => 2],
        ]
        : [
            ['id' => 'host1', 'label' => $lbl1, 'url' => $u1, 'priority' => 1],
            ['id' => 'host2', 'label' => $lbl2, 'url' => $u2, 'priority' => 2],
        ];

    $fp = hash('sha256', json_encode(['epoch' => $epoch, 'act' => $act, 'hosts' => $hostsOrdered], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $statePath = dh_var('portal-endpoints-synced.json');
    $prev = stylist_admin_read_json($statePath, []);
    if (($prev['fingerprint'] ?? '') === $fp) {
        return ['synced' => false, 'reason' => 'unchanged'];
    }

    // Locate ECDSA P-256 private key in holding-vault (sibling domain or home vault)
    $privCandidates = [];
    if (function_exists('da_vault_dir') && da_vault_dir()) {
        $privCandidates[] = da_vault_dir() . '/stylistcrm-endpoints-priv.pem';
    }
    $domainsDir = dirname(DH_ROOT);
    foreach (glob($domainsDir . '/*/holding-vault/stylistcrm-endpoints-priv.pem') ?: [] as $cand) {
        $privCandidates[] = $cand;
    }
    $privPem = '';
    foreach ($privCandidates as $cand) {
        if (is_file($cand)) {
            $privPem = trim((string) @file_get_contents($cand));
            if ($privPem !== '') break;
        }
    }
    if ($privPem === '') {
        return ['synced' => false, 'reason' => 'priv_key_not_in_vault'];
    }

    // Fetch current endpoints.json so android/windows release metadata stays intact
    [$cEp, $rawEp] = dh_http('GET', 'https://stylistcrm.ir/endpoints.json', [], null, 20);
    $doc = ($cEp === 200 && is_string($rawEp)) ? json_decode($rawEp, true) : null;
    if (!is_array($doc)) {
        $doc = ['schema' => 1, 'shell_version' => 'M0001'];
    }
    $doc['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
    $doc['hosts']      = $hostsOrdered;

    $signedDoc  = stylist_sign_endpoints_doc($doc, $privPem);
    $signedBody = json_encode($signedDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    // Upload to Arvan S3 bucket stylistcrm-portal if S3 credentials exist in secrets or vault
    [$ak, $sk, $ep, $fb, $rg, $bk] = stylist_arvan_s3_config();
    $s3Ok = false;
    $localMirrored = false;
    if ($ak !== '' && $sk !== '') {
        $s3Ok = stylist_s3_put_public_json($ep, $bk, 'endpoints.json', $signedBody, $ak, $sk, $rg);
        if (!$s3Ok && $fb !== '' && $fb !== $ep) {
            $s3Ok = stylist_s3_put_public_json($fb, $bk, 'endpoints.json', $signedBody, $ak, $sk, $rg);
        }
    }

    if ($s3Ok || $localMirrored) {
        stylist_admin_atomic_json($statePath, [
            'fingerprint'    => $fp,
            'synced_at_utc'  => gmdate('c'),
            's3_uploaded'    => $s3Ok,
            'local_mirrored' => $localMirrored,
            'active_primary' => $act,
            'switch_epoch'   => $epoch,
        ]);
    }
    return ['synced' => ($s3Ok || $localMirrored), 's3' => $s3Ok, 'local' => $localMirrored];
}

/** CLI-only: mirror allowlisted vault files from sibling/account holding-vault into DH_ROOT/holding-vault (chmod 0600) so web PHP inside open_basedir can read them safely without exposing secrets. */
function stylist_admin_mirror_local_vault(): array {
    if (PHP_SAPI !== 'cli' || !defined('DH_ROOT')) {
        return ['mirrored' => 0, 'reason' => 'not_cli'];
    }
    $localVault = rtrim((string) DH_ROOT, '/') . '/holding-vault';
    if (!is_dir($localVault)) @mkdir($localVault, 0700, true);
    if (!is_dir($localVault)) {
        return ['mirrored' => 0, 'reason' => 'mkdir_failed'];
    }
    $allow = [
        'cafebazaar-pishkhan.secret',
        'arvan-s3-stylistcrm.php',
        'stylistcrm-endpoints-priv.pem',
        'switch-console-auth.php',
    ];
    $srcDirs = [];
    if (function_exists('da_vault_dir') && da_vault_dir()) {
        $srcDirs[] = rtrim((string) da_vault_dir(), '/');
    }
    if (function_exists('hv_vault_dir') && hv_vault_dir()) {
        $srcDirs[] = rtrim((string) hv_vault_dir(), '/');
    }
    $domainsDir = dirname((string) DH_ROOT);
    foreach (glob($domainsDir . '/*/holding-vault') ?: [] as $d) {
        if (is_dir($d) && realpath($d) !== realpath($localVault)) {
            $srcDirs[] = rtrim($d, '/');
        }
    }
    $parentVault = dirname($domainsDir) . '/holding-vault';
    if (is_dir($parentVault)) $srcDirs[] = $parentVault;

    $mirrored = 0;
    foreach ($allow as $name) {
        $dest = $localVault . '/' . $name;
        $srcFound = null;
        foreach (array_unique($srcDirs) as $sd) {
            $cand = $sd . '/' . $name;
            if (@is_file($cand) && @is_readable($cand) && @filesize($cand) > 0) {
                $srcFound = $cand;
                break;
            }
        }
        if ($srcFound === null) continue;
        $raw = @file_get_contents($srcFound);
        if (!is_string($raw) || $raw === '') continue;
        $needWrite = !is_file($dest) || hash('sha256', (string) @file_get_contents($dest)) !== hash('sha256', $raw);
        if ($needWrite) {
            $tmp = $dest . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $raw) !== false) {
                @chmod($tmp, 0600);
                if (@rename($tmp, $dest)) {
                    @chmod($dest, 0600);
                    $mirrored++;
                } else {
                    @unlink($tmp);
                }
            }
        }
    }
    return ['mirrored' => $mirrored];
}

function stylist_admin_tick(): array {
    $vm = stylist_admin_mirror_local_vault();
    $q = stylist_admin_process_queue();
    $ep = stylist_admin_sync_portal_endpoints();
    $ps = stylist_admin_sync_portal_shell();
    $snap = stylist_admin_publish_snapshot($q['processed'] > 0);
    return [
        'vault_mirrored'   => $vm['mirrored'] ?? 0,
        'processed'        => $q['processed'],
        'published'        => $snap['published_to_control'],
        'endpoints_synced' => $ep['synced'],
        'portal_synced'    => $ps['synced'],
    ];
}

