<?php
declare(strict_types=1);
// Unit tests for OpenAI Responses API dispatch adapter in routine-host/files/app/ai-dispatch.php.

if (!defined('R_ROOT')) define('R_ROOT', sys_get_temp_dir());
if (!defined('R_PRIVATE_REPO')) define('R_PRIVATE_REPO', 'owner/Agent-Project-Backup');
require_once __DIR__ . '/../files/app/ai-dispatch.php';

$pass = 0;
function oa_assert(bool $cond, string $msg): void {
    global $pass;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $pass++;
}

// 1. Model resolver
oa_assert(rt_ai_openai_model('gpt-4.1') === 'gpt-4.1', 'accepts gpt-4.1');
oa_assert(rt_ai_openai_model('gpt-5.4') === 'gpt-5.4', 'accepts gpt-5.4');
oa_assert(rt_ai_openai_model('o3-mini') === 'o3-mini', 'accepts o3-mini');
oa_assert(rt_ai_openai_model('Codex') === 'gpt-4.1', 'falls back from display label to gpt-4.1');
oa_assert(rt_ai_openai_model('') === 'gpt-4.1', 'falls back from empty to gpt-4.1');

$tmpVar = sys_get_temp_dir() . '/rt-openai-test-' . getmypid();
@mkdir($tmpVar, 0700, true);
$acct = ['alias' => 'acct-codex-trainer', 'provider' => 'codex', 'mode' => 'api_key', 'model' => 'gpt-4.1'];
$payload = ['repo' => 'owner/Agent-Project-Backup', 'branch' => 'main', 'process' => 'trainer.nightly', 'job' => 'nightly-pool', 'run_id' => 'r1', 'instruction' => 'اجرا کن'];

// 2. Missing API key -> pack
$r0 = rt_ai_dispatch_openai_api('trainer.nightly', 'nightly-pool', 'r1', 'acct-codex-trainer', $acct, [], $payload, $tmpVar);
oa_assert($r0['state'] === 'pack' && str_contains($r0['why'], 'OpenAI API'), 'missing token returns pack');

// 3. HTTP 200 -> fired + usage recorded + default endpoint https://api.openai.com/v1/responses
$seenUrl = '';
$seenAuth = false;
$seenModel = '';
$okFn = function (string $url, array $hdrs, string $body) use (&$seenUrl, &$seenAuth, &$seenModel): array {
    $seenUrl = $url;
    foreach ($hdrs as $h) {
        if ($h === 'Authorization: Bearer sk-test-12345678901234567890') $seenAuth = true;
    }
    $j = json_decode($body, true);
    $seenModel = (string) ($j['model'] ?? '');
    return [200, json_encode(['id' => 'resp_123', 'model' => 'gpt-4.1', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]])];
};
$r1 = rt_ai_dispatch_openai_api('trainer.nightly', 'nightly-pool', 'r1', 'acct-codex-trainer', $acct, ['token' => 'sk-test-12345678901234567890'], $payload, $tmpVar, $okFn);
oa_assert($r1['state'] === 'fired' && $r1['session'] === 'resp_123', 'HTTP 200 returns fired with response id');
oa_assert($seenUrl === 'https://api.openai.com/v1/responses', 'default OpenAI Responses API URL used');
oa_assert($seenAuth === true && $seenModel === 'gpt-4.1', 'Bearer auth and model sent');
oa_assert(is_file($tmpVar . '/ai-token-usage.jsonl'), 'token usage recorded');

// 4. HTTP 429 -> pack with 429 cooldown
$r429 = rt_ai_dispatch_openai_api('trainer.nightly', 'nightly-pool', 'r1', 'acct-codex-trainer', $acct, ['token' => 'sk-test-12345678901234567890'], $payload, $tmpVar, fn() => [429, '{}']);
oa_assert($r429['state'] === 'pack' && ($r429['code'] ?? 0) === 429, 'HTTP 429 triggers cooldown pack');

// 5. HTTP 401 -> pack with auth error
$r401 = rt_ai_dispatch_openai_api('trainer.nightly', 'nightly-pool', 'r1', 'acct-codex-trainer', $acct, ['token' => 'sk-bad'], $payload, $tmpVar, fn() => [401, '{}']);
oa_assert($r401['state'] === 'pack' && str_contains($r401['why'], '401'), 'HTTP 401 returns clear auth pack');

@unlink($tmpVar . '/ai-token-usage.jsonl');
@rmdir($tmpVar);
echo "OK: openai api dispatch tests passed ({$pass} assertions)\n";
