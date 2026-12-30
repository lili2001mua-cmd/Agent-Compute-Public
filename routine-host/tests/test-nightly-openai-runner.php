<?php
declare(strict_types=1);
// Unit tests for routine-host/files/app/nightly_openai_runner.php (no network required).

if (!defined('R_ROOT')) define('R_ROOT', sys_get_temp_dir());
if (!defined('R_PRIVATE_REPO')) define('R_PRIVATE_REPO', 'owner/Agent-Project-Backup');
require_once __DIR__ . '/../files/app/ai-dispatch.php';
require_once __DIR__ . '/../files/app/nightly_openai_runner.php';

$pass = 0;
function nr_assert(bool $cond, string $msg): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $pass++;
}

$sampleModelOut = json_encode([
    'onscreen_text' => [['frame' => 'f01', 'time' => '00:02', 'text' => 'نمونه']],
    'topic_and_flow' => [
        'key' => 'b9601', 'paragraph_problem' => 'مسئله', 'paragraph_proposal' => 'پیشنهاد',
        'problem' => 'مسئله', 'solution' => 'راه‌حل', 'today_without_it' => 'وضع فعلی',
        'ladder' => ['domain' => 'infra', 'task' => 'train', 'format' => 'video', 'mechanism' => 'auto'],
        'output_kind' => 'rule', 'tool' => ['name' => 'openai'], 'confidence' => 0.9, 'unknowns' => [],
    ],
    'fusion' => ['timeline' => [['t' => '00:00', 'speech' => 'سلام', 'screen' => 'تیتر']]],
    'classification' => ['root' => 'infra', 'sub' => 'train-upgrade', 'reason' => 'تست', 'confidence' => 0.9, 'plain' => 'آزمون کارگر شبانه'],
], JSON_UNESCAPED_UNICODE);

// 1. Parser positive & negative
[$ok, $err, $files] = rt_nightly_parse_bundle_json('b9601', $sampleModelOut);
nr_assert($ok && count($files) === 4, 'valid 4-part JSON parses into 4 files');
[$okBad, , ] = rt_nightly_parse_bundle_json('b9601', '{"classification":{"root":"invalid","sub":"","plain":""}}');
nr_assert(!$okBad, 'invalid model JSON rejected');

$tmpVar = sys_get_temp_dir() . '/rt-nightly-runner-' . getmypid();
@mkdir($tmpVar, 0700, true);
$acct = ['alias' => 'acct-codex-trainer', 'provider' => 'codex', 'mode' => 'api_key', 'model' => 'gpt-4.1'];
$sec = ['token' => 'sk-test-12345678901234567890'];

// 2. Already delivered night -> zero OpenAI calls, done file committed
$oaiCalls = 0;
$committedPaths = [];
$ghDelivered = function (string $m, string $p, $b = null, string $a = '') use (&$committedPaths) {
    if ($m === 'GET' && str_contains($p, 'nightly-pool/runs?ref=main')) return [200, [['name' => '2026-12-29.json']]];
    if ($m === 'GET' && str_contains($p, 'runs/2026-12-29.json')) return [200, json_encode(['date' => '2026-12-29', 'keys' => ['b9477'], 'delivered_utc' => '2026-12-29T00:09:00Z'])];
    if ($m === 'GET' && str_contains($p, 'git/ref/heads/main')) return [200, ['object' => ['sha' => 'h1']]];
    if ($m === 'GET' && str_contains($p, 'git/commits/h1')) return [200, ['tree' => ['sha' => 't1']]];
    if ($m === 'POST' && str_contains($p, 'git/blobs')) return [201, ['sha' => 'b1']];
    if ($m === 'POST' && str_contains($p, 'git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $committedPaths[] = $it['path'];
        return [201, ['sha' => 't2']];
    }
    if ($m === 'POST' && str_contains($p, 'git/commits')) return [201, ['sha' => 'c2']];
    if ($m === 'PATCH' && str_contains($p, 'git/refs/heads/main')) return [200, ['object' => ['sha' => 'c2']]];
    return [404, null];
};
$rDeliv = rt_nightly_openai_run('nightly-pool-20261229-0807', 'acct-codex-trainer', $acct, $sec, 'Memory-Workflow/nightly-pool/runs/nightly-pool-20261229-0807.done.json', $tmpVar, function () use (&$oaiCalls) { $oaiCalls++; return [200, '{}']; }, $ghDelivered);
nr_assert($rDeliv['state'] === 'fired' && $oaiCalls === 0, 'delivered night spends zero OpenAI calls');
nr_assert(in_array('Memory-Workflow/nightly-pool/runs/nightly-pool-20261229-0807.done.json', $committedPaths, true), 'done file committed for delivered night');

// 3. Open night with 1 pending bundle -> calls OpenAI, commits 4 bundle files + ready + done
$committedPaths = [];
$ghOpen = function (string $m, string $p, $b = null, string $a = '') use (&$committedPaths) {
    if ($m === 'GET' && str_contains($p, 'nightly-pool/runs?ref=main')) return [200, [['name' => '2026-12-30.json']]];
    if ($m === 'GET' && str_contains($p, 'runs/2026-12-30.json')) return [200, json_encode(['date' => '2026-12-30', 'keys' => ['b9601'], 'done' => [], 'failed' => []])];
    if ($m === 'GET' && str_contains($p, 'state/telegram/b9601/status.json')) return [200, json_encode(['key' => 'b9601', 'media_kind' => 'video'])];
    if ($m === 'GET' && str_contains($p, 'state/telegram/b9601/transcript.json')) return [200, json_encode(['verdict' => 'ok', 'text' => 'سلام'])];
    if ($m === 'GET' && str_contains($p, 'git/ref/heads/main')) return [200, ['object' => ['sha' => 'h1']]];
    if ($m === 'GET' && str_contains($p, 'git/commits/h1')) return [200, ['tree' => ['sha' => 't1']]];
    if ($m === 'POST' && str_contains($p, 'git/blobs')) return [201, ['sha' => 'b' . count($committedPaths)]];
    if ($m === 'POST' && str_contains($p, 'git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $committedPaths[] = $it['path'];
        return [201, ['sha' => 't2']];
    }
    if ($m === 'POST' && str_contains($p, 'git/commits')) return [201, ['sha' => 'c2']];
    if ($m === 'PATCH' && str_contains($p, 'git/refs/heads/main')) return [200, ['object' => ['sha' => 'c2']]];
    return [404, null];
};
$oaiOk = function () use (&$oaiCalls, $sampleModelOut) {
    $oaiCalls++;
    return [200, json_encode(['id' => 'resp_9601', 'model' => 'gpt-4.1', 'output_text' => $sampleModelOut, 'usage' => ['input_tokens' => 50, 'output_tokens' => 120]])];
};
$rOpen = rt_nightly_openai_run('nightly-pool-20261230-0307', 'acct-codex-trainer', $acct, $sec, 'Memory-Workflow/nightly-pool/runs/nightly-pool-20261230-0307.done.json', $tmpVar, $oaiOk, $ghOpen);
nr_assert($rOpen['state'] === 'fired' && ($rOpen['processed'] ?? 0) === 1 && $oaiCalls === 1, 'open night processes 1 bundle via OpenAI');
nr_assert(in_array('Memory-Workflow/intake-pool/state/telegram/b9601/classification.json', $committedPaths, true), 'classification.json committed');
nr_assert(in_array('Memory-Workflow/nightly-pool/ready/2026-12-30/b9601.json', $committedPaths, true), 'ready marker committed');
nr_assert(in_array('Memory-Workflow/nightly-pool/runs/nightly-pool-20261230-0307.done.json', $committedPaths, true), 'done marker committed');

// 4. OpenAI 429 -> immediate cooldown pack without committing garbage
$r429 = rt_nightly_openai_run('nightly-pool-20261230-0307', 'acct-codex-trainer', $acct, $sec, 'Memory-Workflow/nightly-pool/runs/nightly-pool-20261230-0307.done.json', $tmpVar, fn() => [429, '{}'], $ghOpen);
nr_assert($r429['state'] === 'pack' && ($r429['code'] ?? 0) === 429, 'HTTP 429 stops with cooldown pack');

// 5. Missing today's runs/2026-12-30.json while only 2026-12-29.json is delivered -> MUST return pack, NOT done
$committedPaths = [];
$staleCalls = 0;
$rStale = rt_nightly_openai_run('nightly-pool-20261230-0307', 'acct-codex-trainer', $acct, $sec, 'Memory-Workflow/nightly-pool/runs/nightly-pool-20261230-0307.done.json', $tmpVar, function () use (&$staleCalls) { $staleCalls++; return [200, '{}']; }, $ghDelivered);
nr_assert($rStale['state'] === 'pack' && $staleCalls === 0 && empty($committedPaths), 'missing today run returns pack without false done commit');
nr_assert(str_contains((string) ($rStale['why'] ?? ''), '2026-12-30'), 'pack message names missing targetDate');

@unlink($tmpVar . '/ai-token-usage.jsonl');
@rmdir($tmpVar);
echo "OK: nightly_openai_runner tests passed ({$pass} assertions)\n";
