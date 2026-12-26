<?php
// Cron, every minute: /usr/local/bin/php /home/<user>/domains/sites.hohedoc.ir/app/tick.php
// Polls the stylistcrm deploy queue once under one lock, and re-checks that the three sites still
// accept this host every 30 minutes. Every failure is written to state.json so status.php shows it:
// the Google channel stopped silently for weeks because an unreadable queue looked like an empty one.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/vault-sync.php';
hv_sync(__DIR__ . '/..', ['GITHUB_TOKEN' => 'gh-write-host.php']);   // before the first dh_secret() call
require __DIR__ . '/jobs.php';
require __DIR__ . '/ops.php';
require __DIR__ . '/editbus.php';
require __DIR__ . '/branches.php';
require __DIR__ . '/phone-backup.php';
require __DIR__ . '/mysites.php';
require __DIR__ . '/iran_host_manifest.php';
require_once __DIR__ . '/da_provision.php';
require_once __DIR__ . '/de_mirror_sync.php';
require_once __DIR__ . '/db_parity_audit.php';
require_once __DIR__ . '/code_parity_audit.php';
require_once __DIR__ . '/stylist_admin_bridge.php';
require_once __DIR__ . '/cluster_switch_console.php';
if (is_file(__DIR__ . '/github_mirror.php')) require_once __DIR__ . '/github_mirror.php';
if (is_file(__DIR__ . '/github_warm_standby.php')) require_once __DIR__ . '/github_warm_standby.php';
if (is_file(__DIR__ . '/github_warm_standby_tier2.php')) require_once __DIR__ . '/github_warm_standby_tier2.php';
if (is_file(__DIR__ . '/lili_tg_backup.php')) require_once __DIR__ . '/lili_tg_backup.php';
if (is_file(__DIR__ . '/holding_drive_door.php')) require_once __DIR__ . '/holding_drive_door.php';
set_time_limit(0);
if (in_array('--bg-mysites-inc', $argv ?? [], true)) {
    try { dh_mysites_incremental(); } catch (Throwable $e) { dh_state_set('mysites_inc_error', substr($e->getMessage(), 0, 200)); }
    exit(0);
}
if (in_array('--bg-github-mirror', $argv ?? [], true)) {
    try { if (function_exists('dh_github_mirror')) dh_github_mirror(); } catch (Throwable $e) { dh_state_set('github_mirror_error', substr($e->getMessage(), 0, 200)); }
    exit(0);
}
if (in_array('--bg-github-warm-standby', $argv ?? [], true)) {
    try {
        $forceGws = in_array('--force', $argv ?? [], true);
        if (function_exists('dh_github_warm_standby')) dh_github_warm_standby($forceGws);
    } catch (Throwable $e) {
        dh_state_set('github_warm_standby_error', substr($e->getMessage(), 0, 200));
    }
    exit(0);
}
if (in_array('--bg-github-warm-standby-tier2', $argv ?? [], true)) {
    try {
        $forceGws2 = in_array('--force', $argv ?? [], true);
        if (function_exists('dh_github_warm_standby_tier2')) dh_github_warm_standby_tier2($forceGws2);
    } catch (Throwable $e) {
        dh_state_set('github_warm_standby_tier2_error', substr($e->getMessage(), 0, 200));
    }
    exit(0);
}
if (in_array('--bg-lili-tg-backup', $argv ?? [], true)) {
    try { if (function_exists('dh_lili_tg_backup')) dh_lili_tg_backup(); } catch (Throwable $e) { dh_state_set('lili_tg_backup_error', substr($e->getMessage(), 0, 200)); }
    exit(0);
}
if (in_array('--bg-holding-drive-door', $argv ?? [], true)) {
    try {
        $forceFlag = dh_var('holding-drive-door-force.flag');
        $force = is_file($forceFlag);
        if ($force) @unlink($forceFlag);
        if (function_exists('dh_holding_drive_door_sync')) dh_holding_drive_door_sync($force);
        if (function_exists('dh_holding_drive_bus_drain')) dh_holding_drive_bus_drain();
        dh_state_set('holding_drive_door_error', null);
    } catch (Throwable $e) {
        dh_state_set('holding_drive_door_error', substr($e->getMessage(), 0, 200));
    }
    exit(0);
}
file_put_contents(dh_var('last-tick.txt'), (string) time());
$lock = fopen(dh_var('tick.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;   // an earlier tick is still deploying

try {
    $ping = dh_state()['ping']['at'] ?? '';
    if ($ping === '' || time() - strtotime($ping) > 1800) dh_ping();
    dh_dumps_cleanup();
    try { da_provision_tick(); dh_state_set('da_provision_error', null); } catch (Throwable $e) { dh_state_set('da_provision_error', substr($e->getMessage(), 0, 200)); }
    try { de_mirror_sync_tick(); dh_state_set('de_mirror_error', null); } catch (Throwable $e) { dh_state_set('de_mirror_error', substr($e->getMessage(), 0, 200)); }
    try { db_parity_audit_tick(); dh_state_set('db_parity_error', null); } catch (Throwable $e) { dh_state_set('db_parity_error', substr($e->getMessage(), 0, 200)); }
    try { code_parity_audit_tick(); dh_state_set('code_parity_error', null); } catch (Throwable $e) { dh_state_set('code_parity_error', substr($e->getMessage(), 0, 200)); }
    try { stylist_admin_tick(); dh_state_set('stylist_admin_error', null); } catch (Throwable $e) { dh_state_set('stylist_admin_error', substr($e->getMessage(), 0, 200)); }
    try { switch_console_ensure_parked_bridge(); } catch (Throwable $e) { /* non-fatal */ }
    try { dh_phone_backup(); } catch (Throwable $e) { dh_state_set('phone_backup_error', substr($e->getMessage(), 0, 200)); }
    // 3-channel scheduled ZIP-to-Telegram backup (DB nightly, GitHub every 2 nights, Drive Sorkh weekly; 03:00-05:00 Tehran)
    try {
        if (function_exists('dh_lili_tg_backup')) {
            $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
            $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
            if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-lili-tg-backup >/dev/null 2>&1 9>&- &');
            } else {
                dh_lili_tg_backup();
            }
        }
    } catch (Throwable $e) { dh_state_set('lili_tg_backup_error', substr($e->getMessage(), 0, 200)); }
    // Holding-Door Google Drive AI Entry (BACKUP/Holding-Door/ 30-min sync + 1-min guarded edit-bus drain)
    try {
        if (function_exists('dh_holding_drive_door_sync')) {
            $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
            $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
            if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-holding-drive-door >/dev/null 2>&1 9>&- &');
            } else {
                dh_holding_drive_door_sync(false);
                dh_holding_drive_bus_drain();
            }
        }
    } catch (Throwable $e) { dh_state_set('holding_drive_door_error', substr($e->getMessage(), 0, 200)); }
    try { dh_iran_host_manifest_tick(); } catch (Throwable $e) { dh_state_set('iran_manifest_error', substr($e->getMessage(), 0, 200)); }   // incremental Iran-host manifest (BKP-04-03 / Step 182)
    dh_run_editbus();
    try { dh_mysites_daily(); } catch (Throwable $e) { dh_state_set('mysites_error', substr($e->getMessage(), 0, 200)); }   // daily encrypted DB backup to My-Sites
    try {
        // ۵دقیقه‌ایِ افزایشی: در پردازشِ پس‌زمینهٔ مستقل با قفلِ mysites-inc.lock تا tick.lock هرگز معطلِ درایو نشود
        $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
            @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-mysites-inc >/dev/null 2>&1 9>&- &');
        } else {
            dh_mysites_incremental();
        }
    } catch (Throwable $e) { dh_state_set('mysites_inc_error', substr($e->getMessage(), 0, 200)); }
    try {
        if (function_exists('dh_github_mirror')) {
            $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
            $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
            if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-github-mirror >/dev/null 2>&1 9>&- &');
            } else {
                dh_github_mirror();
            }
        }
    } catch (Throwable $e) { dh_state_set('github_mirror_error', substr($e->getMessage(), 0, 200)); }
    try {
        if (function_exists('dh_github_warm_standby')) {
            $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
            $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
            if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-github-warm-standby >/dev/null 2>&1 9>&- &');
            } else {
                dh_github_warm_standby();
            }
        }
    } catch (Throwable $e) { dh_state_set('github_warm_standby_error', substr($e->getMessage(), 0, 200)); }
    try {
        if (function_exists('dh_github_warm_standby_tier2')) {
            $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) ? PHP_BINARY : '/usr/local/bin/php';
            $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
            if (function_exists('exec') && !in_array('exec', $disabled, true) && @is_executable($phpBin)) {
                @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' --bg-github-warm-standby-tier2 >/dev/null 2>&1 9>&- &');
            } else {
                dh_github_warm_standby_tier2();
            }
        }
    } catch (Throwable $e) { dh_state_set('github_warm_standby_tier2_error', substr($e->getMessage(), 0, 200)); }
    try { dh_mysites_monthly_drill(); } catch (Throwable $e) { dh_state_set('mysites_drill_error', substr($e->getMessage(), 0, 200)); }   // monthly automated backup chain & drill report (STY-02)
    try { dh_branch_tick(); } catch (Throwable $e) { dh_state_set('branch_ops_error', substr($e->getMessage(), 0, 200)); }   // each site records its own result; never stops the queue
    dh_run_jobs();      // each job records its own error; a broken queue must not stop the weekly digest
    dh_poll();
    dh_state_set('last_ok', gmdate('c'));
    dh_state_set('last_error', null);
} catch (Throwable $e) {
    dh_state_set('last_error', ['at' => gmdate('c'), 'msg' => substr($e->getMessage(), 0, 200)]);
    dh_log('error ' . substr($e->getMessage(), 0, 200));
}
