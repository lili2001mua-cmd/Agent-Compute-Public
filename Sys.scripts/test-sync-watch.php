<?php
// test-sync-watch.php — offline selftest of ops-host/files/app/sync_watch.php (no network, no secrets).
// Covers the three-state verdict (unknown is never synced), the tick cadence and the one-alert-per-change rule.
// Run:  php Sys.scripts/test-sync-watch.php   (exit 0 = all green)
define('OPS_ROOT', sys_get_temp_dir() . '/sync-watch-test-' . getmypid());
@mkdir(OPS_ROOT . '/var', 0700, true);
function ops_var(string $n): string { return OPS_ROOT . '/var/' . $n; }
require dirname(__DIR__) . '/ops-host/files/app/sync_watch.php';

$bad = 0;
$ok = function (string $name, bool $cond) use (&$bad) { echo ($cond ? '  ✓ ' : '  ✗ ') . $name . "\n"; if (!$cond) $bad++; };

// pure folds
$ok('equal values → synced', ops_sync_watch_compare('1', '1') === 'synced');
$ok('different values → diverged', ops_sync_watch_compare('1', '2') === 'diverged');
$ok('null on one side → unknown, never synced', ops_sync_watch_compare('1', null) === 'unknown');
$ok('fold: diverged beats unknown', ops_sync_watch_fold(['unknown', 'diverged', 'synced']) === 'diverged');
$ok('fold: unknown beats synced', ops_sync_watch_fold(['synced', 'unknown']) === 'unknown');
$ok('fold: empty is unknown', ops_sync_watch_fold([]) === 'unknown');
$ok('keys sorted and string-only', ops_sync_watch_keys(['vault' => ['keys' => ['B', 'A', 5]]]) === ['A', 'B']);
$ok('tg-style top-level version read', ops_sync_watch_version(['version' => '9']) === '9');

// run(): a fake fetch per URL
$mk = function (array $over) {
    return function (string $url) use ($over) {
        foreach ($over as $needle => $val) if (strpos($url, $needle) !== false) return $val;
        return ['deployed' => ['version' => '1'], 'vault' => ['keys' => ['A']]];
    };
};
$r = ops_sync_watch_run($mk([]), 100);
$ok('all equal → no divergence', $r['diverged'] === [] && $r['subs']['sites']['verdict'] === 'synced');
$r = ops_sync_watch_run($mk(['sites.hohe1.ir' => ['deployed' => ['version' => '2'], 'vault' => ['keys' => ['A']]]]), 100);
$ok('version mismatch → sites diverged', $r['diverged'] === ['sites']);
$r = ops_sync_watch_run($mk(['studio.hohe1.ir' => null]), 100);
$ok('unreachable bridge → unknown, not diverged', $r['subs']['studio']['verdict'] === 'unknown' && $r['diverged'] === []);
$r = ops_sync_watch_run($mk(['apps.hohedoc.ir' => ['deployed' => ['version' => '1']]]), 100);
$ok('no vault.keys on one side → vault_keys unknown', $r['subs']['apps']['vault_keys'] === 'unknown');

// tick(): cadence + alert once per change
$sent = [];
$notify = function (string $t) use (&$sent) { $sent[] = $t; return true; };
$div = $mk(['sites.hohe1.ir' => ['deployed' => ['version' => '2'], 'vault' => ['keys' => ['A']]]]);
$t = ops_sync_watch_tick($div, $notify, 1000);
$ok('first run alerts once', ($t['ran'] ?? false) && count($sent) === 1);
$t = ops_sync_watch_tick($div, $notify, 1000 + 3600);
$ok('within retry window → skipped fresh', ($t['skipped'] ?? '') === 'fresh' && count($sent) === 1);
$t = ops_sync_watch_tick($div, $notify, 1000 + 7 * 3600);
$ok('rerun after retry window with same divergence → no new alert', ($t['ran'] ?? false) && count($sent) === 1);
$t = ops_sync_watch_tick($mk([]), $notify, 1000 + 14 * 3600);
$ok('divergence cleared → one recovery alert', count($sent) === 2 && strpos($sent[1], '✅') !== false);
$t = ops_sync_watch_tick($mk([]), $notify, 1000 + 15 * 3600);
$ok('healthy → daily cadence skips', ($t['skipped'] ?? '') === 'fresh');
$state = json_decode((string) file_get_contents(ops_var('sync-watch.json')), true);
$ok('state file holds verdicts only (no values)', is_array($state) && !isset($state['subs']['sites']['keys']));

// github_warm_standby three-state watch
$nowTs = 1798230000;
$freshUtc = gmdate('c', $nowTs - 3600);
$staleUtc = gmdate('c', $nowTs - 200000);
$ok('warm-standby missing → unknown (never synced)', ops_sync_watch_warm_standby(null, null, $nowTs)['verdict'] === 'unknown');
$ok('warm-standby healthy & fresh → synced', ops_sync_watch_warm_standby(
    ['github_warm_standby' => ['ok' => true, 'owner' => 'liliumesorkh-art', 'repos_synced' => 12, 'repos_failed' => 0, 'repos_quarantined' => 0, 'utc' => $freshUtc]],
    null, $nowTs
)['verdict'] === 'synced');
$ok('warm-standby quarantine → diverged', ops_sync_watch_warm_standby(
    ['github_warm_standby' => ['ok' => true, 'owner' => 'liliumesorkh-art', 'repos_synced' => 11, 'repos_failed' => 0, 'repos_quarantined' => 1, 'utc' => $freshUtc]],
    null, $nowTs
)['verdict'] === 'diverged');
$ok('warm-standby stale > 48h → diverged', ops_sync_watch_warm_standby(
    ['github_warm_standby' => ['ok' => true, 'owner' => 'liliumesorkh-art', 'repos_synced' => 12, 'repos_failed' => 0, 'repos_quarantined' => 0, 'utc' => $staleUtc]],
    null, $nowTs
)['verdict'] === 'diverged');
$rGwsDiv = ops_sync_watch_run($mk(['sites.hohe1.ir' => [
    'deployed' => ['version' => '1'], 'vault' => ['keys' => ['A']],
    'github_warm_standby' => ['ok' => false, 'owner' => 'liliumesorkh-art', 'repos_failed' => 1, 'utc' => $freshUtc],
    'github_warm_standby_tier2' => ['ok' => false, 'owner' => 'lili2026mua-create', 'repos_quarantined' => 1, 'utc' => $freshUtc],
]]), $nowTs);
$ok('run() flags github-warm-standby divergence for Telegram alert', in_array('github-warm-standby', $rGwsDiv['diverged'], true));
$ok('run() flags github-warm-standby-tier2 divergence for Telegram alert', in_array('github-warm-standby-tier2', $rGwsDiv['diverged'], true));

exec('rm -rf ' . escapeshellarg(OPS_ROOT));
echo $bad === 0 ? "✅ test-sync-watch green\n" : "⛔ $bad failing\n";
exit($bad === 0 ? 0 : 1);
