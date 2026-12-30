<?php
declare(strict_types=1);
// Unit tests for session_command_gemini_runner.php and rt_ai_dispatch_gemini_api.

define('R_ROOT', __DIR__ . '/../files');
define('R_PRIVATE_REPO', 'lili2001mua-cmd/Agent-Project-Backup');

require_once __DIR__ . '/../files/app/ai-dispatch.php';
require_once __DIR__ . '/../files/app/session_command_gemini_runner.php';

$fails = 0;
function ok(bool $cond, string $msg): void {
    global $fails;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        $fails++;
    } else {
        echo "OK: {$msg}\n";
    }
}

$tmpVar = sys_get_temp_dir() . '/rt-sc-gem-test-' . getmypid();
@mkdir($tmpVar, 0700, true);

$acct = ['alias' => 'acct-gemini-main', 'provider' => 'gemini', 'mode' => 'api_key', 'model' => 'gemini-2.5-flash'];
$sec = ['token' => 'AIzaTestKey1234567890'];

// 1) Invalid task & missing key
$rBad = rt_session_command_gemini_run('../bad', 'sc-bad-1', 'acct-gemini-main', $acct, $sec, $tmpVar);
ok($rBad['state'] === 'pack', 'rejects invalid task id');

$rNoKey = rt_session_command_gemini_run('b9491', 'sc-b9491-1', 'acct-gemini-main', $acct, [], $tmpVar);
ok($rNoKey['state'] === 'pack', 'packs cleanly when Gemini API key is missing');

// Helper mock GitHub store
function make_mock_gh(array $files, array &$committed): callable {
    return function (string $method, string $path, $body = null, string $accept = 'application/vnd.github+json') use ($files, &$committed): array {
        if ($method === 'GET' && str_contains($path, '/contents/Memory-Workflow/live-sessions/') && str_ends_with($path, '/inbox?ref=main')) {
            $out = [];
            foreach (array_keys($files) as $fp) {
                if (str_contains($fp, '/inbox/') && str_ends_with($fp, '.json')) {
                    $out[] = ['name' => basename($fp)];
                }
            }
            return [200, $out];
        }
        if ($method === 'GET' && str_contains($path, '/contents/')) {
            $rel = preg_replace('#^/repos/[^/]+/[^/]+/contents/#', '', $path);
            $rel = preg_replace('#\?ref=main$#', '', (string) $rel);
            $rel = rawurldecode((string) $rel);
            if (array_key_exists($rel, $files)) {
                return [200, $files[$rel]];
            }
            return [404, null];
        }
        if ($method === 'GET' && str_ends_with($path, '/git/ref/heads/main')) {
            return [200, ['object' => ['sha' => 'sha-head-1']]];
        }
        if ($method === 'GET' && str_ends_with($path, '/git/commits/sha-head-1')) {
            return [200, ['tree' => ['sha' => 'sha-tree-1']]];
        }
        if ($method === 'POST' && str_ends_with($path, '/git/blobs')) {
            $sha = 'blob-' . (count($committed['blobs'] ?? []) + 1);
            $committed['blobs'][$sha] = base64_decode((string) ($body['content'] ?? ''));
            return [201, ['sha' => $sha]];
        }
        if ($method === 'POST' && str_ends_with($path, '/git/trees')) {
            $committed['tree'] = [];
            foreach (($body['tree'] ?? []) as $t) {
                $committed['tree'][$t['path']] = $committed['blobs'][$t['sha']] ?? '';
            }
            return [201, ['sha' => 'sha-tree-new']];
        }
        if ($method === 'POST' && str_ends_with($path, '/git/commits')) {
            $committed['message'] = (string) ($body['message'] ?? '');
            return [201, ['sha' => 'sha-commit-new']];
        }
        if ($method === 'PATCH' && str_ends_with($path, '/git/refs/heads/main')) {
            return [200, ['object' => ['sha' => 'sha-commit-new']]];
        }
        return [404, null];
    };
}

// 2) Normal command + duplicate drain
$files1 = [
    'Memory-Workflow/live-sessions/b9491/inbox/20261230-060001.json' => json_encode(['text' => 'وضعیتِ این بسته چیست؟', 'at' => 1798610401, 'status' => 'pending'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/inbox/20261230-060005.json' => json_encode(['text' => 'وضعیتِ این بسته چیست؟', 'at' => 1798610405, 'status' => 'pending'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/state.json' => json_encode(['stage' => '3.6', 'status' => 'idle', 'cursor' => 'ready'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/TASK.md' => "# بسته b9491\n",
    'Memory-Workflow/live-sessions/b9491/log.jsonl' => "",
];
$committed1 = [];
$gemOk = function (string $url, array $hdrs, string $body): array {
    $reply = json_encode([
        'reply_fa' => 'بستهٔ b9491 آماده است و آزمونِ سه‌گانه سبز شده است.',
        'inbox_status' => 'done',
        'next_status' => 'idle',
        'stage' => '3.6-ready',
        'cursor' => 'پاسخِ وضعیت توسط جمنای ثبت شد',
        'handoff_note' => 'آزمونِ سه‌گانه سبز است.',
    ], JSON_UNESCAPED_UNICODE);
    return [200, json_encode([
        'candidates' => [['content' => ['parts' => [['text' => $reply]]]]],
        'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 45],
    ], JSON_UNESCAPED_UNICODE)];
};

$notifs = [];
$notifyFn = function (string $msg) use (&$notifs): void { $notifs[] = $msg; };
$res1 = rt_session_command_gemini_run('b9491', 'sc-b9491-202612300945', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files1, $committed1), $gemOk, $notifyFn);
ok($res1['state'] === 'fired', 'normal session-command succeeds via Gemini');
ok(count($notifs) === 1 && str_contains($notifs[0], 'دریافت شد') && str_contains($notifs[0], 'b9491'), 'sends immediate receipt notification when Gemini picks up command');
ok(str_contains($committed1['message'] ?? '', 'Employee-Type: gemini'), 'commit carries Employee-Type: gemini');
ok(str_contains($committed1['message'] ?? '', 'Via: api'), 'commit carries Via: api');
$in1 = json_decode($committed1['tree']['Memory-Workflow/live-sessions/b9491/inbox/20261230-060001.json'] ?? '{}', true);
$in2 = json_decode($committed1['tree']['Memory-Workflow/live-sessions/b9491/inbox/20261230-060005.json'] ?? '{}', true);
ok(($in1['status'] ?? '') === 'done' && ($in2['status'] ?? '') === 'done', 'primary and duplicate pending commands both marked done');
$st1 = json_decode($committed1['tree']['Memory-Workflow/live-sessions/b9491/state.json'] ?? '{}', true);
ok(($st1['status'] ?? '') === 'idle' && ($st1['executor'] ?? '') === 'acct-gemini-main', 'state.json updated with idle and acct-gemini-main');
$done1 = json_decode($committed1['tree']['Memory-Workflow/routine-host/runs/sc-b9491-202612300945.done.json'] ?? '{}', true);
ok(($done1['status'] ?? '') === 'done', 'done.json written with status=done');

// 3) Unsigned doc-edit safety gate enforcement (even if model says done!)
$files2 = [
    'Memory-Workflow/live-sessions/b9491/inbox/20261230-060500.json' => json_encode(['text' => 'همهٔ پیشنهادهای ارتقا را اعمال کن', 'at' => 1798610700, 'status' => 'pending'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/state.json' => json_encode(['stage' => '3.6', 'status' => 'idle'], JSON_UNESCAPED_UNICODE),
];
$committed2 = [];
$res2 = rt_session_command_gemini_run('b9491', 'sc-b9491-202612300950', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files2, $committed2), $gemOk);
ok($res2['state'] === 'fired' && ($res2['next_status'] ?? '') === 'waiting-user', 'unsigned doc-edit command forced to waiting-user');
$inDoc = json_decode($committed2['tree']['Memory-Workflow/live-sessions/b9491/inbox/20261230-060500.json'] ?? '{}', true);
ok(($inDoc['status'] ?? '') === 'deferred-to-owner', 'unsigned doc-edit inbox status forced to deferred-to-owner');
$stDoc = json_decode($committed2['tree']['Memory-Workflow/live-sessions/b9491/state.json'] ?? '{}', true);
ok(($stDoc['doc_gate_deferred'] ?? false) === true && ($stDoc['handoff_ready_for_session'] ?? false) === true, 'doc-edit state.json records doc_gate_deferred and handoff_ready_for_session');
ok(!empty($stDoc['last_command_handled_utc']), 'state.json records last_command_handled_utc');
$hoDoc = (string) ($committed2['tree']['Memory-Workflow/live-sessions/b9491/HANDOFF.md'] ?? '');
ok(str_contains($hoDoc, 'بستهٔ تحویلِ امن به سشنِ دارای'), 'HANDOFF.md includes standardized skill-maker handoff block');
ok(rt_sc_requires_owner_doc_gate('اجرای نگاشت بسته b9491') && rt_sc_requires_owner_doc_gate('گامِ ۳٫۸ را اجرا کن'), 'doc-gate catches apply_mapping and step 3.8 commands');
$done2 = json_decode($committed2['tree']['Memory-Workflow/routine-host/runs/sc-b9491-202612300950.done.json'] ?? '{}', true);
ok(($done2['status'] ?? '') === 'partial', 'unsigned doc-edit done.json status is partial');

// 3b) Signed My-Control-Project command (device: phone1) does NOT require re-confirmation
$files2b = [
    'Memory-Workflow/live-sessions/b9491/inbox/20261230-060600.json' => json_encode(['text' => 'همهٔ پیشنهادهای ارتقا را اعمال کن', 'at' => 1798610760, 'device' => 'phone1', 'status' => 'pending'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/state.json' => json_encode(['stage' => '3.6', 'status' => 'idle'], JSON_UNESCAPED_UNICODE),
];
$committed2b = [];
$res2b = rt_session_command_gemini_run('b9491', 'sc-b9491-202612300951', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files2b, $committed2b), $gemOk);
ok($res2b['state'] === 'fired' && ($res2b['next_status'] ?? '') === 'idle', 'signed My-Control-Project command executes without waiting-user gate');
$inSigned = json_decode($committed2b['tree']['Memory-Workflow/live-sessions/b9491/inbox/20261230-060600.json'] ?? '{}', true);
ok(($inSigned['status'] ?? '') === 'done', 'signed My-Control-Project command marked done directly');

// 4) HTTP 429 cooldown
$committed3 = [];
$gem429 = fn(string $u, array $h, string $b): array => [429, '{}'];
$res3 = rt_session_command_gemini_run('b9491', 'sc-b9491-202612300955', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files1, $committed3), $gem429);
ok($res3['state'] === 'pack' && ($res3['code'] ?? 0) === 429, '429 returns pack with cooldown');
ok(empty($committed3), '429 writes nothing to GitHub');

// 5) Generic rt_ai_dispatch_gemini_api test
$genRes = rt_ai_dispatch_gemini_api('routine.custom', 'custom', 'run-1', 'acct-gemini-main', $acct, $sec, ['instruction' => 'سلام'], $tmpVar, $gemOk);
ok($genRes['state'] === 'fired' && str_contains((string) ($genRes['via'] ?? ''), 'gemini_api'), 'generic Gemini API dispatch succeeds');

// 6) Step 3.6 concise before/after report infrastructure
ok(rt_sc_is_step36_command('گامِ یگانهٔ ۳٫۶ (آزمونِ سه‌گانه) را اجرا کن'), 'detects Persian Step 3.6 command');
ok(rt_sc_is_step36_command('تستِ سه‌مرحله‌ایِ گامِ 3.6'), 'detects Latin 3.6 command');
ok(!rt_sc_is_step36_command('وضعیت چیست؟'), 'does not misclassify plain status query as Step 3.6');

$files36 = [
    'Memory-Workflow/live-sessions/b9491/inbox/20261230-103000.json' => json_encode(['text' => 'گامِ یگانهٔ ۳٫۶ (آزمونِ سه‌گانه) را برای b9491 اجرا کن', 'at' => 1798626600, 'device' => 'phone1', 'status' => 'pending'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/live-sessions/b9491/state.json' => json_encode(['stage' => '3.6-three-way-test', 'status' => 'idle'], JSON_UNESCAPED_UNICODE),
    'Memory-Workflow/upgrade-benchmarks/b9491/pre-upgrade-answer.md' => 'قبل از ارتقا: فقط کرومیوم سنگین پیشنهاد می‌شد (نمره ۳).',
    'Memory-Workflow/upgrade-benchmarks/b9491/post-upgrade-draft-answer.md' => 'بعد از ارتقا: Obscura کم‌رم با دو مرز پیشنهاد می‌شود (نمره ۹).',
];
$capturedBody36 = '';
$gemCapture36 = function (string $url, array $hdrs, string $body) use (&$capturedBody36, $gemOk): array {
    $capturedBody36 = $body;
    return $gemOk($url, $hdrs, $body);
};
$committed36 = [];
$res36 = rt_session_command_gemini_run('b9491', 'sc-b9491-202612301400', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files36, $committed36), $gemCapture36);
ok($res36['state'] === 'fired', 'Step 3.6 command runs cleanly');
ok(str_contains($capturedBody36, 'چه چیزی ارتقا پیدا کرد') && str_contains($capturedBody36, 'قبل از ارتقا') && str_contains($capturedBody36, 'بعد از ارتقا'), 'Step 3.6 prompt enforces 3-part before/after summary');
ok(str_contains($capturedBody36, 'قبل از ارتقا: فقط کرومیوم') && str_contains($capturedBody36, 'بعد از ارتقا: Obscura کم‌رم'), 'Step 3.6 loads pre-upgrade and post-upgrade answers into context');

// 7) HTTP 503 high-demand automatic fallback to gemini-4-hydrogen
$urls503 = [];
$gem503ThenOk = function (string $url, array $hdrs, string $body) use (&$urls503, $gemOk): array {
    $urls503[] = $url;
    if (count($urls503) === 1) return [503, '{"error":{"code":503,"message":"high demand"}}'];
    return $gemOk($url, $hdrs, $body);
};
$committed503 = [];
$res503 = rt_session_command_gemini_run('b9491', 'sc-b9491-202612301410', 'acct-gemini-main', $acct, $sec, $tmpVar, make_mock_gh($files1, $committed503), $gem503ThenOk);
ok($res503['state'] === 'fired' && count($urls503) === 2 && str_contains($urls503[1], 'gemini-4-hydrogen'), '503 high-demand falls back automatically to gemini-4-hydrogen');

@unlink($tmpVar . '/ai-token-usage.jsonl');
@rmdir($tmpVar);

if ($fails > 0) {
    fwrite(STDERR, "TOTAL FAILS: {$fails}\n");
    exit(1);
}
echo "ALL_TESTS_PASSED\n";
