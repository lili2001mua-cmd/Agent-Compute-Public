<?php
// Multi-AI dispatch adapters for routine.hohedoc.ir (app v68).
// Reads non-secret routing from control.hohedoc.ir/var/ (synced from Memory-Workflow/ai-routing/)
// and decrypts credentials on-host from control.hohedoc.ir/var/ai-vault/ (0600, never in git).
// Preserves all account-safety rules: r_armed(), r_country_ok(), and strict 429 cooldown (never rotate on 429).
declare(strict_types=1);

foreach ([
    dirname((string) realpath(__DIR__ . '/..')) . '/control.hohe1.ir/app/ai-vault.php',
    dirname((string) realpath(__DIR__ . '/..')) . '/control.hohedoc.ir/app/ai-vault.php',
    __DIR__ . '/../../../control-host/files/app/ai-vault.php',
    __DIR__ . '/../../control-host/files/app/ai-vault.php',
] as $_ai_vp) {
    if (is_file($_ai_vp)) { require_once $_ai_vp; break; }
}

function rt_ai_control_root(): ?string {
    $parent = dirname((string) realpath(R_ROOT));
    $prefer = str_contains((string) realpath(R_ROOT), 'hohe1.ir')
        ? ['control.hohe1.ir', 'control.hohedoc.ir']
        : ['control.hohedoc.ir', 'control.hohe1.ir'];
    foreach ($prefer as $dir) {
        if (is_dir($parent . '/' . $dir)) return $parent . '/' . $dir;
    }
    return null;
}

function rt_ai_control_var(): string {
    $root = rt_ai_control_root();
    if ($root !== null && is_dir($root . '/var')) return $root . '/var';
    return R_ROOT . '/var';
}

function rt_ai_is_rate_limited(int $httpCode): bool {
    return $httpCode === 429;
}

/**
 * Bridge 2 in standby covers one run only when Bridge 1 already gave up on that same run for want of a key
 * (state "pack" with a key reason in its status.php recent_runs). Bridge 1 never fired it, so firing here
 * cannot double-fire; any other state, or a run Bridge 1 has not reached yet, stays with Bridge 1.
 * Known flaw: bridge-role-change-leaves-routine-keys-behind (1405-09-20).
 */
function r_standby_covers(array $primaryStatus, string $runId): bool {
    $r = $primaryStatus['recent_runs'][$runId] ?? null;
    if (!is_array($r) || ($r['state'] ?? '') !== 'pack') return false;
    return str_contains((string) ($r['why'] ?? ''), 'کلید');
}

/** Pure resolver: given process_key, executors table, and catalog, return active account row or null. */
function rt_ai_resolve_process(string $processKey, array $executors, array $catalog): ?array {
    $row = $executors['processes'][$processKey] ?? null;
    if (!is_array($row)) return null;
    $alias = (string) ($row['account_alias'] ?? '');
    if ($alias === '') return null;
    foreach (($catalog['accounts'] ?? []) as $acct) {
        if (is_array($acct) && ($acct['alias'] ?? '') === $alias && !empty($acct['enabled'])) {
            return $acct;
        }
    }
    return null;
}

/** Read master key from sibling control.{hohe1,hohedoc}.ir/secrets.php without leaking it. */
function rt_ai_master_key(): ?string {
    $root = rt_ai_control_root();
    if ($root !== null && is_file($root . '/secrets.php')) {
        require_once $root . '/secrets.php';
    }
    return function_exists('ai_vault_master_key') ? ai_vault_master_key() : null;
}

/** Find the existing legacy Claude routine key (acct-a) on routine.hohedoc.ir/keys/. */
function rt_ai_legacy_claude_key(?array $legacyKeys = null): ?array {
    $keys = $legacyKeys ?? (function_exists('r_keys') ? (r_keys()['keys'] ?? []) : []);
    $acctA = $keys['acct-a'] ?? null;
    if (!is_array($acctA) || empty($acctA)) return null;
    if (isset($acctA['agent-project-backup']) && is_array($acctA['agent-project-backup'])) {
        $k = $acctA['agent-project-backup'];
        if (!empty($k['url']) && !empty($k['token'])) return $k;
    }
    foreach ($acctA as $k) {
        if (is_array($k) && !empty($k['url']) && !empty($k['token'])) return $k;
    }
    return null;
}

/**
 * One-way on-host bridge: import existing routine-host Claude key (acct-a) into
 * control.hohedoc.ir/var/ai-vault/acct-claude-main.enc.json (AES-256-GCM, 0600)
 * and record ONLY non-secret hint metadata in ai-vault-hints.json (0600).
 * Never overwrites an existing vault entry (user edits from the app always win).
 */
function rt_ai_sync_legacy_claude_keys(?string $cvar = null, ?string $masterKey = null, ?array $legacyKeys = null): array {
    $cvar = $cvar ?? rt_ai_control_var();
    $mk = $masterKey ?? rt_ai_master_key();
    if ($mk === null || strlen($mk) !== 32) {
        return ['synced' => false, 'reason' => 'master key unavailable'];
    }
    $legacy = rt_ai_legacy_claude_key($legacyKeys);
    if ($legacy === null) {
        return ['synced' => false, 'reason' => 'no legacy acct-a key'];
    }

    $alias = 'acct-claude-main';
    $vdir = rtrim($cvar, '/') . '/ai-vault';
    $vfile = ai_vault_file($vdir, $alias);
    if ($vfile !== null && is_file($vfile)) {
        return ['synced' => false, 'reason' => 'already present in vault'];
    }

    $secret = [
        'token' => (string) $legacy['token'],
        'url' => (string) $legacy['url'],
        'beta' => (string) ($legacy['beta'] ?? (defined('R_DEFAULT_BETA') ? R_DEFAULT_BETA : '')),
        'header' => '',
    ];
    if (!ai_vault_put($vdir, $mk, $alias, $secret)) {
        return ['synced' => false, 'reason' => 'vault write failed'];
    }

    $hintsFile = rtrim($cvar, '/') . '/ai-vault-hints.json';
    $hints = @json_decode((string) @file_get_contents($hintsFile), true);
    if (!is_array($hints)) $hints = [];
    $hints[$alias] = [
        'secret_present' => true,
        'secret_hint' => ai_vault_hint($secret['token']),
        'source' => 'routine-host:acct-a',
        'synced_at' => time(),
    ];
    $tmp = $hintsFile . '.tmp';
    if (@file_put_contents($tmp, json_encode($hints, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false) {
        @chmod($tmp, 0600);
        @rename($tmp, $hintsFile);
    }

    return ['synced' => true, 'alias' => $alias, 'hint' => $hints[$alias]['secret_hint']];
}

/** Append non-secret token usage from API/webhook response JSON (if present) to var/ai-token-usage.jsonl. */
function rt_ai_record_usage(string $cvar, string $alias, string $provider, string $model, string $processKey, $respBody): void {
    if (!is_string($respBody) || $respBody === '') return;
    $j = @json_decode($respBody, true);
    if (!is_array($j)) return;
    if (!isset($j['usage']) && !isset($j['usageMetadata'])) return;
    $row = [
        'ts' => gmdate('c'),
        'alias' => $alias,
        'provider' => $provider,
        'model' => (string) ($j['model'] ?? $j['modelVersion'] ?? $model),
        'process' => $processKey,
    ];
    if (isset($j['usage']) && is_array($j['usage'])) $row['usage'] = $j['usage'];
    if (isset($j['usageMetadata']) && is_array($j['usageMetadata'])) $row['usageMetadata'] = $j['usageMetadata'];
    @file_put_contents(rtrim($cvar, '/') . '/ai-token-usage.jsonl', json_encode($row, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

/** Dispatch one job/stage through the selected AI account adapter. */
function rt_ai_fire_process(string $processKey, string $jobId, string $runId, array $extra = []): ?array {
    $cvar = rt_ai_control_var();
    $exec = @json_decode((string) @file_get_contents($cvar . '/ai-process-executors.json'), true) ?: [];
    $cat = @json_decode((string) @file_get_contents($cvar . '/ai-accounts-catalog.json'), true) ?: [];
    $acct = rt_ai_resolve_process($processKey, $exec, $cat);
    if ($acct === null) return null; // caller falls back to legacy jobs.json path

    $alias = (string) $acct['alias'];
    $mode = (string) ($acct['mode'] ?? '');
    $mk = rt_ai_master_key();
    $sec = ($mk !== null) ? ai_vault_get($cvar . '/ai-vault', $mk, $alias) : null;

    if ($mode === 'claude_routine') {
        if ((!is_array($sec) || empty($sec['url']) || empty($sec['token'])) && $alias === 'acct-claude-main') {
            $legacy = rt_ai_legacy_claude_key();
            if ($legacy !== null) {
                $sec = ['url' => (string) $legacy['url'], 'token' => (string) $legacy['token'], 'beta' => (string) ($legacy['beta'] ?? R_DEFAULT_BETA)];
            }
        }
        if (!is_array($sec) || empty($sec['url']) || empty($sec['token'])) {
            return ['state' => 'pack', 'why' => "کلیدِ {$alias} در گاوصندوقِ هاست ناقص است"];
        }
        $r = r_fire([
            'url' => (string) $sec['url'],
            'token' => (string) $sec['token'],
            'beta' => (string) ($sec['beta'] ?? R_DEFAULT_BETA),
        ], $jobId, $runId);
        $code = (int) $r['code'];
        if ($code >= 200 && $code < 300) {
            return ['state' => 'fired', 'via' => $alias, 'fired_at' => time(), 'session' => (string) ($r['session'] ?? '')];
        }
        // 401 = token expired/invalid — try legacy key before giving up
        if ($code === 401 && $alias === 'acct-claude-main') {
            $legacy = rt_ai_legacy_claude_key();
            if ($legacy !== null) {
                $r2 = r_fire([
                    'url' => (string) $legacy['url'],
                    'token' => (string) $legacy['token'],
                    'beta' => (string) ($legacy['beta'] ?? R_DEFAULT_BETA),
                ], $jobId, $runId);
                $code2 = (int) $r2['code'];
                if ($code2 >= 200 && $code2 < 300) {
                    r_log("ai-dispatch: vault 401 for {$alias}, legacy key worked for {$runId}");
                    return ['state' => 'fired', 'via' => 'acct-a-agent-project-backup (legacy fallback)', 'fired_at' => time(), 'session' => (string) ($r2['session'] ?? '')];
                }
            }
        }
        if (rt_ai_is_rate_limited($code)) {
            return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => (int) ($r['retry'] ?? 3600)];
        }
        if ($code === 403) return ['state' => 'halt', 'why' => 'HTTP 403 — شاید منطقه یا سازمان بسته است'];
        return ['state' => 'pack', 'why' => "پاسخِ خطا از {$alias} (HTTP {$code})"];
    }

    $doneSuffix = !empty($extra['done_path'])
        ? " در پایانِ اجرا حتماً فایلِ پایانِ {$extra['done_path']} را با محتوای JSON (`{\"status\":\"done\",\"run_id\":\"{$runId}\",\"job\":\"{$jobId}\"}` یا در صورتِ یافتهٔ باز `\"status\":\"partial\"`) روی شاخهٔ main کامیت و پوش کن تا ساعتِ هاست پایانِ کار را ثبت کند."
        : "";
    $defaultInstruction = !empty($extra['runbook'])
        ? "مخزن Agent-Project-Backup را از شاخهٔ main تازه کن و فایل {$extra['runbook']} را با شناسهٔ {$runId} عیناً اجرا کن." . $doneSuffix
        : "مخزن Agent-Project-Backup را از شاخهٔ main تازه کن و کارِ {$processKey} ({$jobId} · {$runId}) را طبقِ رانبوکِ مربوط اجرا کن." . $doneSuffix;
    $basePayload = ['repo' => R_PRIVATE_REPO, 'branch' => 'main', 'process' => $processKey, 'job' => $jobId, 'run_id' => $runId, 'instruction' => (string) ($extra['instruction'] ?? $defaultInstruction)] + $extra;

    $provider = strtolower(trim((string) ($acct['provider'] ?? '')));
    if ($mode === 'api_key' && in_array($provider, ['codex', 'chatgpt'], true) && (empty($sec['url']) || str_contains((string) $sec['url'], 'api.openai.com'))) {
        // Resolve optional helper_alias configured for this process in process-executors.json
        $helperAlias = strtolower(trim((string) ($exec['processes'][$processKey]['helper_alias'] ?? '')));
        $helperCfg = null;
        if ($helperAlias !== '' && $helperAlias !== $alias) {
            foreach (($cat['accounts'] ?? []) as $hRow) {
                if (is_array($hRow) && ($hRow['alias'] ?? '') === $helperAlias && !empty($hRow['enabled'])) {
                    $hSec = ($mk !== null) ? ai_vault_get($cvar . '/ai-vault', $mk, $helperAlias) : null;
                    $helperCfg = [
                        'alias' => $helperAlias,
                        'provider' => strtolower(trim((string) ($hRow['provider'] ?? ''))),
                        'model' => (string) ($hRow['model'] ?? ''),
                        'sec' => is_array($hSec) ? $hSec : [],
                    ];
                    break;
                }
            }
        }
        $basePayload['_helper_cfg'] = $helperCfg;
        return rt_ai_dispatch_openai_api($processKey, $jobId, $runId, $alias, $acct, is_array($sec) ? $sec : [], $basePayload, $cvar);
    }

    if ($mode === 'api_key' && $provider === 'gemini' && (empty($sec['url']) || str_contains((string) $sec['url'], 'generativelanguage.googleapis.com'))) {
        return rt_ai_dispatch_gemini_api($processKey, $jobId, $runId, $alias, $acct, is_array($sec) ? $sec : [], $basePayload, $cvar);
    }

    if ($mode === 'webhook' || $mode === 'api_key') {
        if (!is_array($sec) || empty($sec['url'])) {
            return ['state' => 'pack', 'why' => "نشانیِ {$alias} در گاوصندوقِ هاست نیست"];
        }
        $hdrs = ['Content-Type: application/json', 'User-Agent: routine-hohedoc'];
        if (!empty($sec['token'])) $hdrs[] = 'Authorization: Bearer ' . $sec['token'];
        if (!empty($sec['header'])) $hdrs[] = (string) $sec['header'];
        $payload = json_encode($basePayload + ['model' => (string) ($acct['model'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init((string) $sec['url']);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_POST => true, CURLOPT_HTTPHEADER => $hdrs, CURLOPT_POSTFIELDS => $payload]);
        $respBody = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 300) {
            rt_ai_record_usage($cvar, $alias, $provider, (string) ($acct['model'] ?? ''), $processKey, $respBody);
            return ['state' => 'fired', 'via' => $alias, 'fired_at' => time(), 'session' => ''];
        }
        if (rt_ai_is_rate_limited($code)) return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600];
        return ['state' => 'pack', 'why' => "پاسخِ خطا از {$alias} (HTTP {$code})"];
    }

    if ($mode === 'github_queue') {
        return rt_ai_dispatch_queue_result($processKey, $runId, $alias, $sec, $basePayload, $extra);
    }

    return ['state' => 'pack', 'why' => "روشِ ناشناخته برای {$alias}"];
}

/** Resolve a valid OpenAI API model slug from accounts-catalog model field (fallback: gpt-4.1). */
function rt_ai_openai_model(string $rawModel): string {
    $m = trim($rawModel);
    if ($m !== '' && preg_match('/^(?:gpt-[a-z0-9._-]+|o[1-9][a-z0-9._-]*|codex-[a-z0-9._-]+)$/i', $m)) {
        return $m;
    }
    return 'gpt-4.1';
}

/** Dispatch a holding routine directly to OpenAI Responses API using the vault-stored API key (host-scheduled). */
function rt_ai_dispatch_openai_api(string $processKey, string $jobId, string $runId, string $alias, array $acct, array $sec, array $basePayload, string $cvar, ?callable $httpFn = null): array {
    if ($httpFn === null && ($processKey === 'trainer.nightly' || $jobId === 'nightly-pool') && is_file(__DIR__ . '/nightly_openai_runner.php')) {
        require_once __DIR__ . '/nightly_openai_runner.php';
        if (function_exists('rt_nightly_openai_run')) {
            return rt_nightly_openai_run($runId, $alias, $acct, $sec, (string) ($basePayload['done_path'] ?? ''), $cvar);
        }
    }
    if ($httpFn === null && ($processKey === 'trainer.step38_routing' || $jobId === 'step38-routing') && is_file(__DIR__ . '/step38_codex_runner.php')) {
        require_once __DIR__ . '/step38_codex_runner.php';
        if (function_exists('rt_step38_codex_run')) {
            $hCfg = is_array($basePayload['_helper_cfg'] ?? null) ? $basePayload['_helper_cfg'] : null;
            return rt_step38_codex_run((string) ($basePayload['task'] ?? $basePayload['key'] ?? ''), $runId, $alias, $acct, $sec, $cvar, null, null, null, $hCfg);
        }
    }
    if ($httpFn === null && ($processKey === 'trainer.step3_mapping' || $processKey === 'trainer.one_button_to_step3' || $jobId === 'step3-bundle') && is_file(__DIR__ . '/step3_openai_gemini_runner.php')) {
        require_once __DIR__ . '/step3_openai_gemini_runner.php';
        if (function_exists('rt_step3_openai_gemini_run')) {
            $hCfg = is_array($basePayload['_helper_cfg'] ?? null) ? $basePayload['_helper_cfg'] : null;
            return rt_step3_openai_gemini_run((string) ($basePayload['key'] ?? ''), $runId, $alias, $acct, $sec, $cvar, null, null, null, null, $hCfg, $processKey);
        }
    }
    if ($httpFn === null && ($processKey === 'trainer.step4' || $jobId === 'step4-audit') && is_file(__DIR__ . '/step4_openai_gemini_runner.php')) {
        require_once __DIR__ . '/step4_openai_gemini_runner.php';
        if (function_exists('rt_step4_openai_gemini_run')) {
            $hCfg = is_array($basePayload['_helper_cfg'] ?? null) ? $basePayload['_helper_cfg'] : null;
            return rt_step4_openai_gemini_run((string) ($basePayload['key'] ?? ''), $runId, $alias, $acct, $sec, $cvar, null, null, null, $hCfg);
        }
    }
    $token = trim((string) ($sec['token'] ?? ''));
    if ($token === '') {
        return ['state' => 'pack', 'why' => "کلیدِ OpenAI API برای {$alias} در گاوصندوقِ هاست نیست"];
    }
    $url = trim((string) ($sec['url'] ?? ''));
    if ($url === '') $url = 'https://api.openai.com/v1/responses';
    $model = rt_ai_openai_model((string) ($acct['model'] ?? ''));
    $reqBody = (string) json_encode([
        'model' => $model,
        'instructions' => 'تو مجریِ رسمیِ روتینِ هلدینگ هستی. دستورِ دریافت‌شده از هاستِ routine.hohedoc.ir را دقیق اجرا کن و نتیجه را کوتاه و ساختاریافته گزارش بده.',
        'input' => (string) ($basePayload['instruction'] ?? '') . "\n\n" . json_encode($basePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hdrs = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        'User-Agent: routine-hohedoc',
    ];
    if ($httpFn !== null) {
        [$code, $respBody] = $httpFn($url, $hdrs, $reqBody);
        $code = (int) $code;
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_POSTFIELDS => $reqBody,
        ]);
        $respBody = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    if ($code >= 200 && $code < 300) {
        rt_ai_record_usage($cvar, $alias, (string) ($acct['provider'] ?? 'codex'), $model, $processKey, $respBody);
        $j = is_string($respBody) ? @json_decode($respBody, true) : null;
        $respId = is_array($j) ? (string) ($j['id'] ?? '') : '';
        return ['state' => 'fired', 'via' => $alias . ' (openai_api)', 'fired_at' => time(), 'session' => $respId];
    }
    if (rt_ai_is_rate_limited($code)) {
        return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600];
    }
    if ($code === 401 || $code === 403) {
        return ['state' => 'pack', 'why' => "کلیدِ OpenAI API برای {$alias} رد شد (HTTP {$code})"];
    }
    return ['state' => 'pack', 'why' => "پاسخِ خطا از OpenAI API برای {$alias} (HTTP {$code})"];
}

/** Resolve a valid active Gemini API model slug (remaps deprecated gemini-2.5-flash to gemini-helium). */
function rt_ai_gemini_model(string $rawModel): string {
    $m = trim($rawModel);
    if ($m !== '' && strtolower($m) !== 'gemini-2.5-flash' && preg_match('/^gemini-[a-z0-9._-]+$/i', $m)) {
        return $m;
    }
    return 'gemini-helium';
}

/** Dispatch a holding routine directly to Gemini API using the vault-stored API key (host-scheduled). */
function rt_ai_dispatch_gemini_api(string $processKey, string $jobId, string $runId, string $alias, array $acct, array $sec, array $basePayload, string $cvar, ?callable $httpFn = null): array {
    if ($httpFn === null && ($processKey === 'routine.session-command' || $jobId === 'session-command') && is_file(__DIR__ . '/session_command_gemini_runner.php')) {
        require_once __DIR__ . '/session_command_gemini_runner.php';
        if (function_exists('rt_session_command_gemini_run')) {
            return rt_session_command_gemini_run((string) ($basePayload['task'] ?? ''), $runId, $alias, $acct, $sec, $cvar);
        }
    }
    $token = trim((string) ($sec['token'] ?? ''));
    if ($token === '') {
        return ['state' => 'pack', 'why' => "کلیدِ Gemini API برای {$alias} در گاوصندوقِ هاست نیست"];
    }
    $model = rt_ai_gemini_model((string) ($acct['model'] ?? ''));
    $url = trim((string) ($sec['url'] ?? ''));
    if ($url === '' || !str_contains($url, 'generativelanguage.googleapis.com')) {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
    }
    $reqBody = (string) json_encode([
        'systemInstruction' => ['parts' => [['text' => 'تو مجریِ رسمیِ روتینِ هلدینگ هستی. دستورِ دریافت‌شده از هاستِ routine.hohedoc.ir را دقیق اجرا کن و نتیجه را کوتاه و ساختاریافته به فارسی گزارش بده.']]],
        'contents' => [['role' => 'user', 'parts' => [['text' => (string) ($basePayload['instruction'] ?? '') . "\n\n" . json_encode($basePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]]],
        'generationConfig' => [
            'maxOutputTokens' => 8192,
            'thinkingConfig' => ['thinkingLevel' => 'MEDIUM'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hdrs = [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $token,
        'User-Agent: routine-hohedoc',
    ];
    if ($httpFn !== null) {
        [$code, $respBody] = $httpFn($url, $hdrs, $reqBody);
        $code = (int) $code;
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_POSTFIELDS => $reqBody,
        ]);
        $respBody = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    if ($code >= 200 && $code < 300) {
        rt_ai_record_usage($cvar, $alias, 'gemini', $model, $processKey, $respBody);
        return ['state' => 'fired', 'via' => $alias . ' (gemini_api)', 'fired_at' => time(), 'session' => $runId];
    }
    if (rt_ai_is_rate_limited($code)) {
        return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600];
    }
    if ($code === 401 || $code === 403) {
        return ['state' => 'pack', 'why' => "کلیدِ Gemini API برای {$alias} رد شد (HTTP {$code})"];
    }
    return ['state' => 'pack', 'why' => "پاسخِ خطا از Gemini API برای {$alias} (HTTP {$code})"];
}

/** Send a wake webhook POST with one retry on transient network/5xx errors. */
function rt_ai_post_webhook(string $url, array $hdrs, string $jsonBody, int $timeout = 15, int $attempts = 2, ?callable $httpFn = null, int $sleepSec = 2): int {
    $code = 0;
    for ($i = 1; $i <= max(1, $attempts); $i++) {
        if ($httpFn !== null) {
            $code = (int) $httpFn($url, $hdrs, $jsonBody, $timeout);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => $hdrs,
                CURLOPT_POSTFIELDS => $jsonBody,
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
        if ($code >= 200 && $code < 300) return $code;
        if (($code === 0 || $code >= 500) && $i < $attempts) {
            if ($sleepSec > 0) sleep($sleepSec);
            continue;
        }
        return $code;
    }
    return $code;
}

/** Dispatch a github_queue employee: require a 2xx wake webhook unless allow_no_webhook is explicitly set. */
function rt_ai_dispatch_queue_result(string $processKey, string $runId, string $alias, ?array $sec, array $basePayload, array $extra = [], ?callable $httpFn = null, int $sleepSec = 2): array {
    $hasUrl = is_array($sec) && !empty($sec['url']);
    if (!$hasUrl) {
        if (function_exists('r_log')) r_log("ai-dispatch {$processKey} {$runId} via {$alias} (queue, no webhook)");
        if (!empty($extra['allow_no_webhook'])) {
            return ['state' => 'fired', 'via' => $alias . ' (queue)', 'fired_at' => time(), 'session' => '', 'webhook_sent' => false, 'webhook_code' => 0];
        }
        return ['state' => 'pack', 'why' => "وب‌هوکِ بیدارباشِ {$alias} در گاوصندوقِ هاست نیست", 'webhook_sent' => false, 'webhook_code' => 0];
    }
    $hdrs = ['Content-Type: application/json', 'User-Agent: routine-hohedoc'];
    if (!empty($sec['token'])) $hdrs[] = 'Authorization: Bearer ' . $sec['token'];
    if (!empty($sec['header'])) $hdrs[] = (string) $sec['header'];
    $jsonBody = (string) json_encode($basePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $webhookCode = rt_ai_post_webhook((string) $sec['url'], $hdrs, $jsonBody, 15, 2, $httpFn, $sleepSec);
    $webhookSent = ($webhookCode >= 200 && $webhookCode < 300);
    if (function_exists('r_log')) r_log("ai-dispatch {$processKey} {$runId} via {$alias} (queue+webhook) http={$webhookCode}");
    if ($webhookSent) {
        return ['state' => 'fired', 'via' => $alias . ' (queue)', 'fired_at' => time(), 'session' => '', 'webhook_sent' => true, 'webhook_code' => $webhookCode];
    }
    if (rt_ai_is_rate_limited($webhookCode)) {
        return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600, 'webhook_sent' => false, 'webhook_code' => 429];
    }
    return ['state' => 'pack', 'why' => "وب‌هوکِ بیدارباشِ {$alias} پاسخِ خطا داد (HTTP {$webhookCode})", 'webhook_sent' => false, 'webhook_code' => $webhookCode];
}
