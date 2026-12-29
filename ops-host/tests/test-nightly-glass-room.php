<?php
declare(strict_types=1);
// Unit tests for ops-host/files/app/nightly_glass_room_watch.php (no network required).

if (!defined('OPS_VAR_DIR')) define('OPS_VAR_DIR', sys_get_temp_dir());
require_once __DIR__ . '/../files/app/nightly_glass_room_watch.php';

$pass = 0;
function ng_assert(bool $cond, string $msg): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $pass++;
}

// 1. Key / date / done-name validators
ng_assert(nightly_glass_valid_key('b9477'), 'valid key b9477');
ng_assert(!nightly_glass_valid_key('../b9477'), 'reject traversal key');
ng_assert(!nightly_glass_valid_key('abc'), 'reject non-b key');
ng_assert(nightly_glass_valid_date('2026-12-29'), 'valid date');
ng_assert(!nightly_glass_valid_date('2026-12-29/../x'), 'reject traversal date');
ng_assert(nightly_glass_valid_done_name('nightly-pool-20261229-0307.done.json'), 'valid done name 0307');
ng_assert(nightly_glass_valid_done_name('nightly-pool-20261229-manual.done.json'), 'valid done name manual');
ng_assert(!nightly_glass_valid_done_name('evil.json'), 'reject bad done name');

// 2. Sanitize status strips drive secrets/links
$san = nightly_glass_sanitize_status([
    'key' => 'b9477',
    'source' => 'telegram',
    'media_kind' => 'video',
    'media_count' => 1,
    'drive_files' => ['uploaded' => [['drive_id' => 'SECRET_ID', 'web_view_link' => 'https://drive.google.com/secret']]],
    'token' => 'ghp_secret',
], 'b9477');
ng_assert(!isset($san['drive_files']) && !isset($san['token']), 'sanitize strips drive_files and token');
ng_assert($san['media_kind'] === 'video', 'sanitize preserves media_kind');

// 3. Validate 4 bundle outputs (positive & negative)
$validBundle = [
    'onscreen-text.json' => json_encode([['frame' => 'f01', 'time' => '00:02', 'text' => 'نمونه']]),
    'topic-and-flow.json' => json_encode([
        'key' => 'b9477', 'paragraph_problem' => 'مسئله', 'paragraph_proposal' => 'پیشنهاد',
        'problem' => 'مسئله', 'solution' => 'راه‌حل', 'today_without_it' => 'وضع فعلی',
        'ladder' => ['domain' => 'infra', 'task' => 'train', 'format' => 'video', 'mechanism' => 'auto'],
        'output_kind' => 'rule', 'tool' => ['name' => 'codex'], 'confidence' => 0.9, 'unknowns' => [],
    ]),
    'fusion.json' => json_encode(['timeline' => [['t' => '00:00', 'speech' => 'سلام', 'screen' => 'تیتر']]]),
    'classification.json' => json_encode(['root' => 'infra', 'sub' => 'train-upgrade', 'plain' => 'آزمون']),
];
ng_assert(nightly_glass_validate_outputs('b9477', $validBundle) === [], 'valid 4-file bundle passes');
$badBundle = $validBundle;
$badBundle['classification.json'] = json_encode(['root' => 'hacker', 'sub' => 'x', 'plain' => '']);
ng_assert(count(nightly_glass_validate_outputs('b9477', $badBundle)) >= 2, 'invalid classification rejected');

// 4. Mocked forward sync (Agent-Project-Backup -> ChatGPT-Agent-Backup inbox)
$committed = [];
$mockGh = function (string $method, string $path, $body = null, ?string $accept = null) use (&$committed, $validBundle) {
    if ($method === 'GET' && str_contains($path, '/Agent-Project-Backup/contents/Memory-Workflow/nightly-pool/runs?ref=main')) {
        return [200, [['name' => '2026-12-30.json']]];
    }
    if ($method === 'GET' && str_contains($path, 'nightly-pool/runs/2026-12-30.json')) {
        return [200, json_encode(['date' => '2026-12-30', 'jalali' => '1405-10-09', 'keys' => ['b9501'], 'done' => [], 'failed' => []])];
    }
    if ($method === 'GET' && str_contains($path, 'state/telegram/b9501/status.json')) {
        return [200, json_encode(['key' => 'b9501', 'source' => 'telegram', 'media_kind' => 'video', 'media_count' => 1, 'drive_files' => ['secret' => 1]])];
    }
    if ($method === 'GET' && str_contains($path, 'state/telegram/b9501/transcript.json')) {
        return [200, json_encode(['verdict' => 'ok', 'segments' => []])];
    }
    if ($method === 'GET' && str_contains($path, 'git/ref/heads/main')) {
        return [200, ['object' => ['sha' => 'aaa111']]];
    }
    if ($method === 'GET' && str_contains($path, 'git/commits/aaa111')) {
        return [200, ['tree' => ['sha' => 'ttt111']]];
    }
    if ($method === 'POST' && str_contains($path, 'git/blobs')) {
        $committed[] = base64_decode((string) $body['content']);
        return [201, ['sha' => 'bbb' . count($committed)]];
    }
    if ($method === 'POST' && str_contains($path, 'git/trees')) {
        return [201, ['sha' => 'ttt222']];
    }
    if ($method === 'POST' && str_contains($path, 'git/commits')) {
        return [201, ['sha' => 'ccc222']];
    }
    if ($method === 'PATCH' && str_contains($path, 'git/refs/heads/main')) {
        return [200, ['object' => ['sha' => 'ccc222']]];
    }
    // Return sync mocks
    if ($method === 'GET' && str_contains($path, 'matching-refs/heads/codex/nightly-pool-')) {
        return [200, [['ref' => 'refs/heads/codex/nightly-pool-2026-12-30', 'object' => ['sha' => 'br999']]]];
    }
    if ($method === 'GET' && str_contains($path, 'outbox/2026-12-30/ready.json')) {
        return [200, json_encode(['keys' => [['key' => 'b9501', 'ok' => true]]])];
    }
    foreach ($validBundle as $fn => $fc) {
        if ($method === 'GET' && str_contains($path, "outbox/2026-12-30/b9501/{$fn}")) {
            return [200, $fc];
        }
    }
    if ($method === 'GET' && str_contains($path, 'outbox/runs?ref=')) {
        return [200, [['name' => 'nightly-pool-20261230-0307.done.json']]];
    }
    if ($method === 'GET' && str_contains($path, 'outbox/runs/nightly-pool-20261230-0307.done.json')) {
        return [200, json_encode(['status' => 'done', 'executor' => 'codex'])];
    }
    return [404, null];
};

$state = [];
$inRes = nightly_glass_sync_inbox('owner', $state, $mockGh);
ng_assert($inRes['synced'] === 1 && $inRes['date'] === '2026-12-30', 'forward sync pushes 1 pending key');
ng_assert(!empty($state['sent_inbox']['2026-12-30']['b9501']), 'state records sent key');

// Re-running forward sync is idempotent
$inRes2 = nightly_glass_sync_inbox('owner', $state, $mockGh);
ng_assert($inRes2['synced'] === 0, 'forward sync is idempotent');

// Return sync pulls 4 validated files + ready + done
$outRes = nightly_glass_sync_outbox('owner', $state, $mockGh);
ng_assert($outRes['returned'] === 1, 'return sync pulls 1 branch');
$outRes2 = nightly_glass_sync_outbox('owner', $state, $mockGh);
ng_assert($outRes2['returned'] === 0, 'return sync is idempotent');

echo "OK: nightly_glass_room_watch tests passed ({$pass} assertions)\n";
