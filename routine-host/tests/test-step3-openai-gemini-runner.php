<?php
declare(strict_types=1);
// Unit tests for routine-host/files/app/step3_openai_gemini_runner.php (no network required).

if (!defined('R_ROOT')) define('R_ROOT', sys_get_temp_dir());
if (!defined('R_PRIVATE_REPO')) define('R_PRIVATE_REPO', 'owner/Agent-Project-Backup');
require_once __DIR__ . '/../files/app/ai-dispatch.php';
require_once __DIR__ . '/../files/app/step3_openai_gemini_runner.php';

$pass = 0;
function s3_assert(bool $cond, string $msg): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $pass++;
}

s3_assert(rt_step3_gemini_model('gemini-2.5-flash') === 'gemini-2.5-flash', 'valid gemini model');
s3_assert(rt_step3_gemini_model('Gemini') === 'gemini-2.5-flash', 'fallback display label to gemini-2.5-flash');

$tmpVar = sys_get_temp_dir() . '/rt-step3-hybrid-' . getmypid();
@mkdir($tmpVar, 0700, true);
$acct = ['alias' => 'acct-codex-trainer', 'provider' => 'codex', 'mode' => 'api_key', 'model' => 'gpt-4.1'];
$sec = ['token' => 'sk-test-12345678901234567890'];
$gemSec = ['token' => 'AIzaSyTestKey12345678901234567890'];

// 1. Invalid key rejected
$rBad = rt_step3_openai_gemini_run('../evil', 'r1', 'acct-codex-trainer', $acct, $sec, $tmpVar);
s3_assert($rBad['state'] === 'pack', 'path traversal key rejected');

$sampleReport = "## ۱. خلاصه و ماهیتِ بسته\nاین بسته دربارهٔ بهبودِ تستِ خودکار در هلدینگ است.\n\n"
    . "## ۲. راستی‌آزماییِ ادعاها و منابع\nادعاها با جست‌وجوی وب بررسی و تأیید شدند.\n\n"
    . "## ۳. نگاشت به هلدینگ (کدام ایجنت یا بانک؟)\nمقصد: discipline-monitor و system-tester.\n\n"
    . "## ۴. پیشنهادهای ارتقا (فقط قابلِ‌اجرا و سنجیدنی)\nافزودنِ یک آزمونِ منفیِ تازه.\n\n"
    . "## ۵. حکمِ نهایی برای تصمیمِ مالک\nتأیید برای گامِ ۴.";

$committedPaths = [];
$createdRef = '';
$ghMock = function (string $m, string $p, $b = null, string $a = '') use (&$committedPaths, &$createdRef) {
    if ($m === 'GET' && str_contains($p, 'state/telegram/b9701/status.json')) return [200, json_encode(['key' => 'b9701', 'media_kind' => 'video'])];
    if ($m === 'GET' && str_contains($p, 'state/telegram/b9701/topic-and-flow.json')) return [200, json_encode(['key' => 'b9701', 'problem' => 'تست'])];
    if ($m === 'GET' && str_contains($p, 'catalog-short.md')) return [200, '# کاتالوگ: discipline-monitor, system-tester'];
    if ($m === 'GET' && str_contains($p, 'capability-map.md')) return [200, '# نقشه'];
    if ($m === 'GET' && str_contains($p, 'git/ref/heads/main')) return [200, ['object' => ['sha' => 'h1']]];
    if ($m === 'GET' && str_contains($p, 'git/commits/h1')) return [200, ['tree' => ['sha' => 't1']]];
    if ($m === 'POST' && str_contains($p, 'git/blobs')) return [201, ['sha' => 'b' . count($committedPaths)]];
    if ($m === 'POST' && str_contains($p, 'git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $committedPaths[] = $it['path'];
        return [201, ['sha' => 't2']];
    }
    if ($m === 'POST' && str_contains($p, 'git/commits')) return [201, ['sha' => 'c2']];
    if ($m === 'POST' && str_contains($p, 'git/refs')) {
        $createdRef = (string) ($b['ref'] ?? '');
        return [201, ['ref' => $createdRef]];
    }
    return [404, null];
};

$gemOk = function (string $url, array $hdrs, string $body): array {
    return [200, json_encode([
        'candidates' => [['content' => ['parts' => [['text' => 'شواهدِ جمنای: discipline-monitor مرتبط است.']]]]],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 40],
    ], JSON_UNESCAPED_UNICODE)];
};
$seenWebSearch = false;
$oaiOk = function (string $url, array $hdrs, string $body) use (&$seenWebSearch, $sampleReport): array {
    $j = json_decode($body, true);
    foreach (($j['tools'] ?? []) as $t) {
        if (($t['type'] ?? '') === 'web_search') $seenWebSearch = true;
    }
    return [200, json_encode([
        'id' => 'resp_s3_1',
        'model' => 'gpt-4.1',
        'output_text' => $sampleReport,
        'usage' => ['input_tokens' => 200, 'output_tokens' => 180],
    ], JSON_UNESCAPED_UNICODE)];
};

// 2. Full hybrid path (Gemini helper + Codex manager with web_search)
$r1 = rt_step3_openai_gemini_run('b9701', 'step3-b9701-1', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, $gemOk, $ghMock, $gemSec);
s3_assert($r1['state'] === 'fired' && $r1['helper_ok'] === true && str_contains($r1['via'], 'codex+gemini'), 'hybrid path succeeds with codex+gemini');
s3_assert($seenWebSearch === true, 'Codex manager enabled web_search tool');
s3_assert(str_starts_with($createdRef, 'refs/heads/codex/step3-b9701-'), 'pushed to codex/step3-<key>-* branch');
s3_assert($committedPaths === ['Memory-Workflow/intake-pool/reports/b9701.md', 'Memory-Workflow/intake-pool/after-requests/b9701.json'], 'commit touches ONLY allowed Step-3 files');

// 3. Gemini fallback (Gemini 429 -> Codex still completes gracefully)
$committedPaths = [];
$r2 = rt_step3_openai_gemini_run('b9701', 'step3-b9701-2', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, fn() => [429, '{}'], $ghMock, $gemSec);
s3_assert($r2['state'] === 'fired' && $r2['helper_ok'] === false && str_contains($r2['via'], '(codex)'), 'Gemini 429 gracefully falls back to Codex-only');

// 4. Codex 429 with Gemini helper configured -> symmetric fallback to Gemini manager with google_search
$committedPaths = [];
$createdRef = '';
$seenGoogleSearch = false;
$gemMgrOk = function (string $url, array $hdrs, string $body) use (&$seenGoogleSearch, $sampleReport): array {
    $j = json_decode($body, true);
    foreach (($j['tools'] ?? []) as $t) {
        if (array_key_exists('google_search', $t)) $seenGoogleSearch = true;
    }
    return [200, json_encode([
        'candidates' => [['content' => ['parts' => [['text' => $sampleReport]]]]],
        'usageMetadata' => ['promptTokenCount' => 150, 'candidatesTokenCount' => 120],
    ], JSON_UNESCAPED_UNICODE)];
};
$r3 = rt_step3_openai_gemini_run('b9701', 'step3-b9701-3', 'acct-codex-trainer', $acct, $sec, $tmpVar, fn() => [429, '{}'], $gemMgrOk, $ghMock, $gemSec);
s3_assert($r3['state'] === 'fired' && $seenGoogleSearch === true && str_contains($r3['via'], 'gemini-fallback'), 'Codex 429 symmetrically falls back to Gemini manager with google_search');
s3_assert(str_starts_with($createdRef, 'refs/heads/gemini/step3-b9701-'), 'Gemini fallback pushes to gemini/step3-<key>-* branch');
s3_assert($committedPaths === ['Memory-Workflow/intake-pool/reports/b9701.md', 'Memory-Workflow/intake-pool/after-requests/b9701.json'], 'Gemini fallback touches ONLY allowed Step-3 files');

// 4b. Codex 429 with NO helper (solo) -> strict cooldown pack, zero commits
$committedPaths = [];
$r3Solo = rt_step3_openai_gemini_run('b9701', 'step3-b9701-3b', 'acct-codex-trainer', $acct, $sec, $tmpVar, fn() => [429, '{}'], $gemOk, $ghMock, null, null);
s3_assert($r3Solo['state'] === 'pack' && ($r3Solo['code'] ?? 0) === 429 && $committedPaths === [], 'Codex 429 without Gemini helper halts with cooldown and zero commits');

// 5. No helper configured (helperCfg = null, gemSecOverride = null) -> single-executor codex, zero Gemini calls
$committedPaths = [];
$gemCalled = false;
$gemSpy = function (string $url, array $hdrs, string $body) use (&$gemCalled, $gemOk): array {
    $gemCalled = true;
    return $gemOk($url, $hdrs, $body);
};
$r4 = rt_step3_openai_gemini_run('b9701', 'step3-b9701-4', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, $gemSpy, $ghMock, null, null);
s3_assert($r4['state'] === 'fired' && $r4['helper_ok'] === false && $gemCalled === false && str_contains($r4['via'], '(codex)'), 'when helper_alias is unset, Gemini is NOT called and Codex runs solo');

// 6. Explicit helperCfg (acct-gemini-main) -> codex+gemini hybrid
$committedPaths = [];
$gemCalled = false;
$helperCfg = ['alias' => 'acct-gemini-main', 'provider' => 'gemini', 'model' => 'gemini-2.5-flash', 'sec' => $gemSec];
$r5 = rt_step3_openai_gemini_run('b9701', 'step3-b9701-5', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, $gemSpy, $ghMock, null, $helperCfg);
s3_assert($r5['state'] === 'fired' && $r5['helper_ok'] === true && $gemCalled === true && str_contains($r5['via'], 'codex+gemini'), 'explicit helperCfg runs codex+gemini hybrid');

@unlink($tmpVar . '/ai-token-usage.jsonl');
@rmdir($tmpVar);
echo "OK: step3_openai_gemini_runner tests passed ({$pass} assertions)\n";
