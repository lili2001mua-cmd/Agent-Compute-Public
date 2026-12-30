<?php
declare(strict_types=1);
// Unit tests for full atomic Step-4 closure on main (sc_finalize_step4_inbox + sc_is_step4_command).

define('R_PRIVATE_REPO', 'lili2001mua-cmd/Agent-Project-Backup');
require_once __DIR__ . '/../files/app/nightly_openai_runner.php';
require_once __DIR__ . '/../files/app/step38_codex_runner.php';

// Load only the pure Step-4 helper functions from session-command-fire.php without pulling in live host dispatch.php
$src = (string) file_get_contents(__DIR__ . '/../files/app/session-command-fire.php');
preg_match('/function sc_is_step4_command\(.*?\nfunction r_session_command_fire_one/s', $src, $m);
$helperCode = preg_replace('/\nfunction r_session_command_fire_one$/', '', (string) ($m[0] ?? ''));
$helperCode = str_replace("__DIR__ . '/nightly_openai_runner.php'", "'" . __DIR__ . "/../files/app/nightly_openai_runner.php'", $helperCode);
eval($helperCode);

$pass = 0; $fail = 0;
function s4_ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: {$label}\n"; }
    else { $fail++; echo "FAIL: {$label}\n"; }
}

s4_ok(sc_is_step4_command('گامِ ۴ (پاک‌کردن و بستن) را برای بستهٔ b9491 کامل اجرا کن'), 'detects Step 4 Persian command');
s4_ok(sc_is_step4_command('بسته را با close-package ببند'), 'detects close-package command');
s4_ok(!sc_is_step4_command('گامِ ۳٫۸ را اجرا کن'), 'ignores Step 3.8 command');
s4_ok(!sc_is_step4_command('وضعیت چیست'), 'ignores plain status command');

$committed = [];
$commitMsg = '';
$ghMock = function (string $method, string $path, $body = null, string $accept = 'application/vnd.github+json') use (&$committed, &$commitMsg): array {
    if ($method === 'GET' && str_contains($path, '/inbox?ref=main')) {
        return [200, [['name' => '20261230-140000.json'], ['name' => '20261230-140010.json']]];
    }
    if ($method === 'GET' && str_contains($path, '20261230-140000.json')) {
        return [200, json_encode(['text' => 'گامِ ۴ (پاک‌کردن و بستن) را کامل اجرا کن', 'status' => 'pending', 'device' => 'phone1'], JSON_UNESCAPED_UNICODE)];
    }
    if ($method === 'GET' && str_contains($path, '20261230-140010.json')) {
        return [200, json_encode(['text' => 'وضعیت چیست', 'status' => 'pending', 'device' => 'phone1'], JSON_UNESCAPED_UNICODE)];
    }
    if ($method === 'GET' && str_contains($path, 'status.json')) {
        return [200, json_encode(['key' => 'b9491', 'source' => 'telegram', 'status' => 'تحلیل‌شده'], JSON_UNESCAPED_UNICODE)];
    }
    if ($method === 'GET' && str_contains($path, '_runs.md')) {
        return [200, "| 2026-12-03T06:24:04Z | session-step4 | b9120 | telegram | no | success |\n"];
    }
    if ($method === 'GET' && str_contains($path, 'pending-drive-prune.json')) {
        return [200, "{\"pending\":[]}\n"];
    }
    if ($method === 'GET' && str_contains($path, 'state.json')) {
        return [200, '{"stage":"3.8-routing-test","status":"idle"}'];
    }
    if ($method === 'GET' && str_contains($path, 'log.jsonl')) {
        return [200, ''];
    }
    if ($method === 'GET' && str_contains($path, '/git/ref/heads/main')) return [200, ['object' => ['sha' => 'h1']]];
    if ($method === 'GET' && str_contains($path, '/git/commits/h1')) return [200, ['tree' => ['sha' => 't1']]];
    if ($method === 'POST' && str_contains($path, '/git/blobs')) {
        $s = 'b' . count($committed);
        $committed[$s] = base64_decode((string) ($body['content'] ?? ''));
        return [201, ['sha' => $s]];
    }
    if ($method === 'POST' && str_contains($path, '/git/trees')) {
        $by = [];
        foreach (($body['tree'] ?? []) as $it) $by[$it['path']] = $committed[$it['sha']] ?? '';
        $committed = $by;
        return [201, ['sha' => 't2']];
    }
    if ($method === 'POST' && str_contains($path, '/git/commits')) {
        $commitMsg = (string) ($body['message'] ?? '');
        return [201, ['sha' => 'c2']];
    }
    if ($method === 'PATCH' && str_contains($path, '/git/refs/heads/main')) return [200, ['object' => ['sha' => 'c2']]];
    return [404, null];
};

$notifs = [];
$hasMore = sc_finalize_step4_inbox('b9491', 'sc-b9491-test', [
    'via' => 'acct-gemini-main (gemini-fallback)',
    'branch' => 'gemini/step4-b9491-202612301400',
    'idea_keep_drive' => false,
    'chat_query' => 'Instant Saver',
    'feedback_json' => "{\"key\":\"b9491\"}\n",
    'report_md' => "# Report\n",
], $ghMock, function (string $msg) use (&$notifs): void { $notifs[] = $msg; });

s4_ok($hasMore === true, 'detects remaining non-step4 pending command in inbox');
s4_ok(isset($committed['Memory-Workflow/step3-feedback/b9491.json']), 'lands step3-feedback JSON on main');
s4_ok(isset($committed['Memory-Workflow/close-package/audits/b9491-step4-report.md']), 'lands effectiveness report on main');
s4_ok(str_contains((string) ($committed['Memory-Workflow/close-package/_runs.md'] ?? ''), '| host-step4 | b9491 | telegram | no | success |'), 'appends success row to _runs.md');
$st = json_decode((string) ($committed['Memory-Workflow/intake-pool/state/telegram/b9491/status.json'] ?? '{}'), true);
s4_ok(($st['status'] ?? '') === 'بسته‌شده', 'updates status.json to بسته‌شده');
$pr = json_decode((string) ($committed['Memory-Workflow/close-package/pending-drive-prune.json'] ?? '{}'), true);
s4_ok(count($pr['pending'] ?? []) === 1 && ($pr['pending'][0]['key'] ?? '') === 'b9491', 'queues b9491 in pending-drive-prune.json when not an idea');
$ls = json_decode((string) ($committed['Memory-Workflow/live-sessions/b9491/state.json'] ?? '{}'), true);
s4_ok(($ls['stage'] ?? '') === '4-closed' && ($ls['status'] ?? '') === 'done', 'sets live-session state to 4-closed / done');
$in0 = json_decode((string) ($committed['Memory-Workflow/live-sessions/b9491/inbox/20261230-140000.json'] ?? '{}'), true);
s4_ok(($in0['status'] ?? '') === 'done', 'marks Step 4 inbox command done');
s4_ok(!isset($committed['Memory-Workflow/live-sessions/b9491/inbox/20261230-140010.json']), 'leaves unrelated pending command intact for next drain');
s4_ok(str_contains($commitMsg, 'Employee-Type: gemini') && str_contains($commitMsg, 'Writer: pool-archiver · gemini-cli'), 'includes valid git trailers');
s4_ok(count($notifs) === 1 && str_contains($notifs[0], 'پایانِ کاملِ گامِ ۴'), 'sends concise completion notification');

// Verify idea_keep_drive=true does NOT queue Drive prune
$committedIdea = [];
$ghMockIdea = function (string $m, string $p, $b = null, string $a = 'application/vnd.github+json') use ($ghMock, &$committedIdea): array {
    if ($m === 'POST' && str_contains($p, '/git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $committedIdea[] = $it['path'];
    }
    return $ghMock($m, $p, $b, $a);
};
sc_finalize_step4_inbox('b9491', 'sc-b9491-idea', [
    'via' => 'acct-codex-trainer (codex)',
    'idea_keep_drive' => true,
    'feedback_json' => "{\"key\":\"b9491\"}\n",
    'report_md' => "# Report\n",
], $ghMockIdea, fn($m) => null);
s4_ok(!in_array('Memory-Workflow/close-package/pending-drive-prune.json', $committedIdea, true), 'respects idea-package-media-is-kept lock (skips Drive prune)');

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
