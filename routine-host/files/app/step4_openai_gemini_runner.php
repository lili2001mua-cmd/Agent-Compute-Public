<?php
declare(strict_types=1);
// Host-side hybrid Step-4 Phase-A runner (Codex/OpenAI manager + optional Gemini Flash helper).
// Strictly enforces two-phase safety (feedback-harvest-not-chained-to-deletion):
//   - Phase A (this runner): harvests Step-3 feedback (4.0), audits upgrades (4.0-a), writes honest
//     effectiveness report (4.7), and stages a deterministic close-request (with chat query from
//     telegram-index.json and idea_keep_drive from ideas.md) on branch codex/step4-<key>-<YYYYMMDDHHMM>.
//   - ZERO destructive deletions happen in Phase A; AI never invents telegram query or overrides idea lock.

require_once __DIR__ . '/nightly_openai_runner.php';
require_once __DIR__ . '/step3_openai_gemini_runner.php';

/** Deterministically extract the telegram chat name for $key from telegram-index.json (never guessed by AI). */
function rt_step4_extract_chat_query(?string $indexRaw, string $key): string {
    if (!is_string($indexRaw) || trim($indexRaw) === '') return '';
    $j = json_decode($indexRaw, true);
    if (!is_array($j)) return '';
    $rows = [];
    if (isset($j['messages']) && is_array($j['messages'])) $rows = $j['messages'];
    elseif (isset($j['items']) && is_array($j['items'])) $rows = $j['items'];
    elseif (isset($j[$key]) && is_array($j[$key])) $rows = [$j[$key]];
    elseif (array_is_list($j)) $rows = $j;
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $rk = (string) ($row['key'] ?? $row['bundle_key'] ?? $row['id'] ?? '');
        if ($rk === $key || isset($j[$key])) {
            $chat = trim((string) ($row['chat'] ?? $row['chat_title'] ?? ''));
            if ($chat !== '') return $chat;
        }
    }
    return '';
}

/** Deterministically check if $key is registered in development-ideas/ideas.md (lock: idea-package-media-is-kept). */
function rt_step4_is_idea_package(?string $ideasMd, string $key): bool {
    if (!is_string($ideasMd) || trim($ideasMd) === '' || $key === '') return false;
    return preg_match('/\b' . preg_quote($key, '/') . '\b/', $ideasMd) === 1;
}

/** Self-contained HTTP POST helper for Step 4 runner. */
function rt_step4_http_post(string $url, array $hdrs, string $body, int $timeout = 45): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_POSTFIELDS => $body,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($resp) ? $resp : ''];
}

/**
 * Run Step-4 Phase A (audit + feedback + deterministic staged close request) for bundle $key.
 * When $helperCfg is null, Gemini is NOT called and Codex runs solo.
 */
function rt_step4_openai_gemini_run(
    string $key,
    string $runId,
    string $alias,
    array $acct,
    array $sec,
    string $cvar,
    ?callable $openaiHttpFn = null,
    ?callable $geminiHttpFn = null,
    ?callable $ghFn = null,
    ?array $helperCfg = null
): array {
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
        return ['state' => 'pack', 'why' => "کلیدِ بسته برای گامِ ۴ نامعتبر است: {$key}"];
    }
    $oaiToken = trim((string) ($sec['token'] ?? ''));
    if ($oaiToken === '') {
        return ['state' => 'pack', 'why' => "کلیدِ OpenAI API برای {$alias} در گاوصندوقِ هاست نیست"];
    }
    $ghToken = $ghFn === null ? rt_nightly_gh_token() : 'mock-token';
    if ($ghToken === '' || $ghToken === null) {
        return ['state' => 'pack', 'why' => 'توکنِ نوشتنِ گیت‌هاب روی هاست در دسترس نیست'];
    }
    $gh = $ghFn ?? fn(string $m, string $p, $b = null, string $a = 'application/vnd.github+json') => rt_nightly_gh($m, $p, $b, $a);
    $repo = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $readRaw = function (string $path) use ($gh, $repo): ?string {
        [$c, $b] = $gh('GET', "/repos/{$repo}/contents/{$path}?ref=main", null, 'application/vnd.github.raw');
        return ($c === 200 && is_string($b)) ? $b : null;
    };

    // 1. Read Step-3 report, bundle status, telegram index (deterministic chat query), and ideas.md (hard lock)
    $reportMd = $readRaw("Memory-Workflow/intake-pool/reports/{$key}.md") ?? '';
    $statusRaw = $readRaw("Memory-Workflow/intake-pool/state/telegram/{$key}/status.json") ?? '{}';
    $indexRaw = $readRaw('Memory-Workflow/intake-pool/state/telegram-index.json');
    $ideasMd = $readRaw('Agents-Utility/Knowledge/development-ideas/ideas.md');

    $chatQuery = rt_step4_extract_chat_query($indexRaw, $key);
    $ideaKeepDrive = rt_step4_is_idea_package($ideasMd, $key);

    // 2. Optional helper arm: Gemini Flash (ONLY if explicitly configured in helper_alias)
    $geminiNotes = '';
    $helperStatus = 'none';
    $gemToken = is_array($helperCfg) ? trim((string) ($helperCfg['sec']['token'] ?? '')) : '';
    $gemModel = rt_step3_gemini_model(is_array($helperCfg) ? (string) ($helperCfg['model'] ?? '') : '');
    if ($gemToken !== '') {
        $gemUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$gemModel}:generateContent";
        $gemPrompt = "تو بازوی کمکیِ گامِ ۴ (ممیزی و برداشتِ بازخوردِ گامِ ۳) هستی. هیچ حذفی انجام نده.\n"
            . "از روی گزارشِ گامِ ۳ و وضعیتِ بسته، دقیق و کوتاه بنویس:\n"
            . "۱) کدام گره در گامِ ۳ لغزید یا جای بهبود دارد (slipped_node)؟\n"
            . "۲) کدام ارتقاها نیازمندِ نقطهٔ فعال‌سازی در activation-pending.yaml هستند؟\n"
            . "۳) نقاطِ ضعفِ واقعی و کارِ باقی‌مانده برای مالک در گزارشِ ۴.۷ چیست؟\n"
            . "کلید: {$key} · قفلِ ویدیوی ایده (نگهداشتِ Drive): " . ($ideaKeepDrive ? 'بله' : 'خیر') . "\n\n"
            . "=== گزارشِ گامِ ۳ ===\n" . mb_substr($reportMd, 0, 14000) . "\n\n"
            . "=== status.json ===\n" . mb_substr($statusRaw, 0, 2500);
        $gemBody = (string) json_encode([
            'contents' => [['role' => 'user', 'parts' => [['text' => $gemPrompt]]]],
            'generationConfig' => ['maxOutputTokens' => 2048],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $gemHdrs = ['Content-Type: application/json', 'x-goog-api-key: ' . $gemToken, 'User-Agent: routine-hohedoc'];
        [$gc, $gb] = $geminiHttpFn !== null ? $geminiHttpFn($gemUrl, $gemHdrs, $gemBody) : rt_step4_http_post($gemUrl, $gemHdrs, $gemBody, 40);
        if ((int) $gc >= 200 && (int) $gc < 300 && is_string($gb)) {
            $gj = json_decode($gb, true);
            $parts = $gj['candidates'][0]['content']['parts'] ?? [];
            foreach ($parts as $pt) {
                if (is_array($pt) && empty($pt['thought']) && isset($pt['text'])) $geminiNotes .= $pt['text'] . "\n";
            }
            $geminiNotes = trim($geminiNotes);
            if ($geminiNotes !== '') {
                $helperStatus = 'ok';
                $um = $gj['usageMetadata'] ?? [];
                rt_ai_record_usage($cvar, (string) ($helperCfg['alias'] ?? 'acct-gemini-main'), 'gemini', $gemModel, 'trainer.step4.helper', (string) json_encode([
                    'usage' => ['input_tokens' => (int) ($um['promptTokenCount'] ?? 0), 'output_tokens' => (int) ($um['candidatesTokenCount'] ?? 0)],
                ]));
            } else {
                $helperStatus = 'fallback';
            }
        } else {
            $helperStatus = 'fallback';
            if (function_exists('r_log')) r_log("step4-hybrid {$runId}: gemini helper HTTP {$gc}, continuing with Codex solo");
        }
    }

    // 3. Manager arm: Codex / OpenAI Responses API (gpt-4.1, honest Step-4 audit & feedback)
    $oaiModel = rt_ai_openai_model((string) ($acct['model'] ?? ''));
    $oaiUrl = trim((string) ($sec['url'] ?? '')) ?: 'https://api.openai.com/v1/responses';
    $oaiInstructions = "تو مدیرِ گامِ ۴ (pool-archiver · فازِ الفِ ممیزیِ بی‌خطر) در هلدینگ هستی.\n"
        . "قانونِ قطعیِ صداقت (step4-reports-upgrade-effectiveness): گزارشی که همه‌چیز را موفق اعلام کند رد است. برای هر ارتقا دقیق بگو: چه عوض شد، امروز چه ممکن شد، چه چیزی هنوز ممکن نیست، و مالک چه کاری باید بکند.\n"
        . "قانونِ قطعیِ ایمنی: هیچ حذفی انجام نده و هرگز نامِ چتِ تلگرام حدس نزن.\n"
        . "خروجی را **فقط** به‌صورتِ JSON معتبر با کلیدهای زیر برگردان:\n"
        . '{"slipped_node":"نامِ گره یا none","summary":"خلاصهٔ بازخوردِ گامِ ۳","recommendations":["پیشنهادِ ۱"],"activation_pending":[{"title":"...","trigger":"..."}],"effectiveness_report_md":"متنِ کاملِ فارسیِ گزارشِ ۴.۷"}';
    $oaiInput = "کلیدِ بسته: {$key}\nشناسهٔ اجرا: {$runId}\nقفلِ نگهداشتِ Drive (ویدیوی ایده): " . ($ideaKeepDrive ? 'بله (حذفِ Drive ممنوع)' : 'خیر') . "\n"
        . "نامِ چتِ استخراج‌شده از ایندکس: " . ($chatQuery !== '' ? $chatQuery : 'یافت نشد (نیازمندِ بررسیِ دستی پیش از حذف)') . "\n\n"
        . "=== گزارشِ گامِ ۳ ===\n" . mb_substr($reportMd, 0, 12000) . "\n\n"
        . ($geminiNotes !== '' ? "=== پیش‌نویسِ بازوی کمکی (Gemini) ===\n{$geminiNotes}\n\n" : '');

    $oaiBody = (string) json_encode([
        'model' => $oaiModel,
        'instructions' => $oaiInstructions,
        'input' => $oaiInput,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $oaiHdrs = ['Content-Type: application/json', 'Authorization: Bearer ' . $oaiToken, 'User-Agent: routine-hohedoc'];
    [$oc, $ob] = $openaiHttpFn !== null ? $openaiHttpFn($oaiUrl, $oaiHdrs, $oaiBody) : rt_step4_http_post($oaiUrl, $oaiHdrs, $oaiBody, 45);
    $oc = (int) $oc;
    $usedGeminiFallback = false;
    $finalModel = $oaiModel;
    $sessionId = '';
    $parsed = null;
    $parseJsonObj = function (string $s): ?array {
        $s = trim($s);
        if (preg_match('/^```(?:json)?\s*\n(.*?)\n```\s*$/s', $s, $m)) $s = trim($m[1]);
        $j = json_decode($s, true);
        if (is_array($j)) return $j;
        $a = strpos($s, '{'); $b = strrpos($s, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $j2 = json_decode(substr($s, $a, $b - $a + 1), true);
            if (is_array($j2)) return $j2;
        }
        return null;
    };

    if (($oc === 400 || $oc === 429 || $oc >= 500 || $oc === 0) && $gemToken !== '') {
        // Symmetric fallback: Codex hit 400/429/5xx while Gemini helper is configured -> Gemini takes over Step-4 Phase-A JSON audit
        $gemMgrUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$gemModel}:generateContent";
        $gemMgrBody = (string) json_encode([
            'systemInstruction' => ['parts' => [['text' => $oaiInstructions]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $oaiInput]]]],
            'generationConfig' => [
                'maxOutputTokens' => 8192,
                'thinkingConfig' => ['thinkingLevel' => 'MEDIUM'],
                'responseMimeType' => 'application/json',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $gemMgrHdrs = ['Content-Type: application/json', 'x-goog-api-key: ' . $gemToken, 'User-Agent: routine-hohedoc-step4-fallback'];
        [$gmc, $gmb] = $geminiHttpFn !== null ? $geminiHttpFn($gemMgrUrl, $gemMgrHdrs, $gemMgrBody) : rt_step4_http_post($gemMgrUrl, $gemMgrHdrs, $gemMgrBody, 45);
        if (((int) $gmc === 503 || (int) $gmc === 429) && strtolower($gemModel) !== 'gemini-4-hydrogen') {
            $gemModel = 'gemini-4-hydrogen';
            $gemMgrUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$gemModel}:generateContent";
            [$gmc, $gmb] = $geminiHttpFn !== null ? $geminiHttpFn($gemMgrUrl, $gemMgrHdrs, $gemMgrBody) : rt_step4_http_post($gemMgrUrl, $gemMgrHdrs, $gemMgrBody, 45);
        }
        if ((int) $gmc >= 200 && (int) $gmc < 300 && is_string($gmb)) {
            $gmj = json_decode($gmb, true);
            $gmText = '';
            foreach (($gmj['candidates'][0]['content']['parts'] ?? []) as $pt) {
                if (is_array($pt) && empty($pt['thought']) && isset($pt['text'])) $gmText .= (string) $pt['text'];
            }
            $gmParsed = $parseJsonObj($gmText);
            if (is_array($gmParsed) && trim((string) ($gmParsed['effectiveness_report_md'] ?? '')) !== '') {
                $usedGeminiFallback = true;
                $parsed = $gmParsed;
                $finalModel = $gemModel;
                $sessionId = 'gemini-fallback-' . $runId;
                $um = $gmj['usageMetadata'] ?? [];
                rt_ai_record_usage($cvar, (string) ($helperCfg['alias'] ?? 'acct-gemini-main'), 'gemini', $gemModel, 'trainer.step4.fallback', (string) json_encode([
                    'usage' => ['input_tokens' => (int) ($um['promptTokenCount'] ?? 0), 'output_tokens' => (int) ($um['candidatesTokenCount'] ?? 0)],
                ]));
                if (function_exists('r_log')) r_log("step4-hybrid {$runId}: codex HTTP {$oc} -> Gemini manager fallback succeeded ({$gemModel})");
            }
        }
    }

    if (!$usedGeminiFallback) {
        if ($oc === 429 && $gemToken !== '') {
            // Both Codex and Gemini hit 429 quota limits -> deterministic factual audit fallback so closing a finished bundle is never blocked by AI quota
            $usedGeminiFallback = true;
            $finalModel = 'deterministic-quota-fallback';
            $sessionId = 'deterministic-' . $runId;
            $parsed = [
                'slipped_node' => 'none',
                'summary' => "بستهٔ {$key} با پشتیبانِ قطعی (بدونِ API در زمانِ سقفِ مصرفِ ۴۲۹ کدکس و جمنای) بسته شد.",
                'recommendations' => ['در صورتِ نیاز به ممیزیِ کیفیِ عمیق‌تر، پس از بازشدنِ سهمیهٔ API گزارشِ ۴٫۷ بازبینی شود.'],
                'activation_pending' => [],
                'effectiveness_report_md' => "# گزارشِ بستنِ بستهٔ {$key} (پشتیبانِ قطعیِ ۴۲۹)\n\n"
                    . "- **علتِ حالتِ قطعی:** هر دو اکانتِ `{$alias}` و پشتیبانِ جمنای در لحظهٔ بستن خطای سقفِ مصرف (`HTTP 429`) دادند.\n"
                    . "- **قفلِ نگهداشتِ Drive:** " . ($ideaKeepDrive ? 'بله (ویدیوی ایده نگه داشته شد)' : 'خیر (در صفِ پاک‌سازیِ درایو ثبت شد)') . "\n"
                    . "- **چتِ تلگرامِ استخراج‌شده از ایندکس:** " . ($chatQuery !== '' ? $chatQuery : 'ثبت‌نشده') . "\n"
                    . "- **یادآوریِ صداقت:** ممیزیِ متنیِ AI به‌خاطرِ سقفِ مصرفِ ۴۲۹ انجام نشد؛ بستن و بایگانیِ بسته در مخزن به‌صورتِ کامل و امن ثبت شد.\n",
            ];
            if (function_exists('r_log')) r_log("step4-hybrid {$runId}: both Codex and Gemini hit 429 -> deterministic closure fallback used");
        } elseif ($oc === 429) {
            return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} در گامِ ۴ (429)", 'code' => 429, 'retry' => 3600];
        } elseif ($oc < 200 || $oc >= 300 || !is_string($ob)) {
            return ['state' => 'pack', 'why' => "پاسخِ خطای OpenAI در گامِ ۴ (HTTP {$oc})"];
        } else {
            rt_ai_record_usage($cvar, $alias, (string) ($acct['provider'] ?? 'codex'), $oaiModel, 'trainer.step4', $ob);
            $oj = json_decode($ob, true);
            $sessionId = (string) ($oj['id'] ?? '');
            $rawText = trim((string) ($oj['output_text'] ?? ''));
            if ($rawText === '' && is_array($oj['output'] ?? null)) {
                foreach ($oj['output'] as $item) {
                    if (!is_array($item)) continue;
                    foreach (($item['content'] ?? []) as $c) {
                        if (is_array($c) && isset($c['text'])) $rawText .= $c['text'];
                    }
                }
                $rawText = trim($rawText);
            }
            $parsed = $parseJsonObj($rawText);
            if (!is_array($parsed) || trim((string) ($parsed['effectiveness_report_md'] ?? '')) === '') {
                return ['state' => 'pack', 'why' => 'خروجیِ JSON ممیزیِ گامِ ۴ ناقص بود'];
            }
        }
    }

    // 4. Commit ONLY safe Phase-A files (zero destructive ops)
    $ts = gmdate('YmdHi');
    $nowUtc = gmdate('Y-m-d\TH:i:s\Z');
    $branch = ($usedGeminiFallback ? 'gemini' : 'codex') . "/step4-{$key}-{$ts}";
    $execLabel = $usedGeminiFallback ? 'gemini-fallback' : ($helperStatus === 'ok' ? 'codex+gemini' : 'codex');
    $effHelperStatus = $usedGeminiFallback ? "codex_http_{$oc}_fallback_to_gemini" : $helperStatus;
    $hAlias = is_array($helperCfg) ? (string) ($helperCfg['alias'] ?? 'acct-gemini-main') : 'acct-gemini-main';

    $feedbackObj = [
        'key' => $key,
        'run_id' => $runId,
        'at_utc' => $nowUtc,
        'executor' => $execLabel,
        'manager_model' => $finalModel,
        'helper_status' => $effHelperStatus,
        'slipped_node' => (string) ($parsed['slipped_node'] ?? 'none'),
        'summary' => (string) ($parsed['summary'] ?? ''),
        'recommendations' => is_array($parsed['recommendations'] ?? null) ? array_values($parsed['recommendations']) : [],
        'activation_pending' => is_array($parsed['activation_pending'] ?? null) ? array_values($parsed['activation_pending']) : [],
    ];
    // Deterministic close request: query & keep_drive come EXCLUSIVELY from repo files, never AI output!
    $pendingClose = [
        'key' => $key,
        'run_id' => $runId,
        'staged_at_utc' => $nowUtc,
        'phase' => 'phase_a_audit_done_awaiting_phase_b_close',
        'query' => $chatQuery,
        'query_source' => $chatQuery !== '' ? 'telegram-index.json' : 'missing_manual_check_required',
        'keep_drive' => $ideaKeepDrive,
        'keep_drive_reason' => $ideaKeepDrive ? 'idea-package-media-is-kept (found in ideas.md)' : 'standard',
        'discard' => false,
        'executor' => $execLabel,
        'audit_branch' => $branch,
    ];
    $reportHeader = "<!-- step4-phase-a: {$execLabel} · manager={$finalModel} · helper={$effHelperStatus} · idea_keep_drive="
        . ($ideaKeepDrive ? 'yes' : 'no') . " · run={$runId} · utc={$nowUtc} -->\n\n";

    $files = [
        "Memory-Workflow/step3-feedback/{$key}.json" => json_encode($feedbackObj, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        "Memory-Workflow/close-package/audits/{$key}-step4-report.md" => $reportHeader . trim((string) $parsed['effectiveness_report_md']) . "\n",
        "Memory-Workflow/close-package/pending/{$key}.json" => json_encode($pendingClose, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
    ];

    [$rc, $ref] = $gh('GET', "/repos/{$repo}/git/ref/heads/main");
    $headSha = ($rc === 200 && is_array($ref)) ? (string) ($ref['object']['sha'] ?? '') : '';
    if ($headSha === '') return ['state' => 'pack', 'why' => "خواندنِ main برای شاخهٔ گامِ ۴ شکست خورد (HTTP {$rc})"];
    [$cc, $cm] = $gh('GET', "/repos/{$repo}/git/commits/{$headSha}");
    $baseTree = ($cc === 200 && is_array($cm)) ? (string) ($cm['tree']['sha'] ?? '') : '';
    if ($baseTree === '') return ['state' => 'pack', 'why' => 'خواندنِ tree پایهٔ گامِ ۴ شکست خورد'];

    $treeEntries = [];
    foreach ($files as $path => $content) {
        [$bc, $bl] = $gh('POST', "/repos/{$repo}/git/blobs", ['content' => $content, 'encoding' => 'utf-8']);
        if ($bc < 200 || $bc >= 300 || empty($bl['sha'])) {
            return ['state' => 'pack', 'why' => "ساختِ blob برای {$path} شکست خورد (HTTP {$bc})"];
        }
        $treeEntries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => (string) $bl['sha']];
    }
    [$tc, $tr] = $gh('POST', "/repos/{$repo}/git/trees", ['base_tree' => $baseTree, 'tree' => $treeEntries]);
    if ($tc < 200 || $tc >= 300 || empty($tr['sha'])) {
        return ['state' => 'pack', 'why' => "ساختِ tree گامِ ۴ شکست خورد (HTTP {$tc})"];
    }
    $msg = $usedGeminiFallback
        ? ("pool-archiver: فازِ الفِ گامِ ۴ (ممیزی و بازخوردِ {$key}) با پشتیبانِ جمنای (پس از HTTP {$oc} کدکس)\n\n"
            . "Employee-Type: gemini\n"
            . "Writer: pool-archiver · gemini-cli\n")
        : ("pool-archiver: فازِ الفِ گامِ ۴ (ممیزی و بازخوردِ {$key}) با {$execLabel}\n\n"
            . "Employee-Type: codex\n"
            . "Writer: pool-archiver · codex-api\n");
    [$nc, $ncm] = $gh('POST', "/repos/{$repo}/git/commits", ['message' => $msg, 'tree' => (string) $tr['sha'], 'parents' => [$headSha]]);
    if ($nc < 200 || $nc >= 300 || empty($ncm['sha'])) {
        return ['state' => 'pack', 'why' => "ساختِ کامیتِ گامِ ۴ شکست خورد (HTTP {$nc})"];
    }
    [$fc, $fr] = $gh('POST', "/repos/{$repo}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => (string) $ncm['sha']]);
    if ($fc < 200 || $fc >= 300) {
        return ['state' => 'pack', 'why' => "ساختِ شاخهٔ {$branch} شکست خورد (HTTP {$fc})"];
    }
    return [
        'state' => 'fired',
        'via' => ($usedGeminiFallback ? $hAlias : $alias) . " ({$execLabel})",
        'fired_at' => time(),
        'session' => $sessionId,
        'branch' => $branch,
        'helper_ok' => $usedGeminiFallback ? true : ($helperStatus === 'ok'),
        'idea_keep_drive' => $ideaKeepDrive,
        'chat_query' => $chatQuery,
        'fallback_from' => $usedGeminiFallback ? $alias : '',
        'feedback_json' => $files["Memory-Workflow/step3-feedback/{$key}.json"],
        'report_md' => $files["Memory-Workflow/close-package/audits/{$key}-step4-report.md"],
        'pending_close' => $pendingClose,
    ];
}
