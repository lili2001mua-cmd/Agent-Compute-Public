<?php
// Unit test for tg_pending_purge_repo_tick() (repo-native Step-4 Telegram purge queue):
// Verifies:
//   1) Closed bundle (status === "بسته‌شده") is enqueued and moved from pending -> processed
//   2) Open bundle (status !== "بسته‌شده") is NOT enqueued and stays in pending
//   3) Invalid bundle key is dropped safely without enqueueing
//   4) TG_REPO_ALLOW permits Memory-Workflow/close-package/pending-tg-purge.json

define('TG_BASE', sys_get_temp_dir() . '/tg-pending-purge-test-' . getmypid());
@mkdir(TG_BASE . '/var', 0750, true);
define('TG_REPO', 'lili2001mua-cmd/Agent-Project-Backup');
define('TG_QUEUE_CAP', 40);

require_once __DIR__ . '/../files/app/lib.php';
require_once __DIR__ . '/../files/app/jobs/phase7.php';
require_once __DIR__ . '/../files/app/jobs/phase11.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { echo "PASS: $msg\n"; $pass++; }
    else { echo "FAIL: $msg\n"; $fail++; }
}

ok(tg_repo_allowed('Memory-Workflow/close-package/pending-tg-purge.json'), 'TG_REPO_ALLOW allows pending-tg-purge.json');
ok(!tg_repo_allowed('Memory-Workflow/intake-pool/state/telegram/b9030/status.json'), 'TG_REPO_ALLOW still blocks status.json');

$queueDoc = [
    'pending' => [
        ['key' => 'b9030', 'added_utc' => '2026-12-31T05:00:00Z', 'requested_by' => 'chatgpt · chatgpt-chat'],
        ['key' => 'b9999', 'added_utc' => '2026-12-31T05:01:00Z', 'requested_by' => 'chatgpt · chatgpt-chat'],
        ['key' => 'bad;key', 'added_utc' => '2026-12-31T05:02:00Z', 'requested_by' => 'test'],
    ],
    'processed' => [],
];
$statuses = [
    'b9030' => ['key' => 'b9030', 'status' => 'بسته‌شده'],
    'b9999' => ['key' => 'b9999', 'status' => 'چاپ‌شده'],
];

$ghFn = function (string $method, string $path) use ($queueDoc, $statuses): array {
    if (str_contains($path, 'pending-tg-purge.json')) {
        return [200, ['content' => base64_encode(json_encode($queueDoc, JSON_UNESCAPED_UNICODE))]];
    }
    foreach ($statuses as $k => $st) {
        if (str_contains($path, "/$k/status.json")) {
            return [200, ['content' => base64_encode(json_encode($st, JSON_UNESCAPED_UNICODE))]];
        }
    }
    return [404, []];
};

$enqueued = [];
$written = null;
$enqueueFn = function (string $key) use (&$enqueued): string {
    $enqueued[] = $key;
    return 'job-' . $key;
};
$putFn = function (string $path, string $content, string $msg, string $branch) use (&$written): array {
    $written = ['path' => $path, 'content' => json_decode($content, true), 'msg' => $msg, 'branch' => $branch];
    return ['ok' => true, 'code' => 200, 'tries' => 1];
};

$res = tg_pending_purge_repo_tick($ghFn, $putFn, $enqueueFn, true);

ok($res['checked'] === true, 'queue checked');
ok($enqueued === ['b9030'], 'only closed bundle b9030 enqueued');
ok($res['skipped_unclosed'] === ['b9999'], 'unclosed bundle b9999 skipped');
ok($written !== null && $written['path'] === 'Memory-Workflow/close-package/pending-tg-purge.json', 'updated queue written back');
ok(count($written['content']['pending']) === 1 && $written['content']['pending'][0]['key'] === 'b9999', 'b9999 kept in pending and invalid key dropped');
ok(count($written['content']['processed']) === 1 && $written['content']['processed'][0]['key'] === 'b9030' && $written['content']['processed'][0]['job_id'] === 'job-b9030', 'b9030 recorded in processed with job_id');

@rmdir(TG_BASE . '/var');
@rmdir(TG_BASE);

echo "\nSUMMARY: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
