<?php
declare(strict_types=1);
// Unit tests for routine-host/files/app/step4_openai_gemini_runner.php (no network required).

if (!defined('R_ROOT')) define('R_ROOT', sys_get_temp_dir());
if (!defined('R_PRIVATE_REPO')) define('R_PRIVATE_REPO', 'owner/Agent-Project-Backup');
require_once __DIR__ . '/../files/app/ai-dispatch.php';
require_once __DIR__ . '/../files/app/step4_openai_gemini_runner.php';

$pass = 0;
function s4_assert(bool $cond, string $msg): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $pass++;
}

// 1. Deterministic helpers
$idxSample = json_encode(['messages' => [['key' => 'b9801', 'chat' => 'کانالِ آموزشِ هوشِ مصنوعی']]], JSON_UNESCAPED_UNICODE);
s4_assert(rt_step4_extract_chat_query($idxSample, 'b9801') === 'کانالِ آموزشِ هوشِ مصنوعی', 'extracts exact chat name from telegram-index.json');
s4_assert(rt_step4_extract_chat_query($idxSample, 'b9999') === '', 'returns empty when key missing from index');
s4_assert(rt_step4_is_idea_package("| b9801 | ایدهٔ جدید |", 'b9801') === true, 'detects idea package in ideas.md');
s4_assert(rt_step4_is_idea_package("| b9802 | ایدهٔ دیگر |", 'b9801') === false, 'non-idea package returns false');

$tmpVar = sys_get_temp_dir() . '/rt-step4-hybrid-' . getmypid();
@mkdir($tmpVar, 0700, true);
$acct = ['alias' => 'acct-codex-trainer', 'provider' => 'codex', 'mode' => 'api_key', 'model' => 'gpt-4.1'];
$sec = ['token' => 'sk-test-12345678901234567890'];
$gemSec = ['token' => 'AIzaSyTestKey12345678901234567890'];
$helperCfg = ['alias' => 'acct-gemini-main', 'provider' => 'gemini', 'model' => 'gemini-2.5-flash', 'sec' => $gemSec];

// 2. Invalid key rejected
$rBad = rt_step4_openai_gemini_run('../evil', 'r1', 'acct-codex-trainer', $acct, $sec, $tmpVar);
s4_assert($rBad['state'] === 'pack', 'path traversal key rejected');

$committedBlobs = [];
$committedPaths = [];
$createdRef = '';
$ideasContent = "| b9801 | ایدهٔ داشبوردِ هوشمند |\n";
$ghMock = function (string $m, string $p, $b = null, string $a = '') use (&$committedBlobs, &$committedPaths, &$createdRef, $idxSample, &$ideasContent) {
    if ($m === 'GET' && str_contains($p, 'reports/b9801.md')) return [200, "## گزارشِ گامِ ۳\nپیشنهادِ ارتقا برای discipline-monitor."];
    if ($m === 'GET' && str_contains($p, 'state/telegram/b9801/status.json')) return [200, json_encode(['key' => 'b9801'])];
    if ($m === 'GET' && str_contains($p, 'telegram-index.json')) return [200, $idxSample];
    if ($m === 'GET' && str_contains($p, 'development-ideas/ideas.md')) return [200, $ideasContent];
    if ($m === 'GET' && str_contains($p, 'git/ref/heads/main')) return [200, ['object' => ['sha' => 'h1']]];
    if ($m === 'GET' && str_contains($p, 'git/commits/h1')) return [200, ['tree' => ['sha' => 't1']]];
    if ($m === 'POST' && str_contains($p, 'git/blobs')) {
        $sha = 'blob' . count($committedBlobs);
        $committedBlobs[$sha] = (string) ($b['content'] ?? '');
        return [201, ['sha' => $sha]];
    }
    if ($m === 'POST' && str_contains($p, 'git/trees')) {
        foreach (($b['tree'] ?? []) as $it) $committedPaths[$it['path']] = $committedBlobs[$it['sha']] ?? '';
        return [201, ['sha' => 't2']];
    }
    if ($m === 'POST' && str_contains($p, 'git/commits')) return [201, ['sha' => 'c2']];
    if ($m === 'POST' && str_contains($p, 'git/refs')) {
        $createdRef = (string) ($b['ref'] ?? '');
        return [201, ['ref' => $createdRef]];
    }
    return [404, null];
};

$gemCalled = false;
$gemOk = function (string $url, array $hdrs, string $body) use (&$gemCalled): array {
    $gemCalled = true;
    return [200, json_encode([
        'candidates' => [['content' => ['parts' => [['text' => 'شواهدِ ممیزیِ جمنای: ارتقا نیازمندِ تستِ زنده است.']]]]],
        'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 50],
    ], JSON_UNESCAPED_UNICODE)];
};
$oaiJsonPayload = json_encode([
    'slipped_node' => 'mapping-specialist',
    'summary' => 'نگاشت درست بود ولی نیاز به قفلِ تازگی داشت.',
    'recommendations' => ['افزودنِ چکِ تازگی پیش از بستن'],
    'activation_pending' => [['title' => 'فعال‌سازیِ گارد', 'trigger' => 'تأییدِ مالک']],
    'effectiveness_report_md' => "## گزارشِ کارآمدیِ ارتقاها (۴.۷)\n- چه عوض شد: ثبتِ گارد.\n- چه چیزی هنوز ممکن نیست: حذفِ خودکار بی تأیید.\n- کارِ مالک: تأییدِ فازِ ب.",
], JSON_UNESCAPED_UNICODE);
$oaiOk = fn() => [200, json_encode(['id' => 'resp_s4_1', 'model' => 'gpt-4.1', 'output_text' => $oaiJsonPayload, 'usage' => ['input_tokens' => 250, 'output_tokens' => 190]], JSON_UNESCAPED_UNICODE)];

// 3. Full hybrid path with idea-package hard lock (keep_drive=true, exact chat query from index)
$r1 = rt_step4_openai_gemini_run('b9801', 'step4-b9801-1', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, $gemOk, $ghMock, $helperCfg);
s4_assert($r1['state'] === 'fired' && $r1['helper_ok'] === true && $gemCalled === true && str_contains($r1['via'], 'codex+gemini'), 'hybrid Step-4 succeeds with codex+gemini');
s4_assert($r1['idea_keep_drive'] === true && $r1['chat_query'] === 'کانالِ آموزشِ هوشِ مصنوعی', 'deterministic idea lock and chat query preserved');
s4_assert(str_starts_with($createdRef, 'refs/heads/codex/step4-b9801-'), 'pushed to codex/step4-<key>-* branch');
s4_assert(array_keys($committedPaths) === [
    'Memory-Workflow/step3-feedback/b9801.json',
    'Memory-Workflow/close-package/audits/b9801-step4-report.md',
    'Memory-Workflow/close-package/pending/b9801.json',
], 'commits ONLY safe Phase-A files (zero destructive files)');
$pendingJson = json_decode($committedPaths['Memory-Workflow/close-package/pending/b9801.json'], true);
s4_assert(($pendingJson['keep_drive'] ?? false) === true && ($pendingJson['query'] ?? '') === 'کانالِ آموزشِ هوشِ مصنوعی', 'staged close request locks keep_drive=true and exact index query');

// 4. Solo mode when helperCfg = null -> zero Gemini calls
$committedPaths = [];
$gemCalled = false;
$r2 = rt_step4_openai_gemini_run('b9801', 'step4-b9801-2', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, $gemOk, $ghMock, null);
s4_assert($r2['state'] === 'fired' && $r2['helper_ok'] === false && $gemCalled === false && str_contains($r2['via'], '(codex)'), 'when helper_alias is unset, Gemini is NOT called');

// 5. Gemini 429 fallback -> Codex still finishes gracefully
$committedPaths = [];
$r3 = rt_step4_openai_gemini_run('b9801', 'step4-b9801-3', 'acct-codex-trainer', $acct, $sec, $tmpVar, $oaiOk, fn() => [429, '{}'], $ghMock, $helperCfg);
s4_assert($r3['state'] === 'fired' && $r3['helper_ok'] === false && str_contains($r3['via'], '(codex)'), 'Gemini 429 gracefully falls back to Codex solo');

// 6. Codex 429 with Gemini helper configured -> symmetric fallback to Gemini JSON manager
$committedPaths = [];
$createdRef = '';
$gemJsonOk = function (string $url, array $hdrs, string $body): array {
    $j = json_decode($body, true);
    $isJsonMgr = (($j['generationConfig']['responseMimeType'] ?? '') === 'application/json');
    $txt = $isJsonMgr
        ? json_encode([
            'slipped_node' => 'none',
            'summary' => 'ممیزیِ گامِ ۴ با پشتیبانِ جمنای',
            'recommendations' => ['بازبینیِ قفل'],
            'activation_pending' => [],
            'effectiveness_report_md' => "# گزارشِ اثربخشیِ ۴.۷\nچه عوض شد: بررسی شد. چه هنوز ممکن نیست: تاییدِ مالک.",
        ], JSON_UNESCAPED_UNICODE)
        : 'پیش‌نویسِ جمنای برای گامِ ۴';
    return [200, json_encode([
        'candidates' => [['content' => ['parts' => [['text' => $txt]]]]],
        'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 80],
    ], JSON_UNESCAPED_UNICODE)];
};
$r4 = rt_step4_openai_gemini_run('b9801', 'step4-b9801-4', 'acct-codex-trainer', $acct, $sec, $tmpVar, fn() => [429, '{}'], $gemJsonOk, $ghMock, $helperCfg);
s4_assert($r4['state'] === 'fired' && str_contains($r4['via'], 'gemini-fallback') && str_starts_with($r4['branch'], 'gemini/step4-b9801-'), 'Codex 429 symmetrically falls back to Gemini manager in Step 4');

// 6b. Codex 429 without Gemini helper -> strict cooldown pack, zero commits
$committedPaths = [];
$r4Solo = rt_step4_openai_gemini_run('b9801', 'step4-b9801-4b', 'acct-codex-trainer', $acct, $sec, $tmpVar, fn() => [429, '{}'], $gemOk, $ghMock, null);
s4_assert($r4Solo['state'] === 'pack' && ($r4Solo['code'] ?? 0) === 429 && $committedPaths === [], 'Codex 429 without Gemini helper halts with cooldown and zero commits');

@unlink($tmpVar . '/ai-token-usage.jsonl');
@rmdir($tmpVar);
echo "OK: step4_openai_gemini_runner tests passed ({$pass} assertions)\n";
