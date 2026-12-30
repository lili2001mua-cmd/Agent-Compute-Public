<?php
declare(strict_types=1);
// session_command_gemini_runner.php — Host-side worker for routine.session-command using Gemini API.
// Runs directly on Germany routine-host (scheduled exclusively by routine.hohedoc.ir):
//   1) Reads pending commands from Memory-Workflow/live-sessions/<task>/inbox/ in Agent-Project-Backup.
//   2) Reads task context (TASK.md, state.json, log.jsonl, HANDOFF.md, and bundle report if b<id>).
//   3) Calls Gemini API (acct-gemini-main key from control.hohedoc.ir/var/ai-vault/) for structured Persian reply & next state.
//   4) Commits updated inbox, state.json, log.jsonl, HANDOFF.md, and runs/<run_id>.done.json atomically to main.
// Preserves all safety locks: zero secrets in git, strict 429 cooldown, no unattended doc edits (single-writer-of-docs),
// atomic commit with Employee-Type: gemini + Via: api.

require_once __DIR__ . '/nightly_openai_runner.php';

/** Resolve a valid active Gemini API model slug (remaps deprecated gemini-2.5-flash to gemini-helium). */
function rt_sc_gemini_model(string $rawModel): string {
    $m = trim($rawModel);
    if ($m !== '' && strtolower($m) !== 'gemini-2.5-flash' && preg_match('/^gemini-[a-z0-9._-]+$/i', $m)) {
        return $m;
    }
    return 'gemini-helium';
}

/** Parse Gemini JSON response safely (strips optional ```json fences). */
function rt_sc_parse_json_reply(string $rawText): ?array {
    $s = trim($rawText);
    if ($s === '') return null;
    if (preg_match('/^```(?:json)?\s*\n(.*?)\n```\s*$/s', $s, $m)) {
        $s = trim($m[1]);
    }
    $j = json_decode($s, true);
    if (is_array($j)) return $j;
    $first = strpos($s, '{');
    $last = strrpos($s, '}');
    if ($first !== false && $last !== false && $last > $first) {
        $j2 = json_decode(substr($s, $first, $last - $first + 1), true);
        if (is_array($j2)) return $j2;
    }
    return null;
}

/** Detect whether a command explicitly asks to edit holding behavioral docs/skills (must defer to owner + skill-maker). */
function rt_sc_requires_owner_doc_gate(string $cmdText): bool {
    return (bool) preg_match('/(اعمالِ?\s+(?:همهٔ\s+)?پیشنهاد(?:های)?\s+ارتقا|اجرای\s+نگاشت|ویرایشِ?\s+سند|ارتقا(?:ی)?\s+را\s+اعمال\s+کن|SKILL\.md|CLAUDE\.md|ledger\.json|probes\.yaml|step38-routing-test\.json|گامِ?\s*۳[٫\.]۸)/u', $cmdText);
}

/** Detect whether a command is running Step 3.6 (three-way comparative upgrade test). */
function rt_sc_is_step36_command(string $cmdText): bool {
    return (bool) preg_match('/(گامِ?\s*(?:یگانهٔ\s*)?۳[٫\.]۶|3\.6|آزمونِ?\s*سه‌گانه|تستِ?\s*سه‌مرحله|three-way-test)/u', $cmdText);
}

/** Execute one session-command run via Gemini API on Germany routine-host. */
function rt_session_command_gemini_run(
    string $task,
    string $runId,
    string $alias,
    array $acct,
    array $sec,
    string $cvar,
    ?callable $ghFn = null,
    ?callable $gemFn = null,
    ?callable $notifyFn = null
): array {
    if (!preg_match('/^(b[0-9]{1,8}|t-[a-z0-9-]{1,40})$/', $task)) {
        return ['state' => 'pack', 'why' => "شناسهٔ کار نامعتبر است ({$task})"];
    }
    $token = trim((string) ($sec['token'] ?? ''));
    if ($token === '') {
        return ['state' => 'pack', 'why' => "کلیدِ Gemini API برای {$alias} در گاوصندوقِ هاست نیست"];
    }

    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $base = "Memory-Workflow/live-sessions/{$task}";
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');
    $donePath = "Memory-Workflow/routine-host/runs/{$runId}.done.json";

    // 1) List inbox files and find oldest pending command
    $inboxPath = "{$base}/inbox";
    [$ic, $ilist] = rt_nightly_gh('GET', "/repos/{$repoFull}/contents/" . str_replace('%2F', '/', rawurlencode($inboxPath)) . '?ref=main', null, 'application/vnd.github+json', $ghFn);
    $pendingFiles = [];
    if ($ic === 200 && is_array($ilist)) {
        usort($ilist, fn($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        foreach ($ilist as $item) {
            $name = (string) ($item['name'] ?? '');
            if (!str_ends_with($name, '.json')) continue;
            $raw = rt_nightly_gh_raw($repoFull, "{$inboxPath}/{$name}", $ghFn);
            if ($raw === null) continue;
            $j = json_decode($raw, true);
            if (!is_array($j)) continue;
            if ((string) ($j['status'] ?? '') === 'pending') {
                $pendingFiles[] = ['name' => $name, 'path' => "{$inboxPath}/{$name}", 'data' => $j];
            }
        }
    }

    if (empty($pendingFiles)) {
        $doneJson = json_encode(['status' => 'done', 'job' => 'session-command', 'run_id' => $runId, 'at_utc' => $nowIso, 'note' => 'no pending inbox command'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        rt_nightly_gh_commit($repoFull, [$donePath => $doneJson], "routine-host: {$runId} done — صفِ {$task} خالی بود [skip ci]\n\nEmployee-Type: gemini\nVia: api", $ghFn);
        return ['state' => 'fired', 'via' => $alias . ' (gemini_session_runner:empty)', 'fired_at' => time(), 'session' => $runId];
    }

    // Pick oldest pending + collect exact duplicates so button double-taps are drained together
    $primary = $pendingFiles[0];
    $cmdText = trim((string) ($primary['data']['text'] ?? ''));
    $batch = [$primary];
    for ($i = 1; $i < count($pendingFiles); $i++) {
        if (trim((string) ($pendingFiles[$i]['data']['text'] ?? '')) === $cmdText) {
            $batch[] = $pendingFiles[$i];
        }
    }

    // Notify owner immediately that Gemini received the command
    $preview = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cmdText)), 0, 120);
    $ackMsg = "📥 «{$task}» — فرمان توسطِ جمنای دریافت شد و در حالِ اجراست.\n«{$preview}»";
    if ($notifyFn !== null) {
        $notifyFn($ackMsg);
    } elseif ($gemFn === null && function_exists('r_notify')) {
        r_notify($ackMsg);
    }

    // 2) Gather live-session context
    $stateRaw = rt_nightly_gh_raw($repoFull, "{$base}/state.json", $ghFn);
    $state = ($stateRaw !== null) ? (json_decode($stateRaw, true) ?: []) : [];
    $taskMd = rt_nightly_gh_raw($repoFull, "{$base}/TASK.md", $ghFn) ?? '';
    $logRaw = rt_nightly_gh_raw($repoFull, "{$base}/log.jsonl", $ghFn) ?? '';
    $handoffMd = rt_nightly_gh_raw($repoFull, "{$base}/HANDOFF.md", $ghFn) ?? '';

    $logLines = array_values(array_filter(explode("\n", trim($logRaw)), fn($l) => trim($l) !== ''));
    $recentLog = implode("\n", array_slice($logLines, -15));

    $isStep36 = rt_sc_is_step36_command($cmdText);
    $extraCtx = '';
    if (preg_match('/^b[0-9]{1,8}$/', $task)) {
        $rep = rt_nightly_gh_raw($repoFull, "Memory-Workflow/intake-pool/reports/{$task}.md", $ghFn);
        if ($rep !== null) {
            $extraCtx .= "\n\n=== گزارشِ بسته {$task} ===\n" . mb_substr($rep, 0, 8000);
        }
        $tw = rt_nightly_gh_raw($repoFull, "Memory-Workflow/upgrade-benchmarks/{$task}/three-way-test.json", $ghFn);
        if ($tw !== null) {
            $extraCtx .= "\n\n=== وضعیتِ آزمونِ سه‌گانه (three-way-test.json) ===\n" . mb_substr($tw, 0, 2000);
        }
        if ($isStep36) {
            $pre = rt_nightly_gh_raw($repoFull, "Memory-Workflow/upgrade-benchmarks/{$task}/pre-upgrade-answer.md", $ghFn);
            if ($pre !== null) {
                $extraCtx .= "\n\n=== پاسخِ قبل از ارتقا (pre-upgrade-answer.md) ===\n" . mb_substr($pre, 0, 2500);
            }
            $post = rt_nightly_gh_raw($repoFull, "Memory-Workflow/upgrade-benchmarks/{$task}/post-upgrade-draft-answer.md", $ghFn);
            if ($post !== null) {
                $extraCtx .= "\n\n=== پاسخِ بعد از ارتقا (post-upgrade-draft-answer.md) ===\n" . mb_substr($post, 0, 2500);
            }
        }
    }

    // 3) Call Gemini API (generativelanguage.googleapis.com)
    $model = rt_sc_gemini_model((string) ($acct['model'] ?? ''));
    $url = trim((string) ($sec['url'] ?? ''));
    if ($url === '' || !str_contains($url, 'generativelanguage.googleapis.com')) {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
    }

    $device = trim((string) ($primary['data']['device'] ?? ''));
    $fromControlApp = ($device !== '');
    $needsDocGate = !$fromControlApp && rt_sc_requires_owner_doc_gate($cmdText);
    $authRule = $fromControlApp
        ? "۲) این فرمان مستقیم از نرم‌افزارِ مدیریتِ پروژه (My-Control-Project) با امضای دستگاهِ مالک (`{$device}`) آمده و **خودِ تأییدِ قطعیِ مالک است**. هرگز تأییدِ مجدد نخواه، وضعیت را به خاطرِ گرفتنِ اجازه روی `waiting-user` نگذار و مستقیم اجرا و گزارش کن. (صداقتِ فنی: فقط ادعای کاری را بکن که واقعاً انجام شده؛ اگر بخشی نیاز به اجرای اسکریپتِ محلی یا شِل بیرون از این هاست داشت، بدونِ درخواستِ تأییدِ دوباره، دقیقاً همان خروجیِ آماده را تحویل بده و فقط محدودیتِ ابزاری را یک خط بگو.)\n"
        : "۲) این فرمان امضای دستگاهِ مدیریتِ پروژه را ندارد؛ بنابراین اگر خواستارِ ویرایشِ سندهای ایجنت‌ها (SKILL.md / CLAUDE.md / Sys.registry) بود، هرگز ادعای انجام نکن و inbox_status را \"deferred-to-owner\" و next_status را \"waiting-user\" بگذار.\n";
    $step36Rule = $isStep36
        ? "۵) ⛔ قانونِ اجباریِ پایانِ گامِ ۳٫۶ (خواستِ مستقیمِ مالک): در `reply_fa` (که مستقیم در چتِ اپ چاپ می‌شود) حتماً یک گزارشِ خیلی کوتاه و روشن با دقیقاً همین ۳ تیتر بنویس (حداکثر ۵ تا ۶ خط، بدونِ توضیحاتِ اضافه):\n"
          . "✅ پایانِ گامِ ۳٫۶ — گزارشِ کوتاهِ ارتقا:\n"
          . "• چه چیزی ارتقا پیدا کرد: <یک جملهٔ خیلی کوتاه و مشخص>\n"
          . "• قبل از ارتقا: <شرایطِ قبلی و ضعفش در ۱ خط کوتاه>\n"
          . "• بعد از ارتقا: <بهبودِ واقعی و نتیجهٔ آزمونِ سه‌گانه در ۱ خط کوتاه>\n"
          . "در فیلدِ `cursor` هم خلاصهٔ فشردهٔ همین سه مورد را (حداکثر ۲۸۰ نویسه) بگذار تا در پیامِ تلگرام هم بیاید.\n"
        : "";
    $sysPrompt = "تو مجریِ رسمیِ فرمان‌های مستقیمِ سشن (session-command) در هلدینگ روی موتورِ Gemini هستی.\n"
        . "قواعدِ قطعی:\n"
        . "۱) پاسخ را به فارسیِ روشن، کوتاه و محاوره‌ای بنویس (بدونِ حاشیه و بدونِ گزارشِ اداری).\n"
        . $authRule
        . "۳) برای پرسش‌ها، پیگیریِ وضعیت، خلاصه‌سازی، تحلیل یا دستورهای اجرایی، پاسخِ دقیق و کاربردی بده و inbox_status را \"done\" و next_status را \"idle\" (یا در صورتِ اتمامِ کاملِ کار \"done\") بگذار.\n"
        . $step36Rule
        . "۴) خروجی را **فقط** به‌صورتِ یک شیء JSON معتبر با همین کلیدها بده:\n"
        . '{"reply_fa":"...","inbox_status":"done|deferred-to-owner","next_status":"idle|done|waiting-user","stage":"...","cursor":"...","handoff_note":"..."}';

    $userPrompt = "شناسهٔ کار: {$task}\nشناسهٔ اجرا: {$runId}\nفایلِ فرمان: {$primary['name']}\n"
        . "منبعِ فرمان: " . ($fromControlApp ? "اپِ مدیریتِ پروژه (امضاشده توسط دستگاهِ مالک: {$device} — نیازی به تأییدِ مجدد نیست)" : "نامشخص (بی امضای دستگاه)") . "\n"
        . "فرمانِ کاربر:\n{$cmdText}\n\n"
        . "=== state.json فعلی ===\n" . json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
        . "=== TASK.md ===\n" . mb_substr($taskMd, 0, 3000) . "\n\n"
        . "=== ۱۵ خطِ آخرِ log.jsonl ===\n" . mb_substr($recentLog, 0, 4000) . "\n\n"
        . "=== HANDOFF.md قبلی ===\n" . mb_substr($handoffMd, 0, 2000)
        . $extraCtx;

    $makeReqBody = function (string $level) use ($sysPrompt, $userPrompt): string {
        return (string) json_encode([
            'systemInstruction' => ['parts' => [['text' => $sysPrompt]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
            'generationConfig' => [
                'maxOutputTokens' => 8192,
                'thinkingConfig' => ['thinkingLevel' => $level],
                'responseMimeType' => 'application/json',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
    $reqBody = $makeReqBody('MEDIUM');

    $hdrs = [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $token,
        'User-Agent: routine-hohedoc-session-command',
    ];

    $callGemini = function (string $targetUrl, ?string $bodyOverride = null) use ($gemFn, $hdrs, $reqBody): array {
        $payload = $bodyOverride ?? $reqBody;
        if ($gemFn !== null) {
            [$c, $b] = $gemFn($targetUrl, $hdrs, $payload);
            return [(int) $c, $b];
        }
        $ch = curl_init($targetUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $b = curl_exec($ch);
        $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$c, $b];
    };

    [$code, $respBody] = $callGemini($url);
    if ($code === 0) {
        // Timeout or transient drop at MEDIUM thinking -> fast retry at LOW thinking
        [$code, $respBody] = $callGemini($url, $makeReqBody('LOW'));
    }
    if ($code === 503 || $code === 429) {
        // High-demand spike (503) or per-model free-tier cap (429) -> switch to sibling Gemini model's separate quota
        if ($gemFn === null && $code === 503) sleep(3);
        $fallbackModel = ($model === 'gemini-4-hydrogen') ? 'gemini-helium' : 'gemini-4-hydrogen';
        $model = $fallbackModel;
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
        [$code, $respBody] = $callGemini($url);
    }
    if ($code === 404 && $model !== 'gemini-helium') {
        $model = 'gemini-helium';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
        [$code, $respBody] = $callGemini($url);
    }

    if ($code === 429) {
        return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600];
    }
    if ($code === 401 || $code === 403) {
        return ['state' => 'pack', 'why' => "کلیدِ Gemini API برای {$alias} رد شد (HTTP {$code})"];
    }
    if ($code < 200 || $code >= 300 || !is_string($respBody)) {
        $errSnippet = is_string($respBody) ? mb_substr(trim((string) preg_replace('/\s+/', ' ', $respBody)), 0, 140) : 'network';
        return ['state' => 'pack', 'why' => "پاسخِ خطا از Gemini API برای {$alias} (HTTP {$code}: {$errSnippet})"];
    }

    if (function_exists('rt_ai_record_usage')) {
        rt_ai_record_usage($cvar, $alias, 'gemini', $model, 'routine.session-command', $respBody);
    }

    $respJson = json_decode($respBody, true);
    $rawText = '';
    if (is_array($respJson)) {
        foreach (($respJson['candidates'][0]['content']['parts'] ?? []) as $part) {
            if (is_array($part) && isset($part['text'])) {
                $rawText .= (string) $part['text'];
            }
        }
    }
    $parsed = rt_sc_parse_json_reply($rawText);
    $replyFa = is_array($parsed) && trim((string) ($parsed['reply_fa'] ?? '')) !== ''
        ? trim((string) $parsed['reply_fa'])
        : trim($rawText);
    if ($replyFa === '') {
        return ['state' => 'pack', 'why' => "پاسخِ {$alias} خالی بود"];
    }

    // Enforce doc-edit safety gate only on unsigned commands; signed My-Control-Project commands are owner-confirmed
    $inboxStatus = is_array($parsed) ? trim((string) ($parsed['inbox_status'] ?? 'done')) : 'done';
    if (!in_array($inboxStatus, ['done', 'deferred-to-owner'], true)) $inboxStatus = 'done';
    $nextStatus = is_array($parsed) ? trim((string) ($parsed['next_status'] ?? 'idle')) : 'idle';
    if (!in_array($nextStatus, ['idle', 'done', 'waiting-user'], true)) $nextStatus = 'idle';
    if ($needsDocGate) {
        $inboxStatus = 'deferred-to-owner';
        $nextStatus = 'waiting-user';
        $gatePrefix = '⛔ ویرایشِ مستقیمِ سندهای ایجنت‌ها از هاست به‌دلیلِ قفلِ single-writer-of-docs و گاردهای pre-commit ممنوع است؛ هیچ سندی عوض نشد و بستهٔ تحویلِ آماده در HANDOFF.md برای سشنِ دارای skill-maker ثبت شد.';
        if (!str_contains($replyFa, 'single-writer-of-docs') && !str_contains($replyFa, 'HANDOFF.md')) {
            $replyFa = $gatePrefix . "\n\n" . $replyFa;
        }
    }

    $newStage = is_array($parsed) && trim((string) ($parsed['stage'] ?? '')) !== ''
        ? trim((string) $parsed['stage'])
        : (string) ($state['stage'] ?? 'session-command');
    $cursorMax = $isStep36 ? 300 : 220;
    $newCursor = is_array($parsed) && trim((string) ($parsed['cursor'] ?? '')) !== ''
        ? mb_substr(trim((string) $parsed['cursor']), 0, $cursorMax)
        : mb_substr($replyFa, 0, $cursorMax);
    if ($needsDocGate) {
        $newCursor = 'در انتظارِ اجرا در سشنِ دارای skill-maker (تحویل در HANDOFF.md ثبت شد)';
    }
    $handoffNote = is_array($parsed) && trim((string) ($parsed['handoff_note'] ?? '')) !== ''
        ? trim((string) $parsed['handoff_note'])
        : $replyFa;

    // 4) Prepare atomic commit changes
    $changes = [];
    foreach ($batch as $idx => $bf) {
        $d = $bf['data'];
        $d['status'] = $inboxStatus;
        $d['handled_utc'] = $nowIso;
        $d['handled_by'] = $runId;
        $d['handled_via'] = $alias . ' (' . $model . ')';
        $d['handled_note'] = $idx === 0 ? mb_substr($newCursor, 0, 220) : 'تکراری؛ همراه با فرمانِ اصلی پردازش شد';
        $changes[$bf['path']] = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }

    $newState = array_merge($state, [
        'stage' => $newStage,
        'status' => $nextStatus,
        'cursor' => $newCursor,
        'holder' => null,
        'updated_utc' => $nowIso,
        'executor' => $alias,
        'last_command_file' => $primary['name'],
        'last_command_handled_utc' => $nowIso,
        'doc_gate_deferred' => $needsDocGate,
        'handoff_ready_for_session' => $needsDocGate,
    ]);
    if ($needsDocGate) {
        $newState['doc_gate_reason'] = 'host_runner_cannot_bypass_skill_maker_and_precommit';
        $newState['handoff_file'] = "{$base}/HANDOFF.md";
    } else {
        unset($newState['doc_gate_reason']);
    }
    $changes["{$base}/state.json"] = json_encode($newState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    $cmdEntry = json_encode([
        'ts' => $nowIso,
        'actor' => $alias,
        'kind' => 'command',
        'text' => "[inbox: {$primary['name']}] {$cmdText} (run={$runId})",
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $resEntry = json_encode([
        'ts' => $nowIso,
        'actor' => $alias,
        'kind' => 'result',
        'text' => $replyFa,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $newLog = ($logRaw !== '' && !str_ends_with($logRaw, "\n") ? $logRaw . "\n" : $logRaw) . $cmdEntry . "\n" . $resEntry . "\n";
    $changes["{$base}/log.jsonl"] = $newLog;

    $newHandoff = "# دست‌به‌دستِ کارِ {$task}\n\n"
        . "- **آخرین اجرا:** `{$runId}` · مجری: `{$alias}` (`{$model}`) · زمانِ UTC: `{$nowIso}`\n"
        . "- **وضعیت:** `{$nextStatus}` · مرحله: `{$newStage}`\n"
        . "- **فرمانِ پردازش‌شده:** `{$primary['name']}` ({$inboxStatus})\n\n"
        . "## خلاصهٔ نتیجه\n\n{$handoffNote}\n";
    if ($needsDocGate) {
        $deviceTag = trim((string) ($primary['data']['device'] ?? 'unknown'));
        $newHandoff .= "\n## بستهٔ تحویلِ امن به سشنِ دارای `skill-maker`\n\n"
            . "- **شناسهٔ بسته:** `{$task}` · **فایلِ فرمان:** `{$primary['path']}` · **دستگاهِ صادرکننده:** `{$deviceTag}`\n"
            . "- **دلیلِ ارجاع:** `host_runner_cannot_bypass_skill_maker_and_precommit` (ویرایشِ مستقیمِ `SKILL.md`/`ledger.json` از هاست ممنوع است)\n"
            . "- **متنِ فرمانِ کاربر:**\n> {$cmdText}\n\n"
            . "- **گام‌های استاندارد در سشنِ زنده:**\n"
            . "  1. `bash Sys.scripts/session-bootstrap.sh`\n"
            . "  2. اعمالِ تغییرات از راهِ `skill-maker` با به‌روزرسانیِ `last-upgraded-by` و `ledger.json` / `probes.yaml`\n"
            . "  3. کامیت با `Employee-Type:` و `Writer:` (بی `--no-verify`) و پوش با `bash Sys.scripts/safe-push.sh`\n";
    }
    $changes["{$base}/HANDOFF.md"] = $newHandoff;

    $doneStatus = ($nextStatus === 'waiting-user') ? 'partial' : 'done';
    $changes[$donePath] = json_encode([
        'status' => $doneStatus,
        'job' => 'session-command',
        'run_id' => $runId,
        'task' => $task,
        'executor' => $alias,
        'model' => $model,
        'at_utc' => $nowIso,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    $commitMsg = "live-session {$task}: پاسخِ جمنای برای {$primary['name']} ({$nextStatus}) [skip ci]\n\nEmployee-Type: gemini\nVia: api";
    [$ok, $info] = rt_nightly_gh_commit($repoFull, $changes, $commitMsg, $ghFn);
    if (!$ok) {
        return ['state' => 'pack', 'why' => "ثبتِ نتیجه در گیت‌هاب شکست خورد ({$info})"];
    }

    return [
        'state' => 'fired',
        'via' => $alias . ' (gemini_session_runner)',
        'fired_at' => time(),
        'session' => $runId,
        'commit' => $info,
        'next_status' => $nextStatus,
        'has_more_pending' => count($pendingFiles) > count($batch),
    ];
}
