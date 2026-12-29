<?php
// Run by deploy.php's cron (every 5 min), CLI only. For every watched routine: if its last beat is older than
// its limit, send ONE Telegram alert (on the transition to stale); when a beat comes back, send ONE recovery.
// A routine that never beat counts from the day this host first ran, so a fresh install does not alarm at once.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/vault-sync.php';
hv_sync(OPS_ROOT, ['OPS_GITHUB_TOKEN' => 'gh-write-host.php']);   // before the first ops_secret() call
// Self-heal sibling tg.<domain> vault if stuck on an older vault-sync.php (breaks 401/deploy deadlock)
$opsReal = realpath(OPS_ROOT) ?: OPS_ROOT;
$tgSib = dirname($opsReal) . '/tg.' . preg_replace('/^ops\./', '', basename($opsReal));
if (is_dir($tgSib)) {
    $tgVj = @json_decode((string) @file_get_contents($tgSib . '/var/vault.json'), true);
    if (($tgVj['state'] ?? '') !== 'ok' || (time() - (int) ($tgVj['at'] ?? 0)) > 2700) {
        hv_sync($tgSib, ['TG_GITHUB_TOKEN' => 'gh-write-host.php']);
    }
}
file_put_contents(ops_var('last-tick.txt'), (string) time());
file_put_contents(ops_var('cli-bot.json'), json_encode(ops_bot_token() !== ''));
$tlock = fopen(ops_var('beats.lock'), 'c');
if (!$tlock || !flock($tlock, LOCK_EX)) exit;
$s = ops_state();
$born = (int) ($s['_born'] ?? 0);
if (!$born) { $born = time(); $s['_born'] = $born; }
foreach (OPS_WATCH as $id => $h) {
    $at = (int) ($s[$id]['at'] ?? 0);
    $gap = (time() - ($at ?: $born)) / 3600;
    $stale = $gap > $h;
    $was = (bool) ($s[$id]['stale'] ?? false);
    if ($stale && !$was) {
        $msg = "⚠️ نگهبانِ ops: روتینِ «{$id}» در بازهٔ خودش اجرا نشد.\n"
             . "آخرین نشانه " . ($at ? round($gap, 1) . " ساعت پیش" : "هنوز نرسیده") . " (سقف: {$h} ساعت).\n"
             . "در claude.ai/code/routines وضعیت و آخرین اجرای همین تسک را ببین.";
        if (ops_telegram($msg)) { $s[$id]['stale'] = true; ops_log("alert $id gap=" . round($gap, 1)); }
        else ops_log("alert-failed $id");
    } elseif (!$stale && $was) {
        if (ops_telegram("✅ نگهبانِ ops: روتینِ «{$id}» دوباره اجرا شد (" . round($gap, 1) . " ساعت پیش).")) {
            $s[$id]['stale'] = false; ops_log("recovered $id");
        }
    }
}
ops_save_state($s);
flock($tlock, LOCK_UN);

// One-shot Telegram test, driven by the repo: when app/test-alert.flag (pulled by deploy.php) has a value this
// host has not answered yet, send one test message and record the result for status.php (no secret in it).
$flag = __DIR__ . '/test-alert.flag';
if (is_file($flag)) {
    $nonce = trim((string) file_get_contents($flag));
    $done = @json_decode((string) @file_get_contents(ops_var('test-alert.json')), true) ?: [];
    if ($nonce !== '' && ($done['nonce'] ?? '') !== $nonce) {
        $ok = ops_telegram("🧪 آزمایشِ نگهبانِ ops.hohedoc.ir — اگر این پیام را می‌بینی، هشدارِ روتین‌ها به همین کانال می‌رسد. ({$nonce})");
        file_put_contents(ops_var('test-alert.json'), json_encode(['nonce' => $nonce, 'sent' => $ok, 'at' => gmdate('c')]));
        ops_log("test-alert $nonce sent=" . ($ok ? 1 : 0));
    }
}

// The clock for Claude routines is routine.hohedoc.ir (routine-host/, armed 1405-08-08): one clock only.

// auto-pr-stranded-branches, daily (app/stranded.php).
require_once __DIR__ . '/stranded.php';
ops_stranded_tick();

// delete-branch / reconcile-branch door and the daily token probe (app/branchq.php).
require_once __DIR__ . '/branchq.php';
ops_gh_probe();
ops_branch_tick();

// sync-routing-digest, GitHub half (app/routing.php): every 30 min, writes only on change.
require_once __DIR__ . '/routing.php';
ops_routing_tick();

// Google Drive credentials beside secrets.php (the web side cannot read OPS_ROOT): presence only, never content.
$df = [];
foreach (['drive-sa.json', 'drive-oauth.env'] as $n) {
    $p = OPS_ROOT . '/' . $n;
    if (is_file($p)) @chmod($p, 0600);
    $df[$n] = is_file($p) && filesize($p) > 0;
}
$sa = @json_decode((string) @file_get_contents(OPS_ROOT . '/drive-sa.json'), true);
$df['sa_valid'] = is_array($sa) && ($sa['type'] ?? '') === 'service_account' && !empty($sa['private_key']);
file_put_contents(ops_var('drive-files.json'), json_encode($df));

// main debt deadlines (app/debt.php, ر۹ ِ commit-path-repair, 1405-08-19): one Telegram alert per step past its 48 h deadline.
require_once __DIR__ . '/debt.php';
debt_tick();

// landing queue (app/lander.php, ر۷ ِ commit-path-repair, 1405-08-19): mode from the private repo's flag file; shadow
// writes only refs/heads/shadow/main. Before the long bus tick.
require_once __DIR__ . '/lander.php';
land_tick();

// daily guard & upkeep clock on Germany host (app/guard_clock.php, 1405-09-03): replaces GitHub Actions schedule crons.
require_once __DIR__ . '/guard_clock.php';
ops_guard_clock_tick();

// Germany-host vault manifest & HBV1 encrypted capsule builder (app/vault_capsule.php, BKP-04-02 / Step 181).
require_once __DIR__ . '/vault_capsule.php';
ops_vault_capsule_tick();

// Unified HBV1 encrypted vault capsule & 3-way zero-AI sync (Bridge 1 <-> private repo `bridge` <-> Bridge 2).
if (is_file(__DIR__ . '/unified_capsule.php')) {
    require_once __DIR__ . '/unified_capsule.php';
    ops_unified_capsule_sync_tick();
}

// Automatic 90-day GitHub token rotation & health monitor (app/token_watch.php, 1405-09-08).
require_once __DIR__ . '/token_watch.php';
ops_token_watch_tick();

// Daily two-bridge parity watch (app/sync_watch.php): deployed version + vault key NAMES per subdomain; the holding's sync-steward runner.
require_once __DIR__ . '/sync_watch.php';
ops_sync_watch_tick();

// ChatGPT Glass Room v2 ops-bridge watcher (app/aron_bridge_watch.php, 1405-09-28): zero-Actions monitor for Arvan requests.
if (is_file(__DIR__ . '/aron_bridge_watch.php')) {
    require_once __DIR__ . '/aron_bridge_watch.php';
    ops_aron_bridge_watch_tick();
}

// Codex Nightly Trainer Glass Room bridge watcher (app/nightly_glass_room_watch.php, 1405-10-08): zero-Actions bidirectional sync.
if (is_file(__DIR__ . '/nightly_glass_room_watch.php')) {
    require_once __DIR__ . '/nightly_glass_room_watch.php';
    ops_nightly_glass_room_watch_tick();
}

// chain-bus relay (app/bus.php, 1405-08-13): the long tick polls the private repo's chain-bus branch for ~285 s so a
// Claude session with GitHub-only network still reaches every holding host. Last in the tick, behind its own lock.
require_once __DIR__ . '/bus.php';
bus_tick();
