<?php
// Unit test for Phase 13 (tg_pending_deliver_repo_tick, caption builder, jalali conversion, allowlist, menu pages).

define('TG_BASE', sys_get_temp_dir() . '/tg-pending-deliver-test-' . getmypid());
@mkdir(TG_BASE . '/var', 0750, true);
define('TG_REPO', 'lili2001mua-cmd/Agent-Project-Backup');
define('TG_QUEUE_CAP', 40);

require_once __DIR__ . '/../files/app/lib.php';
require_once __DIR__ . '/../files/app/jobs/phase7.php';
require_once __DIR__ . '/../files/app/jobs/phase13.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { echo "PASS: $msg\n"; $pass++; }
    else { echo "FAIL: $msg\n"; $fail++; }
}

// 1) Allowlist checks
ok(tg_repo_allowed('Memory-Workflow/nightly-pool/pending-tg-deliver.json'), 'TG_REPO_ALLOW allows pending-tg-deliver.json');
ok(tg_repo_allowed('Memory-Workflow/nightly-pool/archive/b9518.json'), 'TG_REPO_ALLOW allows archive/b9518.json');
ok(tg_repo_allowed('Memory-Workflow/nightly-pool/menu.json'), 'TG_REPO_ALLOW allows menu.json');
ok(tg_repo_allowed('Memory-Workflow/intake-pool/state/telegram/b9518/host-deliver.json'), 'TG_REPO_ALLOW allows host-deliver.json');
ok(!tg_repo_allowed('Memory-Workflow/intake-pool/state/telegram/b9518/status.json'), 'TG_REPO_ALLOW still blocks status.json');
ok(!tg_repo_allowed('.github/workflows/foo.yml'), 'TG_REPO_ALLOW still blocks .github/');

// 2) Jalali conversion check (2026-12-31 == 1405-10-10)
[$jy, $jm, $jd] = tg_to_jalali(2026, 12, 31);
ok(sprintf('%04d-%02d-%02d', $jy, $jm, $jd) === '1405-10-10', 'tg_to_jalali(2026-12-31) == 1405-10-10');

// 3) Caption builder check
$tax = tg_parse_taxonomy("roots:\n  - id: engineering\n    title: مهندسی و نرم‌افزار\n    subs:\n      - {id: integrations, title: اتصال و ادغام}\n");
$cap = tg_build_archive_caption([
    'key' => 'b9518',
    'topic' => 'تنظیم مهارت‌های سرویس‌های گوگل در Claude',
    'source_url' => 'https://www.instagram.com/reel/DhlDe4fKpiT/',
    'classification' => ['root' => 'engineering', 'sub' => 'integrations'],
], $tax);
ok(str_contains($cap, "📦 b9518\n🧭 تنظیم مهارت‌های سرویس‌های گوگل در Claude\n🗂 مهندسی و نرم‌افزار › اتصال و ادغام  #engineering_integrations\n🔗 https://www.instagram.com/reel/DhlDe4fKpiT/"), 'caption matches nightly_pool.py format');

// 4) Queue watcher test: ready bundle enqueued, not-ready kept, invalid dropped
$queueDoc = [
    'pending' => [
        ['key' => 'b9518', 'source_message_ids' => [9518, 9519], 'purge_source' => true, 'sync_menu' => true, 'added_utc' => '2026-12-31T13:50:00Z', 'requested_by' => 'ChatGPT'],
        ['key' => 'b9998', 'added_utc' => '2026-12-31T13:51:00Z', 'requested_by' => 'ChatGPT'],
        ['key' => 'bad;key', 'added_utc' => '2026-12-31T13:52:00Z', 'requested_by' => 'test'],
    ],
    'processed' => [],
];
$ghFn = function (string $method, string $path) use ($queueDoc): array {
    if (str_contains($path, 'pending-tg-deliver.json')) {
        return [200, ['content' => base64_encode(json_encode($queueDoc, JSON_UNESCAPED_UNICODE))]];
    }
    if (str_contains($path, '/b9518/status.json')) {
        return [200, ['content' => base64_encode(json_encode(['key' => 'b9518', 'status' => 'کشیده‌شده']))]];
    }
    if (str_contains($path, '/b9518/analysis.json')) {
        return [200, ['content' => base64_encode(json_encode(['key' => 'b9518', 'topic' => 'موضوع', 'classification' => ['root' => 'engineering', 'sub' => 'integrations']]))]];
    }
    if (str_contains($path, '/b9998/status.json')) {
        return [200, ['content' => base64_encode(json_encode(['key' => 'b9998', 'status' => 'کشیده‌شده']))]];
    }
    return [404, []];
};
$enqueued = [];
$written = null;
$enqueueFn = function (string $key, array $args) use (&$enqueued): string {
    $enqueued[$key] = $args;
    return 'job-' . $key;
};
$putFn = function (string $path, string $content, string $msg, string $branch) use (&$written): array {
    $written = ['path' => $path, 'content' => json_decode($content, true), 'msg' => $msg, 'branch' => $branch];
    return ['ok' => true, 'code' => 200, 'tries' => 1];
};

$res = tg_pending_deliver_repo_tick($ghFn, $putFn, $enqueueFn, true);
ok($res['checked'] === true, 'deliver queue checked');
ok(array_keys($enqueued) === ['b9518'], 'only ready bundle b9518 enqueued');
ok($enqueued['b9518']['source_message_ids'] === [9518, 9519], 'source_message_ids preserved');
ok($res['skipped_not_ready'] === ['b9998'], 'bundle without analysis.json skipped');
ok($written !== null && count($written['content']['pending']) === 1 && $written['content']['pending'][0]['key'] === 'b9998', 'not-ready kept & invalid dropped');
ok(count($written['content']['processed']) === 1 && $written['content']['processed'][0]['job_id'] === 'job-b9518', 'processed records job_id');

// 5) Menu page builder test
$pages = tg_menu_build_pages([
    ['key' => 'b9518', 'date' => '2026-12-31', 'root' => 'engineering', 'sub' => 'integrations', 'plain' => 'مهارت‌های گوگل برای Claude', 'archive_link' => 'https://t.me/c/3977407606/1812', 'urgent' => false],
], $tax, '۱۴۰۵-۱۰-۱۰');
ok(isset($pages['main'], $pages['r:engineering'], $pages['a:engineering:1'], $pages['s:engineering:integrations:1']), 'menu pages built for main/root/all/sub');
ok(str_contains($pages['s:engineering:integrations:1']['text'], 'گامِ ۳ · b9518'), 'sub page contains step3 prompt for b9518');

@rmdir(TG_BASE . '/var');
@rmdir(TG_BASE);

echo "\nSUMMARY: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
