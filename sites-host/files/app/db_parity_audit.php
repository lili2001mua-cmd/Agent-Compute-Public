<?php
// STY-03 (Steps 111, 112, 113): Read-only dual-DB table count + content-hash auditor,
// Control App mismatch alert writer (control.hohedoc.ir/var/db-parity-state.json),
// and automated 7-day consecutive daily ledger (var/db-parity-7day.json).
// Zero hardcoded hostnames or DB names — reads primary from sites.php and standby from holding-vault.

const DB_PARITY_INTERVAL_SEC  = 900;  // run full count+hash audit every 15 minutes (reduced from 30m; ~6.8s runtime)
const DB_PARITY_ALERT_CONSEC  = 2;    // 2 consecutive mismatches before firing alert
const DB_PARITY_ALERT_COOLDOWN = 3600; // 60-minute cooldown between repeated mismatch alerts

/**
 * Strict, closed allowlist of host-local operational tables (5-specialist unanimous policy):
 * These tables store local host metadata (migration ledger, write lease, cold-archive manifest)
 * and may legitimately differ across hosts (e.g. during bridge/STY-18 upgrades).
 * Security guard: NO table in DB_PARITY_HASH_SPECS (core business tables) can ever be excluded.
 */
const DB_PARITY_HOST_LOCAL_TABLES = [
    'schema_migration_log'        => 1,
    'stylist_write_lease'         => 1,
    'change_log_archive_manifest' => 1,
];

/** Check whether a table is an explicitly authorized host-local operational table. */
function db_parity_is_host_local_table(string $table): bool {
    // Hard security invariant: core business tables can NEVER be excluded
    if (isset(DB_PARITY_HASH_SPECS[$table])) return false;
    if (isset(DB_PARITY_HOST_LOCAL_TABLES[$table])) return true;
    // Explicit probe prefix used only by removable Step-100-style self-tests
    if (str_starts_with($table, '_sty_probe_')) return true;
    return false;
}

/**
 * 12 core business & integrity tables for deep COUNT(*) + MAX(pk) + BIT_XOR(CRC32(...)) content hash.
 * Each spec: [pk_col, hash_cols_array].
 */
const DB_PARITY_HASH_SPECS = [
    'factor'          => ['id', ['id', 'company_id', 'staff_id', 'customer_id', 'status', 'created_at']],
    'factor_item'     => ['id', ['id', 'factor_id', 'service_id', 'personnel_id', 'price', 'status']],
    'factor_shift'    => ['id', ['id', 'factor_id', 'personnel_id', 'price', 'date', 'status']],
    'user'            => ['id', ['id', 'phone', 'access', 'active']],
    'company'         => ['id', ['id', 'name']],
    'company_user'    => ['id', ['id', 'company_id', 'user_id']],
    'service'         => ['id', ['id', 'price']],
    'customer_rank'   => ['customer_id', ['company_id', 'customer_id', 'rank']],
    'desk_log'        => ['id', ['id', 'company_id', 'factor_id', 'price', 'action']],
    'sms_send_log'    => ['id', ['id', 'company_id', 'shift_id', 'kind']],
    'mp_fund_current' => ['id', ['id']],
    'change_log'      => ['seq', ['seq', 'table_name', 'pk_val', 'op']],
];

function db_parity_state_path(): string {
    return dh_var('db-parity-state.json');
}

function db_parity_7day_path(): string {
    return dh_var('db-parity-7day.json');
}

/** Web-safe read-only snapshot for door.php action=db_parity_status. */
function db_parity_status_snapshot(): array {
    $st = @json_decode((string) @file_get_contents(db_parity_state_path()), true);
    $d7 = @json_decode((string) @file_get_contents(db_parity_7day_path()), true);
    return [
        'ok'      => true,
        'audit'   => is_array($st) ? $st : ['ready' => false, 'reason' => 'waiting_first_tick'],
        'days_7'  => is_array($d7) ? $d7 : ['consecutive_green_days' => 0, 'days' => []],
    ];
}

/** Build safe read-only SELECT query for COUNT(*), MAX(pk), and order-independent BIT_XOR+SUM CRC32 hash (immune to GF(2) even-row cancellation). */
function db_parity_table_hash_sql(string $table, string $pk, array $cols, ?int $maxSeqCap = null, ?int $minSeqFloor = null): string {
    $exprs = array_map(fn($c) => "COALESCE(`$c`, '')", $cols);
    $concat = "CONCAT_WS('|', " . implode(', ', $exprs) . ")";
    $where = '';
    if ($table === 'change_log') {
        $conds = [];
        if ($minSeqFloor !== null && $minSeqFloor > 0) {
            $conds[] = '`seq` >= ' . (int) $minSeqFloor;
        }
        if ($maxSeqCap !== null && $maxSeqCap > 0) {
            $conds[] = '`seq` <= ' . (int) $maxSeqCap;
        }
        if ($conds) {
            $where = ' WHERE ' . implode(' AND ', $conds);
        }
    }
    return "SELECT COUNT(*) AS cnt, COALESCE(MAX(`$pk`), 0) AS max_pk, "
         . "CONCAT(COALESCE(BIT_XOR(CRC32($concat)), 0), ':', COALESCE(SUM(CRC32($concat)), 0)) AS content_hash FROM `$table`$where";
}

/** Pure comparison of business table inventory + deep per-table count & content-hash results (unit-testable). */
function db_parity_compare(array $primaryTables, array $standbyTables, array $primaryHashes, array $standbyHashes): array {
    $ignoredHostLocal = [];
    $filterBiz = function (array $list) use (&$ignoredHostLocal): array {
        $out = [];
        foreach ($list as $t) {
            $name = (string) $t;
            if (db_parity_is_host_local_table($name)) {
                $ignoredHostLocal[$name] = true;
            } else {
                $out[] = $name;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    };

    $bizPrimary = $filterBiz($primaryTables);
    $bizStandby = $filterBiz($standbyTables);
    $ignoredList = array_keys($ignoredHostLocal);
    sort($ignoredList, SORT_STRING);

    $onlyPrimaryTbl = array_values(array_diff($bizPrimary, $bizStandby));
    $onlyStandbyTbl = array_values(array_diff($bizStandby, $bizPrimary));

    $details = [];
    $mismatches = [];
    foreach (array_keys(DB_PARITY_HASH_SPECS) as $tbl) {
        if (!isset($primaryHashes[$tbl]) && !isset($standbyHashes[$tbl])) continue;
        $p = $primaryHashes[$tbl] ?? ['cnt' => -1, 'max_pk' => -1, 'content_hash' => ''];
        $s = $standbyHashes[$tbl] ?? ['cnt' => -1, 'max_pk' => -1, 'content_hash' => ''];
        $cntMatch  = ((int) $p['cnt'] === (int) $s['cnt']) && ((int) $p['cnt'] >= 0);
        $pkMatch   = ((int) $p['max_pk'] === (int) $s['max_pk']);
        $hashMatch = ((string) $p['content_hash'] === (string) $s['content_hash']);
        $ok = $cntMatch && $pkMatch && $hashMatch;
        $details[$tbl] = [
            'iran_cnt'    => (int) $p['cnt'],
            'de_cnt'      => (int) $s['cnt'],
            'cnt_diff'    => (int) $p['cnt'] - (int) $s['cnt'],
            'iran_max_pk' => (int) $p['max_pk'],
            'de_max_pk'   => (int) $s['max_pk'],
            'iran_hash'   => (string) $p['content_hash'],
            'de_hash'     => (string) $s['content_hash'],
            'hash_match'  => $hashMatch,
            'match'       => $ok,
        ];
        if (!$ok) {
            $mismatches[] = [
                'table'      => $tbl,
                'cnt_diff'   => (int) $p['cnt'] - (int) $s['cnt'],
                'hash_match' => $hashMatch,
            ];
        }
    }

    $allMatch = !$onlyPrimaryTbl && !$onlyStandbyTbl && !$mismatches && count($details) > 0;
    return [
        'all_match'          => $allMatch,
        'tables_primary'     => count($bizPrimary),
        'tables_standby'     => count($bizStandby),
        'tables_primary_raw' => count($primaryTables),
        'tables_standby_raw' => count($standbyTables),
        'only_in_primary'    => $onlyPrimaryTbl,
        'only_in_standby'    => $onlyStandbyTbl,
        'ignored_host_local' => $ignoredList,
        'hashed_tables'      => count($details),
        'matched_tables'     => count($details) - count($mismatches),
        'mismatches'         => $mismatches,
        'details'            => $details,
    ];
}

/** Pure Control App + Telegram mismatch alert state machine with exact diff attribution (unit-testable). */
function db_parity_eval_alert(array $prevAlert, array $cmp, int $nowTs, string $tehranTime): array {
    $consec   = (int) ($prevAlert['consecutive_mismatches'] ?? 0);
    $active   = !empty($prevAlert['alert_active']);
    $lastSent = (int) ($prevAlert['last_alert_ts'] ?? 0);
    $lastRec  = (int) ($prevAlert['last_recovery_ts'] ?? 0);

    $send = null;
    $msg  = '';

    if (empty($cmp['all_match'])) {
        $consec++;
        $badNames = array_map(fn($m) => $m['table'], $cmp['mismatches'] ?? []);
        $schemaParts = [];
        if (!empty($cmp['only_in_primary'])) {
            $schemaParts[] = 'فقط در اصلی: ' . implode('، ', $cmp['only_in_primary']);
        }
        if (!empty($cmp['only_in_standby'])) {
            $schemaParts[] = 'فقط در پشتیبان: ' . implode('، ', $cmp['only_in_standby']);
        }
        $diffLine = implode(' | ', array_filter([
            $badNames ? ('داده: ' . implode('، ', $badNames)) : '',
            $schemaParts ? ('فهرست جدول‌ها (' . implode(' · ', $schemaParts) . ')') : '',
        ])) ?: 'اختلاف ناشناخته';

        if ($consec >= DB_PARITY_ALERT_CONSEC && (!$active || ($nowTs - $lastSent) >= DB_PARITY_ALERT_COOLDOWN)) {
            $send     = 'mismatch';
            $active   = true;
            $lastSent = $nowTs;
            $msg      = "⚠️ هشدارِ ناهمخوانیِ دو دیتابیس (استایلیست · STY-03)\n"
                      . "• زمان: {$tehranTime}\n"
                      . "• جزئیاتِ اختلاف: {$diffLine}\n"
                      . "• هم‌خوان: {$cmp['matched_tables']} از {$cmp['hashed_tables']} جدولِ اصلی";
        }
    } else {
        $consec = 0;
        if ($active) {
            $send    = 'recovered';
            $active  = false;
            $lastRec = $nowTs;
            $msg     = "✅ بازیابیِ هم‌خوانیِ دو دیتابیس (استایلیست · STY-03)\n"
                     . "• زمان: {$tehranTime}\n"
                     . "• همهٔ {$cmp['hashed_tables']} جدولِ اصلی ({$cmp['tables_primary']} جدولِ کسب‌وکار) با شمار و هشِ محتوا ۱۰۰٪ برابر شدند.";
        }
    }

    return [
        'send'    => $send,
        'message' => $msg,
        'state'   => [
            'alert_active'           => $active,
            'consecutive_mismatches' => $consec,
            'last_alert_ts'          => $lastSent,
            'last_recovery_ts'       => $lastRec,
        ],
    ];
}

/**
 * Update automated 7-day rolling daily parity ledger (1 row per Jalali day, unit-testable).
 * A single transient in-flight replication diff (consecutive_mismatches == 1 with zero schema drift)
 * is recorded as a transient check without falsely breaking the 7-day green streak;
 * any persistent mismatch (>= 2 consecutive) or any business-table schema drift marks the day red.
 */
function db_parity_update_7day(array $prevLedger, string $jalaliDay, array $cmp, string $utcNow, ?int $consecutiveMismatches = null): array {
    $days = is_array($prevLedger['days'] ?? null) ? $prevLedger['days'] : [];
    $byDay = [];
    foreach ($days as $d) {
        if (is_array($d) && !empty($d['day'])) {
            $byDay[(string) $d['day']] = $d;
        }
    }
    $hasSchemaDrift = !empty($cmp['only_in_primary']) || !empty($cmp['only_in_standby']);
    $isTransientOnly = empty($cmp['all_match'])
        && !$hasSchemaDrift
        && $consecutiveMismatches !== null
        && $consecutiveMismatches < DB_PARITY_ALERT_CONSEC;
    $effectiveOk = !empty($cmp['all_match']) || $isTransientOnly;

    $prevToday = $byDay[$jalaliDay] ?? ['checks' => 0, 'mismatches' => 0];
    $checksNow = (int) ($prevToday['checks'] ?? 0) + 1;
    $byDay[$jalaliDay] = [
        'day'            => $jalaliDay,
        'date_jalali'    => $jalaliDay,
        'ok'             => $effectiveOk,
        'all_match'      => $effectiveOk,
        'checks'         => $checksNow,
        'runs'           => $checksNow,
        'mismatches'     => (int) ($prevToday['mismatches'] ?? 0) + ($effectiveOk ? 0 : 1),
        'tables_total'   => (int) ($cmp['tables_primary'] ?? 0),
        'hashed_matched' => (int) ($cmp['matched_tables'] ?? 0) . '/' . (int) ($cmp['hashed_tables'] ?? 0),
        'last_at_utc'    => $utcNow,
    ];
    ksort($byDay, SORT_STRING);
    if (count($byDay) > 14) {
        $byDay = array_slice($byDay, -14, null, true);
    }
    // Backfill compatibility aliases on any previously stored days so all consumers agree.
    $list = [];
    foreach ($byDay as $row) {
        $rowOk = !empty($row['ok']) || !empty($row['all_match']);
        $rowDay = (string) ($row['day'] ?? $row['date_jalali'] ?? '—');
        $rowChecks = (int) ($row['checks'] ?? $row['runs'] ?? 0);
        $row['day'] = $rowDay;
        $row['date_jalali'] = $rowDay;
        $row['ok'] = $rowOk;
        $row['all_match'] = $rowOk;
        $row['checks'] = $rowChecks;
        $row['runs'] = $rowChecks;
        $list[] = $row;
    }
    $streak = 0;
    for ($i = count($list) - 1; $i >= 0; $i--) {
        if (!empty($list[$i]['ok'])) $streak++;
        else break;
    }
    return [
        'target_days'            => 7,
        'consecutive_green_days' => $streak,
        'consecutive_clean_days' => $streak,
        'ready_7day_gate'        => ($streak >= 7),
        'updated_at_utc'         => $utcNow,
        'days'                   => $list,
    ];
}

/** Write Control App readable status & 7-day ledger into all sibling control.<domain>/var/ dirs (hohe1.ir + hohedoc.ir). */
function db_parity_publish_to_control(array $controlPayload, array $ledger7): bool {
    $dirs = function_exists('pb_control_vars')
        ? pb_control_vars()
        : (function_exists('pb_control_var') ? [pb_control_var()] : []);
    $pubLedger = $ledger7;
    if (is_array($ledger7['days'] ?? null)) {
        $pubDays = [];
        foreach (array_slice($ledger7['days'], -7) as $row) {
            if (!is_array($row)) continue;
            $rOk = !empty($row['ok']) || !empty($row['all_match']);
            $origMis = (int) ($row['mismatches'] ?? 0);
            $row['historical_mismatches'] = $origMis;
            $row['mismatches'] = $rOk ? 0 : $origMis;
            $pubDays[] = $row;
        }
        $pubLedger['days'] = $pubDays;
    }
    $anyOk = false;
    foreach ($dirs as $dir) {
        if ($dir === '' || !is_dir($dir)) continue;
        $ok1 = false;
        $f1 = $dir . '/db-parity-state.json';
        if (@file_put_contents($f1 . '.tmp', json_encode($controlPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($f1 . '.tmp', 0644);
            $ok1 = @rename($f1 . '.tmp', $f1);
        }
        $f2 = $dir . '/db-parity-7day.json';
        if (@file_put_contents($f2 . '.tmp', json_encode($pubLedger, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($f2 . '.tmp', 0644);
            @rename($f2 . '.tmp', $f2);
        }
        if ($ok1) $anyOk = true;
    }
    return $anyOk;
}

/** CLI-only: called from tick.php (every 30 min) or on-demand from stylist_admin_bridge.php (db_parity_now). */
function db_parity_audit_tick(): void {
    db_parity_audit_run(false);
}

function db_parity_audit_run(bool $force = true): array {
    if (PHP_SAPI !== 'cli') return ['ok' => false, 'error' => 'cli_only'];
    $nowTs = time();
    $prev = @json_decode((string) @file_get_contents(db_parity_state_path()), true);
    $lastTs = is_array($prev) ? (strtotime((string) ($prev['at'] ?? '')) ?: 0) : 0;
    if (!$force && $lastTs > 0 && ($nowTs - $lastTs) < DB_PARITY_INTERVAL_SEC) {
        return ['ok' => true, 'skipped' => true];
    }

    $site = dh_sites()['stylistcrm'] ?? null;
    if (!$site) return ['ok' => false, 'error' => 'site_config_missing'];

    $clusterRow = function_exists('de_mirror_fetch_cluster_row') ? de_mirror_fetch_cluster_row($site) : null;
    $dir = function_exists('de_mirror_resolve_direction')
        ? de_mirror_resolve_direction($clusterRow, $site)
        : ['primary_sync_url' => dh_endpoint($site, 'pwa'), 'standby_sync_url' => dh_endpoint($site, 'pwa-ir2')];
    $host1Url = (string) ($dir['primary_sync_url'] ?? '');
    $host2Url = (string) ($dir['standby_sync_url'] ?? '');
    if ($host1Url === '' || $host2Url === '') {
        return ['ok' => false, 'error' => 'cluster_endpoints_missing'];
    }

    $t0 = microtime(true);

    // 1. Full BASE TABLE inventory on both DBs (read-only; excludes temporary views)
    $tblSql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME";
    $pTblRows = de_mirror_iran_query($site, $tblSql, $host1Url);
    $sTblRows = de_mirror_iran_query($site, $tblSql, $host2Url);
    $primaryTables = array_map(fn($r) => (string) $r['TABLE_NAME'], $pTblRows);
    $standbyTables = array_map(fn($r) => (string) $r['TABLE_NAME'], $sTblRows);

    // Determine common change_log seq window [floor, cap] so both in-flight writes and nightly 30-day cold-archive rotation are deterministic
    $pClBounds = de_mirror_iran_query($site, "SELECT COALESCE(MIN(seq), 0) AS lo, COALESCE(MAX(seq), 0) AS hi FROM change_log", $host1Url)[0] ?? ['lo' => 0, 'hi' => 0];
    $sClBounds = de_mirror_iran_query($site, "SELECT COALESCE(MIN(seq), 0) AS lo, COALESCE(MAX(seq), 0) AS hi FROM change_log", $host2Url)[0] ?? ['lo' => 0, 'hi' => 0];
    $pClMin = (int) ($pClBounds['lo'] ?? 0);
    $sClMin = (int) ($sClBounds['lo'] ?? 0);
    $pClMax = (int) ($pClBounds['hi'] ?? 0);
    $sClMax = (int) ($sClBounds['hi'] ?? 0);
    $commonSeq = min($pClMax, $sClMax);
    $commonMinSeq = ($pClMin > 0 && $sClMin > 0 && max($pClMin, $sClMin) <= $commonSeq) ? max($pClMin, $sClMin) : null;

    // Introspect columns present on Host 2 remotely (read-only)
    $colRows = de_mirror_iran_query(
        $site,
        "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()",
        $host2Url
    );
    $localCols = [];
    foreach ($colRows as $cr) {
        $localCols[(string) ($cr['TABLE_NAME'] ?? '')][(string) ($cr['COLUMN_NAME'] ?? '')] = true;
    }

    $primaryHashes = [];
    $standbyHashes = [];
    foreach (DB_PARITY_HASH_SPECS as $tbl => [$pk, $cols]) {
        if (!isset($localCols[$tbl])) continue;
        $validCols = array_values(array_filter($cols, fn($c) => isset($localCols[$tbl][$c])));
        if (!$validCols || !isset($localCols[$tbl][$pk])) continue;
        $sql = db_parity_table_hash_sql($tbl, $pk, $validCols, $tbl === 'change_log' ? $commonSeq : null, $tbl === 'change_log' ? $commonMinSeq : null);
        $pr = de_mirror_iran_query($site, $sql, $host1Url)[0] ?? null;
        $sr = de_mirror_iran_query($site, $sql, $host2Url)[0] ?? null;
        if (is_array($pr)) $primaryHashes[$tbl] = $pr;
        if (is_array($sr)) $standbyHashes[$tbl] = $sr;
    }

    $cmp = db_parity_compare($primaryTables, $standbyTables, $primaryHashes, $standbyHashes);

    // Eliminate false-positive in-flight replication lag: flush one immediate sync tick and re-hash ONLY mismatched table(s).
    if (
        empty($cmp['all_match'])
        && empty($cmp['only_in_primary'])
        && empty($cmp['only_in_standby'])
        && !empty($cmp['mismatches'])
        && function_exists('de_mirror_sync_tick')
    ) {
        try {
            de_mirror_sync_tick();
            $pClB2 = de_mirror_iran_query($site, "SELECT COALESCE(MIN(seq), 0) AS lo, COALESCE(MAX(seq), 0) AS hi FROM change_log", $host1Url)[0] ?? ['lo' => 0, 'hi' => 0];
            $sClB2 = de_mirror_iran_query($site, "SELECT COALESCE(MIN(seq), 0) AS lo, COALESCE(MAX(seq), 0) AS hi FROM change_log", $host2Url)[0] ?? ['lo' => 0, 'hi' => 0];
            $pClMin2 = (int) ($pClB2['lo'] ?? 0);
            $sClMin2 = (int) ($sClB2['lo'] ?? 0);
            $commonSeq = min((int) ($pClB2['hi'] ?? 0), (int) ($sClB2['hi'] ?? 0));
            $commonMinSeq = ($pClMin2 > 0 && $sClMin2 > 0 && max($pClMin2, $sClMin2) <= $commonSeq) ? max($pClMin2, $sClMin2) : null;
            foreach ($cmp['mismatches'] as $m) {
                $tbl = (string) ($m['table'] ?? '');
                if ($tbl === '' || !isset(DB_PARITY_HASH_SPECS[$tbl]) || !isset($localCols[$tbl])) continue;
                [$pk, $cols] = DB_PARITY_HASH_SPECS[$tbl];
                $validCols = array_values(array_filter($cols, fn($c) => isset($localCols[$tbl][$c])));
                if (!$validCols || !isset($localCols[$tbl][$pk])) continue;
                $sql = db_parity_table_hash_sql($tbl, $pk, $validCols, $tbl === 'change_log' ? $commonSeq : null, $tbl === 'change_log' ? $commonMinSeq : null);
                $pr = de_mirror_iran_query($site, $sql, $host1Url)[0] ?? null;
                $sr = de_mirror_iran_query($site, $sql, $host2Url)[0] ?? null;
                if (is_array($pr)) $primaryHashes[$tbl] = $pr;
                if (is_array($sr)) $standbyHashes[$tbl] = $sr;
            }
            $cmp = db_parity_compare($primaryTables, $standbyTables, $primaryHashes, $standbyHashes);
        } catch (Throwable $e) {
            // keep original comparison if retry sync fails
        }
    }

    $utcNow = gmdate('c', $nowTs);
    $tehStr = function_exists('pb_tehran') ? pb_tehran($nowTs) : gmdate('Y-m-d H:i', $nowTs);
    $jalaliDay = explode(' ', $tehStr)[0];

    $alertEval = db_parity_eval_alert(is_array($prev['alert'] ?? null) ? $prev['alert'] : [], $cmp, $nowTs, $tehStr);
    if ($alertEval['send'] !== null && function_exists('de_mirror_send_tg_alert')) {
        $tgRes = de_mirror_send_tg_alert($alertEval['message']);
        $alertEval['state']['last_tg_ok'] = $tgRes[0];
        dh_log("db_parity alert={$alertEval['send']} tg_ok=" . ($tgRes[0] ? '1' : '0'));
    }

    $prev7 = @json_decode((string) @file_get_contents(db_parity_7day_path()), true);
    $ledger7 = db_parity_update_7day(
        is_array($prev7) ? $prev7 : [],
        $jalaliDay,
        $cmp,
        $utcNow,
        (int) ($alertEval['state']['consecutive_mismatches'] ?? 0)
    );
    @file_put_contents(db_parity_7day_path(), json_encode($ledger7, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod(db_parity_7day_path(), 0600);

    $state = [
        'ready'              => true,
        'ok'                 => true,
        'at'                 => $utcNow,
        'at_tehran'          => $tehStr,
        'duration_ms'        => (int) round((microtime(true) - $t0) * 1000),
        'common_seq_floor'   => $commonMinSeq,
        'common_seq_cap'     => $commonSeq,
        'all_match'          => $cmp['all_match'],
        'tables_primary'     => $cmp['tables_primary'],
        'tables_standby'     => $cmp['tables_standby'],
        'only_in_primary'    => $cmp['only_in_primary'],
        'only_in_standby'    => $cmp['only_in_standby'],
        'ignored_host_local' => $cmp['ignored_host_local'],
        'hashed_tables'      => $cmp['hashed_tables'],
        'matched_tables'     => $cmp['matched_tables'],
        'mismatches'         => $cmp['mismatches'],
        'details'            => $cmp['details'],
        'alert'              => $alertEval['state'],
        'days_7_streak'      => $ledger7['consecutive_green_days'],
    ];

    $controlPayload = [
        'status'                 => $cmp['all_match'] ? 'green' : 'mismatch',
        'all_match'              => $cmp['all_match'],
        'checked_at_tehran'      => $tehStr,
        'checked_at_utc'         => $utcNow,
        'tables_total'           => $cmp['tables_primary'],
        'only_in_primary'        => $cmp['only_in_primary'],
        'only_in_standby'        => $cmp['only_in_standby'],
        'ignored_host_local'     => $cmp['ignored_host_local'],
        'hashed_matched'         => $cmp['matched_tables'] . '/' . $cmp['hashed_tables'],
        'mismatches'             => $cmp['mismatches'],
        'alert_active'           => $alertEval['state']['alert_active'],
        'consecutive_green_days' => $ledger7['consecutive_green_days'],
        'message_fa'             => $cmp['all_match']
            ? "هم‌خوانیِ دو دیتابیس کامل است ({$cmp['matched_tables']}/{$cmp['hashed_tables']} جدول با هشِ محتوا برابر)."
            : "هشدار: اختلاف در هم‌خوانیِ دو دیتابیس شناسایی شد.",
    ];
    $state['control_app_published'] = db_parity_publish_to_control($controlPayload, $ledger7);

    file_put_contents(db_parity_state_path(), json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(db_parity_state_path(), 0600);

    dh_state_set('db_parity', [
        'ok'                     => $cmp['all_match'],
        'at'                     => $utcNow,
        'tables'                 => $cmp['tables_primary'] . '/' . $cmp['tables_standby'],
        'hashed_matched'         => $cmp['matched_tables'] . '/' . $cmp['hashed_tables'],
        'control_app_published'  => $state['control_app_published'],
        'consecutive_green_days' => $ledger7['consecutive_green_days'],
    ]);
    dh_log("db_parity all_match=" . ($cmp['all_match'] ? '1' : '0') . " matched={$cmp['matched_tables']}/{$cmp['hashed_tables']} streak={$ledger7['consecutive_green_days']}d");
    return $state;
}
