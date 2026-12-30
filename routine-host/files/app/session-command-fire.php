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

/**
 * Scan all pending inbox commands for a bundle and prioritize explicit stage buttons (step4 > step38 > chat)
 * so an older stale chat message (e.g. "وضعیت چیست") never blocks a fresh "۴ · پاک‌کردن" or "۳٫۸" button tap.
 */
function sc_peek_priority_kind(string $task, ?callable $ghFn = null): string {
    if (!preg_match('/^b[0-9]{1,8}$/', $task) || !is_file(__DIR__ . '/nightly_openai_runner.php')) return 'chat';
    require_once __DIR__ . '/nightly_openai_runner.php';
    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $inboxPath = "Memory-Workflow/live-sessions/{$task}/inbox";
    [$ic, $ilist] = rt_nightly_gh('GET', "/repos/{$repoFull}/contents/" . str_replace('%2F', '/', rawurlencode($inboxPath)) . '?ref=main', null, 'application/vnd.github+json', $ghFn);
    if ($ic !== 200 || !is_array($ilist)) return 'chat';
    usort($ilist, fn($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
    $hasStep38 = false;
    foreach ($ilist as $item) {
        $name = (string) ($item['name'] ?? '');
        if (!str_ends_with($name, '.json')) continue;
        $raw = rt_nightly_gh_raw($repoFull, "{$inboxPath}/{$name}", $ghFn);
        if ($raw === null) continue;
        $j = json_decode($raw, true);
        if (!is_array($j) || (string) ($j['status'] ?? '') !== 'pending') continue;
        $txt = trim((string) ($j['text'] ?? ''));
        if ($txt === '') continue;
        if (sc_is_step4_command($txt)) return 'step4';
        if (function_exists('rt_step38_is_command') && rt_step38_is_command($txt)) $hasStep38 = true;
    }
    return $hasStep38 ? 'step38' : 'chat';
}

/**
 * After trainer.step4 Phase A succeeds for a signed user Step-4 button command, complete full atomic Step-4 closure on main:
 *   - Lands step3-feedback/<key>.json and close-package/audits/<key>-step4-report.md on main
 *   - Appends success row to Memory-Workflow/close-package/_runs.md (moves bundle to column "4" in board.php)
 *   - Updates Memory-Workflow/intake-pool/state/telegram/<key>/status.json to "بسته‌شده"
 *   - Updates Memory-Workflow/close-package/request.json and queues pending-drive-prune.json (unless idea_keep_drive lock applies)
 *   - Marks Step-4 + any older pending inbox commands done, sets live-sessions/<key>/state.json to stage="4-closed" / status="done"
 * Returns true if any newer non-step4 pending commands remain in inbox.
 */
function sc_finalize_step4_inbox(string $task, string $runId, array $aiRes, ?callable $ghFn = null, ?callable $notifyFn = null): bool {
    if (!is_file(__DIR__ . '/nightly_openai_runner.php')) return false;
    require_once __DIR__ . '/nightly_openai_runner.php';
    $repoFull = defined('R_PRIVATE_REPO') ? (string) R_PRIVATE_REPO : 'lili2001mua-cmd/Agent-Project-Backup';
    $base = "Memory-Workflow/live-sessions/{$task}";
    $inboxPath = "{$base}/inbox";
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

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
            if (!is_array($j) || (string) ($j['status'] ?? '') !== 'pending') continue;
            $pendingFiles[] = ['name' => $name, 'path' => "{$inboxPath}/{$name}", 'data' => $j];
        }
    }
    $batch = [];
    $primary = null;
    $lastStep4Name = '';
    foreach ($pendingFiles as $pf) {
        $txt = trim((string) ($pf['data']['text'] ?? ''));
        if (sc_is_step4_command($txt)) {
            if ($primary === null) $primary = $pf;
            $lastStep4Name = $pf['name'];
        }
    }
    // Close all pending Step-4 commands AND any older stale chat messages that preceded the Step-4 close
    foreach ($pendingFiles as $pf) {
        $txt = trim((string) ($pf['data']['text'] ?? ''));
        if (sc_is_step4_command($txt) || ($lastStep4Name !== '' && strcmp($pf['name'], $lastStep4Name) <= 0)) {
            $batch[] = $pf;
        }
    }

    $branch = (string) ($aiRes['branch'] ?? '');
    $via = (string) ($aiRes['via'] ?? 'trainer.step4');
    $ideaKeepDrive = !empty($aiRes['idea_keep_drive']);
    $chatQuery = trim((string) ($aiRes['chat_query'] ?? ''));
    $driveNote = $ideaKeepDrive
        ? 'نگهداشتِ فایلِ درایو (قفلِ ویدیوی ایده فعال است)'
        : 'در صفِ پاک‌سازیِ خودکارِ درایو (`pending-drive-prune.json`) ثبت شد';

    $summaryFa = "✅ پایانِ کاملِ گامِ ۴ ({$task}) — بسته بسته و بایگانی شد (مجری: {$via}):\n"
        . "• بازخوردِ گامِ ۳ (`step3-feedback/{$task}.json`) و گزارشِ اثربخشی (`{$task}-step4-report.md`) روی `main` ثبت شد.\n"
        . "• وضعیتِ بسته در استخر به «بسته‌شده» تغییر کرد و ردیفِ موفقیت در `close-package/_runs.md` نشست (انتقال به ستونِ «گامِ ۴»).\n"
        . "• درایو: {$driveNote}.";
    $shortCursor = "✅ گامِ ۴ ({$task}) کامل بسته و بایگانی شد.";

    $changes = [];

    // 1) Land Phase-A feedback & effectiveness audit directly on main
    if (!empty($aiRes['feedback_json']) && is_string($aiRes['feedback_json'])) {
        $changes["Memory-Workflow/step3-feedback/{$task}.json"] = $aiRes['feedback_json'];
    }
    if (!empty($aiRes['report_md']) && is_string($aiRes['report_md'])) {
        $changes["Memory-Workflow/close-package/audits/{$task}-step4-report.md"] = $aiRes['report_md'];
    }

    // 2) Update status.json -> بسته‌شده
    $statusPath = "Memory-Workflow/intake-pool/state/telegram/{$task}/status.json";
    $statusRaw = rt_nightly_gh_raw($repoFull, $statusPath, $ghFn);
    $sourceKind = 'telegram';
    if (is_string($statusRaw) && trim($statusRaw) !== '') {
        $stObj = json_decode($statusRaw, true);
        if (is_array($stObj)) {
            $sourceKind = trim((string) ($stObj['source'] ?? 'telegram')) ?: 'telegram';
            $stObj['status'] = 'بسته‌شده';
            $stObj['closed_utc'] = $nowIso;
            $stObj['closed_by'] = 'host-step4';
            $changes[$statusPath] = json_encode($stObj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
    }

    // 3) Append idempotent success row to Memory-Workflow/close-package/_runs.md
    $runsPath = 'Memory-Workflow/close-package/_runs.md';
    $runsRaw = rt_nightly_gh_raw($repoFull, $runsPath, $ghFn) ?? '';
    $alreadyClosed = (bool) preg_match('/\|\s*' . preg_quote($task, '/') . '\s*\|[^|\n]*\|\s*no\s*\|\s*success\s*\|/', $runsRaw);
    if (!$alreadyClosed) {
        $runRow = "| {$nowIso} | host-step4 | {$task} | {$sourceKind} | no | success |\n";
        $changes[$runsPath] = ($runsRaw !== '' && !str_ends_with($runsRaw, "\n") ? $runsRaw . "\n" : $runsRaw) . $runRow;
    }

    // 4) Record closed request in Memory-Workflow/close-package/request.json
    $changes['Memory-Workflow/close-package/request.json'] = json_encode([
        'key' => $task,
        'dry_run' => 'no',
        'query' => $chatQuery,
        'discard' => 'no',
        'note' => "گامِ ۴ کامل از دکمهٔ نرم‌افزار اجرا و بسته شد ({$nowIso} · {$via}" . ($branch !== '' ? " · {$branch}" : '') . ').',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    // 5) Queue Drive prune if not protected by idea-package-media-is-kept lock
    if (!$ideaKeepDrive) {
        $prunePath = 'Memory-Workflow/close-package/pending-drive-prune.json';
        $pruneRaw = rt_nightly_gh_raw($repoFull, $prunePath, $ghFn);
        $pruneDoc = is_string($pruneRaw) ? (json_decode($pruneRaw, true) ?: ['pending' => []]) : ['pending' => []];
        $plist = is_array($pruneDoc['pending'] ?? null) ? $pruneDoc['pending'] : [];
        $exists = false;
        foreach ($plist as $row) {
            if ((is_array($row) && ($row['key'] ?? '') === $task) || $row === $task) {
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            $plist[] = ['key' => $task, 'added_utc' => $nowIso, 'reason' => 'host-step4-close'];
            $pruneDoc['pending'] = $plist;
            $changes[$prunePath] = json_encode($pruneDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
    }

    // 6) Finalize live-session inbox, state.json (stage=4-closed, status=done), log.jsonl, HANDOFF.md, done.json
    $stateRaw = rt_nightly_gh_raw($repoFull, "{$base}/state.json", $ghFn);
    $state = ($stateRaw !== null) ? (json_decode($stateRaw, true) ?: []) : [];
    $logRaw = rt_nightly_gh_raw($repoFull, "{$base}/log.jsonl", $ghFn) ?? '';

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
        'stage' => '4-closed',
        'status' => 'done',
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

    $changes["{$base}/HANDOFF.md"] = "# دست‌به‌دستِ کارِ {$task}\n\n"
        . "- **آخرین اجرا:** `{$runId}` · مجری: `{$via}` · زمانِ UTC: `{$nowIso}`\n"
        . "- **وضعیت:** `done` · مرحله: `4-closed`\n\n"
        . "## خلاصهٔ بستنِ کامل\n\n{$summaryFa}\n";

    $changes["Memory-Workflow/routine-host/runs/{$runId}.done.json"] = json_encode([
        'status' => 'done',
        'job' => 'step4-close',
        'run_id' => $runId,
        'task' => $task,
        'executor' => $via,
        'branch' => $branch,
        'at_utc' => $nowIso,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    $emp = str_contains($via, 'gemini') ? 'Employee-Type: gemini' : 'Employee-Type: codex';
    $writer = str_contains($via, 'gemini') ? 'Writer: pool-archiver · gemini-cli' : 'Writer: pool-archiver · codex-cli';
    $commitMsg = "step4 {$task}: بستن و بایگانیِ کاملِ بسته از دکمهٔ نرم‌افزار [skip ci]\n\n{$emp}\n{$writer}\nVia: api";
    [$ok, $info] = rt_nightly_gh_commit($repoFull, $changes, $commitMsg, $ghFn);
    if (!$ok) {
        if ($notifyFn !== null) $notifyFn("⚠️ «{$task}» — ثبتِ نهاییِ گامِ ۴ روی main شکست خورد: {$info}");
        elseif (function_exists('r_notify')) r_notify("⚠️ «{$task}» — ثبتِ نهاییِ گامِ ۴ روی main شکست خورد: {$info}");
        return false;
    }
    $tgQueued = ($ghFn === null) ? sc_enqueue_tg_channel_purge($task) : false;
    $finalNotice = $tgQueued
        ? $summaryFa . "\n• کانالِ تلگرامِ ترینر: پاک‌سازیِ پیام‌های بسته در صفِ ۱دقیقه‌ایِ tg-host ثبت شد."
        : $summaryFa;
    if ($notifyFn !== null) $notifyFn($finalNotice);
    elseif (function_exists('r_notify')) r_notify($finalNotice);
    return count($pendingFiles) > count($batch);
}

/** Enqueue internal step4_purge_channel job on sibling tg-host (picked up within 1 min by tg-host/app/tick.php). */
function sc_enqueue_tg_channel_purge(string $task, ?string $queueDirOverride = null): bool {
    if (!preg_match('/^b[0-9]{1,8}$/', $task)) return false;
    $qdir = $queueDirOverride;
    if ($qdir === null) {
        $root = defined('R_ROOT') ? (string) R_ROOT : __DIR__ . '/..';
        $real = (string) (realpath($root) ?: $root);
        $parent = dirname($real);
        $prefer = str_contains($real, 'hohe1.ir')
            ? ['tg.hohe1.ir', 'tg.hohedoc.ir']
            : ['tg.hohedoc.ir', 'tg.hohe1.ir'];
        foreach ($prefer as $d) {
            $cand = $parent . '/' . $d . '/var/queue';
            if (is_dir($cand) || is_dir($parent . '/' . $d . '/var')) {
                $qdir = $cand;
                break;
            }
        }
    }
    if ($qdir === null || $qdir === '') return false;
    if (!is_dir($qdir)) @mkdir($qdir, 0700, true);
    if (!is_dir($qdir)) return false;
    $id = bin2hex(random_bytes(16));
    $payload = [
        'id' => $id,
        'job' => 'step4_purge_channel',
        'args' => ['key' => $task],
        'role' => 'internal',
        'attempt' => 0,
        'not_before' => 0,
    ];
    $dest = rtrim($qdir, '/') . '/' . time() . '-step4_purge_channel-' . $id . '.json';
    return @file_put_contents($dest . '.tmp', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false
        && @rename($dest . '.tmp', $dest);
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
        if (preg_match('/^b[0-9]{1,8}$/', $task)) {
            if (is_file(__DIR__ . '/step38_codex_runner.php')) {
                require_once __DIR__ . '/step38_codex_runner.php';
            }
            $prioKind = sc_peek_priority_kind($task);
            if ($prioKind === 'step4') {
                $isStep4 = true;
            } elseif ($prioKind === 'step38') {
                $isStep38 = true;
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
                    r_notify("📥 «{$task}» — فرمانِ گامِ ۴ (پاک‌کردن و بستن) دریافت شد و در حالِ اجرای کامل است.");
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
                    unset($q['acked']);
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
