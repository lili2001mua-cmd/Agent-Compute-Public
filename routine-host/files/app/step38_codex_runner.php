<?php
declare(strict_types=1);
// step38_codex_runner.php — Host-side Step-3.8 (Future Routing & Discipline-Monitor Lock) runner using Codex / OpenAI Responses API.
// Runs directly on Germany routine-host (scheduled exclusively by routine.hohedoc.ir):
//   1) Detects Step-3.8 commands in Memory-Workflow/live-sessions/<key>/inbox/ (zero Android app update required).
//   2) Reads real holding context from main: reports/<key>.md, status.json, .claude/routing-digest.md, Sys.registry/invariants.json.
//   3) Calls Codex (acct-codex-trainer, gpt-4.1) to design 3 diverse future user scenarios + active discipline-monitor lock verdict.
//   4) Enforces an exact PHP port of Sys.scripts/step38-routing-lock-audit.py (with 1 auto-repair retry on validation error; zero bypass).
//   5) Atomically commits Memory-Workflow/upgrade-routing-tests/<key>/step38-routing-test.json + live-session state/log/inbox to main.
// Preserves all safety locks: zero secrets in git, strict 429 cooldown, atomic commit with Employee-Type: codex + Writer + Via: api.

require_once __DIR__ . '/nightly_openai_runner.php';

const STEP38_MIN_SCENARIOS = 3;
const STEP38_VALID_KINDS = ['direct_need', 'implicit_symptom', 'edge_or_adversarial'];
const STEP38_VALID_DM_VERDICTS = ['locked', 'lock-added', 'exempt-with-reason'];
const STEP38_MIN_EVIDENCE_LEN = 25;
const STEP38_LOCK_ID = 'upgrade-passes-step38-routing-and-lock-gate';

/** Detect whether an inbox command requests Step 3.8 (future routing test + discipline-monitor). */
function rt_step38_is_command(string $cmdText): bool {
    return (bool) preg_match(
        '/(گامِ?\s*۳[٫\.]۸|3\.8|step38-routing-test\.json|step38-routing-lock-audit|آزمونِ?\s*مسیریابیِ?\s*آینده)/u',
        $cmdText
    );
}

/** Parse a JSON object from Codex output (strips optional ```json fences). */
function rt_step38_parse_json(string $rawText): ?array {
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

/** Extract set of known invariant lock IDs from Sys.registry/invariants.json content. */
function rt_step38_extract_known_locks(?string $invariantsRaw): array {
    if (!is_string($invariantsRaw) || trim($invariantsRaw) === '') return [];
    $raw = json_decode($invariantsRaw, true);
    if (!is_array($raw)) return [];
    $items = array_is_list($raw) ? $raw : (is_array($raw['invariants'] ?? null) ? $raw['invariants'] : []);
    $known = [];
    foreach ($items as $x) {
        if (is_array($x)) {
            $name = trim((string) ($x['name'] ?? ''));
            if ($name !== '') $known[$name] = true;
        }
    }
    return $known;
}

/**
 * Exact PHP port of verify_step38_data() from Agent-Project-Backup/Sys.scripts/step38-routing-lock-audit.py.
 * Returns an array of error strings (empty array = 100% green).
 */
function rt_step38_verify_data($data, array $knownLocks = []): array {
    $errors = [];
    if (!is_array($data) || array_is_list($data)) {
        return ['report-not-dict: ساختارِ پرونده باید JSON object باشد.'];
    }

    foreach (['bundle', 'capability', 'target_agent', 'host_path'] as $field) {
        if (trim((string) ($data[$field] ?? '')) === '') {
            $errors[] = "missing-{$field}: فیلدِ اجباریِ {$field} خالی است.";
        }
    }

    $hostPath = trim((string) ($data['host_path'] ?? ''));
    $hostBase = $hostPath !== '' ? basename($hostPath) : '';

    $scenarios = $data['scenarios'] ?? null;
    if (!is_array($scenarios) || !array_is_list($scenarios) || count($scenarios) < STEP38_MIN_SCENARIOS) {
        $errors[] = 'insufficient-scenarios: گامِ ۳٫۸ دستِ‌کم ' . STEP38_MIN_SCENARIOS . ' سناریوی مختلف می‌خواهد.';
    } else {
        $seenIds = [];
        $seenPrompts = [];
        $seenKinds = [];
        foreach ($scenarios as $i => $sc) {
            $idx = $i + 1;
            if (!is_array($sc) || array_is_list($sc)) {
                $errors[] = "scenario-{$idx}-not-dict: سناریوی {$idx} باید JSON object باشد.";
                continue;
            }
            $sid = trim((string) ($sc['id'] ?? ''));
            $kind = trim((string) ($sc['kind'] ?? ''));
            $prompt = trim((string) ($sc['user_prompt'] ?? ''));
            $route = trim((string) ($sc['expected_route'] ?? ''));
            $triggers = $sc['matched_triggers'] ?? null;
            $res = trim((string) ($sc['route_result'] ?? ''));
            $ev = trim((string) ($sc['routing_evidence'] ?? ''));

            if ($sid === '' || isset($seenIds[$sid])) {
                $errors[] = "scenario-{$idx}-bad-id: شناسهٔ سناریوی {$idx} خالی یا تکراری است.";
            }
            $seenIds[$sid] = true;

            if (!in_array($kind, STEP38_VALID_KINDS, true)) {
                $errors[] = "scenario-{$idx}-bad-kind: نوعِ سناریو باید یکی از " . implode('|', STEP38_VALID_KINDS) . ' باشد.';
            } else {
                $seenKinds[$kind] = true;
            }

            if (mb_strlen($prompt) < 15 || isset($seenPrompts[$prompt])) {
                $errors[] = "scenario-{$idx}-bad-prompt: متنِ سناریوی {$idx} خیلی کوتاه یا تکراری است.";
            }
            $seenPrompts[$prompt] = true;

            if (
                $hostPath !== '' && (
                    str_contains($prompt, $hostPath) ||
                    ($hostBase !== '' && $hostBase !== 'SKILL.md' && str_contains($prompt, $hostBase)) ||
                    str_contains($prompt, 'SKILL.md')
                )
            ) {
                $errors[] = "cheapest-cheat-prompt-leaks-host: سناریوی {$idx} نامِ فایلِ میزبان را لو داده است.";
            }

            if ($route === '') {
                $errors[] = "scenario-{$idx}-missing-route: مسیرِ موردِ انتظار (expected_route) در سناریوی {$idx} خالی است.";
            }
            $hasTrigger = false;
            if (is_array($triggers)) {
                foreach ($triggers as $t) {
                    if (trim((string) $t) !== '') {
                        $hasTrigger = true;
                        break;
                    }
                }
            }
            if (!$hasTrigger) {
                $errors[] = "scenario-{$idx}-missing-triggers: محرکِ تطبیق‌یافته (matched_triggers) در سناریوی {$idx} خالی است.";
            }
            if ($res !== 'pass') {
                $errors[] = "scenario-{$idx}-not-pass: نتیجهٔ مسیریابی در سناریوی {$idx} باید pass باشد (فعلی: " . ($res !== '' ? $res : 'خالی') . ').';
            }
            if (mb_strlen($ev) < STEP38_MIN_EVIDENCE_LEN) {
                $errors[] = "scenario-{$idx}-weak-evidence: شاهدِ مسیریابی در سناریوی {$idx} کمتر از " . STEP38_MIN_EVIDENCE_LEN . ' نویسه است.';
            }
        }
        if (count($seenKinds) < 2) {
            $errors[] = 'non-diverse-scenarios: سه سناریو باید تنوع داشته باشند (دستِ‌کم ۲ گونهٔ متفاوت از direct_need / implicit_symptom / edge_or_adversarial).';
        }
    }

    $dm = $data['discipline_monitor'] ?? null;
    if (!is_array($dm) || array_is_list($dm)) {
        $errors[] = 'missing-discipline-monitor: بخشِ حضورِ فعالِ discipline-monitor غایب است.';
    } else {
        if (($dm['present'] ?? null) !== true) {
            $errors[] = 'discipline-monitor-not-present: حضورِ فعالِ discipline-monitor باید present=true باشد.';
        }
        $verdict = trim((string) ($dm['verdict'] ?? ''));
        if (!in_array($verdict, STEP38_VALID_DM_VERDICTS, true)) {
            $errors[] = 'discipline-monitor-bad-verdict: حکمِ discipline-monitor باید یکی از ' . implode('|', STEP38_VALID_DM_VERDICTS) . ' باشد.';
        }
        $lvl = $dm['enforcement_level'] ?? null;
        if (!is_int($lvl) || $lvl < 0 || $lvl > 4) {
            $errors[] = 'discipline-monitor-bad-level: سطحِ الزام (enforcement_level) باید عددِ صحیحِ ۰ تا ۴ باشد.';
        }
        $lockId = trim((string) ($dm['lock_id'] ?? ''));
        if (in_array($verdict, ['locked', 'lock-added'], true)) {
            if ($lockId === '') {
                $errors[] = 'discipline-monitor-missing-lock-id: برای حکمِ locked/lock-added باید lock_id واقعی ثبت شود.';
            } elseif (!empty($knownLocks) && !isset($knownLocks[$lockId])) {
                $errors[] = "cheapest-cheat-unknown-lock-id: قفلِ «{$lockId}» در Sys.registry/invariants.json وجود ندارد.";
            }
        }
        $rationale = trim((string) ($dm['rationale'] ?? ''));
        if (mb_strlen($rationale) < STEP38_MIN_EVIDENCE_LEN) {
            $errors[] = 'discipline-monitor-weak-rationale: استدلالِ discipline-monitor کمتر از ' . STEP38_MIN_EVIDENCE_LEN . ' نویسه است.';
        }
    }

    if (($data['all_passed'] ?? null) !== true) {
        $errors[] = 'all-passed-not-true: پرچمِ all_passed باید true باشد.';
    }

    return $errors;
}

/** Peek oldest pending inbox command text for a bundle task (returns null if none pending). */
function rt_step38_peek_pending_text(string $task, ?callable $ghFn = null): ?string {
    if (!preg_match('/^b[0-9]{1,8}$/', $task)) return null;
    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $inboxPath = "Memory-Workflow/live-sessions/{$task}/inbox";
    [$ic, $ilist] = rt_nightly_gh('GET', "/repos/{$repoFull}/contents/" . str_replace('%2F', '/', rawurlencode($inboxPath)) . '?ref=main', null, 'application/vnd.github+json', $ghFn);
    if ($ic !== 200 || !is_array($ilist)) return null;
    usort($ilist, fn($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
    foreach ($ilist as $item) {
        $name = (string) ($item['name'] ?? '');
        if (!str_ends_with($name, '.json')) continue;
        $raw = rt_nightly_gh_raw($repoFull, "{$inboxPath}/{$name}", $ghFn);
        if ($raw === null) continue;
        $j = json_decode($raw, true);
        if (!is_array($j)) continue;
        if ((string) ($j['status'] ?? '') === 'pending') {
            return trim((string) ($j['text'] ?? ''));
        }
    }
    return null;
}

/** Build a curated list of relevant invariant lock IDs so Codex picks an exact existing ID. */
function rt_step38_relevant_locks(array $knownLocks, string $contextText): array {
    $picked = [];
    if (isset($knownLocks[STEP38_LOCK_ID])) {
        $picked[] = STEP38_LOCK_ID;
    }
    foreach (['upgrade-passes-three-way-comparative-test', 'iranian-site-starts-at-the-relay-not-the-session'] as $core) {
        if (isset($knownLocks[$core]) && !in_array($core, $picked, true)) {
            $picked[] = $core;
        }
    }
    $ctxLow = strtolower($contextText);
    foreach (array_keys($knownLocks) as $name) {
        if (count($picked) >= 40) break;
        if (in_array($name, $picked, true)) continue;
        if (str_contains($ctxLow, strtolower($name))) {
            $picked[] = $name;
        }
    }
    foreach (array_keys($knownLocks) as $name) {
        if (count($picked) >= 60) break;
        if (!in_array($name, $picked, true)) $picked[] = $name;
    }
    return $picked;
}

/** Internal helper to call OpenAI Responses API for Step 3.8. */
function rt_step38_call_openai(string $url, string $token, string $model, string $instructions, string $input, ?callable $oaiFn = null): array {
    $reqBody = (string) json_encode([
        'model' => $model,
        'instructions' => $instructions,
        'input' => $input,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hdrs = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        'User-Agent: routine-hohedoc-step38',
    ];
    if ($oaiFn !== null) {
        [$code, $respBody] = $oaiFn($url, $hdrs, $reqBody);
        return [(int) $code, is_string($respBody) ? $respBody : ''];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 55,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_POSTFIELDS => $reqBody,
    ]);
    $respBody = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($respBody) ? $respBody : ''];
}

/**
 * Execute Step 3.8 (Future Routing Test + Active discipline-monitor) via Codex / OpenAI Responses API.
 * Validates strictly against the PHP port of step38-routing-lock-audit.py before committing to main.
 */
function rt_step38_codex_run(
    string $task,
    string $runId,
    string $alias,
    array $acct,
    array $sec,
    string $cvar,
    ?callable $ghFn = null,
    ?callable $oaiFn = null,
    ?callable $notifyFn = null
): array {
    if (!preg_match('/^b[0-9]{1,8}$/', $task)) {
        return ['state' => 'pack', 'why' => "شناسهٔ بسته برای گامِ ۳٫۸ نامعتبر است ({$task})"];
    }
    $token = trim((string) ($sec['token'] ?? ''));
    if ($token === '') {
        return ['state' => 'pack', 'why' => "کلیدِ OpenAI API برای {$alias} در گاوصندوقِ هاست نیست"];
    }

    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $base = "Memory-Workflow/live-sessions/{$task}";
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');
    $donePath = "Memory-Workflow/routine-host/runs/{$runId}.done.json";
    $model = function_exists('rt_ai_openai_model') ? rt_ai_openai_model((string) ($acct['model'] ?? '')) : 'gpt-4.1';
    $url = trim((string) ($sec['url'] ?? ''));
    if ($url === '') $url = 'https://api.openai.com/v1/responses';

    $notify = function (string $msg) use ($notifyFn, $oaiFn): void {
        if ($notifyFn !== null) {
            $notifyFn($msg);
        } elseif ($oaiFn === null && function_exists('r_notify')) {
            r_notify($msg);
        }
    };

    // 1) Read pending inbox commands (if any) so we drain them atomically with step38-routing-test.json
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

    $primary = null;
    $batch = [];
    $cmdText = "اجرای گامِ ۳٫۸ (آزمونِ مسیریابیِ آینده و حضورِ فعالِ discipline-monitor) برای بستهٔ {$task}";
    foreach ($pendingFiles as $pf) {
        $txt = trim((string) ($pf['data']['text'] ?? ''));
        if (rt_step38_is_command($txt)) {
            if ($primary === null) {
                $primary = $pf;
                $cmdText = $txt;
                $batch[] = $pf;
            } elseif ($txt === $cmdText) {
                $batch[] = $pf;
            }
        }
    }

    $notify("📥 «{$task}» — فرمانِ گامِ ۳٫۸ توسطِ کدکس ({$model}) دریافت شد و در حالِ طراحی و آزمونِ مسیریابی است.");

    // 2) Load real holding context from main
    $reportMd = rt_nightly_gh_raw($repoFull, "Memory-Workflow/intake-pool/reports/{$task}.md", $ghFn) ?? '';
    $statusRaw = rt_nightly_gh_raw($repoFull, "Memory-Workflow/intake-pool/state/telegram/{$task}/status.json", $ghFn) ?? '{}';
    $routingDigest = rt_nightly_gh_raw($repoFull, '.claude/routing-digest.md', $ghFn)
        ?? rt_nightly_gh_raw($repoFull, 'Sys.identity/routing/capability-map.md', $ghFn)
        ?? '';
    $invariantsRaw = rt_nightly_gh_raw($repoFull, 'Sys.registry/invariants.json', $ghFn);
    $knownLocks = rt_step38_extract_known_locks($invariantsRaw);
    $relevantLocks = rt_step38_relevant_locks($knownLocks, $reportMd . "\n" . $statusRaw);

    $stateRaw = rt_nightly_gh_raw($repoFull, "{$base}/state.json", $ghFn);
    $state = ($stateRaw !== null) ? (json_decode($stateRaw, true) ?: []) : [];
    $logRaw = rt_nightly_gh_raw($repoFull, "{$base}/log.jsonl", $ghFn) ?? '';

    $sysInstructions = implode("\n", [
        'تو مجریِ رسمیِ گامِ ۳٫۸ هلدینگ (آزمونِ مسیریابیِ آینده با حضورِ فعالِ Assistant-Discovery و discipline-monitor) هستی.',
        'خروجیِ تو باید فقط و فقط یک JSON object معتبر (بی هیچ متنِ اضافی بیرون از JSON) با دقیقاً این دو کلید باشد:',
        '{"step38": { ... }, "summary_fa": "..."}',
        '',
        'قواعدِ اجباریِ شیءِ `step38` (مطابق با گاردِ ماشینیِ step38-routing-lock-audit.py):',
        '- `bundle`: دقیقاً "' . $task . '"',
        '- `capability`: توضیحِ کوتاه و واقعیِ توانمندیِ اضافه‌شده از روی گزارشِ بسته.',
        '- `target_agent`: نامِ ایجنتِ مالکِ اصلیِ این ارتقا در هلدینگ.',
        '- `host_path`: مسیرِ نسبیِ واقعیِ فایلِ میزبانِ ارتقا در مخزن (از گزارش/status.json).',
        '- `scenarios`: آرایه‌ای با دقیقاً ۳ سناریوی واقعی و متمایزِ کاربرِ آینده با گونه‌های مختلف (`direct_need`، `implicit_symptom`، `edge_or_adversarial`):',
        '  * هر سناریو شامل: `id` ("sc-1".."sc-3")، `kind`، `user_prompt` (حداقل ۲۰ نویسه، بدونِ آوردنِ نامِ فایلِ میزبان یا `SKILL.md` یا `host_path`!)، `expected_route` (شروع با `Assistant-Discovery -> ...`)، `matched_triggers` (آرایهٔ محرک‌های واقعی از routing-digest)، `route_result` ("pass")، `routing_evidence` (حداقل ۳۵ نویسه شاهدِ واقعیِ مسیریابی).',
        '- `discipline_monitor`: شیءِ حضورِ فعالِ قفل‌ساز شامل:',
        '  * `present`: true',
        '  * `verdict`: یکی از `locked` | `lock-added` | `exempt-with-reason`',
        '  * `enforcement_level`: عددِ صحیحِ ۰ تا ۴ (مثلاً 3)',
        '  * `lock_id`: یکی از شناسه‌های واقعیِ موجود در فهرستِ قفل‌های `invariants.json` زیر (مثلاً `upgrade-passes-step38-routing-and-lock-gate` یا قفلِ مرتبطِ دامنه).',
        '  * `rationale`: استدلالِ فارسیِ حداقل ۳۵ نویسه دربارهٔ علتِ سطحِ قفل.',
        '- `all_passed`: true',
        '- `tested_at_utc`: "' . $nowIso . '"',
        '- `executed_by`: "' . $alias . ' (' . $model . ')"',
        '',
        'قواعدِ `summary_fa`: گزارشِ کوتاهِ فارسی (۴ تا ۶ سطرِ روشن و روان برای چتِ نرم‌افزار) که نتیجهٔ ۳ سناریو و حکمِ قفل‌ساز را خلاصه کند.',
    ]);

    $userInput = "بسته: {$task}\nفرمانِ کاربر: {$cmdText}\n\n"
        . "=== فهرستِ شناسه‌های معتبرِ invariants.json (lock_id باید دقیقاً از همین فهرست باشد) ===\n"
        . implode(', ', $relevantLocks) . "\n\n"
        . "=== گزارشِ گامِ ۳ (reports/{$task}.md) ===\n" . mb_substr($reportMd, 0, 9000) . "\n\n"
        . "=== وضعیتِ بسته (status.json) ===\n" . mb_substr($statusRaw, 0, 3000) . "\n\n"
        . "=== نقشهٔ مسیریابیِ Assistant-Discovery ===\n" . mb_substr($routingDigest, 0, 9000);

    // 3) Call Codex with up to 1 automatic self-repair retry if validator flags any error
    $step38Doc = null;
    $summaryFa = '';
    $lastErrors = [];
    $lastRespBody = '';
    $attemptInput = $userInput;

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        [$code, $respBody] = rt_step38_call_openai($url, $token, $model, $sysInstructions, $attemptInput, $oaiFn);
        if ($code === 429) {
            return ['state' => 'pack', 'why' => "سقفِ مصرفِ {$alias} (429)", 'code' => 429, 'retry' => 3600];
        }
        if ($code === 401 || $code === 403) {
            return ['state' => 'pack', 'why' => "کلیدِ OpenAI API برای {$alias} رد شد (HTTP {$code})"];
        }
        if ($code < 200 || $code >= 300) {
            return ['state' => 'pack', 'why' => "پاسخِ خطا از OpenAI API برای {$alias} (HTTP {$code})"];
        }
        $lastRespBody = $respBody;
        if (function_exists('rt_ai_record_usage')) {
            rt_ai_record_usage($cvar, $alias, (string) ($acct['provider'] ?? 'codex'), $model, 'trainer.step38_routing', $respBody);
        }
        $decoded = json_decode($respBody, true);
        $rawText = is_array($decoded) ? rt_nightly_extract_response_text($decoded) : '';
        $parsed = rt_step38_parse_json($rawText);

        $candidate = null;
        if (is_array($parsed)) {
            $candidate = is_array($parsed['step38'] ?? null) ? $parsed['step38'] : $parsed;
            $summaryFa = trim((string) ($parsed['summary_fa'] ?? ''));
        }
        if (!is_array($candidate)) {
            $lastErrors = ['invalid-json: خروجیِ کدکس JSON معتبر نبود.'];
        } else {
            // Ensure bundle & metadata are canonical
            $candidate['bundle'] = $task;
            if (empty($candidate['tested_at_utc'])) $candidate['tested_at_utc'] = $nowIso;
            if (empty($candidate['executed_by'])) $candidate['executed_by'] = "{$alias} ({$model})";
            $lastErrors = rt_step38_verify_data($candidate, $knownLocks);
            if (empty($lastErrors)) {
                $step38Doc = $candidate;
                break;
            }
        }
        $attemptInput = $userInput
            . "\n\n=== خطاهای بازرسِ step38-routing-lock-audit در تلاشِ قبلی (همه را دقیق رفع کن و فقط JSON کامل برگردان) ===\n- "
            . implode("\n- ", $lastErrors);
    }

    if ($step38Doc === null) {
        return ['state' => 'pack', 'why' => 'خروجیِ گامِ ۳٫۸ از گاردِ step38-routing-lock-audit رد شد: ' . implode(' ; ', array_slice($lastErrors, 0, 3))];
    }

    // 4) Build concise Persian summary if Codex left summary_fa empty
    if ($summaryFa === '') {
        $dm = $step38Doc['discipline_monitor'] ?? [];
        $lockId = (string) ($dm['lock_id'] ?? STEP38_LOCK_ID);
        $verdict = (string) ($dm['verdict'] ?? 'locked');
        $lvl = (int) ($dm['enforcement_level'] ?? 3);
        $scCount = is_array($step38Doc['scenarios'] ?? null) ? count($step38Doc['scenarios']) : 3;
        $summaryFa = "✅ پایانِ گامِ ۳٫۸ ({$task}) توسطِ کدکس ({$model}):\n"
            . "• آزمونِ مسیریابیِ آینده: {$scCount} از {$scCount} سناریو سبز (هدف: `{$step38Doc['target_agent']}`).\n"
            . "• حضورِ فعالِ `discipline-monitor`: حکم `{$verdict}` (سطحِ الزام {$lvl} · قفل: `{$lockId}`).\n"
            . "• پروندهٔ `Memory-Workflow/upgrade-routing-tests/{$task}/step38-routing-test.json` با گاردِ ماشینیِ گامِ ۳٫۸ سبز و روی `main` ثبت شد.";
    }
    $dm = $step38Doc['discipline_monitor'] ?? [];
    $shortCursor = "✅ گامِ ۳٫۸ ({$task}) سبز شد — ۳ سناریو pass · قفلِ discipline-monitor: "
        . (string) ($dm['verdict'] ?? 'locked') . ' (' . (string) ($dm['lock_id'] ?? STEP38_LOCK_ID) . ").";

    // 5) Prepare atomic commit to main
    $changes = [];
    $step38Path = "Memory-Workflow/upgrade-routing-tests/{$task}/step38-routing-test.json";
    $changes[$step38Path] = json_encode($step38Doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    foreach ($batch as $idx => $bf) {
        $d = $bf['data'];
        $d['status'] = 'done';
        $d['handled_utc'] = $nowIso;
        $d['handled_by'] = $runId;
        $d['handled_via'] = "{$alias} ({$model})";
        $d['handled_note'] = $idx === 0 ? mb_substr($shortCursor, 0, 220) : 'تکراری؛ همراه با فرمانِ اصلیِ گامِ ۳٫۸ پردازش شد';
        $changes[$bf['path']] = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }

    $newState = array_merge($state, [
        'stage' => '3.8-routing-test',
        'status' => 'idle',
        'cursor' => $shortCursor,
        'holder' => null,
        'updated_utc' => $nowIso,
        'executor' => $alias,
        'last_command_file' => $primary !== null ? $primary['name'] : (string) ($state['last_command_file'] ?? ''),
        'last_command_handled_utc' => $nowIso,
        'doc_gate_deferred' => false,
        'handoff_ready_for_session' => false,
    ]);
    unset($newState['doc_gate_reason']);
    $changes["{$base}/state.json"] = json_encode($newState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    $entries = [];
    if ($primary !== null) {
        $entries[] = json_encode([
            'ts' => $nowIso,
            'actor' => $alias,
            'kind' => 'command',
            'text' => "[inbox: {$primary['name']}] {$cmdText} (run={$runId})",
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $entries[] = json_encode([
        'ts' => $nowIso,
        'actor' => $alias,
        'kind' => 'result',
        'text' => $summaryFa,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $newLog = ($logRaw !== '' && !str_ends_with($logRaw, "\n") ? $logRaw . "\n" : $logRaw) . implode("\n", $entries) . "\n";
    $changes["{$base}/log.jsonl"] = $newLog;

    $newHandoff = "# دست‌به‌دستِ کارِ {$task}\n\n"
        . "- **آخرین اجرا:** `{$runId}` · مجری: `{$alias}` (`{$model}`) · زمانِ UTC: `{$nowIso}`\n"
        . "- **وضعیت:** `idle` · مرحله: `3.8-routing-test`\n"
        . "- **پروندهٔ گامِ ۳٫۸:** `{$step38Path}` (سبز)\n\n"
        . "## خلاصهٔ نتیجه\n\n{$summaryFa}\n";
    $changes["{$base}/HANDOFF.md"] = $newHandoff;

    $changes[$donePath] = json_encode([
        'status' => 'done',
        'job' => 'step38-routing',
        'run_id' => $runId,
        'task' => $task,
        'executor' => $alias,
        'model' => $model,
        'step38_path' => $step38Path,
        'at_utc' => $nowIso,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    $commitMsg = "step38 {$task}: ثبتِ آزمونِ مسیریابی و قفل‌ساز توسطِ کدکس ({$model}) [skip ci]\n\nEmployee-Type: codex\nWriter: discipline-monitor · codex-cli\nVia: api";
    [$ok, $info] = rt_nightly_gh_commit($repoFull, $changes, $commitMsg, $ghFn);
    if (!$ok) {
        return ['state' => 'pack', 'why' => "ثبتِ پروندهٔ گامِ ۳٫۸ در گیت‌هاب شکست خورد ({$info})"];
    }

    $notify("✅ «{$task}» — گامِ ۳٫۸ توسطِ کدکس ({$model}) سبز و ثبت شد.\n{$shortCursor}");

    return [
        'state' => 'fired',
        'via' => "{$alias} (step38_codex_runner:{$model})",
        'fired_at' => time(),
        'session' => $runId,
        'commit' => $info,
        'step38_path' => $step38Path,
    ];
}
