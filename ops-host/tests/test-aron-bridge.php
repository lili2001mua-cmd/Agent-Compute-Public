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
ok(!empty($rBuildAth['ok']) && $rBuildAth['status'] === 'queued' && $rBuildAth['expected_package'] === 'com.lili.workoutplayer', 'build_apk athlete receipt queued');
$rBuildCoach = aron_build_apk_receipt(['job_id' => 'b-coach', 'job_type' => 'build_apk', 'variant' => 'coach'], 'b-coach', '2026-12-25T20:00:00Z');
ok(!empty($rBuildCoach['ok']) && $rBuildCoach['status'] === 'queued' && $rBuildCoach['expected_package'] === 'com.lili.aron.coach', 'build_apk coach receipt queued');
$rBuildBad = aron_build_apk_receipt(['job_id' => 'b-bad', 'job_type' => 'build_apk', 'variant' => 'unknown'], 'b-bad', '2026-12-25T20:00:00Z');
ok(empty($rBuildBad['ok']) && $rBuildBad['status'] === 'error', 'build_apk invalid variant rejected');

echo "OK: aron_bridge_watch tests passed ({$pass} assertions)\n";
