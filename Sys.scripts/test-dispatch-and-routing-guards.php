<?php
// Unit tests for:
// 1. routine-host/files/app/ai-dispatch.php: github_queue wake-webhook guard & transient retry
// 2. ops-host/files/app/routing.php: 5xx/network retry & dual-bridge standby guard
declare(strict_types=1);

require_once __DIR__ . '/../routine-host/files/app/ai-dispatch.php';
require_once __DIR__ . '/../ops-host/files/app/routing.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}\n"; }
}

// ── 1. github_queue wake-webhook guard ──────────────────────────────────────────────────────────────
$payload = ['repo' => 'x/y', 'branch' => 'main', 'process' => 'trainer.nightly', 'job' => 'nightly-pool', 'run_id' => 'r1'];

$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', null, $payload, [], null, 0);
ok(($r['state'] ?? '') === 'pack' && ($r['webhook_sent'] ?? true) === false && ($r['webhook_code'] ?? -1) === 0,
    'missing webhook in vault → pack (no false fired)');

$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', null, $payload, ['allow_no_webhook' => true], null, 0);
ok(($r['state'] ?? '') === 'fired' && ($r['webhook_sent'] ?? true) === false,
    'missing webhook with explicit allow_no_webhook → fired');

$calls = 0;
$flaky = function () use (&$calls): int { $calls++; return $calls === 1 ? 502 : 200; };
$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', ['url' => 'https://example.test/hook', 'token' => 't'], $payload, [], $flaky, 0);
ok(($r['state'] ?? '') === 'fired' && ($r['webhook_sent'] ?? false) === true && ($r['webhook_code'] ?? 0) === 200 && $calls === 2,
    'transient 502 then 200 → retries once and fires');

$calls = 0;
$always500 = function () use (&$calls): int { $calls++; return 500; };
$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', ['url' => 'https://example.test/hook'], $payload, [], $always500, 0);
ok(($r['state'] ?? '') === 'pack' && ($r['webhook_sent'] ?? true) === false && ($r['webhook_code'] ?? 0) === 500 && $calls === 2,
    'persistent 500 → retries once then packs');

$calls = 0;
$unauth = function () use (&$calls): int { $calls++; return 401; };
$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', ['url' => 'https://example.test/hook'], $payload, [], $unauth, 0);
ok(($r['state'] ?? '') === 'pack' && ($r['webhook_code'] ?? 0) === 401 && $calls === 1,
    '401 auth error → no retry, packs immediately');

$calls = 0;
$rateLim = function () use (&$calls): int { $calls++; return 429; };
$r = rt_ai_dispatch_queue_result('trainer.nightly', 'r1', 'acct-grok-trainer', ['url' => 'https://example.test/hook'], $payload, [], $rateLim, 0);
ok(($r['state'] ?? '') === 'pack' && ($r['code'] ?? 0) === 429 && ($r['retry'] ?? 0) === 3600 && $calls === 1,
    '429 rate limit → no retry, packs with cooldown metadata');

// ── 2. ops_routing_gh retry ─────────────────────────────────────────────────────────────────────────
$calls = 0;
$ghFlaky = function () use (&$calls): array {
    $calls++;
    if ($calls === 1) return [502, null];
    if ($calls === 2) return [0, null];
    return [200, ['sha' => 'abc']];
};
[$c, $body] = ops_routing_gh('GET', '/repos/a/b/contents/x', null, 'application/vnd.github+json', 3, $ghFlaky, 0);
ok($c === 200 && ($body['sha'] ?? '') === 'abc' && $calls === 3,
    'ops_routing_gh recovers after 502 + 0 on 3rd attempt');

$calls = 0;
$gh404 = function () use (&$calls): array { $calls++; return [404, null]; };
[$c] = ops_routing_gh('GET', '/repos/a/b/contents/missing', null, 'application/vnd.github+json', 3, $gh404, 0);
ok($c === 404 && $calls === 1, 'ops_routing_gh does not retry 404');

$calls = 0;
$gh503 = function () use (&$calls): array { $calls++; return [503, null]; };
[$c] = ops_routing_gh('PUT', '/repos/a/b/contents/x', ['content' => 'eA=='], 'application/vnd.github+json', 3, $gh503, 0);
ok($c === 503 && $calls === 3, 'ops_routing_gh exhausts 3 attempts on persistent 503');

// ── 3. ops_routing_standby_check ────────────────────────────────────────────────────────────────────
$sb = ops_routing_standby_check('/tmp', fn() => [200, json_encode(['last_tick_age_s' => 120])]);
ok(($sb['standby'] ?? false) === true && ($sb['role'] ?? '') === 'secondary' && ($sb['primary'] ?? '') === 'ops.hohe1.ir',
    'secondary enters standby when primary ops.hohe1.ir is healthy');

$sb = ops_routing_standby_check('/tmp', fn() => [200, json_encode(['last_tick_age_s' => 1200])]);
ok(($sb['standby'] ?? true) === false && ($sb['takeover_reason'] ?? '') === 'primary_stale_1200s',
    'secondary takes over when primary tick is stale (>=900s)');

$sb = ops_routing_standby_check('/tmp', fn() => [502, '']);
ok(($sb['standby'] ?? true) === false && ($sb['takeover_reason'] ?? '') === 'primary_http_502',
    'secondary takes over when primary returns HTTP 502');

// ── 3. routine standby covers runs Bridge 1 packed for want of a key ─────────────────
$prim = ['recent_runs' => [
    'disciplined-log-update-daily-20261211-0600' => ['state' => 'pack', 'why' => 'کلیدِ acct-claude-main در گاوصندوقِ هاست ناقص است'],
    'commercialization-scan-20261211-0700' => ['state' => 'pack', 'why' => 'هیچ کلیدِ سالمی برای این روتین نیست'],
    'nightly-pool-20261211-0307' => ['state' => 'done'],
    'routine-selftest-20261211-0913' => ['state' => 'fired'],
    'invariants-every-other-day-20261211-2117' => ['state' => 'pack', 'why' => 'شلیک هنوز روشن نشده'],
]];
ok(r_standby_covers($prim, 'disciplined-log-update-daily-20261211-0600') === true,
    'standby covers a run primary packed for an incomplete key');
ok(r_standby_covers($prim, 'commercialization-scan-20261211-0700') === true,
    'standby covers a run primary packed for no healthy key');
ok(r_standby_covers($prim, 'nightly-pool-20261211-0307') === false && r_standby_covers($prim, 'routine-selftest-20261211-0913') === false,
    'standby never re-fires a run primary fired or finished (no double fire)');
ok(r_standby_covers($prim, 'invariants-every-other-day-20261211-2117') === false,
    'standby ignores a pack that is not about a key');
ok(r_standby_covers($prim, 'skill-freshness-monthly-20261204-0047') === false && r_standby_covers([], 'x') === false,
    'standby waits when primary has not reached the run or status is unreadable');

if ($fail > 0) {
    fwrite(STDERR, "❌ {$fail} test(s) failed ({$pass} passed)\n");
    exit(1);
}
echo "✅ test-dispatch-and-routing-guards green ({$pass}/{$pass})\n";
