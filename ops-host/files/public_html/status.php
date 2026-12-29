<?php
// Public health endpoint (JSON): ages and booleans only, never a secret value.
require __DIR__ . '/../app/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$s = ops_state();
$rows = [];
foreach (OPS_WATCH as $id => $h) {
    $at = (int) ($s[$id]['at'] ?? 0);
    $rows[$id] = ['max_h' => $h, 'age_h' => $at ? round((time() - $at) / 3600, 1) : null,
                  'stale' => (bool) ($s[$id]['stale'] ?? false)];
}
$lastTick = (int) @file_get_contents(ops_var('last-tick.txt'));
echo json_encode([
    'php' => PHP_VERSION,
    'vault' => @json_decode((string) @file_get_contents(OPS_ROOT . '/var/vault.json'), true) ?: null,   // state + key names only
    'deployed' => @json_decode((string) @file_get_contents(ops_var('deployed.json')), true) ?: null,
    'last_tick_age_s' => $lastTick ? time() - $lastTick : null,
    'bot_token_seen_by_cron' => @json_decode((string) @file_get_contents(ops_var('cli-bot.json')), true),
    'test_alert' => @json_decode((string) @file_get_contents(ops_var('test-alert.json')), true),
    'stranded' => (function () { $x = @json_decode((string) @file_get_contents(ops_var('stranded.json')), true); if (isset($x['result']['items'])) unset($x['result']['items']); return $x; })(),
    'gh_probe' => @json_decode((string) @file_get_contents(ops_var('gh-probe.json')), true),
    'branch_ops' => (function () { $x = @json_decode((string) @file_get_contents(ops_var('branch-ops.json')), true); if (isset($x['done'])) $x['done'] = array_slice($x['done'], -10, null, true); return $x; })(),
    'routing' => (function () { $x = @json_decode((string) @file_get_contents(ops_var('routing.json')), true); if (isset($x['result'])) unset($x['result']); return $x; })(),
    'drive_files' => @json_decode((string) @file_get_contents(ops_var('drive-files.json')), true),
    'bus' => (function () { $x = @json_decode((string) @file_get_contents(ops_var('bus-state.json')), true) ?: null; if (is_array($x)) { unset($x['etag'], $x['res_seen']); if (isset($x['polled_at'])) $x['poll_age_s'] = time() - $x['polled_at']; } return $x; })(),
    'debt' => (function () { $x = @json_decode((string) @file_get_contents(ops_var('debt.json')), true); if (is_array($x)) { $x['alerted'] = count($x['alerted'] ?? []); } return $x; })(),   // ر۹: counts only
    'lander' => @json_decode((string) @file_get_contents(ops_var('lander.json')), true),   // ر۷: mode, sha256 of app/lander.php, last round
    'guard_clock' => @json_decode((string) @file_get_contents(ops_var('guard-clock.json')), true),
    'vault_capsule' => (function () {
        $m = @json_decode((string) @file_get_contents(ops_var('vault-capsule/manifest.json')), true);
        if (!is_array($m)) return null;
        return ['ready' => (bool) ($m['capsule_ready'] ?? false), 'files_count' => (int) ($m['files_count'] ?? 0),
                'bytes' => (int) ($m['capsule_bytes'] ?? 0), 'updated_utc' => $m['updated_utc'] ?? null, 'reason' => $m['reason'] ?? null];
    })(),
    'unified_capsule' => @json_decode((string) @file_get_contents(ops_var('unified-capsule-sync.json')), true) ?: null,
    'token_watch' => (function () {
        $x = @json_decode((string) @file_get_contents(ops_var('token-watch.json')), true);
        if (!is_array($x)) return null;
        return ['checked_utc' => $x['checked_utc'] ?? null, 'warn_days' => $x['warn_days'] ?? 10, 'tokens' => $x['tokens'] ?? []];
    })(),
    'sync_watch' => (function () {
        $x = @json_decode((string) @file_get_contents(ops_var('sync-watch.json')), true);
        if (!is_array($x)) return null;
        return ['checked_utc' => $x['checked_utc'] ?? null, 'diverged' => $x['diverged'] ?? [],
                'verdicts' => array_map(fn($r) => $r['verdict'] ?? 'unknown', $x['subs'] ?? [])];
    })(),
    'aron_bridge_watch' => (function () {
        $x = @json_decode((string) @file_get_contents(ops_var('aron-bridge-watch.json')), true);
        if (!is_array($x)) return null;
        unset($x['req_etag']);
        if (isset($x['checked_at'])) $x['age_s'] = time() - (int) $x['checked_at'];
        return $x;
    })(),
    'nightly_glass_room_watch' => (function () {
        $x = @json_decode((string) @file_get_contents(ops_var('nightly-glass-room-watch.json')), true);
        if (!is_array($x)) return null;
        if (isset($x['checked_at'])) $x['age_s'] = time() - (int) $x['checked_at'];
        return $x;
    })(),
    'routines' => $rows,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
