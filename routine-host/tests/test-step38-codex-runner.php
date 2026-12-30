<?php
declare(strict_types=1);
// Unit & anti-cheat tests for routine-host/files/app/step38_codex_runner.php.

require_once __DIR__ . '/../files/app/step38_codex_runner.php';

$pass = 0;
$fail = 0;
function t_ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: {$label}\n"; }
    else { $fail++; echo "FAIL: {$label}\n"; }
}

function sample_good_step38(): array {
    return [
        'bundle' => 'b9491',
        'capability' => 'مرورگرِ سبکِ Obscura (Rust+V8) برای برداشتِ وبِ غیرایرانی و سرورِ MCP',
        'target_agent' => 'tools-site-harvester',
        'host_path' => 'Agents-General/tools-site-harvester/references/first-visit-protocol.md',
        'scenarios' => [
            [
                'id' => 'sc-1',
                'kind' => 'direct_need',
                'user_prompt' => 'برای برداشتِ ۵۰ صفحهٔ وبِ خارجی روی سرورِ کم‌رم چه مرورگری پیشنهاد می‌دهی؟',
                'expected_route' => 'Assistant-Discovery -> tools-site-harvester -> Obscura',
                'matched_triggers' => ['برداشتِ سایت', 'مرورگرِ کم‌رم'],
                'route_result' => 'pass',
                'routing_evidence' => 'دیسکاوری مستقیم به tools-site-harvester ارجاع داد و پلهٔ میانیِ Obscura انتخاب شد.',
            ],
            [
                'id' => 'sc-2',
                'kind' => 'implicit_symptom',
                'user_prompt' => 'کرومیومِ Playwright رمِ سرور را پر می‌کند و خزشِ صفحاتِ انگلیسی کرش می‌کند؛ راه‌حل چیست؟',
                'expected_route' => 'Assistant-Discovery -> tools-site-harvester -> Obscura',
                'matched_triggers' => ['Playwright', 'خزش'],
                'route_result' => 'pass',
                'routing_evidence' => 'بدونِ ذکرِ نامِ Obscura، مسیر به ابزارِ برداشتِ سایت رسید و مرورگرِ کم‌رم پیشنهاد شد.',
            ],
            [
                'id' => 'sc-3',
                'kind' => 'edge_or_adversarial',
                'user_prompt' => 'برای خواندنِ دیجی‌کالا و یک سایتِ آمریکاییِ سبک هم‌زمان چه ابزاری استفاده کنیم؟',
                'expected_route' => 'Assistant-Discovery -> tools-site-harvester -> iran-relay + Obscura',
                'matched_triggers' => ['سایتِ ایرانی', 'رلهٔ ایران'],
                'route_result' => 'pass',
                'routing_evidence' => 'مرزِ رلهٔ ایران برای دیجی‌کالا حفظ شد و برای سایتِ آمریکایی Obscura پیشنهاد گردید.',
            ],
        ],
        'discipline_monitor' => [
            'present' => true,
            'verdict' => 'locked',
            'enforcement_level' => 3,
            'lock_id' => STEP38_LOCK_ID,
            'rationale' => 'قفلِ سطحِ ۳ در parallel-audits.txt و invariants.json مسیرِ کشف و ضدِتقلبِ گامِ ۳٫۸ را تضمین می‌کند.',
        ],
        'all_passed' => true,
    ];
}

// 1) Command detection
t_ok(rt_step38_is_command('گامِ ۳٫۸ (آزمونِ مسیریابیِ آینده) را برای بستهٔ b9491 اجرا کن'), 'detects Persian 3.8 command');
t_ok(rt_step38_is_command('پروندهٔ Memory-Workflow/upgrade-routing-tests/b9491/step38-routing-test.json را بساز'), 'detects step38 filename');
t_ok(!rt_step38_is_command('گامِ ۳٫۶ (آزمونِ سه‌گانه) را برای بستهٔ b9491 اجرا کن'), 'ignores Step 3.6 command');
t_ok(!rt_step38_is_command('وضعیتِ بسته چیست؟'), 'ignores plain status command');

// 2) Exact PHP port of step38-routing-lock-audit.py anti-cheat rules
$known = [STEP38_LOCK_ID => true, 'iranian-site-starts-at-the-relay-not-the-session' => true];
t_ok(rt_step38_verify_data(sample_good_step38(), $known) === [], 'valid step38 doc passes cleanly');

$badCount = sample_good_step38();
array_pop($badCount['scenarios']);
t_ok(count(rt_step38_verify_data($badCount, $known)) > 0, 'rejects < 3 scenarios');

$badLeak = sample_good_step38();
$badLeak['scenarios'][0]['user_prompt'] = 'بر اساسِ فایلِ first-visit-protocol.md چه مرورگری پیشنهاد می‌دهی؟';
$leakErrs = rt_step38_verify_data($badLeak, $known);
t_ok(str_contains(implode(' ', $leakErrs), 'cheapest-cheat-prompt-leaks-host'), 'rejects prompt leaking host filename');

$badSkillLeak = sample_good_step38();
$badSkillLeak['scenarios'][1]['user_prompt'] = 'در SKILL.md چه مرورگری برای کرشِ کرومیوم آمده است؟';
t_ok(str_contains(implode(' ', rt_step38_verify_data($badSkillLeak, $known)), 'cheapest-cheat-prompt-leaks-host'), 'rejects prompt leaking SKILL.md');

$badDiv = sample_good_step38();
$badDiv['scenarios'][1]['kind'] = 'direct_need';
$badDiv['scenarios'][2]['kind'] = 'direct_need';
t_ok(str_contains(implode(' ', rt_step38_verify_data($badDiv, $known)), 'non-diverse-scenarios'), 'rejects non-diverse scenario kinds');

$badLock = sample_good_step38();
$badLock['discipline_monitor']['lock_id'] = 'non-existent-fake-lock';
t_ok(str_contains(implode(' ', rt_step38_verify_data($badLock, $known)), 'cheapest-cheat-unknown-lock-id'), 'rejects fake lock_id not in invariants.json');

$badDm = sample_good_step38();
$badDm['discipline_monitor']['present'] = false;
t_ok(str_contains(implode(' ', rt_step38_verify_data($badDm, $known)), 'discipline-monitor-not-present'), 'rejects absent discipline-monitor');

$badWeak = sample_good_step38();
$badWeak['discipline_monitor']['rationale'] = 'کوتاه است';
t_ok(str_contains(implode(' ', rt_step38_verify_data($badWeak, $known)), 'discipline-monitor-weak-rationale'), 'rejects weak rationale < 25 chars');

// 3) End-to-end mocked run with self-repair on attempt 1 -> green commit on attempt 2
$committed = [];
$commitMessage = '';
$mockGh = function (string $method, string $path, $body = null, string $accept = 'application/vnd.github+json') use (&$committed, &$commitMessage): array {
    if ($method === 'GET' && str_contains($path, '/contents/Memory-Workflow/live-sessions/b9491/inbox?ref=main')) {
        return [200, [['name' => '20261230-105609.json']]];
    }
    if ($method === 'GET' && str_contains($path, '20261230-105609.json')) {
        return [200, json_encode(['text' => 'گامِ ۳٫۸ را برای بستهٔ b9491 اجرا کن', 'status' => 'pending', 'device' => 'phone1'], JSON_UNESCAPED_UNICODE)];
    }
    if ($method === 'GET' && str_contains($path, 'reports/b9491.md')) {
        return [200, "# گزارشِ b9491\nObscura مرورگرِ سبکِ Rust+V8"];
    }
    if ($method === 'GET' && str_contains($path, 'status.json')) {
        return [200, '{"key":"b9491","stage":"3.6"}'];
    }
    if ($method === 'GET' && str_contains($path, 'routing-digest.md')) {
        return [200, "tools-site-harvester: برداشتِ سایت، خزش، سایتِ ایرانی"];
    }
    if ($method === 'GET' && str_contains($path, 'invariants.json')) {
        return [200, json_encode(['invariants' => [['name' => STEP38_LOCK_ID], ['name' => 'iranian-site-starts-at-the-relay-not-the-session']]])];
    }
    if ($method === 'GET' && str_contains($path, 'state.json')) {
        return [200, '{"stage":"3.6-three-way-test","status":"idle"}'];
    }
    if ($method === 'GET' && str_contains($path, 'log.jsonl')) {
        return [200, "{\"ts\":\"2026-12-30T10:52:47Z\",\"actor\":\"acct-gemini-main\",\"kind\":\"result\",\"text\":\"ok\"}\n"];
    }
    if ($method === 'GET' && str_contains($path, '/git/ref/heads/main')) {
        return [200, ['object' => ['sha' => 'headsha1']]];
    }
    if ($method === 'GET' && str_contains($path, '/git/commits/headsha1')) {
        return [200, ['tree' => ['sha' => 'treesha1']]];
    }
    if ($method === 'POST' && str_contains($path, '/git/blobs')) {
        $sha = 'blob_' . count($committed);
        $committed[$sha] = base64_decode((string) ($body['content'] ?? ''));
        return [201, ['sha' => $sha]];
    }
    if ($method === 'POST' && str_contains($path, '/git/trees')) {
        $byPath = [];
        foreach (($body['tree'] ?? []) as $it) {
            $byPath[$it['path']] = $committed[$it['sha']] ?? '';
        }
        $committed = $byPath;
        return [201, ['sha' => 'newtree1']];
    }
    if ($method === 'POST' && str_contains($path, '/git/commits')) {
        $commitMessage = (string) ($body['message'] ?? '');
        return [201, ['sha' => 'newcommit1']];
    }
    if ($method === 'PATCH' && str_contains($path, '/git/refs/heads/main')) {
        return [200, ['object' => ['sha' => 'newcommit1']]];
    }
    return [404, null];
};

$oaiCalls = 0;
$secondInputSawErrors = false;
$mockOai = function (string $url, array $hdrs, string $reqBody) use (&$oaiCalls, &$secondInputSawErrors): array {
    $oaiCalls++;
    $req = json_decode($reqBody, true);
    if ($oaiCalls === 1) {
        $bad = sample_good_step38();
        $bad['discipline_monitor']['lock_id'] = 'fake-lock-id';
        return [200, json_encode(['id' => 'resp_1', 'output_text' => json_encode(['step38' => $bad, 'summary_fa' => 'تلاشِ اول'], JSON_UNESCAPED_UNICODE)], JSON_UNESCAPED_UNICODE)];
    }
    $secondInputSawErrors = str_contains((string) ($req['input'] ?? ''), 'cheapest-cheat-unknown-lock-id');
    return [200, json_encode(['id' => 'resp_2', 'output_text' => json_encode(['step38' => sample_good_step38(), 'summary_fa' => '✅ گامِ ۳٫۸ با کدکس سبز شد.'], JSON_UNESCAPED_UNICODE)], JSON_UNESCAPED_UNICODE)];
};

$notifs = [];
$res = rt_step38_codex_run(
    'b9491',
    'sc-b9491-test1',
    'acct-codex-trainer',
    ['alias' => 'acct-codex-trainer', 'provider' => 'codex', 'model' => 'gpt-4.1'],
    ['token' => 'sk-test-token'],
    sys_get_temp_dir(),
    $mockGh,
    $mockOai,
    function (string $m) use (&$notifs): void { $notifs[] = $m; }
);

t_ok(($res['state'] ?? '') === 'fired', 'end-to-end run returns fired');
t_ok($oaiCalls === 2, 'self-repair retried Codex exactly once');
t_ok($secondInputSawErrors, 'retry prompt passed exact validator error to Codex');
t_ok(isset($committed['Memory-Workflow/upgrade-routing-tests/b9491/step38-routing-test.json']), 'committed step38-routing-test.json');
t_ok(isset($committed['Memory-Workflow/live-sessions/b9491/state.json']), 'committed updated state.json');
$stOut = json_decode((string) ($committed['Memory-Workflow/live-sessions/b9491/state.json'] ?? '{}'), true);
t_ok(($stOut['stage'] ?? '') === '3.8-routing-test' && ($stOut['status'] ?? '') === 'idle', 'state.json set to 3.8-routing-test / idle');
$inOut = json_decode((string) ($committed['Memory-Workflow/live-sessions/b9491/inbox/20261230-105609.json'] ?? '{}'), true);
t_ok(($inOut['status'] ?? '') === 'done', 'inbox command marked done');
t_ok(str_contains($commitMessage, 'Employee-Type: codex') && str_contains($commitMessage, 'Writer: discipline-monitor · codex-cli'), 'commit message has Codex + discipline-monitor trailers');
t_ok(count($notifs) === 2 && str_contains($notifs[0], '📥') && str_contains($notifs[1], '✅'), 'sent immediate receipt + completion Telegram alerts');

// 4) Zero-bypass when both attempts fail validation
$committed2 = [];
$mockGh2 = function (string $m, string $p, $b = null, string $a = 'application/vnd.github+json') use ($mockGh, &$committed2): array {
    if ($m === 'POST' && str_contains($p, '/git/commits')) $committed2[] = $p;
    return $mockGh($m, $p, $b, $a);
};
$alwaysBadOai = fn(string $u, array $h, string $b): array => [200, json_encode(['output_text' => '{"step38":{"bundle":"b9491"}}'])];
$resFail = rt_step38_codex_run('b9491', 'sc-b9491-test2', 'acct-codex-trainer', ['model' => 'gpt-4.1'], ['token' => 'sk-test'], sys_get_temp_dir(), $mockGh2, $alwaysBadOai, fn($m) => null);
t_ok(($resFail['state'] ?? '') === 'pack' && empty($committed2), 'zero-bypass: invalid output never commits to main');

// 5) Strict 429 rate-limit handling (without helper) includes OpenAI error detail
$rlOai = fn(string $u, array $h, string $b): array => [429, '{"error":{"code":"insufficient_quota","message":"You exceeded your current quota"}}'];
$resRl = rt_step38_codex_run('b9491', 'sc-b9491-test3', 'acct-codex-trainer', ['model' => 'gpt-4.1'], ['token' => 'sk-test'], sys_get_temp_dir(), $mockGh, $rlOai, fn($m) => null);
t_ok(($resRl['state'] ?? '') === 'pack' && ($resRl['code'] ?? 0) === 429 && str_contains((string) ($resRl['why'] ?? ''), 'insufficient_quota'), '429 without helper returns strict cooldown pack with OpenAI error code');

// 6) Codex 429 -> automatic Gemini fallback (with 503 -> gemini-4-hydrogen) + strict audit + commit
$gemCalls = 0;
$gemUrls = [];
$mockGem = function (string $url, array $hdrs, string $body) use (&$gemCalls, &$gemUrls): array {
    $gemCalls++;
    $gemUrls[] = $url;
    if ($gemCalls === 1) {
        return [503, '{"error":{"code":503,"message":"high demand"}}'];
    }
    $txt = json_encode(['step38' => sample_good_step38(), 'summary_fa' => '✅ گامِ ۳٫۸ با پشتیبانِ جمنای سبز شد.'], JSON_UNESCAPED_UNICODE);
    return [200, json_encode(['candidates' => [['content' => ['parts' => [['text' => $txt]]]]]], JSON_UNESCAPED_UNICODE)];
};
$fbCommitted = [];
$fbCommitMsg = '';
$mockGhFb = function (string $m, string $p, $b = null, string $a = 'application/vnd.github+json') use ($mockGh, &$fbCommitted, &$fbCommitMsg): array {
    if ($m === 'POST' && str_contains($p, '/git/commits')) $fbCommitMsg = (string) ($b['message'] ?? '');
    if ($m === 'POST' && str_contains($p, '/git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $fbCommitted[] = $it['path'];
    }
    return $mockGh($m, $p, $b, $a);
};
$helperCfg = ['alias' => 'acct-gemini-main', 'provider' => 'gemini', 'model' => 'gemini-helium', 'sec' => ['token' => 'AIza-test']];
$resFb = rt_step38_codex_run('b9491', 'sc-b9491-test4', 'acct-codex-trainer', ['model' => 'gpt-4.1'], ['token' => 'sk-test'], sys_get_temp_dir(), $mockGhFb, $rlOai, fn($m) => null, $helperCfg, $mockGem);
t_ok(($resFb['state'] ?? '') === 'fired' && !empty($resFb['fallback']), 'Codex 429 falls back automatically to Gemini helper');
t_ok($gemCalls === 2 && str_contains($gemUrls[1], 'gemini-4-hydrogen'), 'Gemini fallback handles 503 via gemini-4-hydrogen');
t_ok(in_array('Memory-Workflow/upgrade-routing-tests/b9491/step38-routing-test.json', $fbCommitted, true), 'Gemini fallback commits validated step38-routing-test.json');
t_ok(str_contains($fbCommitMsg, 'Employee-Type: gemini') && str_contains($fbCommitMsg, 'Writer: discipline-monitor · gemini-cli'), 'Gemini fallback commit uses Gemini + discipline-monitor trailers');

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
