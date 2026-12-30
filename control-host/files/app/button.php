<?php
// وضعیتِ زندهٔ دکمهٔ «بستهٔ تازه» (۱۴۰۵-۰۸-۱۹ · خواستِ کاربر: «دکمه در حالِ انتظار بماند تا بسته واقعاً گامِ ۳ را طی کند و
// منتقل شود»). یک رکورد برای آخرین فشار در var/button-state.json؛ سه نویسنده:
//   ۱) api.php (op=session-command ، t-intake)  → queued  (فشارِ تازه، یا 409 اگر قبلی هنوز در راه است)
//   ۲) runner.php?op=progress (امضای OIDC ِ button-chain.yml) → step1 · step2 · step3 · delivering · delivered · failed
//   ۳) btn_tick() (کرونِ ۵ دقیقه‌ای) → نگهبان: گزارشِ گامِ ۳ روی main ، تلاشِ دوبارهٔ یک‌بارهٔ گامِ ۳ ، مهلتِ هر مرحله
// پایان فقط دو حالت است: delivered (بسته در «Routine Trainer 1 & 2» با پیوند) یا failed (با دلیل و مرحله).
// سند: Agent-Project-Backup/Memory-Workflow/idea-orchestrations/button-chain-wait/PANEL.md
require_once __DIR__ . '/lib.php';

const BTN_STAGES = ['queued', 'step1', 'step2', 'step3', 'delivering', 'delivered', 'failed'];
// ⛔ ۱۴۰۵-۰۸-۲۱ (تصمیمِ کاربر، کمیتهٔ پنج‌نفره): step2 ۱۲۰ ⇒ ۱۸۰ — صبرِ ۸۰ دقیقه‌ایِ رانرِ عمومی + کلید + فرود از ۱۲۰ می‌گذشت
const BTN_LIMIT_MIN = ['queued' => 15, 'step1' => 60, 'step2' => 180, 'step3' => 90, 'delivering' => 45];
const BTN_HEAL_MIN = 15;     // «در حالِ انتقال» بی پیوند پس از ۱۵ دقیقه ⇒ یک بار تحویلِ دوباره (mode=deliver) — خودترمیم
const BTN_TOTAL_MIN = 355;   // سقفِ کلِ یک فشار — زیرِ قفلِ ۶ ساعتهٔ اپ (۳۶۰) و فشارِ دوباره؛ ۳۳۰ ⇒ ۳۵۵ با step2 ِ تازه (۱۴۰۵-۰۸-۲۱)
const BTN_RETRY_STEP3 = 2;   // دو شلیکِ دوباره: سشنِ اول ممکن است فقط گامِ ۲ را تمام کند (partial)، دومی فقط گامِ ۳ ؛ بعد «ناموفق»

function btn_read(): array { return ctl_json_read('button-state.json', []) ?: []; }
function btn_write(array $s): void { ctl_json_write('button-state.json', $s); }

/** خواندن-تغییر-نوشتنِ اتمی زیرِ قفل (فشارِ هم‌زمان، رانر و کرون هم‌دیگر را پاک نکنند). $fn: state → state|null(بی‌تغییر). */
function btn_update(callable $fn) {
    $lk = fopen(ctl_var('button.lock'), 'c');
    if ($lk) flock($lk, LOCK_EX);
    try { $s = btn_read(); $n = $fn($s); if (is_array($n)) btn_write($n); return is_array($n) ? $n : $s; }
    finally { if ($lk) { flock($lk, LOCK_UN); fclose($lk); } }
}
function btn_active(array $s): bool { return in_array($s['stage'] ?? '', ['queued', 'step1', 'step2', 'step3', 'delivering'], true); }

/** یک گذار؛ مرحله هرگز عقب نمی‌رود (پیامِ دیررسِ رانر حالتِ جلوتر را خراب نمی‌کند). */
function btn_set(array $s, string $stage, array $extra = []): array {
    $cur = array_search($s['stage'] ?? 'queued', BTN_STAGES, true);
    $new = array_search($stage, BTN_STAGES, true);
    if ($new === false) return $s;
    if (!in_array($s['stage'] ?? '', ['delivered', 'failed'], true) && ($stage === 'failed' || $new >= $cur)) {
        if (($s['stage'] ?? '') !== $stage) { if ($stage === 'failed') $s['stage_before_fail'] = $s['stage'] ?? ''; $s['stage'] = $stage; $s['stage_at'] = time(); }
        $s['history'][] = ['stage' => $stage, 'at' => time()] + array_intersect_key($extra, ['note' => 1]);
        $s['history'] = array_slice($s['history'], -20);
    }
    foreach (['key', 'link', 'error', 'run'] as $f) if (isset($extra[$f]) && $extra[$f] !== '') $s[$f] = $extra[$f];
    if ($stage === 'failed' && empty($s['failed_stage'])) $s['failed_stage'] = (string) ($extra['at_stage'] ?? ($s['stage_before_fail'] ?? ''));
    if ($stage === 'delivered' || $stage === 'failed') $s['done_at'] = $s['done_at'] ?? time();
    return $s;
}

/** فشارِ تازه: [ok, state]. فشارِ دوم وقتی قبلی هنوز در راه است رد می‌شود (ضدِ دوباره‌کشیدن). */
function btn_press(): array {
    $fresh = false;
    $s = btn_update(function (array $s) use (&$fresh) {
        if (btn_active($s) && time() - (int) ($s['pressed_at'] ?? 0) < 6 * 3600) return null;
        $fresh = true;
        return ['id' => gmdate('YmdHis'), 'pressed_at' => time(), 'stage' => 'queued', 'stage_at' => time(), 'retries' => 0,
                'history' => [['stage' => 'queued', 'at' => time()]]];
    });
    return [$fresh, $s];
}

/** آنچه اپ می‌بیند (op=trainer-board → button). */
function btn_public(): array {
    $s = btn_read();
    if (!$s) return ['stage' => ''];
    // ⛔ «رسید» کارِ تمام‌شده است: ده دقیقه بعد کارت بسته می‌شود (خواستِ کاربر ۱۴۰۵-۰۸-۱۹ «باید بسته شده باشد و نشان داده نشود»)
    if (($s['stage'] ?? '') === 'delivered' && time() - (int) ($s['done_at'] ?? 0) > 600) return ['stage' => ''];
    $out = array_intersect_key($s, array_flip(['id', 'pressed_at', 'stage', 'stage_at', 'key', 'link', 'error', 'retries', 'done_at', 'failed_stage']));
    $out['active'] = btn_active($s);
    return $out;
}

/** پیوندِ آرشیوِ بسته از main ، برای هر منبع (telegram یا drive) — یک جا برای همهٔ بررسی‌های «رسید». */
function btn_archive_link(string $key): string {
    foreach (['telegram', 'drive'] as $src) {
        $st = json_decode((string) gh_raw("Memory-Workflow/intake-pool/state/$src/$key/status.json"), true);
        if (is_array($st)) return (string) (($st['archive'] ?? [])['link'] ?? '');
    }
    return '';
}

/** شاهدِ اینکه گامِ ۳ ِ بسته واقعاً تمام شده: گزارشِ step3-done روی main ، یا بستهٔ بسته‌شده (close-package گزارش را پاک می‌کند).
 *  ⛔ پیوندِ آرشیو شاهد نیست: تحویلِ شبانه (nightly-pool) بسته را پیش از نگاشت هم به کانال می‌برد
 *  (۱۴۰۵-۰۸-۱۹ · b8875 · ردیف: archive-link-taken-as-step3-proof). */
function btn_step3_proven(string $key): bool {
    $rep = gh_raw("Memory-Workflow/intake-pool/reports/$key.md");
    if ($rep !== null && preg_match('/^status:\s*step3-done\b/m', $rep)) return true;
    foreach (['telegram', 'drive'] as $src) {
        $st = json_decode((string) gh_raw("Memory-Workflow/intake-pool/state/$src/$key/status.json"), true);
        if (is_array($st)) return ($st['status'] ?? '') === 'بسته‌شده';
    }
    return false;
}

function btn_tehran_stamp(int $t): string { return (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('YmdHi'); }

/** شکستِ کرون: اجرای گیت‌هابِ همان فشار هم لغو می‌شود تا فشارِ بعدی پشتِ آن در صف نماند. */
function btn_fail(array $obs, string $why, string $at): void {
    $n = btn_update(function (array $s) use ($obs, $why, $at) {
        if (($s['id'] ?? '') !== ($obs['id'] ?? '') || ($s['stage'] ?? '') !== ($obs['stage'] ?? '')) return null;   // کسی جلوتر برده
        return btn_set($s, 'failed', ['error' => $why, 'note' => $at, 'at_stage' => $at]);
    });
    if (($n['stage'] ?? '') === 'failed' && !empty($n['run'])) gh('POST', '/repos/' . CTL_REPO . '/actions/runs/' . $n['run'] . '/cancel');
}

/** نوشتنِ اتمیِ یک درخواست در زیرپوشهٔ var (fire-req · deliver-req · revoke-drive-req). */
function btn_enqueue_req(string $subdir, string $name, array $payload): bool {
    $dir = ctl_var($subdir);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (function_exists('hv_align_web_owner')) hv_align_web_owner($dir, 0750);
    $dst = $dir . '/' . $name . '.json';
    $tmp = $dst . '.tmp';
    $ok = @file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false
        && @rename($tmp, $dst);
    if ($ok && function_exists('hv_align_web_owner')) hv_align_web_owner($dst, 0640);
    return $ok;
}

/** Commit helper using toggle.php's ctl_commit (atomic GitHub Git Data API). */
function btn_commit_files(array $files, string $msg): array {
    require_once __DIR__ . '/toggle.php';
    return ctl_commit($files, $msg . " [skip ci]\n\nEmployee-Type: gemini\nVia: api\nWriter: tools-skill-tester · ci");
}

/** 1) مصرفِ خروجیِ گامِ ۱ از هاستِ تلگرام (var/intake-pulled/<key>.json): ثبت روی main و شروعِ گامِ ۲ (رایگانِ عمومی) یا گامِ ۳. */
function btn_consume_pulled(): void {
    $files = glob(ctl_var('intake-pulled') . '/*.json') ?: [];
    if (!$files) return;
    sort($files);
    foreach ($files as $f) {
        $p = @json_decode((string) @file_get_contents($f), true);
        @unlink($f);
        if (!is_array($p) || !preg_match('/^b[0-9]{1,8}$/', (string) ($p['key'] ?? ''))) continue;
        $key = (string) $p['key'];
        $shares = is_array($p['share_links'] ?? null) ? $p['share_links'] : [];
        $needsEnrich = count($shares) > 0;
        $caption = (string) ($p['caption'] ?? '');
        $statusDoc = [
            'key' => $key,
            'source' => 'telegram',
            'status' => $needsEnrich ? 'کشیده‌شده' : 'تحلیل‌شده',
            'contract_complete' => true,
            'contract_missing' => [],
            'media_ok' => true,
            'media_kind' => (string) ($p['media_kind'] ?? 'photo'),
            'media_count' => (int) ($p['media_count'] ?? 0),
            'pulled_utc' => (string) ($p['pulled_utc'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            'source_url' => $p['source_url'] ?? null,
            'source_message_ids' => array_values(array_map('intval', (array) ($p['source_message_ids'] ?? []))),
            'drive_folder_id' => (string) ($p['drive_folder_id'] ?? ''),
            'drive_files' => is_array($p['drive_files'] ?? null) ? $p['drive_files'] : ['uploaded' => [], 'failed' => []],
            'writer' => 'host-bridge',
        ];
        if (!$needsEnrich) $statusDoc['enriched_utc'] = gmdate('Y-m-d\TH:i:s\Z');
        $reviewMd = "# {$key}\n\n- منبع: telegram (`host-bridge`)\n- نوع: `{$statusDoc['media_kind']}` ({$statusDoc['media_count']} فایل)\n"
            . (!empty($statusDoc['source_url']) ? "- پیوندِ منبع: {$statusDoc['source_url']}\n" : "")
            . "\n## کپشن\n\n" . ($caption !== '' ? $caption : '(بدونِ کپشن)') . "\n";

        $base = "Memory-Workflow/intake-pool/state/telegram/{$key}";
        [$ok, $sha] = btn_commit_files([
            "{$base}/status.json" => json_encode($statusDoc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            "{$base}/REVIEW.md" => $reviewMd,
        ], "host-bridge: کشیدنِ بستهٔ {$key} از تلگرام");
        if (!$ok) {
            ctl_log("button intake-pulled commit failed {$key}: {$sha}");
            btn_update(fn(array $x) => btn_active($x) ? btn_set($x, 'failed', ['key' => $key, 'error' => 'ثبتِ بستهٔ کشیده‌شده روی گیت‌هاب نشد', 'at_stage' => 'step1']) : null);
            continue;
        }

        if ($needsEnrich) {
            $firstUrl = (string) ($shares[0]['url'] ?? '');
            $lines = [];
            foreach ($shares as $sh) {
                $rp = preg_replace('/\s+/', '_', (string) ($sh['rel_path'] ?? 'media.mp4'));
                if (!empty($sh['url'])) $lines[] = $rp . ' ' . $sh['url'];
            }
            $inputs = ['key' => $key, 'media_url' => $firstUrl, 'source' => 'telegram', 'whisper_model' => 'medium'];
            if (count($lines) > 1) $inputs['media_urls'] = implode("\n", $lines);
            $pubRepo = ctl_gh_repo('Agent-Compute-Public');
            [$dc, , $draw] = gh('POST', "/repos/{$pubRepo}/actions/workflows/enrich.yml/dispatches", ['ref' => 'main', 'inputs' => $inputs]);
            ctl_log("button host-bridge enrich dispatch {$key} -> http={$dc}");
            if ($dc !== 204) {
                btn_enqueue_req('revoke-drive-req', $key, ['key' => $key, 'permissions' => $shares]);
                btn_update(fn(array $x) => btn_active($x) ? btn_set($x, 'failed', ['key' => $key, 'error' => "شروعِ استخراجِ رایگان روی مخزنِ عمومی نشد (HTTP {$dc})", 'at_stage' => 'step2']) : null);
                continue;
            }
            ctl_json_write('button-enrich.json', [
                'key' => $key,
                'dispatched_at' => time(),
                'permissions' => $shares,
                'status_doc' => $statusDoc,
                'caption' => $caption,
            ]);
            btn_update(fn(array $x) => btn_active($x) ? btn_set($x, 'step2', ['key' => $key, 'note' => 'گامِ ۲ روی رانرِ رایگانِ عمومی شروع شد']) : null);
        } else {
            btn_enqueue_req('fire-req', time() . '-' . $key, ['key' => $key, 'at' => time(), 'device' => 'host-bridge', 'process' => 'trainer.one_button_to_step3']);
            btn_update(fn(array $x) => btn_active($x) ? btn_set($x, 'step3', ['key' => $key, 'note' => 'بستهٔ عکسی آماده؛ گامِ ۳ روی هاستِ روتین شلیک شد']) : null);
            ctl_log("button host-bridge photo bundle {$key} -> step3 fire-req queued");
        }
    }
}

/** 2) پایشِ رانرِ رایگانِ Agent-Compute-Public/enrich.yml و فرودِ آرتیفکتِ گامِ ۲ روی main (صفر Actionsِ خصوصی). */
function btn_watch_enrich(array $s, callable $same): bool {
    $key = (string) ($s['key'] ?? '');
    $en = ctl_json_read('button-enrich.json', null);
    if (!is_array($en) || ($en['key'] ?? '') !== $key) return false;
    $pubRepo = ctl_gh_repo('Agent-Compute-Public');
    [$c, $runs] = gh('GET', "/repos/{$pubRepo}/actions/workflows/enrich.yml/runs?event=workflow_dispatch&per_page=10");
    if ($c !== 200 || !is_array($runs)) return false;
    $dispatched = (int) ($en['dispatched_at'] ?? 0);
    $hit = null;
    foreach (($runs['workflow_runs'] ?? []) as $r) {
        $ct = strtotime((string) ($r['created_at'] ?? '')) ?: 0;
        if ($ct >= $dispatched - 30) { $hit = $r; break; }
    }
    if (!$hit || ($hit['status'] ?? '') !== 'completed') return false;

    // Always revoke temporary Drive share links as soon as enrich finishes.
    if (!empty($en['permissions'])) {
        btn_enqueue_req('revoke-drive-req', $key, ['key' => $key, 'permissions' => $en['permissions']]);
    }
    @unlink(ctl_var('button-enrich.json'));

    if (($hit['conclusion'] ?? '') !== 'success') {
        btn_fail($s, 'استخراجِ گامِ ۲ روی رانرِ عمومی ناموفق بود (' . (string) ($hit['conclusion'] ?? 'failed') . ')', 'step2');
        return true;
    }

    $runId = (int) ($hit['id'] ?? 0);
    [$ca, $arts] = gh('GET', "/repos/{$pubRepo}/actions/runs/{$runId}/artifacts");
    $artId = 0;
    if ($ca === 200 && is_array($arts)) {
        foreach (($arts['artifacts'] ?? []) as $a) {
            if (($a['name'] ?? '') === "enriched-{$key}" && empty($a['expired'])) { $artId = (int) $a['id']; break; }
        }
    }
    if ($artId <= 0) {
        btn_fail($s, "آرتیفکتِ enriched-{$key} در خروجیِ گامِ ۲ پیدا نشد", 'step2');
        return true;
    }

    // Download artifact zip via authenticated GitHub redirect
    $tmpZip = ctl_var("tmp-enriched-{$key}.zip");
    $ch = curl_init("https://api.github.com/repos/{$pubRepo}/actions/artifacts/{$artId}/zip");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . ctl_gh_token(), 'Accept: application/vnd.github+json', 'User-Agent: control-hohedoc'],
    ]);
    $zipBin = curl_exec($ch);
    $zCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($zCode !== 200 || !is_string($zipBin) || strlen($zipBin) < 22) {
        btn_fail($s, "دانلودِ آرتیفکتِ گامِ ۲ نشد (HTTP {$zCode})", 'step2');
        return true;
    }
    file_put_contents($tmpZip, $zipBin);
    $filesToCommit = [];
    $base = "Memory-Workflow/intake-pool/state/telegram/{$key}";
    $coverDriveId = '';
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($tmpZip) === true) {
            $frameIdx = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $bn = basename($name);
                if (in_array($bn, ['transcript.md', 'enrichment.json', 'REVIEW.md'], true)) {
                    $content = $zip->getFromIndex($i);
                    if (is_string($content)) $filesToCommit["{$base}/{$bn}"] = $content;
                } elseif (preg_match('/\.(jpe?g|png)$/i', $bn)) {
                    $frameIdx[$bn] = $i;
                }
            }
            if ($frameIdx && function_exists('board_save_cover_bytes')) {
                ksort($frameIdx);
                $vals = array_values($frameIdx);
                $midBytes = $zip->getFromIndex($vals[intdiv(count($vals), 2)]);
                if (is_string($midBytes) && strlen($midBytes) > 100) {
                    $coverDriveId = board_save_cover_bytes($key, $midBytes);
                }
            }
            $zip->close();
        }
    }
    @unlink($tmpZip);

    $stDoc = is_array($en['status_doc'] ?? null) ? $en['status_doc'] : ['key' => $key, 'source' => 'telegram'];
    $stDoc['status'] = 'تحلیل‌شده';
    $stDoc['enriched_utc'] = gmdate('Y-m-d\TH:i:s\Z');
    if ($coverDriveId !== '') $stDoc['cover_drive_id'] = $coverDriveId;
    $filesToCommit["{$base}/status.json"] = json_encode($stDoc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    [$ok, $sha] = btn_commit_files($filesToCommit, "host-bridge: فرودِ گامِ ۲ برای {$key}");
    if (!$ok) {
        btn_fail($s, 'ثبتِ خروجیِ گامِ ۲ روی گیت‌هاب نشد', 'step2');
        return true;
    }
    btn_enqueue_req('fire-req', time() . '-' . $key, ['key' => $key, 'at' => time(), 'device' => 'host-bridge', 'process' => 'trainer.one_button_to_step3']);
    btn_update(fn(array $x) => $same($x) ? btn_set($x, 'step3', ['note' => 'گامِ ۲ فرود آمد؛ گامِ ۳ روی هاستِ روتین شلیک شد']) : null);
    ctl_log("button host-bridge enrich landed {$key} -> step3 fire-req queued");
    return true;
}

/** 3) فرودِ گزارشِ گامِ ۳ از شاخهٔ مجری (codex/grok/gemini) به main بی نیاز به اکشنِ خصوصی. */
function btn_land_step3_branch(string $key, int $since): ?string {
    $mark = btn_tehran_stamp($since);
    foreach (['codex', 'grok', 'gemini', 'claude'] as $prov) {
        [$rc, $refs] = gh('GET', '/repos/' . CTL_REPO . "/git/matching-refs/heads/{$prov}/step3-{$key}-");
        if ($rc !== 200 || !is_array($refs)) continue;
        $bestBranch = ''; $bestStamp = '';
        foreach ($refs as $r) {
            if (preg_match('#^refs/heads/(' . $prov . '/step3-' . preg_quote($key, '#') . '-([0-9]{12}))$#', (string) ($r['ref'] ?? ''), $m) && $m[2] >= $mark) {
                if ($m[2] > $bestStamp) { $bestStamp = $m[2]; $bestBranch = $m[1]; }
            }
        }
        if ($bestBranch === '') continue;
        $repPath = "Memory-Workflow/intake-pool/reports/{$key}.md";
        [$fc, $doc] = gh('GET', '/repos/' . CTL_REPO . '/contents/' . str_replace('%2F', '/', rawurlencode($repPath)) . '?ref=' . rawurlencode($bestBranch));
        if ($fc !== 200 || !is_array($doc) || empty($doc['content'])) continue;
        $rep = (string) base64_decode((string) $doc['content']);
        if (preg_match('/^status:\s*(step3-done|blocked-step2|nothing-to-do)\b/m', $rep)) {
            [$ok] = btn_commit_files([$repPath => $rep], "host-bridge: فرودِ گزارشِ گامِ ۳ برای {$key} از {$bestBranch}");
            if ($ok) {
                ctl_log("button host-bridge landed {$repPath} from {$bestBranch}");
                return $rep;
            }
        }
    }
    return null;
}

/** 4) مصرفِ پایانِ تحویل از هاستِ تلگرام (var/deliver-done/<key>.json) و ثبتِ archive.link روی main. */
function btn_consume_delivered(): void {
    $files = glob(ctl_var('deliver-done') . '/*.json') ?: [];
    if (!$files) return;
    sort($files);
    foreach ($files as $f) {
        $d = @json_decode((string) @file_get_contents($f), true);
        @unlink($f);
        if (!is_array($d) || !preg_match('/^b[0-9]{1,8}$/', (string) ($d['key'] ?? '')) || empty($d['link'])) continue;
        $key = (string) $d['key'];
        $link = (string) $d['link'];
        $stPath = "Memory-Workflow/intake-pool/state/telegram/{$key}/status.json";
        $raw = gh_raw($stPath);
        $st = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($st)) {
            $st['archive'] = [
                'link' => $link,
                'forwarded_ids' => array_values(array_map('intval', (array) ($d['forwarded_ids'] ?? []))),
                'archived_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            if (!empty($d['source_purged'])) {
                if (!is_array($st['purge'] ?? null)) $st['purge'] = [];
                $st['purge']['source_utc'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            btn_commit_files([$stPath => json_encode($st, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"],
                "host-bridge: ثبتِ پیوندِ کانالِ آرشیو برای {$key}");
        }
        btn_update(fn(array $x) => (btn_active($x) && ($x['key'] ?? '') === $key)
            ? btn_set($x, 'delivered', ['link' => $link, 'note' => 'در کانالِ Routine Trainer 1 & 2'])
            : null);
        ctl_log("button host-bridge delivered {$key} -> {$link}");
    }
}

/** نگهبانِ کرون. خواندن فقط از main ِ مخزنِ خصوصی و fire-state ِ هاستِ روتین؛ نوشتن فقط زیرِ قفل و فقط اگر رکورد عوض نشده. */
function btn_tick(): void {
    require_once __DIR__ . '/board.php';   // gh_raw
    try { btn_consume_pulled(); } catch (Throwable $e) { ctl_log('btn_consume_pulled: ' . substr($e->getMessage(), 0, 160)); }
    try { btn_consume_delivered(); } catch (Throwable $e) { ctl_log('btn_consume_delivered: ' . substr($e->getMessage(), 0, 160)); }
    $s = btn_read();
    // ⛔ «نشد»ی که بسته‌اش بعداً (با ترمیم یا شلیکِ دستی) گامِ ۳ را تمام کرد و به کانال رسید، «رسید» می‌شود؛ وگرنه کارتِ قرمز
    //    دروغ می‌گوید (b8879). ⛔ ولی فقط با شاهدِ گامِ ۳ — پیوندِ کانال به‌تنهایی را تحویلِ شبانه هم می‌سازد (b8875).
    if (($s['stage'] ?? '') === 'failed' && ($s['key'] ?? '') !== '' && time() - (int) ($s['done_at'] ?? 0) < 24 * 3600) {
        $fkey = (string) $s['key'];
        if (btn_step3_proven($fkey)) {
            $link = btn_archive_link($fkey);
            if ($link !== '') {
                btn_update(function (array $x) use ($s, $link) {
                    if (($x['id'] ?? '') !== ($s['id'] ?? '') || ($x['stage'] ?? '') !== 'failed') return null;
                    $x['stage'] = 'delivered'; $x['link'] = $link; $x['done_at'] = time(); unset($x['error'], $x['failed_stage']);
                    $x['history'][] = ['stage' => 'delivered', 'at' => time(), 'note' => 'پس از ترمیم به کانال رسید'];
                    return $x;
                });
            } else {
                $nowRec = time();
                $n = btn_update(function (array $x) use ($s, $nowRec) {
                    if (($x['id'] ?? '') !== ($s['id'] ?? '') || ($x['stage'] ?? '') !== 'failed') return null;
                    $x['stage'] = 'delivering'; $x['stage_at'] = $nowRec; unset($x['error'], $x['failed_stage'], $x['done_at']);
                    $x['history'][] = ['stage' => 'delivering', 'at' => $nowRec, 'note' => 'گزارشِ گامِ ۳ روی main نشست؛ ارسال به صفِ تحویلِ تلگرام'];
                    return $x;
                });
                if (($n['stage'] ?? '') === 'delivering') {
                    btn_enqueue_req('deliver-req', $fkey, ['key' => $fkey, 'at' => $nowRec]);
                    ctl_log("button host-bridge recovered failed {$fkey} -> deliver-req queued");
                }
            }
        }
        return;
    }
    if (!btn_active($s)) return;
    $now = time(); $stage = $s['stage']; $since = (int) ($s['stage_at'] ?? $now); $key = (string) ($s['key'] ?? '');
    // ⛔ «عوض نشده» شمارهٔ تلاش را هم می‌سنجد: دو تیکِ هم‌زمان در یک ثانیه هر دو stage_at ِ یکسان می‌دیدند و retries دو بار بالا می‌رفت
    $same = fn(array $x) => ($x['id'] ?? '') === ($s['id'] ?? '') && ($x['stage'] ?? '') === $stage && (int) ($x['stage_at'] ?? 0) === $since
                            && (int) ($x['retries'] ?? 0) === (int) ($s['retries'] ?? 0);
    if ($now - (int) ($s['pressed_at'] ?? $now) > 60 * BTN_TOTAL_MIN) { btn_fail($s, 'زمانِ کلِ این بسته گذشت', $stage); return; }
    if ($stage === 'step2' && $key !== '' && btn_watch_enrich($s, $same)) return;
    // اگر گزارشِ step3-done همین الان روی main یا شاخهٔ مجری هست، مستقیم به تحویل برو (پیش از بررسیِ خطای fire-state).
    if ($stage === 'step3' && $key !== '') {
        $rep = gh_raw("Memory-Workflow/intake-pool/reports/$key.md");
        if ($rep === null) $rep = btn_land_step3_branch($key, $since);
        if ($rep !== null && preg_match('/^status:\s*step3-done\b/m', $rep)) {
            $n = btn_update(fn(array $x) => $same($x) ? btn_set($x, 'delivering', ['note' => 'گزارشِ گامِ ۳ روی main؛ ارسال به صفِ تحویلِ تلگرام']) : null);
            if (($n['stage'] ?? '') === 'delivering') {
                btn_enqueue_req('deliver-req', $key, ['key' => $key, 'at' => $now]);
                ctl_log("button host-bridge deliver-req queued {$key}");
            }
            return;
        }
        if ($rep !== null && preg_match('/^status:\s*(blocked-step2|nothing-to-do)\b/m', $rep, $m)) {
            btn_fail($s, $m[1] === 'blocked-step2' ? 'گامِ ۳ ایستاد: گامِ ۲ ناقص بود' : 'گامِ ۳ چیزی برای انجام پیدا نکرد', 'step3'); return;
        }
    }
    // هاستِ روتین شلیک را رد کرد (مسلح نیست، کشورِ نامعتبر، کلیدِ ناسالم) یا شلیک کرد ولی گزارشِ step3 ِ رانر نرسید
    if ($key !== '' && in_array($stage, ['step2', 'step3'], true)) {
        $fs = (ctl_json_read('fire-state.json', []) ?: [])[$key] ?? null;
        if (is_array($fs) && (int) ($fs['at'] ?? 0) >= $since) {
            if (($fs['state'] ?? '') === 'failed') { btn_fail($s, 'هاستِ روتین گامِ ۳ را شلیک نکرد: ' . (string) ($fs['error'] ?? ''), 'step3'); return; }
            if (($fs['state'] ?? '') === 'fired' && $stage === 'step2') {
                btn_update(fn(array $x) => $same($x) ? btn_set($x, 'step3', ['note' => 'سشنِ گامِ ۳ ساخته شد']) : null); return;
            }
        }
    }
    if ($stage === 'step3' && $key !== '') {
        // فقط نشانهٔ واقعیِ شکست (فایلِ failed ِ دیسپچر پس از درخواست) تلاشِ دوباره می‌گیرد؛ دیرکردِ تنها هرگز دو سشنِ هم‌زمان نمی‌سازد
        [$c, $ls] = gh('GET', '/repos/' . CTL_REPO . '/contents/Memory-Workflow/routine-host/runs?ref=' . CTL_BRANCH);
        $failed = false; $mark = btn_tehran_stamp($since); $fname = '';
        foreach (($c === 200 ? $ls : []) as $f) {
            if (preg_match('/^step3-' . preg_quote($key, '/') . '-([0-9]{12})\.failed\.json$/', (string) ($f['name'] ?? ''), $m) && $m[1] >= $mark) { $failed = true; $fname = $f['name']; }
            // ⛔ اجرای «ناقص» (done با status=partial ، گزارشِ گامِ ۳ هنوز نیست) = سشن فقط بخشی را تمام کرد (معمولاً نیمهٔ سشنیِ گامِ ۲)؛
            //    شلیکِ بعدی فقط گامِ ۳ را دارد (ایجنتِ تصمیم‌گیر ۱۴۰۵-۰۸-۱۹ · ردیف: step3-session-quit-saying-it-did-not-fit · b8879)
            elseif (preg_match('/^step3-' . preg_quote($key, '/') . '-([0-9]{12})\.done\.json$/', (string) ($f['name'] ?? ''), $m) && $m[1] >= $mark
                    && ((json_decode((string) gh_raw('Memory-Workflow/routine-host/runs/' . $f['name']), true) ?: [])['status'] ?? '') === 'partial') { $failed = true; $fname = $f['name']; }
        }
        // ⛔ شکستِ محیطی (دسترسیِ بسته، 403 ، آرتیفکتِ نبود) با تلاشِ دوباره درست نمی‌شود — همان‌جا با دلیل بایست، سشنِ دوم نسوزان
        //    (ردیف: photo-step3-needs-drive-but-session-is-github-only · b8879 دو بار با studio 403 افتاد)
        if ($failed) {
            $why = (string) ((json_decode((string) gh_raw('Memory-Workflow/routine-host/runs/' . $fname), true) ?: [])['reason'] ?? '');
            if (preg_match('/unreachable|403|denied|blocked|artifact|not-found/i', $why)) { btn_fail($s, 'گامِ ۳ به منبعِ لازم نرسید: ' . $why, 'step3'); return; }
            // ⛔ شکستِ ساختاری (کار در یک نوبت جا نمی‌شود) هم با شلیکِ دوباره درست نمی‌شود — b8875: خوانشِ ۱۵۸۲ فایل
            if (preg_match('/infeasible|did-not-fit/i', $why)) { btn_fail($s, 'گامِ ۳ در یک نوبت جا نشد (نیاز به ترمیم): ' . $why, 'step3'); return; }
        }
        if ($failed) {
            if ((int) ($s['retries'] ?? 0) < BTN_RETRY_STEP3) {
                $n = btn_update(function (array $x) use ($same, $now, $key) {
                    if (!$same($x)) return null;
                    btn_enqueue_req('fire-req', $now . '-' . $key, ['key' => $key, 'at' => $now, 'device' => 'button-watch', 'process' => 'trainer.one_button_to_step3']);
                    $x['retries'] = (int) ($x['retries'] ?? 0) + 1;
                    $x = btn_set($x, 'step3', ['note' => 'سشنِ گامِ ۳ ناتمام یا نیمه‌کاره ماند؛ شلیکِ بعدی فقط گامِ ۳']);
                    $x['stage_at'] = $now;
                    return $x;
                });
                if (($n['retries'] ?? 0) > ($s['retries'] ?? 0)) ctl_log("button step3 retry $key");
                return;
            }
            btn_fail($s, 'سشنِ گامِ ۳ پس از سه شلیک هم گزارش نداد', 'step3'); return;
        }
    }
    if ($stage === 'delivering' && $key !== '') {
        $link = btn_archive_link($key);
        if ($link !== '') { btn_update(fn(array $x) => $same($x) ? btn_set($x, 'delivered', ['link' => $link, 'note' => 'در کانالِ Routine Trainer 1 & 2']) : null); return; }
        // ⛔ خودترمیمِ بدون اکشنز (۱۴۰۵-۱۰-۰۸): گزارشِ گامِ ۳ روی main هست ولی پس از ۱۵ دقیقه هنوز به کانال نرسیده ⇒ دوباره به صفِ هاستِ تلگرام بفرست.
        if ($now - $since > 60 * BTN_HEAL_MIN && empty($s['healed'])) {
            $n = btn_update(function (array $x) use ($same, $now) { if (!$same($x)) return null; $x['healed'] = $now; $x['history'][] = ['stage' => 'delivering', 'at' => $now, 'note' => 'خودترمیم: تحویلِ دوباره به هاستِ تلگرام فرستاده شد']; return $x; });
            if (!empty($n['healed']) && (int) $n['healed'] === $now) {
                btn_enqueue_req('deliver-req', $key . '-heal', ['key' => $key, 'at' => $now]);
                ctl_log("button heal $key -> host-bridge deliver-req queued");
            }
            return;
        }
    }
    if ($now - $since > 60 * (BTN_LIMIT_MIN[$stage] ?? 120)) {
        $why = ['queued' => 'در صفِ هاستِ تلگرام شروع نشد', 'step1' => 'گامِ ۱ در مهلت تمام نشد', 'step2' => 'گامِ ۲ در مهلت تمام نشد',
                'step3' => 'گامِ ۳ در مهلت تمام نشد', 'delivering' => 'انتقال به کانالِ Routine Trainer 1 & 2 در مهلت نرسید'][$stage] ?? 'مهلت گذشت';
        if ($stage === 'step3' && $key !== '') {
            $fs = (ctl_json_read('fire-state.json', []) ?: [])[$key] ?? null;
            if (is_array($fs) && str_ends_with((string) ($fs['via'] ?? ''), '(queue)') && empty($fs['webhook_sent'])) {
                $why = 'گامِ ۳ در مهلت تمام نشد (مجری در حالتِ صف است و نشانیِ بیدارباشِ فوری در گاوصندوقِ هاستِ آلمان ثبت نشده)';
            }
        }
        btn_fail($s, $why, $stage);
    }
}
