<?php
// «فرمانِ مستقیم به سشن» of the My-Control-Project app (ارکستر github-backed-session-ledger).
// control.hohedoc.ir writes the command into the bundle's live-session inbox on GitHub (op=session-command),
// then drops a request file in its own var/sc-req/ (signed by the phone). This cron (same hosting user, so it
// can read the sibling folder) fires the account's dispatcher with job=session-command run=sc-<task>-<yyyymmddhhmm>;
// the dispatcher runs Memory-Routine-Runbook/session-command.md, which reads the inbox, moves one step, and checkpoints.
// One request per tick; the same safety as the clock: armed + supported country + healthy key; 429 never rotates.
require_once __DIR__ . '/dispatch.php';

if (!function_exists('f_control_var')) {
    function f_control_var(): string {
        $parent = dirname((string) realpath(R_ROOT));
        $prefer = str_contains((string) realpath(R_ROOT), 'hohe1.ir')
            ? ['control.hohe1.ir', 'control.hohedoc.ir']
            : ['control.hohedoc.ir', 'control.hohe1.ir'];
        foreach ($prefer as $d) {
            if (is_dir($parent . '/' . $d . '/var')) return $parent . '/' . $d . '/var';
        }
        return $parent . '/control.hohedoc.ir/var';
    }
}

function sc_state(array $s): void {
    $f = f_control_var() . '/sc-fire-state.json';
    $all = @json_decode((string) @file_get_contents($f), true) ?: [];
    $all[$s['task']] = $s;
    @file_put_contents($f . '.tmp', json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($f . '.tmp', 0600);
    @rename($f . '.tmp', $f);
}

// ⛔ آزمونِ ۱۴۰۵-۰۸-۱۹ (ردیف: session-command-request-lost-on-coalesce): تا امروز هر نوبت فقط درخواستِ اول را برمی‌داشت
//    و فایلِ درخواستی را که در پنجرهٔ ۵ دقیقه‌ای «ادغام» می‌شد پیش از تصمیم پاک می‌کرد؛ رانبوک هم در هر اجرا فقط
//    قدیمی‌ترین فرمانِ pending را برمی‌دارد ⇒ فرمانِ دوم برای همیشه pending می‌ماند. حالا هر نوبت تا سه کارِ جدا
//    شلیک می‌شود و درخواستِ ادغام‌شده سرِ جایش می‌ماند تا بعد از پنجره شلیک شود.
function r_session_command_fire(): void {
    $reqs = glob(f_control_var() . '/sc-req/*.json') ?: [];
    if (!$reqs) return;
    sort($reqs);
    $done = [];
    foreach ($reqs as $file) {
        if (count($done) >= 3) break;                       // سقفِ هر نوبت: سه شلیک، تا اکانت سیل نخورد
        $q = json_decode((string) @file_get_contents($file), true) ?: [];
        $task = (string) ($q['task'] ?? '');
        if (isset($done[$task])) { @unlink($file); continue; }   // همان کار در همین نوبت شلیک شد؛ سشن کلِ inbox را می‌خواند
        $done[$task] = 1;
        if (!r_session_command_fire_one($file, $task)) break;    // خطای اکانت/کلید ⇒ این نوبت بس است
    }
}

/** Detect whether an inbox command requests Step 4 (close-package / archive-bundle / پاک‌کردن و بستن). */
function sc_is_step4_command(string $cmdText): bool {
    if (function_exists('rt_step38_is_command') && rt_step38_is_command($cmdText)) return false;
    return (bool) preg_match('/(گامِ?\s*(?:۴|4)\b|پاک‌کردن و بستن|close-package|archive-bundle)/u', $cmdText);
}

/** After trainer.step4 (Phase A) succeeds, mark Step 4 inbox command(s) done, update state.json/log.jsonl, and return true if more pending commands remain. */
function sc_finalize_step4_inbox(string $task, string $runId, array $aiRes): bool {
    if (!is_file(__DIR__ . '/nightly_openai_runner.php')) return false;
    require_once __DIR__ . '/nightly_openai_runner.php';
    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $base = "Memory-Workflow/live-sessions/{$task}";
    $inboxPath = "{$base}/inbox";
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    [$ic, $ilist] = rt_nightly_gh('GET', "/repos/{$repoFull}/contents/" . str_replace('%2F', '/', rawurlencode($inboxPath)) . '?ref=main', null, 'application/vnd.github+json');
    $pendingFiles = [];
    if ($ic === 200 && is_array($ilist)) {
        usort($ilist, fn($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        foreach ($ilist as $item) {
            $name = (string) ($item['name'] ?? '');
            if (!str_ends_with($name, '.json')) continue;
            $raw = rt_nightly_gh_raw($repoFull, "{$inboxPath}/{$name}");
            if ($raw === null) continue;
            $j = json_decode($raw, true);
            if (!is_array($j) || (string) ($j['status'] ?? '') !== 'pending') continue;
            $pendingFiles[] = ['name' => $name, 'path' => "{$inboxPath}/{$name}", 'data' => $j];
        }
    }
    $batch = [];
    $primary = null;
    foreach ($pendingFiles as $pf) {
        $txt = trim((string) ($pf['data']['text'] ?? ''));
        if (sc_is_step4_command($txt)) {
            if ($primary === null) $primary = $pf;
            $batch[] = $pf;
        }
    }
    $branch = (string) ($aiRes['branch'] ?? '');
    $via = (string) ($aiRes['via'] ?? 'trainer.step4');
    $keepDrive = !empty($aiRes['idea_keep_drive']) ? 'بله (قفلِ ایده)' : 'خیر';
    $summaryFa = "✅ فازِ الفِ گامِ ۴ ({$task}) با موفقیت روی شاخهٔ `{$branch}` آماده شد (مجری: {$via}):\n"
        . "• بازخوردِ گامِ ۳ (`step3-feedback/{$task}.json`)، گزارشِ اثربخشی و درخواستِ بستن (`close-package/pending/{$task}.json`) ثبت شد.\n"
        . "• نگهداشتِ فایلِ درایو: {$keepDrive} · هیچ حذفِ مخربی روی سرور انجام نشد (آمادهٔ فازِ ب برای بستنِ نهایی).";
    $shortCursor = "✅ فازِ الفِ گامِ ۴ ({$task}) آماده شد — شاخه: {$branch}";

    $stateRaw = rt_nightly_gh_raw($repoFull, "{$base}/state.json");
    $state = ($stateRaw !== null) ? (json_decode($stateRaw, true) ?: []) : [];
    $logRaw = rt_nightly_gh_raw($repoFull, "{$base}/log.jsonl") ?? '';

    $changes = [];
    foreach ($batch as $idx => $bf) {
        $d = $bf['data'];
        $d['status'] = 'done';
        $d['handled_utc'] = $nowIso;
        $d['handled_by'] = $runId;
        $d['handled_via'] = $via;
        $d['handled_note'] = $idx === 0 ? mb_substr($shortCursor, 0, 220) : 'تکراری؛ همراه با فرمانِ اصلیِ گامِ ۴ پردازش شد';
        $changes[$bf['path']] = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }
    $newState = array_merge($state, [
        'stage' => '4-close-phase-a',
        'status' => 'idle',
        'cursor' => $shortCursor,
        'holder' => null,
        'updated_utc' => $nowIso,
        'executor' => $via,
        'last_command_file' => $primary !== null ? $primary['name'] : (string) ($state['last_command_file'] ?? ''),
        'last_command_handled_utc' => $nowIso,
        'doc_gate_deferred' => false,
        'handoff_ready_for_session' => false,
    ]);
    $changes["{$base}/state.json"] = json_encode($newState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    $entries = [];
    if ($primary !== null) {
        $entries[] = json_encode(['ts' => $nowIso, 'actor' => $via, 'kind' => 'command', 'text' => "[inbox: {$primary['name']}] " . trim((string) ($primary['data']['text'] ?? '')) . " (run={$runId})"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $entries[] = json_encode(['ts' => $nowIso, 'actor' => $via, 'kind' => 'result', 'text' => $summaryFa], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $changes["{$base}/log.jsonl"] = ($logRaw !== '' && !str_ends_with($logRaw, "\n") ? $logRaw . "\n" : $logRaw) . implode("\n", $entries) . "\n";

    $emp = str_contains($via, 'gemini') ? 'Employee-Type: gemini' : 'Employee-Type: codex';
    $commitMsg = "live-session {$task}: ثبتِ نتیجهٔ فازِ الفِ گامِ ۴ ({$branch}) [skip ci]\n\n{$emp}\nVia: api";
    rt_nightly_gh_commit($repoFull, $changes, $commitMsg);
    if (function_exists('r_notify')) {
        r_notify($summaryFa);
    }
    return count($pendingFiles) > count($batch);
}

/** یک درخواست؛ false یعنی شلیک به‌خاطرِ اکانت/کلید/مسلح‌نبودن شکست خورد و بقیهٔ نوبت هم بی‌فایده است. */
function r_session_command_fire_one(string $file, string $task): bool {
    if (!preg_match('/^(b[0-9]{1,8}|t-[a-z0-9-]{1,40})$/', $task)) { @unlink($file); return true; }
    $d = new DateTime('now', new DateTimeZone('Asia/Tehran'));
    $runId = 'sc-' . $task . '-' . $d->format('YmdHi');
    $base = ['task' => $task, 'run' => $runId, 'at' => time()];
    // Async sessions (Claude) take several minutes to drain the inbox (300s window);
    // synchronous on-host runners finish in seconds, so a 10s window allows rapid follow-ups (<1 min).
    $fs = @json_decode((string) @file_get_contents(f_control_var() . '/sc-fire-state.json'), true) ?: [];
    $prevVia = (string) ($fs[$task]['via'] ?? '');
    $isFastPrev = str_contains($prevVia, 'gemini_session_runner') || str_contains($prevVia, 'step38_codex_runner') || str_contains($prevVia, 'step4') || str_contains($prevVia, 'gemini-fallback');
    $coalesceSec = $isFastPrev ? 10 : 300;
    if (($fs[$task]['state'] ?? '') === 'fired' && time() - (int) ($fs[$task]['at'] ?? 0) < $coalesceSec) { return true; }
    $q = json_decode((string) @file_get_contents($file), true) ?: [];
    if ((int) ($q['next_try_at'] ?? 0) > time()) { return true; }
    $attempts = (int) ($q['attempts'] ?? 0);
    if ($attempts >= 3) { @unlink($file); return true; }
    // Crash-proof pre-lock: bump attempts and cool down 90s BEFORE firing so a fatal error or timeout can never spam every 10s
    $q['attempts'] = $attempts + 1;
    $q['next_try_at'] = time() + 90;
    @file_put_contents($file . '.tmp', json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @rename($file . '.tmp', $file);
    if (!r_armed() || !r_country_ok()) { @unlink($file); sc_state($base + ['state' => 'failed', 'error' => !r_armed() ? 'firing is not armed' : 'host country not confirmed']); return false; }
    $jobs = r_jobs()['jobs'] ?? [];
    $job = null; foreach ($jobs as $j) if (($j['id'] ?? '') === 'session-command') $job = $j;
    if (!$job) { @unlink($file); sc_state($base + ['state' => 'failed', 'error' => 'session-command missing from jobs.json']); return false; }
    $runbook = (string) ($job['runbook'] ?? 'Memory-Routine-Runbook/session-relay.md');
    if (is_file(__DIR__ . '/ai-dispatch.php')) {
        require_once __DIR__ . '/ai-dispatch.php';
        $isStep38 = false;
        $isStep4 = false;
        if (preg_match('/^b[0-9]{1,8}$/', $task) && is_file(__DIR__ . '/step38_codex_runner.php')) {
            require_once __DIR__ . '/step38_codex_runner.php';
            if (function_exists('rt_step38_peek_pending_text')) {
                $pendingTxt = rt_step38_peek_pending_text($task);
                if (is_string($pendingTxt) && $pendingTxt !== '') {
                    if (function_exists('rt_step38_is_command') && rt_step38_is_command($pendingTxt)) {
                        $isStep38 = true;
                    } elseif (sc_is_step4_command($pendingTxt)) {
                        $isStep4 = true;
                    }
                }
            }
        }
        try {
            if ($isStep38) {
                $step38Payload = [
                    'task' => $task,
                    'key' => $task,
                    'runbook' => $runbook,
                    'instruction' => "گامِ ۳٫۸ (آزمونِ مسیریابیِ آینده و حضورِ فعالِ discipline-monitor) را برای بستهٔ {$task} اجرا کن و step38-routing-test.json را بساز.",
                ];
                $aiRes = rt_ai_fire_process('trainer.step38_routing', 'step38-routing', $runId, $step38Payload);
                if ($aiRes === null) {
                    $aiRes = rt_ai_fire_process('trainer.step3_mapping', 'step38-routing', $runId, $step38Payload);
                }
            } elseif ($isStep4) {
                if (empty($q['acked']) && function_exists('r_notify')) {
                    $q['acked'] = true;
                    @file_put_contents($file . '.tmp', json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
                    @rename($file . '.tmp', $file);
                    r_notify("📥 «{$task}» — فرمانِ گامِ ۴ (پاک‌کردن و بستن) دریافت شد و در حالِ اجرای فازِ الف (ممیزی و بازخورد) است.");
                }
                $aiRes = rt_ai_fire_process('trainer.step4', 'step4-audit', $runId, [
                    'task' => $task,
                    'key' => $task,
                    'runbook' => $runbook,
                    'instruction' => "گامِ ۴ (فازِ الفِ ممیزی، برداشتِ بازخورد و آماده‌سازیِ بستن) را برای بستهٔ {$task} اجرا کن.",
                ]);
            } else {
                $aiRes = rt_ai_fire_process('routine.session-command', 'session-command', $runId, [
                    'task' => $task,
                    'runbook' => $runbook,
                    'instruction' => "مخزن Agent-Project-Backup را از main تازه کن و رانبوک {$runbook} را برای کار {$task} اجرا کن.",
                ]);
            }
        } catch (Throwable $e) {
            @unlink($file);
            $errMsg = substr($e->getMessage(), 0, 180);
            sc_state($base + ['state' => 'failed', 'error' => $errMsg]);
            r_log("session-command-fire {$runId} exception: {$errMsg}");
            if (function_exists('r_notify')) {
                r_notify("⚠️ «{$task}» — خطای داخلیِ سرور هنگامِ اجرای فرمان: {$errMsg}");
            }
            return false;
        }
        if ($aiRes !== null) {
            if (($aiRes['state'] ?? '') === 'fired') {
                $hasMore = !empty($aiRes['has_more_pending']);
                if ($isStep4) {
                    $hasMore = sc_finalize_step4_inbox($task, $runId, $aiRes) || $hasMore;
                }
                if ($hasMore) {
                    $q['attempts'] = 0;
                    $q['next_try_at'] = time() + 12;
                    @file_put_contents($file . '.tmp', json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
                    @rename($file . '.tmp', $file);
                } else {
                    @unlink($file);
                }
                $st = $base + ['state' => 'fired', 'session' => (string) ($aiRes['session'] ?? ''), 'via' => (string) ($aiRes['via'] ?? '') . ($isStep4 ? ' [step4]' : '')];
                if (array_key_exists('webhook_sent', $aiRes)) $st['webhook_sent'] = (bool) $aiRes['webhook_sent'];
                if (array_key_exists('webhook_code', $aiRes)) $st['webhook_code'] = (int) $aiRes['webhook_code'];
                sc_state($st);
                r_log("session-command-fire {$runId} via " . ($st['via'] ?: 'ai-dispatch') . ($hasMore ? ' (more pending queued)' : '') . (isset($st['webhook_sent']) ? ' webhook=' . ($st['webhook_sent'] ? 'ok' : 'none') : ''));
                if ((str_contains((string) $st['via'], 'gemini_session_runner') || str_contains((string) $st['via'], 'step38_codex_runner') || $isStep4) && function_exists('r_session_command_watch')) {
                    try { r_session_command_watch(); } catch (Throwable $e) { r_log('session-command-watch(sync) ' . substr($e->getMessage(), 0, 200)); }
                }
                return true;
            }
            $why = (string) ($aiRes['why'] ?? 'dispatch failed');
            $code = (int) ($aiRes['code'] ?? 0);
            $isTransient = ($code !== 429) && (str_contains($why, '503') || str_contains($why, '502') || str_contains($why, '504') || str_contains($why, 'HTTP 0') || str_contains($why, 'network'));
            if ($isTransient && $attempts < 2) {
                $q['attempts'] = $attempts + 1;
                $q['next_try_at'] = time() + 20;
                $q['last_error'] = mb_substr($why, 0, 140);
                @file_put_contents($file . '.tmp', json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
                @rename($file . '.tmp', $file);
                r_log("session-command-fire {$runId} transient failure (attempt " . ($attempts + 1) . "/3), will retry in 20s: {$why}");
                return true;
            }
            @unlink($file);
            sc_state($base + ['state' => 'failed', 'error' => $why]);
            r_log("session-command-fire {$runId} failed: {$why}");
            if (function_exists('r_notify')) {
                r_notify("⚠️ «{$task}» — اجرای فرمان متوقف شد: " . mb_substr($why, 0, 220));
            }
            return false;
        }
    }
    @unlink($file);
    $keys = r_keys()['keys'];
    $health = r_read_json('keys-health.json');
    $scope = $job['account_class'];
    foreach ($job['accounts'] as $alias) {
        $k = $keys[$alias][$scope] ?? null;
        $hk = "$alias-$scope";
        if (!$k) continue;
        $hs = $health[$hk] ?? ['state' => 'ok'];
        if ($hs['state'] === 'dead' || ($hs['state'] === 'cooldown' && ($hs['until'] ?? 0) > time())) continue;
        $r = r_fire($k, 'session-command', $runId);
        r_log("session-command-fire {$runId} via {$hk} http={$r['code']}");
        $health[$hk] = ['state' => 'ok', 'last_code' => $r['code'], 'at' => time()];
        if ($r['code'] === 429) $health[$hk] = ['state' => 'cooldown', 'until' => time() + max($r['retry'], 3600), 'last_code' => 429, 'at' => time()];
        r_write_json('keys-health.json', $health);
        if ($r['code'] >= 200 && $r['code'] < 300) { sc_state($base + ['state' => 'fired', 'session' => $r['session']]); return true; }
        sc_state($base + ['state' => 'failed', 'error' => $r['code'] === 429 ? 'usage cap of the account' : 'Claude answered HTTP ' . $r['code']]);
        return false;                                       // one account, one try: never work around a cap or a refusal
    }
    sc_state($base + ['state' => 'failed', 'error' => 'no healthy dispatcher key on the host']);
    return false;
}

// ── پیگیریِ دفترِ زنده روی خودِ هاست (۱۴۰۵-۰۸-۱۷ · ردیف: progress-follow-up-was-scheduled-on-the-claude-account) ──
// پیگیریِ «بسته تا کدام گام رفت» کارِ هاست است، نه یادآورِ روی اکانتِ کلاد. هر ۵ دقیقه، برای هر کارِ شلیک‌شده در
// ۶ ساعتِ گذشته، live-sessions/<task>/state.json را از main می‌خواند و هر تغییرِ stage/status را یک بار به تلگرامِ
// کنترل می‌فرستد. پایان: done/failed/waiting-user. شلیکی که ۴۵ دقیقه دفتر را برنداشت یک هشدار می‌گیرد.
function sc_read_main(string $path): ?array {
    $tok = r_secret('GITHUB_READ_TOKEN');
    if ($tok === '') return null;
    $ch = curl_init('https://api.github.com/repos/' . R_PRIVATE_REPO . '/contents/' . str_replace('%2F', '/', rawurlencode($path)) . '?ref=main');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'routine-host',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Accept: application/vnd.github.raw+json']]);
    $b = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($b)) return null;      // خواندنِ ناموفق «نامعلوم» است، نه «تغییری نیست»؛ نوبتِ بعد دوباره
    $j = json_decode($b, true);
    return is_array($j) ? $j : null;
}

function r_session_command_watch(): void {
    $fs = @json_decode((string) @file_get_contents(f_control_var() . '/sc-fire-state.json'), true) ?: [];
    $w = r_read_json('sc-watch.json');
    $now = time();
    foreach ($fs as $task => $s) {
        if (($s['state'] ?? '') !== 'fired' || $now - (int) ($s['at'] ?? 0) > 6 * 3600) continue;
        if (!preg_match('/^(b[0-9]{1,8}|t-[a-z0-9-]{1,40})$/', (string) $task)) continue;
        $run = (string) ($s['run'] ?? '');
        $seen = $w[$task] ?? [];
        if (($seen['run'] ?? '') !== $run) $seen = ['run' => $run, 'sig' => '', 'closed' => false, 'stale_sent' => false];
        if (!empty($seen['closed'])) continue;
        $st = sc_read_main("Memory-Workflow/live-sessions/{$task}/state.json");
        if ($st === null) { $w[$task] = $seen; continue; }
        $upd = strtotime((string) ($st['updated_utc'] ?? '')) ?: 0;
        $status = (string) ($st['status'] ?? '');
        if ($upd < (int) ($s['at'] ?? 0)) {                 // دفتر هنوز مالِ پیش از این شلیک است
            if (empty($seen['stale_sent']) && $now - (int) ($s['at'] ?? 0) > 45 * 60) {
                r_notify("⏳ «{$task}»: سشنِ {$run} ۴۵ دقیقه است دفتر را برنداشته (وضعِ قبلی: {$status}).");
                $seen['stale_sent'] = true;
            }
            $w[$task] = $seen;
            continue;
        }
        $sig = $status . '|' . ($st['stage'] ?? '');
        if ($sig !== ($seen['sig'] ?? '')) {
            $icon = ['done' => '✅', 'failed' => '⛔', 'waiting-user' => '🟡', 'running' => '▶️', 'idle' => '⏸'][$status] ?? '📍';
            r_notify("{$icon} «{$task}» — {$status} · گام: " . ($st['stage'] ?? '?') . "\n" . mb_substr((string) ($st['cursor'] ?? ''), 0, 300));
            $seen['sig'] = $sig;
        }
        if (in_array($status, ['done', 'failed', 'waiting-user'], true)) $seen['closed'] = true;
        $w[$task] = $seen;
    }
    foreach ($w as $t => $v) if (!isset($fs[$t])) unset($w[$t]);
    r_write_json('sc-watch.json', $w);
}
