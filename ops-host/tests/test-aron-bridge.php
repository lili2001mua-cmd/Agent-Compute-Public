<?php
declare(strict_types=1);
// Unit tests for ops-host/files/app/aron_bridge_watch.php & aron-bridge-hook.php (no network required).
require_once __DIR__ . '/../files/app/aron_bridge_watch.php';

$pass = 0;
function ok(bool $cond, string $label): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
}

// 1. Jalali date parity
ok(aron_gregorian_to_jalali(2026, 12, 25) === '1405-10-04', 'Jalali 2026-12-25 == 1405-10-04');
ok(aron_gregorian_to_jalali(2026, 3, 21) === '1405-01-01', 'Jalali Nowruz 1405-01-01');

// 2. job_id traversal guard
ok(aron_validate_job_id('sync-approve-530-20261225-160404'), 'valid job_id accepted');
ok(!aron_validate_job_id('../../escape'), 'path traversal job_id rejected');
ok(!aron_validate_job_id('a/b'), 'slash job_id rejected');

// 3. Plain Persian validation
[$good, $err] = aron_validate_report_body("خط اول گزارش ساده است.\nخط دوم نتیجه آزمون را می‌گوید.");
ok($good !== null && $err === null, 'clean Persian report passes');
[$bad1, $err1] = aron_validate_report_body('متن با `code` ممنوع است');
ok($bad1 === null && str_contains((string) $err1, 'بک‌تیک'), 'backticks rejected');
[$bad2, $err2] = aron_validate_report_body("فایل test.py عوض شد");
ok($bad2 === null && str_contains((string) $err2, 'فایل'), 'file extension rejected');
[$bad3, $err3] = aron_validate_report_body(implode("\n", array_fill(0, 9, 'سطر ساده')));
ok($bad3 === null && str_contains((string) $err3, 'سقفِ مجاز'), '>8 lines rejected');

// 4. Full sync_and_draft -> sync_and_approve transformation + human-approval gate + rollup
$hub = [
    'updated_utc' => '2026-12-20T00:00:00Z',
    'projects' => [[
        'id' => 'aron-club',
        'nodes' => [
            ['id' => 'root', 'parent' => '', 'operational' => false, 'progress' => 0],
            [
                'id' => 'arn02', 'parent' => 'root', 'operational' => true, 'code' => 'ARN-02', 'progress' => 0,
                'steps' => [
                    ['num' => 531, 'id' => 'ARN-02-01', 'status' => 'todo', 'note' => 'قدیمی'],
                    ['num' => 532, 'id' => 'ARN-02-02', 'status' => 'todo', 'note' => ''],
                ],
            ],
        ],
    ]],
];
$stepsJson = [
    'code' => 'ARN-02',
    'steps' => [
        ['id' => 'ARN-02-01', 'num' => 531, 'status' => 'todo', 'note' => 'قدیمی'],
        ['id' => 'ARN-02-02', 'num' => 532, 'status' => 'todo', 'note' => ''],
    ],
];
$reportMd = "# گزارش — ARN-02\n\n## گامِ ۵۳۱ — آزمون ارتقا\n<!-- step-num: 531 -->\n_هنوز گزارشی برای این گام ثبت نشده است._\n\n## گامِ ۵۳۲ — اجرای آزمون\n<!-- step-num: 532 -->\n_هنوز گزارشی برای این گام ثبت نشده است._\n";
$stepsMd = "| `531` | `ARN-02` | آرون | `todo` | عنوان | [START.md](x) |\n";

// 4a. sync_and_draft turns 531 yellow (doing)
$rDraft = aron_apply_step_files(
    [
        'job_id' => 'sync-draft-531',
        'job_type' => 'sync_and_draft',
        'step' => 531,
        'chapter' => 'ARN-02',
        'employee' => 'chatgpt',
        'model' => 'gpt-5-codex',
        'report' => "طراحی آزمون ارتقا کامل شد.\nهر دو مسیر ورزشکار و مربی بررسی شدند.",
    ],
    $hub, $reportMd, $stepsJson, '', $stepsMd, '1405-10-04', '2026-12-25T18:40:00Z'
);
ok(!empty($rDraft['ok']) && $rDraft['status'] === 'doing', 'sync_and_draft succeeds with doing');
$hubAfterDraft = json_decode($rDraft['files']['Memory-Workflow/projects-hub/hub.json'], true);
ok($hubAfterDraft['projects'][0]['nodes'][1]['steps'][0]['status'] === 'doing', 'hub.json step 531 is doing');
ok($hubAfterDraft['projects'][0]['nodes'][1]['steps'][0]['note'] === '', 'hub.json note cleared');
ok(str_contains($rDraft['files']['Memory-Workflow/projects-hub/STEPS.md'], '| `doing` |'), 'STEPS.md updated to doing');
ok(str_contains($rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/REPORT.md'], 'state: draft'), 'REPORT.md stamped draft');

// 4b. sync_and_approve WITHOUT owner_approved MUST BE BLOCKED
$rNoApprove = aron_apply_step_files(
    [
        'job_id' => 'sync-approve-531-no',
        'job_type' => 'sync_and_approve',
        'step' => 531,
        'owner_approved' => false,
        'approval_quote' => 'سبز کن',
    ],
    $hubAfterDraft,
    $rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/REPORT.md'],
    json_decode($rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/steps.json'], true),
    $rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/log.jsonl'],
    $rDraft['files']['Memory-Workflow/projects-hub/STEPS.md'],
    '1405-10-04', '2026-12-25T18:41:00Z'
);
ok(empty($rNoApprove['ok']) && $rNoApprove['status'] === 'awaiting_owner_approval', 'human-approval lock enforced');

// 4c. sync_and_approve WITH owner_approved=true turns 531 green (done) and updates progress to 50%
$rApprove = aron_apply_step_files(
    [
        'job_id' => 'sync-approve-531-yes',
        'job_type' => 'sync_and_approve',
        'step' => 531,
        'employee' => 'chatgpt',
        'model' => 'gpt-5-codex',
        'owner_approved' => true,
        'approval_quote' => 'حالا سبز کن و برو بعدی',
    ],
    $hubAfterDraft,
    $rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/REPORT.md'],
    json_decode($rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/steps.json'], true),
    $rDraft['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/log.jsonl'],
    $rDraft['files']['Memory-Workflow/projects-hub/STEPS.md'],
    '1405-10-04', '2026-12-25T18:41:00Z'
);
ok(!empty($rApprove['ok']) && $rApprove['status'] === 'done', 'sync_and_approve succeeds with done');
$hubAfterApprove = json_decode($rApprove['files']['Memory-Workflow/projects-hub/hub.json'], true);
ok($hubAfterApprove['projects'][0]['nodes'][1]['steps'][0]['status'] === 'done', 'hub.json step 531 is done');
ok($hubAfterApprove['projects'][0]['nodes'][1]['progress'] === 50, 'operational chapter progress rolled up to 50%');
ok($hubAfterApprove['projects'][0]['nodes'][0]['progress'] === 50, 'parent folder progress rolled up to 50%');
ok(str_contains($rApprove['files']['Memory-Workflow/projects-hub/STEPS.md'], '| `done` |'), 'STEPS.md updated to done');
ok(str_contains($rApprove['files']['Memory-Workflow/projects-hub/aron-club/chapters/ARN-02/REPORT.md'], 'approved: 1405-10-04'), 'REPORT.md stamped approved');

// 4d. Out-of-range step blocked
$rBadStep = aron_apply_step_files(
    ['job_id' => 'bad-step', 'job_type' => 'sync_and_draft', 'step' => 999, 'report' => 'تست ساده'],
    $hub, $reportMd, $stepsJson, '', $stepsMd
);
ok(empty($rBadStep['ok']) && $rBadStep['status'] === 'blocked_invalid_step', 'out-of-range step blocked');

// 5. build_apk immediate receipt/queued status
$rBuildAth = aron_build_apk_receipt(['job_id' => 'b-ath', 'job_type' => 'build_apk', 'variant' => 'athlete'], 'b-ath', '2026-12-25T20:00:00Z');
ok(!empty($rBuildAth['ok']) && $rBuildAth['status'] === 'queued' && $rBuildAth['stage'] === 'queued' && $rBuildAth['expected_package'] === 'com.lili.workoutplayer' && $rBuildAth['retry_count'] === 0, 'build_apk athlete receipt queued');
$rBuildCoach = aron_build_apk_receipt(['job_id' => 'b-coach', 'job_type' => 'build_apk', 'variant' => 'coach'], 'b-coach', '2026-12-25T20:00:00Z');
ok(!empty($rBuildCoach['ok']) && $rBuildCoach['status'] === 'queued' && $rBuildCoach['expected_package'] === 'com.lili.aron.coach', 'build_apk coach receipt queued');
$rBuildBad = aron_build_apk_receipt(['job_id' => 'b-bad', 'job_type' => 'build_apk', 'variant' => 'unknown'], 'b-bad', '2026-12-25T20:00:00Z');
ok(empty($rBuildBad['ok']) && $rBuildBad['status'] === 'error', 'build_apk invalid variant rejected');

// 6. drive_ops receipts + human-approval lock + unsupported action (zero silent deferral)
$rDrvList = aron_runner_job_receipt(['action' => 'list', 'path' => 'v21/'], 'd-list', 'drive_ops', '2026-12-26T07:00:00Z');
ok(!empty($rDrvList['ok']) && $rDrvList['status'] === 'queued' && $rDrvList['action'] === 'list', 'drive_ops list queued');
$rDrvNoApp = aron_runner_job_receipt(['action' => 'publish_iran_relay_24h', 'owner_approved' => false], 'd-noapp', 'drive_ops', '2026-12-26T07:00:00Z');
ok(empty($rDrvNoApp['ok']) && $rDrvNoApp['status'] === 'awaiting_owner_approval', 'drive_ops relay without approval blocked');
$rDrvApp = aron_runner_job_receipt(['action' => 'publish_iran_relay_24h', 'owner_approved' => true, 'approval_quote' => 'اجازه می‌دهم'], 'd-app', 'drive_ops', '2026-12-26T07:00:00Z');
ok(!empty($rDrvApp['ok']) && $rDrvApp['status'] === 'queued', 'drive_ops relay with approval queued');
$rDrvBad = aron_runner_job_receipt(['action' => 'delete_all'], 'd-bad', 'drive_ops', '2026-12-26T07:00:00Z');
ok(empty($rDrvBad['ok']) && $rDrvBad['status'] === 'unsupported_operation', 'drive_ops unknown action explicitly rejected');

// 7. Stall monitor: 25m -> bounded retry; 60m -> failed (stalled_timeout)
$mockFiles = [
    'stall-retry.json' => json_encode(['job_id' => 'stall-retry', 'job_type' => 'build_apk', 'status' => 'queued', 'last_activity_utc' => '2026-12-26T06:30:00Z', 'retry_count' => 0]),
    'stall-fail.json'  => json_encode(['job_id' => 'stall-fail',  'job_type' => 'build_apk', 'status' => 'queued', 'last_activity_utc' => '2026-12-26T05:00:00Z', 'retry_count' => 1]),
    'already-done.json' => json_encode(['job_id' => 'already-done', 'job_type' => 'build_apk', 'status' => 'done', 'last_activity_utc' => '2026-12-25T00:00:00Z']),
];
$committedBlobs = [];
$mockGh = function (string $method, string $path, $body = null) use (&$mockFiles, &$committedBlobs): array {
    if ($method === 'GET' && preg_match('#contents/aron-workspace/ops-bridge/results/([^?]+)#', $path, $m)) {
        return isset($mockFiles[$m[1]]) ? [200, $mockFiles[$m[1]]] : [404, null];
    }
    if ($method === 'GET' && str_ends_with($path, 'ref/heads/main')) return [200, ['object' => ['sha' => 'aaa']]];
    if ($method === 'GET' && str_contains($path, 'commits/aaa')) return [200, ['tree' => ['sha' => 'ttt']]];
    if ($method === 'POST' && str_ends_with($path, 'blobs')) {
        $committedBlobs[] = base64_decode((string) ($body['content'] ?? ''));
        return [201, ['sha' => 'bbb']];
    }
    if ($method === 'POST' && str_ends_with($path, 'trees')) return [201, ['sha' => 'ntt']];
    if ($method === 'POST' && str_ends_with($path, 'commits')) return [201, ['sha' => 'ncc']];
    if ($method === 'PATCH') return [200, ['ok' => true]];
    return [404, null];
};
$stallOut = aron_check_stalled_results('owner', array_keys($mockFiles), strtotime('2026-12-26T07:00:00Z'), $mockGh);
ok(count($stallOut['active']) === 2, 'stall monitor ignores done jobs and tracks 2 active jobs');
ok(count($stallOut['actions']) === 2, 'stall monitor produced 2 actions (retry + fail)');
ok($stallOut['actions'][0]['action'] === 'retried' && $stallOut['actions'][0]['retry_count'] === 1, '30m stalled job retried once');
ok($stallOut['actions'][1]['action'] === 'marked_failed', '120m stalled job marked failed');
$failedPayload = json_decode((string) ($committedBlobs[1] ?? '{}'), true);
ok(($failedPayload['status'] ?? '') === 'failed' && ($failedPayload['stage'] ?? '') === 'stalled_timeout', 'failed payload has stalled_timeout');

// 8. android_device_test receipts + security policy lock (zero ADB exposure / secrets)
$rAdtOk = aron_runner_job_receipt([
    'steps' => [['action' => 'install', 'drive_path' => 'v22/AronAthlete-v22.zip']],
    'device_state_key' => 'aron-533-v1',
], 'adt-ok', 'android_device_test', '2026-12-26T08:40:00Z');
ok(!empty($rAdtOk['ok']) && $rAdtOk['status'] === 'queued' && $rAdtOk['executor'] === 'github-actions-kvm' && $rAdtOk['step_count'] === 1, 'android_device_test valid request queued');

$rAdtEmpty = aron_runner_job_receipt(['steps' => []], 'adt-empty', 'android_device_test', '2026-12-26T08:40:00Z');
ok(empty($rAdtEmpty['ok']) && $rAdtEmpty['status'] === 'invalid_request', 'android_device_test empty steps rejected');

$rAdtAdb = aron_runner_job_receipt([
    'adb_port' => 5555,
    'steps' => [['action' => 'launch', 'package' => 'com.lili.workoutplayer']],
], 'adt-adb', 'android_device_test', '2026-12-26T08:40:00Z');
ok(empty($rAdtAdb['ok']) && $rAdtAdb['status'] === 'blocked_security_policy', 'android_device_test adb_port blocked');

// 9. Workflow dispatch routing for drive_ops and android_device_test
$dispatched = [];
$mockDispGh = function (string $method, string $path, $body = null) use (&$dispatched): array {
    if ($method === 'POST' && str_ends_with($path, '/dispatches')) {
        $dispatched[] = ['path' => $path, 'body' => $body];
        return [204, null];
    }
    return [404, null];
};
$d1 = aron_dispatch_github_workflow('lili2001mua-cmd', 'ChatGPT-Agent-Backup', 'aron-drive-ops.yml', ['job_id' => 'j1'], $mockDispGh);
ok(!empty($d1['ok']) && $d1['http'] === 204 && empty($d1['skipped_duplicate']) && count($dispatched) === 1, 'drive_ops workflow dispatch succeeded');
ok(($dispatched[0]['body']['inputs']['job_id'] ?? '') === 'j1', 'workflow dispatch passes job_id input');

// 10. Duplicate dispatch & 25m stall-retry suppressed when an active workflow_run exists for the same job_id
$activeDispatched = [];
$mockActiveGh = function (string $method, string $path, $body = null) use (&$activeDispatched): array {
    if ($method === 'GET' && str_contains($path, '/runs?per_page=')) {
        return [200, ['workflow_runs' => [
            ['id' => 9001, 'status' => 'in_progress', 'display_title' => 'Aron Android Device Test (job-live-1)', 'created_at' => '2026-12-26T12:40:00Z'],
            ['id' => 9002, 'status' => 'completed', 'display_title' => 'Aron Android Device Test (job-done-1)', 'created_at' => '2026-12-26T12:00:00Z'],
        ]]];
    }
    if ($method === 'GET' && str_contains($path, 'results/job-live-1.json')) {
        return [200, json_encode(['job_id' => 'job-live-1', 'job_type' => 'android_device_test', 'status' => 'queued', 'last_activity_utc' => '2026-12-26T12:30:00Z', 'retry_count' => 0])];
    }
    if ($method === 'POST' && str_ends_with($path, '/dispatches')) {
        $activeDispatched[] = $body;
        return [204, null];
    }
    return [404, null];
};
$dSkip = aron_dispatch_github_workflow('lili2001mua-cmd', 'ChatGPT-Agent-Backup', 'aron-android-device-test.yml', ['job_id' => 'job-live-1'], $mockActiveGh);
ok(!empty($dSkip['ok']) && !empty($dSkip['skipped_duplicate']) && ($dSkip['active_run_id'] ?? 0) === 9001 && count($activeDispatched) === 0, 'duplicate dispatch skipped for active run');
$dDone = aron_dispatch_github_workflow('lili2001mua-cmd', 'ChatGPT-Agent-Backup', 'aron-android-device-test.yml', ['job_id' => 'job-done-1'], $mockActiveGh);
ok(!empty($dDone['ok']) && empty($dDone['skipped_duplicate']) && count($activeDispatched) === 1, 'completed run does not block new dispatch');
$stallSkip = aron_check_stalled_results('lili2001mua-cmd', ['job-live-1.json'], strtotime('2026-12-26T13:00:00Z'), $mockActiveGh);
ok(count($stallSkip['actions']) === 1 && ($stallSkip['actions'][0]['action'] ?? '') === 'skipped_active_run' && ($stallSkip['actions'][0]['active_run_id'] ?? 0) === 9001, '25m stall monitor skips retry while workflow_run is active');

// 13. ETag bypass on pending items (prevents 304 starvation deadlock after transient error)
ok(aron_effective_req_etag(['req_etag' => '"abc"', 'pending' => [], 'pending_count' => 0], false) === '"abc"', 'etag used when no pending items');
ok(aron_effective_req_etag(['req_etag' => '"abc"', 'pending' => ['sync-draft-533.json'], 'pending_count' => 1], false) === '', 'etag bypassed when pending items exist');
ok(aron_effective_req_etag(['req_etag' => '"abc"', 'pending' => [], 'pending_count' => 0], true) === '', 'etag bypassed on force tick');

// 14. Fast-lane priority ordering (lightweight sync ops always run before heavy android/build jobs)
$ordered = aron_order_pending_jobs([
    'a-heavy-android.json' => ['job_type' => 'android_device_test'],
    'z-fast-draft.json' => ['job_type' => 'sync_and_draft'],
    'b-heavy-build.json' => ['job_type' => 'build_apk'],
    'm-fast-approve.json' => ['job_type' => 'sync_and_approve'],
]);
ok(array_keys($ordered) === ['m-fast-approve.json', 'z-fast-draft.json', 'a-heavy-android.json', 'b-heavy-build.json'], 'fast-lane jobs prioritized before heavy jobs');
ok(aron_job_lane('sync_and_draft') === 'fast' && aron_job_lane('android_device_test') === 'heavy', 'lane classification matches fast/heavy');
ok(aron_estimate_duration_s('sync_and_draft') <= 60 && aron_estimate_duration_s('android_device_test', ['steps' => [['action' => 'launch']]]) <= 180, 'ETA estimates sensible');

echo "OK: aron_bridge_watch tests passed ({$pass} assertions)\n";
