<?php
// Unit tests for ad-hoc manual completion file parsing in routine-host/files/app/dispatch.php.
require_once __DIR__ . '/../files/app/dispatch.php';

$pass = 0; $fail = 0;
function t_ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { echo "  ✓ $msg\n"; $pass++; }
    else { echo "  ✗ FAIL: $msg\n"; $fail++; }
}

$now = 1797624000; // 2026-12-18T20:00:00Z
$jobsById = [
    'nightly-pool' => [
        'id' => 'nightly-pool',
        'done_path' => 'Memory-Workflow/nightly-pool/runs/{run_id}.done.json',
    ],
];
$dir = 'Memory-Workflow/nightly-pool/runs';

$ok = r_parse_manual_done_entry('nightly-pool-20261218-1946-manual', [
    'status' => 'done',
    'mode' => 'manual',
    'run_id' => 'nightly-pool-20261218-1946-manual',
    'job' => 'nightly-pool',
    'done_at' => '2026-12-18T19:46:45Z',
    'via' => 'grok-bot',
], $jobsById, $dir, $now);
t_ok(is_array($ok) && $ok['state'] === 'done_manual' && $ok['via'] === 'grok-bot' && $ok['done_at'] === 1797623205 && $ok['manual'] === true,
    '1) Valid manual done file parses to done_manual with ISO timestamp');

$partial = r_parse_manual_done_entry('nightly-pool-20261218-1950-manual', [
    'status' => 'partial',
    'run_id' => 'nightly-pool-20261218-1950-manual',
    'job' => 'nightly-pool',
    'done_at' => 1797623400,
], $jobsById, $dir, $now);
t_ok(is_array($partial) && $partial['state'] === 'done_partial' && $partial['via'] === 'manual',
    '2) Valid manual partial file parses to done_partial with default via');

$wrongDir = r_parse_manual_done_entry('nightly-pool-20261218-1946-manual', [
    'status' => 'done',
    'job' => 'nightly-pool',
    'done_at' => '2026-12-18T19:46:45Z',
], $jobsById, 'Memory-Workflow/routine-host/runs', $now);
t_ok($wrongDir === null, '3) File in wrong done_path directory is rejected');

$tooOld = r_parse_manual_done_entry('nightly-pool-20261101-0000-manual', [
    'status' => 'done',
    'job' => 'nightly-pool',
    'done_at' => '2026-11-01T00:00:00Z',
], $jobsById, $dir, $now);
t_ok($tooOld === null, '4) Manual file older than 30 days is rejected');

$badStatus = r_parse_manual_done_entry('nightly-pool-20261218-1955-manual', [
    'status' => 'running',
    'job' => 'nightly-pool',
], $jobsById, $dir, $now);
t_ok($badStatus === null, '5) Non-terminal status is rejected');

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
