<?php
declare(strict_types=1);
// aron_bridge_watch.php — Zero-Actions Germany-host executor & fast-poll watcher for ChatGPT Glass Room v2
// (`ChatGPT-Agent-Backup/aron-workspace/ops-bridge/`).
//
// Architecture (permanent <30s fix):
//   1) Called every ~10s inside bus_tick() (with GitHub ETag If-None-Match → 304 Not Modified = zero rate cost)
//      AND immediately on GitHub push webhook (`public_html/aron-bridge-hook.php`).
//   2) Dual-bridge safe: Bridge 1 (`ops.hohe1.ir`) is primary; Bridge 2 (`ops.hohedoc.ir`) stays in silent standby
//      while Bridge 1 is healthy (<15 min tick), automatically taking over if Bridge 1 stalls.
//   3) Native executor for `sync_and_draft` (yellow/doing) and `sync_and_approve` (green/done) over GitHub Git Data API:
//      - Preserves ALL security & human-approval locks (exact parity with aron_glass_room_sync.py + chapter-step-close.py):
//        * job_id allowlist regex (blocks path traversal)
//        * step range 528..560 & dynamic resolution in hub.json under aron-club
//        * employee allowlist & required model
//        * sync_and_approve REQUIRES owner_approved === true AND approval_quote (len >= 3)
//        * plain Persian report validation (<= 8 lines, no backticks/URLs/code/snake_case/bookish phrases)
//      - Atomic single-commit updates to Agent-Project-Backup (REPORT.md, steps.json, hub.json with progress rollup,
//        log.jsonl, STEPS.md, optional outputs.md) + atomic result commit to ChatGPT-Agent-Backup
//        (`ops-bridge/results/<job_id>.json` + synced chapter files).
//      - Non-blocking flock + idempotent results/ check prevents duplicate execution across webhook/poll/cron.
//      - Telegram alerts via ops_telegram() (fixed from broken ops_tg_send).

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/stranded.php';   // ops_gh(), ops_github_token()
require_once __DIR__ . '/routing.php';    // ops_routing_standby_check()

const ARON_BRIDGE_STEP_MIN = 528;
const ARON_BRIDGE_STEP_MAX = 560;
const ARON_BRIDGE_MAX_LINES = 8;
const ARON_BRIDGE_EMPTY_MARKER = '_هنوز گزارشی برای این گام ثبت نشده است._';
const ARON_BRIDGE_EMPLOYEES = ['claude', 'gemini', 'codex', 'grok', 'chatgpt', 'cursor'];
const ARON_BRIDGE_APPROVAL_JOBS = ['bazaar_publish', 'avatar_render', 'sync_and_approve'];
const ARON_BRIDGE_FAST_JOBS = ['sync_and_draft', 'sync_and_approve', 'bazaar_status'];
const ARON_BRIDGE_RUNNER_JOBS = ['build_apk', 'drive_ops', 'android_device_test', 'iran_fetch', 'web_preview'];
const ARON_BRIDGE_SUPPORTED_JOBS = [
    'sync_and_draft', 'sync_and_approve', 'build_apk', 'drive_ops',
    'android_device_test', 'iran_fetch', 'web_preview', 'bazaar_status', 'bazaar_publish', 'avatar_render',
];
const ARON_BRIDGE_WORKFLOW_MAP = [
    'drive_ops' => 'aron-drive-ops.yml',
    'android_device_test' => 'aron-android-device-test.yml',
];
const ARON_BRIDGE_POLL_MIN_S = 10;
const ARON_BRIDGE_STALL_CHECK_S = 300;   // every 5 min check queued/building jobs
const ARON_BRIDGE_STALL_RETRY_S = 1500;  // 25 min -> controlled retry + alert
const ARON_BRIDGE_STALL_FAIL_S = 3600;   // 60 min -> mark failed (stalled_timeout) + alert
const ARON_BRIDGE_MAX_RETRIES = 2;

function aron_job_lane(string $jtype): string {
    return in_array($jtype, ARON_BRIDGE_FAST_JOBS, true) ? 'fast' : 'heavy';
}

function aron_estimate_duration_s(string $jtype, array $job = []): int {
    if ($jtype === 'sync_and_draft' || $jtype === 'sync_and_approve') return 25;
    if ($jtype === 'drive_ops') return 45;
    if ($jtype === 'build_apk') return 300;
    if ($jtype === 'android_device_test') {
        $steps = is_array($job['steps'] ?? null) ? $job['steps'] : (is_array($job['actions'] ?? null) ? $job['actions'] : []);
        $hasBuild = false;
        foreach ($steps as $s) {
            if (is_array($s) && strtolower((string) ($s['action'] ?? '')) === 'build_and_install') {
                $hasBuild = true;
                break;
            }
        }
        return $hasBuild ? 240 : 120;
    }
    return 60;
}
const ARON_BRIDGE_BOOKISH = [
    'قرار بود بررسی شود',
    'قرار بود ساخته شود',
    'مورد بررسی قرار گرفت',
    'انجام گردید',
    'امتحان می‌گردد',
    'فعال گردد',
    'مختل گردید',
    'مطلع نگشت',
    'پاک‌سازی شد',
];

/** Exact Gregorian (Y, m, d) to Jalali YYYY-MM-DD (matches Sys.scripts/today-jalali.py). */
function aron_gregorian_to_jalali(int $gy, int $gm, int $gd): string {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return sprintf('%04d-%02d-%02d', $jy, $jm, $jd);
}

/** Today's Jalali date in Asia/Tehran (UTC+03:30). */
function aron_today_jalali(?int $ts = null): string {
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    $dt = $dt->setTimezone(new DateTimeZone('Asia/Tehran'));
    return aron_gregorian_to_jalali((int) $dt->format('Y'), (int) $dt->format('m'), (int) $dt->format('d'));
}

function aron_validate_job_id(string $jid): bool {
    return (bool) preg_match('/^[A-Za-z0-9._-]{1,80}$/', $jid) && !str_contains($jid, '..');
}

/** Port of Sys.scripts/lib/plain_step_report.py check_plain_persian(kind='report'). */
function aron_validate_report_body(string $text): array {
    $norm = str_replace(["\r\n", "\r"], "\n", $text);
    $lines = [];
    foreach (explode("\n", $norm) as $ln) {
        $t = trim($ln);
        if ($t !== '') $lines[] = $t;
    }
    if (!$lines) return [null, 'متنِ گزارش خالی است'];
    if (count($lines) === 1 && $lines[0] === ARON_BRIDGE_EMPTY_MARKER) {
        return [null, 'متنِ گزارش هنوز روی نشانگرِ خالی است'];
    }
    if (count($lines) > ARON_BRIDGE_MAX_LINES) {
        return [null, 'متنِ گزارش ' . count($lines) . ' خط دارد (سقفِ مجاز: ' . ARON_BRIDGE_MAX_LINES . ' خط)'];
    }
    $joined = implode("\n", $lines);
    $errs = [];
    if (str_contains($joined, '`')) $errs[] = 'بک‌تیکِ خام (`) در متنِ گزارش مجاز نیست';
    if (str_contains($joined, '⛔')) $errs[] = 'نشانگرِ داخلیِ ⛔ در متنِ گزارش مجاز نیست';
    if (preg_match('#https?://|/[a-z0-9_-]+\.(?:php|html|json)\b#i', $joined, $m)) {
        $errs[] = "نشانیِ فنی ({$m[0]}) در متنِ گزارش مجاز نیست";
    }
    if (preg_match('/\b[A-Za-z0-9_.-]+\.(?:php|sql|json|jsonl|txt|py|md|kt|kts|yml|yaml|sh|js|ts|css|html|xml|apk|zip)\b/i', $joined, $m)) {
        $errs[] = "نامِ فایلِ کدی ({$m[0]}) در متنِ گزارش مجاز نیست";
    }
    if (preg_match('/\b(?:SHOW\s+(?:GRANTS|TABLES|TRIGGERS)|ALL\s+PRIVILEGES|(?:AFTER|BEFORE)\s+(?:INSERT|UPDATE|DELETE)|JSON_OBJECT|CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE|SELECT\s+\*|INSERT\s+INTO)\b/', $joined, $m)) {
        $errs[] = "دستورِ کدی/SQL ({$m[0]}) در متنِ گزارش مجاز نیست";
    }
    if (preg_match('/\b[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/', $joined, $m)) {
        $errs[] = "شناسهٔ کدی ({$m[0]}) در متنِ گزارش مجاز نیست";
    }
    if (preg_match('/(?:کامیتِ?|commit)\s+[a-f0-9]{7,40}\b/iu', $joined, $m)) {
        $errs[] = "شمارهٔ کامیت ({$m[0]}) در متنِ گزارش مجاز نیست";
    }
    preg_match_all('/[A-Za-z]{2,}/', $joined, $lm);
    if (count($lm[0]) > 2) {
        $errs[] = 'واژه‌های لاتین بیش از حدِ مجازند (' . count($lm[0]) . ' واژه، سقفِ مجاز 2)';
    }
    foreach (ARON_BRIDGE_BOOKISH as $ph) {
        if (str_contains($joined, $ph)) {
            $errs[] = "عبارتِ خشک یا اداریِ «{$ph}» مجاز نیست";
        }
    }
    foreach ($lines as $idx => $ln) {
        if (mb_strlen($ln) > 260) {
            $errs[] = 'خطِ ' . ($idx + 1) . ' خیلی بلند است (سقف 260 نویسه)';
        }
    }
    if ($errs) return [null, 'قفلِ فارسیِ روان: ' . implode(' · ', $errs)];
    return [$joined, null];
}

function aron_parse_meta_comment(string $block): array {
    if (!preg_match('/<!--\s*(employee:[^>]+?)\s*-->/u', $block, $m, PREG_OFFSET_CAPTURE)) {
        return [[], null];
    }
    $meta = [];
    foreach (preg_split('/\s*·\s*/u', $m[1][0]) as $part) {
        $pos = strpos($part, ':');
        if ($pos === false) continue;
        $k = strtolower(trim(substr($part, 0, $pos)));
        $v = trim(substr($part, $pos + 1));
        if ($k !== '') $meta[$k] = $v;
    }
    return [$meta, ['offset' => $m[0][1], 'len' => strlen($m[0][0])]];
}

function aron_format_meta_comment(string $emp, string $model, string $date, ?string $state = null, ?string $approved = null): string {
    $parts = ['employee: ' . trim($emp), 'model: ' . trim($model), 'date: ' . trim($date)];
    if ($state !== null && $state !== '') $parts[] = 'state: ' . trim($state);
    if ($approved !== null && $approved !== '') $parts[] = 'approved: ' . trim($approved);
    return '<!-- ' . implode(' · ', $parts) . ' -->';
}

/** Update REPORT.md content in memory (exact parity with chapter-step-close.py update_report_md). */
function aron_update_report_md(string $md, int $stepNum, string $emp, string $model, string $today, string $mode, ?string $newBody = null): array {
    $md = str_replace(["\r\n", "\r"], "\n", $md);
    $marker = "<!-- step-num: {$stepNum} -->";
    $idx = strpos($md, $marker);
    if ($idx === false) {
        return ['ok' => false, 'error' => "نشانگرِ {$marker} در REPORT.md پیدا نشد"];
    }
    $after = $idx + strlen($marker);
    $rest = substr($md, $after);
    $secEnd = preg_match('/\n##\s+/', $rest, $nm, PREG_OFFSET_CAPTURE) ? ($after + $nm[0][1]) : strlen($md);
    $oldBlock = substr($md, $after, $secEnd - $after);
    [$oldMeta, $metaPos] = aron_parse_meta_comment($oldBlock);
    $oldBody = $metaPos !== null
        ? trim(substr($oldBlock, $metaPos['offset'] + $metaPos['len']))
        : trim($oldBlock);

    if ($newBody !== null && trim($newBody) !== '') {
        [$finalBody, $err] = aron_validate_report_body($newBody);
        if ($err !== null) return ['ok' => false, 'error' => $err];
    } else {
        [$finalBody, $err] = aron_validate_report_body($oldBody);
        if ($err !== null) {
            return ['ok' => false, 'error' => "در REPORT.md پیش‌نویسِ معتبری برای گامِ {$stepNum} نیست ({$err})"];
        }
    }

    $effDate = ($mode === 'approve' && !empty($oldMeta['date'])) ? $oldMeta['date'] : $today;
    $effEmp = $emp !== '' ? $emp : ($oldMeta['employee'] ?? '');
    $effModel = $model !== '' ? $model : ($oldMeta['model'] ?? '');
    if ($effEmp === '' || $effModel === '') {
        return ['ok' => false, 'error' => 'نامِ کارمند یا مدلِ هوشِ مصنوعی خالی است'];
    }

    $metaLine = $mode === 'draft'
        ? aron_format_meta_comment($effEmp, $effModel, $effDate, 'draft', null)
        : aron_format_meta_comment($effEmp, $effModel, $effDate, null, $today);

    $replacement = "\n{$metaLine}\n{$finalBody}\n";
    $newMd = substr($md, 0, $after) . $replacement . substr($md, $secEnd);
    if (!str_ends_with($newMd, "\n")) $newMd .= "\n";

    return [
        'ok' => true,
        'md' => $newMd,
        'employee' => $effEmp,
        'model' => $effModel,
        'date' => $effDate,
        'lines' => count(explode("\n", $finalBody)),
    ];
}

/** Recalculate operational chapter progress & parent folder rollups in hub.json (parity with chapter-step-close.py). */
function aron_recalc_hub_rollup(array &$proj): void {
    $nodes = &$proj['nodes'];
    if (!is_array($nodes)) return;
    $byId = [];
    $children = [];
    foreach ($nodes as $idx => $n) {
        $id = $n['id'] ?? '';
        if ($id !== '') $byId[$id] = $idx;
        $par = $n['parent'] ?? '';
        if ($par !== '') $children[$par][] = $id;
    }
    foreach ($nodes as $idx => &$n) {
        if (!empty($n['operational'])) {
            $sts = $n['steps'] ?? [];
            if (is_array($sts) && count($sts) > 0) {
                $done = 0;
                foreach ($sts as $s) if (($s['status'] ?? '') === 'done') $done++;
                $n['progress'] = (int) round(100 * $done / count($sts));
            } else {
                $n['progress'] = 0;
            }
        }
    }
    unset($n);

    $memo = [];
    $rollup = function (string $nid) use (&$rollup, &$nodes, $byId, $children, &$memo): ?int {
        if (array_key_exists($nid, $memo)) return $memo[$nid];
        if (!isset($byId[$nid])) return null;
        $idx = $byId[$nid];
        if (!empty($nodes[$idx]['operational'])) {
            $sts = $nodes[$idx]['steps'] ?? [];
            $val = (is_array($sts) && count($sts) > 0) ? (int) ($nodes[$idx]['progress'] ?? 0) : null;
            $memo[$nid] = $val;
            return $val;
        }
        $vals = [];
        foreach ($children[$nid] ?? [] as $cid) {
            $v = $rollup($cid);
            if ($v !== null) $vals[] = $v;
        }
        $val = count($vals) > 0 ? (int) round(array_sum($vals) / count($vals)) : 0;
        $nodes[$idx]['progress'] = $val;
        $memo[$nid] = $val;
        return $val;
    };
    foreach ($nodes as $n) {
        if (empty($n['operational']) && !empty($n['id'])) {
            $rollup((string) $n['id']);
        }
    }
}

/** Update a single step's status column in Memory-Workflow/projects-hub/STEPS.md. */
function aron_update_steps_md(string $stepsMd, int $stepNum, string $newStatus): string {
    $pat = '/^(\|\s*`' . $stepNum . '`\s*\|\s*`[^`]+`\s*\|\s*[^|]+\|\s*)`[a-z]+`(\s*\|.*)$/mu';
    return (string) preg_replace($pat, '$1`' . $newStatus . '`$2', $stepsMd, 1);
}

/** Resolve (project_slug, chapter_code) by step number in hub.json. */
function aron_resolve_step_in_hub(array $hub, int $stepNum): ?array {
    foreach ($hub['projects'] ?? [] as $p) {
        foreach ($p['nodes'] ?? [] as $n) {
            if (empty($n['operational'])) continue;
            foreach ($n['steps'] ?? [] as $st) {
                if ((int) ($st['num'] ?? 0) === $stepNum) {
                    return [(string) ($p['id'] ?? ''), (string) ($n['code'] ?? ''), (string) ($st['id'] ?? '')];
                }
            }
        }
    }
    return null;
}

/** Pure in-memory transformation for sync_and_draft / sync_and_approve (fully unit-testable). */
function aron_apply_step_files(
    array $job,
    array $hubData,
    string $reportMd,
    array $stepsData,
    string $logJsonl,
    string $stepsMd,
    ?string $today = null,
    ?string $nowIso = null
): array {
    $jtype = (string) ($job['job_type'] ?? '');
    $mode = $jtype === 'sync_and_approve' ? 'approve' : 'draft';
    $stepNum = (int) ($job['step'] ?? 0);
    $emp = strtolower(trim((string) ($job['employee'] ?? 'chatgpt')));
    $model = trim((string) ($job['model'] ?? 'gpt-5-codex'));
    $quote = trim((string) ($job['approval_quote'] ?? ''));
    $repText = isset($job['report']) ? trim((string) $job['report']) : null;
    if ($repText === '') $repText = null;

    if (!in_array($emp, ARON_BRIDGE_EMPLOYEES, true)) {
        return ['ok' => false, 'status' => 'error', 'message' => "کارمندِ غیرمجاز: {$emp}"];
    }
    if ($model === '') {
        return ['ok' => false, 'status' => 'error', 'message' => 'نامِ مدلِ هوشِ مصنوعی الزامی است.'];
    }
    if ($stepNum < ARON_BRIDGE_STEP_MIN || $stepNum > ARON_BRIDGE_STEP_MAX) {
        return ['ok' => false, 'status' => 'blocked_invalid_step', 'message' => 'شمارهٔ گام خارج از بازهٔ مجازِ آرون (528..560) است.'];
    }
    if ($mode === 'approve') {
        if (($job['owner_approved'] ?? false) !== true) {
            return ['ok' => false, 'status' => 'awaiting_owner_approval', 'message' => 'کارِ پرریسک (sync_and_approve) تا تأییدِ صریحِ کارفرما (owner_approved: true) اجرا نمی‌شود.'];
        }
        if (mb_strlen($quote) < 3) {
            return ['ok' => false, 'status' => 'blocked_missing_approval_quote', 'message' => 'نقلِ عینیِ تأییدِ کارفرما (approval_quote) الزامی است.'];
        }
    } elseif ($repText === null) {
        return ['ok' => false, 'status' => 'blocked_missing_report', 'message' => 'متنِ گزارشِ فارسی (report) برای زردکردنِ گام الزامی است.'];
    }

    $resolved = aron_resolve_step_in_hub($hubData, $stepNum);
    if ($resolved === null || $resolved[0] !== 'aron-club') {
        return ['ok' => false, 'status' => 'blocked_invalid_step', 'message' => "گامِ {$stepNum} در پروژهٔ aron-club داخلِ hub.json پیدا نشد."];
    }
    [$projSlug, $code] = $resolved;
    $reqChapter = trim((string) ($job['chapter'] ?? ''));
    if ($reqChapter !== '' && $reqChapter !== $code) {
        return ['ok' => false, 'status' => 'error', 'message' => "گامِ {$stepNum} متعلق به فصلِ {$code} است نه {$reqChapter}."];
    }

    $todayStr = $today ?? aron_today_jalali();
    $ts = $nowIso ?? gmdate('Y-m-d\TH:i:s\Z');

    // 1. Update REPORT.md first (fails cleanly before touching anything else)
    $repRes = aron_update_report_md($reportMd, $stepNum, $emp, $model, $todayStr, $mode, $mode === 'draft' ? $repText : ($repText ?: null));
    if (empty($repRes['ok'])) {
        return ['ok' => false, 'status' => 'error', 'message' => (string) ($repRes['error'] ?? 'خطا در به‌روزرسانیِ REPORT.md')];
    }
    $newStatus = $mode === 'approve' ? 'done' : 'doing';

    // 2. Update steps.json
    $stepId = "{$code}-{$stepNum}";
    $foundStep = false;
    foreach ($stepsData['steps'] as &$st) {
        if ((int) ($st['num'] ?? 0) === $stepNum) {
            $foundStep = true;
            if (!empty($st['id'])) $stepId = (string) $st['id'];
            $st['status'] = $newStatus;
            $st['employee'] = $repRes['employee'];
            $st['model'] = $repRes['model'];
            $st['note'] = '';
            break;
        }
    }
    unset($st);
    if (!$foundStep) {
        return ['ok' => false, 'status' => 'error', 'message' => "گامِ {$stepNum} در steps.json فصلِ {$code} پیدا نشد."];
    }

    // 3. Update hub.json + progress rollup
    $hubUpdated = false;
    foreach ($hubData['projects'] as &$p) {
        if (($p['id'] ?? '') !== $projSlug) continue;
        foreach ($p['nodes'] as &$n) {
            if (!empty($n['operational']) && ($n['code'] ?? '') === $code) {
                foreach ($n['steps'] as &$st) {
                    if ((int) ($st['num'] ?? 0) === $stepNum) {
                        $st['status'] = $newStatus;
                        $st['employee'] = $repRes['employee'];
                        $st['model'] = $repRes['model'];
                        $st['note'] = '';
                        $hubUpdated = true;
                        break;
                    }
                }
                unset($st);
            }
        }
        unset($n);
        aron_recalc_hub_rollup($p);
    }
    unset($p);
    if (!$hubUpdated) {
        return ['ok' => false, 'status' => 'error', 'message' => "گامِ {$stepNum} در hub.json پیدا نشد."];
    }
    $hubData['updated_utc'] = $ts;

    // 4. Append log.jsonl
    $rec = $mode === 'approve'
        ? [
            'ts' => $ts,
            'actor' => $repRes['employee'] . ':' . $repRes['model'],
            'kind' => 'approval',
            'step' => $stepId,
            'num' => $stepNum,
            'model' => $repRes['model'],
            'text' => "تأییدِ کاربر («{$quote}») در {$todayStr}؛ گامِ {$stepNum} سبز (done) شد و گزارشِ فصل با ابزار {$repRes['employee']} ({$repRes['model']}) مهر خورد.",
        ]
        : [
            'ts' => $ts,
            'actor' => $repRes['employee'] . ':' . $repRes['model'],
            'kind' => 'draft-report',
            'step' => $stepId,
            'num' => $stepNum,
            'model' => $repRes['model'],
            'text' => "پیش‌نویسِ گزارشِ گامِ {$stepNum} توسط {$repRes['employee']} ({$repRes['model']}) در REPORT.md ثبت شد (در انتظارِ تأییدِ سبزِ کاربر).",
        ];
    $newLog = rtrim(str_replace(["\r\n", "\r"], "\n", $logJsonl), "\n");
    $newLog = ($newLog === '' ? '' : $newLog . "\n") . json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    // 5. Update STEPS.md
    $newStepsMd = aron_update_steps_md($stepsMd, $stepNum, $newStatus);

    return [
        'ok' => true,
        'project' => $projSlug,
        'code' => $code,
        'step' => $stepNum,
        'mode' => $mode,
        'status' => $newStatus,
        'employee' => $repRes['employee'],
        'model' => $repRes['model'],
        'date' => $repRes['date'],
        'lines' => $repRes['lines'],
        'files' => [
            "Memory-Workflow/projects-hub/{$projSlug}/chapters/{$code}/REPORT.md" => $repRes['md'],
            "Memory-Workflow/projects-hub/{$projSlug}/chapters/{$code}/steps.json" => json_encode($stepsData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n",
            "Memory-Workflow/projects-hub/{$projSlug}/chapters/{$code}/log.jsonl" => $newLog,
            'Memory-Workflow/projects-hub/hub.json' => json_encode($hubData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n",
            'Memory-Workflow/projects-hub/STEPS.md' => $newStepsMd,
        ],
        'chapter_files' => [
            "aron-workspace/hub/chapters/{$code}/REPORT.md" => $repRes['md'],
            "aron-workspace/hub/chapters/{$code}/steps.json" => json_encode($stepsData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n",
            "aron-workspace/hub/chapters/{$code}/log.jsonl" => $newLog,
        ],
    ];
}

/** Atomic multi-file commit to any GitHub repo main branch via Git Data API (with retry on moved head). */
function aron_gh_commit_files(string $owner, string $repo, array $changes, string $message, ?callable $ghFn = null): array {
    $call = $ghFn ?? 'ops_gh';
    $base = "/repos/{$owner}/{$repo}/git/";
    for ($try = 0; $try < 4; $try++) {
        [$c, $ref] = $call('GET', $base . 'ref/heads/main');
        if ($c !== 200 || !is_array($ref)) return [false, "ref http={$c}"];
        $head = (string) ($ref['object']['sha'] ?? '');
        [$c, $cm] = $call('GET', $base . 'commits/' . $head);
        if ($c !== 200 || !is_array($cm)) return [false, "commit http={$c}"];
        $items = [];
        foreach ($changes as $path => $content) {
            [$cb, $b] = $call('POST', $base . 'blobs', ['content' => base64_encode($content), 'encoding' => 'base64']);
            if ($cb !== 201 || empty($b['sha'])) return [false, "blob {$path} http={$cb}"];
            $items[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $b['sha']];
        }
        [$ct, $t] = $call('POST', $base . 'trees', ['base_tree' => $cm['tree']['sha'], 'tree' => $items]);
        if ($ct !== 201 || empty($t['sha'])) return [false, "tree http={$ct}"];
        [$cc, $nc] = $call('POST', $base . 'commits', ['message' => $message, 'tree' => $t['sha'], 'parents' => [$head]]);
        if ($cc !== 201 || empty($nc['sha'])) return [false, "create-commit http={$cc}"];
        [$cu, ] = $call('PATCH', $base . 'refs/heads/main', ['sha' => $nc['sha'], 'force' => false]);
        if ($cu === 200) return [true, (string) $nc['sha']];
        usleep(300000);
    }
    return [false, 'ref_update_conflict'];
}

function aron_gh_get_raw(string $owner, string $repo, string $path, ?callable $ghFn = null): ?string {
    $call = $ghFn ?? 'ops_gh';
    [$c, $raw] = $call('GET', "/repos/{$owner}/{$repo}/contents/{$path}?ref=main", null, 'application/vnd.github.raw');
    return $c === 200 && is_string($raw) ? $raw : null;
}

/** Build an immediate receipt/queued status object for build_apk jobs (visible to ChatGPT in ops-bridge/results/). */
function aron_build_apk_receipt(array $job, string $jid, string $nowIso): array {
    $variant = strtolower(trim((string) ($job['variant'] ?? 'athlete')));
    if (!in_array($variant, ['athlete', 'coach'], true)) {
        return [
            'ok' => false,
            'job_id' => $jid,
            'job_type' => 'build_apk',
            'status' => 'error',
            'stage' => 'validation_failed',
            'variant' => $variant,
            'processed_utc' => $nowIso,
            'via' => 'ops-host-aron-bridge',
            'message' => "مقدار variant نامعتبر است ({$variant})؛ فقط athlete یا coach مجاز است.",
            'timeline' => [
                ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                ['stage' => 'error', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
            ],
        ];
    }
    $expectedPkg = $variant === 'coach' ? 'com.lili.aron.coach' : 'com.lili.workoutplayer';
    $expectedName = $variant === 'coach' ? 'آرون مربی' : 'آرون ورزشکار';
    return [
        'ok' => true,
        'job_id' => $jid,
        'job_type' => 'build_apk',
        'status' => 'queued',
        'stage' => 'queued',
        'variant' => $variant,
        'expected_package' => $expectedPkg,
        'expected_app_name' => $expectedName,
        'git_ref' => (string) ($job['git_ref'] ?? 'main'),
        'publish_iran_relay_24h' => (bool) ($job['publish_iran_relay_24h'] ?? false),
        'archive_source_to_drive' => (bool) ($job['archive_source_to_drive'] ?? false),
        'received_utc' => $nowIso,
        'last_activity_utc' => $nowIso,
        'processed_utc' => $nowIso,
        'retry_count' => 0,
        'via' => 'ops-host-aron-bridge',
        'message' => 'درخواست ساخت APK روی دیده‌بان هاست آلمان دریافت و صف‌بندی شد؛ آمادهٔ اجرا توسط مجری بیلد (aron_glass_room_sync.py process-ops) با امضای گاوصندوق.',
        'timeline' => [
            ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
            ['stage' => 'queued', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
        ],
    ];
}

/** Build an immediate receipt/queued status object for runner-backed jobs (drive_ops, android_device_test, iran_fetch, web_preview). */
function aron_runner_job_receipt(array $job, string $jid, string $jtype, string $nowIso): array {
    $base = [
        'job_id' => $jid,
        'job_type' => $jtype,
        'queue_lane' => aron_job_lane($jtype),
        'estimated_duration_s' => aron_estimate_duration_s($jtype, $job),
        'received_utc' => $nowIso,
        'last_activity_utc' => $nowIso,
        'processed_utc' => $nowIso,
        'retry_count' => 0,
        'via' => 'ops-host-aron-bridge',
    ];
    if ($jtype === 'drive_ops') {
        $action = strtolower(trim((string) ($job['action'] ?? $job['op'] ?? '')));
        $allowedActions = ['ls', 'meta', 'list', 'publish_iran_relay_24h'];
        if (!in_array($action, $allowedActions, true)) {
            return $base + [
                'ok' => false,
                'status' => 'unsupported_operation',
                'stage' => 'failed',
                'action' => $action,
                'error_reason' => "عملیات drive_ops «{$action}» پشتیبانی نمی‌شود (عملیات‌های مجاز: " . implode(', ', $allowedActions) . ').',
                'timeline' => [
                    ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                    ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                ],
            ];
        }
        if ($action === 'publish_iran_relay_24h') {
            $quote = trim((string) ($job['approval_quote'] ?? ''));
            if (($job['owner_approved'] ?? false) !== true || mb_strlen($quote) < 3) {
                return $base + [
                    'ok' => false,
                    'status' => 'awaiting_owner_approval',
                    'stage' => 'failed',
                    'action' => $action,
                    'error_reason' => 'ایجاد لینک موقت ۲۴ساعته از بایگانی درایو نیازمند تأیید صریح مالک (owner_approved: true + approval_quote) است.',
                    'timeline' => [
                        ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                        ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                    ],
                ];
            }
        }
        $base['action'] = $action;
        if (!empty($job['path'])) $base['path'] = (string) $job['path'];
        $base['executor'] = 'github-actions-oidc';
    } elseif ($jtype === 'android_device_test') {
        // Security lock: never allow exposing ADB ports, remote ADB hosts, or passing secrets/keystores
        foreach (['adb_host', 'adb_port', 'expose_adb', 'public_adb', 'keystore', 'keystore_password', 'signing_key'] as $forbidden) {
            if (!empty($job[$forbidden])) {
                return $base + [
                    'ok' => false,
                    'status' => 'blocked_security_policy',
                    'stage' => 'failed',
                    'error_reason' => "فیلدِ ممنوعهٔ «{$forbidden}» در درخواست android_device_test مسدود شد؛ هیچ درگاه عمومی ADB یا کلید/رمزی مجاز نیست.",
                    'timeline' => [
                        ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                        ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                    ],
                ];
            }
        }
        $steps = $job['steps'] ?? $job['actions'] ?? null;
        if (!is_array($steps) || count($steps) === 0) {
            return $base + [
                'ok' => false,
                'status' => 'invalid_request',
                'stage' => 'failed',
                'error_reason' => 'درخواست android_device_test باید آرایهٔ غیرخالی steps (یا actions) داشته باشد.',
                'timeline' => [
                    ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                    ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                ],
            ];
        }
        if (count($steps) > 40) {
            return $base + [
                'ok' => false,
                'status' => 'invalid_request',
                'stage' => 'failed',
                'error_reason' => 'تعداد گام‌های android_device_test بیش از سقف مجاز (۴۰ گام) است.',
                'timeline' => [
                    ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                    ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                ],
            ];
        }
        $base['executor'] = 'github-actions-kvm';
        if (!empty($job['device_state_key'])) $base['device_state_key'] = (string) $job['device_state_key'];
        $base['step_count'] = count($steps);
    }
    return $base + [
        'ok' => true,
        'status' => 'queued',
        'stage' => 'queued',
        'message' => "درخواست {$jtype} روی دیده‌بان هاست آلمان دریافت و برای اجرای خودکار صف‌بندی شد.",
        'timeline' => [
            ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
            ['stage' => 'queued', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
        ],
    ];
}

/** Check whether a GitHub Actions workflow already has an active (queued/in_progress/pending) run for the given job_id. */
function aron_find_active_workflow_run(string $owner, string $repo, string $workflow, string $jobId, ?callable $ghFn = null): ?array {
    if ($jobId === '') return null;
    $fn = $ghFn ?? 'ops_gh';
    [$code, $resp] = $fn('GET', "/repos/{$owner}/{$repo}/actions/workflows/{$workflow}/runs?per_page=15");
    if ($code !== 200 || !is_array($resp) || !is_array($resp['workflow_runs'] ?? null)) {
        return null;
    }
    $activeStatuses = ['queued', 'in_progress', 'waiting', 'pending', 'requested'];
    $needle = "({$jobId})";
    foreach ($resp['workflow_runs'] as $run) {
        if (!is_array($run)) continue;
        $status = (string) ($run['status'] ?? '');
        if (!in_array($status, $activeStatuses, true)) continue;
        $title = (string) ($run['display_title'] ?? $run['name'] ?? '');
        if (str_contains($title, $needle)) {
            return [
                'id' => (int) ($run['id'] ?? 0),
                'status' => $status,
                'created_at' => (string) ($run['created_at'] ?? ''),
                'title' => $title,
            ];
        }
    }
    return null;
}

/** Dispatch a dedicated GitHub Actions workflow on ChatGPT-Agent-Backup (zero secrets in ChatGPT, OIDC/KVM on runner). */
function aron_dispatch_github_workflow(string $owner, string $repo, string $workflow, array $inputs = [], ?callable $ghFn = null): array {
    $fn = $ghFn ?? 'ops_gh';
    $jobId = (string) ($inputs['job_id'] ?? '');
    if ($jobId !== '') {
        $activeRun = aron_find_active_workflow_run($owner, $repo, $workflow, $jobId, $fn);
        if ($activeRun !== null) {
            return [
                'ok' => true,
                'http' => 200,
                'workflow' => $workflow,
                'skipped_duplicate' => true,
                'active_run_id' => $activeRun['id'],
                'active_run_status' => $activeRun['status'],
                'error' => '',
            ];
        }
    }
    $body = ['ref' => 'main'];
    if (!empty($inputs)) $body['inputs'] = $inputs;
    [$code, $resp] = $fn('POST', "/repos/{$owner}/{$repo}/actions/workflows/{$workflow}/dispatches", $body);
    $ok = ($code === 204 || $code === 200 || $code === 201);
    return ['ok' => $ok, 'http' => $code, 'workflow' => $workflow, 'skipped_duplicate' => false, 'error' => $ok ? '' : (is_array($resp) ? (string) ($resp['message'] ?? "HTTP {$code}") : "HTTP {$code}")];
}

/** Drop a trigger file into sibling control.hohedoc.ir/var/aron-build-req/ so routine.hohe1.ir fires aron-build-apk within ~10s. */
function aron_enqueue_build_trigger(string $jid, string $variant, ?string $baseRoot = null): bool {
    $root = $baseRoot ?? (defined('OPS_ROOT') ? (string) realpath(OPS_ROOT) : '');
    if ($root === '') return false;
    $ctlVar = dirname($root) . '/control.hohedoc.ir/var';
    if (!is_dir($ctlVar)) return false;
    $qDir = $ctlVar . '/aron-build-req';
    if (!is_dir($qDir)) @mkdir($qDir, 0750, true);
    if (!is_dir($qDir)) return false;
    $file = $qDir . '/' . time() . '-' . $jid . '.json';
    $payload = json_encode(['job_id' => $jid, 'variant' => $variant, 'at' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return @file_put_contents($file, $payload, LOCK_EX) !== false;
}

/** Detect stalled queued/building/uploading jobs, perform bounded retry, or mark failed with explicit error_reason. */
function aron_check_stalled_results(string $owner, array $resultNames, int $nowTs, ?callable $ghFn = null, ?string $baseRoot = null): array {
    $active = [];
    $actions = [];
    foreach ($resultNames as $name) {
        if (!str_ends_with($name, '.json') || str_starts_with($name, 'blocked-')) continue;
        $raw = aron_gh_get_raw($owner, 'ChatGPT-Agent-Backup', "aron-workspace/ops-bridge/results/{$name}", $ghFn);
        if ($raw === null) continue;
        $res = json_decode($raw, true);
        if (!is_array($res)) continue;
        $st = (string) ($res['status'] ?? '');
        if (!in_array($st, ['queued', 'building', 'uploading', 'running', 'ready_for_build_runner'], true)) continue;

        $lastStr = (string) ($res['last_activity_utc'] ?? $res['processed_utc'] ?? $res['received_utc'] ?? '');
        $lastTs = $lastStr !== '' ? (int) strtotime($lastStr) : 0;
        $age = $lastTs > 0 ? max(0, $nowTs - $lastTs) : 0;
        $retries = (int) ($res['retry_count'] ?? 0);
        $jid = (string) ($res['job_id'] ?? pathinfo($name, PATHINFO_FILENAME));
        $jtype = (string) ($res['job_type'] ?? 'build_apk');
        $active[] = ['job_id' => $jid, 'job_type' => $jtype, 'status' => $st, 'age_s' => $age, 'retry_count' => $retries];

        if ($age >= ARON_BRIDGE_STALL_FAIL_S || ($age >= ARON_BRIDGE_STALL_RETRY_S && $retries >= ARON_BRIDGE_MAX_RETRIES)) {
            $freshRaw = aron_gh_get_raw($owner, 'ChatGPT-Agent-Backup', "aron-workspace/ops-bridge/results/{$name}", $ghFn);
            $fresh = $freshRaw !== null ? json_decode($freshRaw, true) : null;
            if (is_array($fresh) && in_array((string) ($fresh['status'] ?? ''), ['done', 'failed', 'unsupported_operation'], true)) {
                continue;
            }
            $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
            $tl = is_array($res['timeline'] ?? null) ? $res['timeline'] : [];
            $tl[] = ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-stall-monitor', 'reason' => 'stalled_timeout'];
            $res['status'] = 'failed';
            $res['stage'] = 'stalled_timeout';
            $res['finished_utc'] = $nowIso;
            $res['last_activity_utc'] = $nowIso;
            $res['processed_utc'] = $nowIso;
            $res['error_reason'] = "درخواست پس از {$age} ثانیه (و {$retries} تلاش مجدد) بدون پیشرفت متوقف ماند؛ نیاز به بررسی محیط رانر یا دیسپچر.";
            $res['timeline'] = $tl;
            aron_gh_commit_files(
                $owner, 'ChatGPT-Agent-Backup',
                ["aron-workspace/ops-bridge/results/{$name}" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
                "ops-bridge: ثبت توقف غیرعادی صف و بستن با وضعیت failed ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
                $ghFn
            );
            @ops_telegram("🚨 توقفِ صفِ پلِ آرون: درخواست {$jid} ({$jtype}) بیش از " . round($age / 60) . " دقیقه بی‌حرکت ماند و به وضعیت failed (stalled_timeout) منتقل شد.");
            $actions[] = ['job_id' => $jid, 'action' => 'marked_failed', 'age_s' => $age];
        } elseif ($age >= ARON_BRIDGE_STALL_RETRY_S && $retries < ARON_BRIDGE_MAX_RETRIES) {
            if (isset(ARON_BRIDGE_WORKFLOW_MAP[$jtype])) {
                $activeRun = aron_find_active_workflow_run($owner, 'ChatGPT-Agent-Backup', ARON_BRIDGE_WORKFLOW_MAP[$jtype], $jid, $ghFn);
                if ($activeRun !== null) {
                    $actions[] = [
                        'job_id' => $jid,
                        'action' => 'skipped_active_run',
                        'active_run_id' => $activeRun['id'],
                        'active_run_status' => $activeRun['status'],
                        'age_s' => $age,
                    ];
                    continue;
                }
            }
            $freshRaw = aron_gh_get_raw($owner, 'ChatGPT-Agent-Backup', "aron-workspace/ops-bridge/results/{$name}", $ghFn);
            $fresh = $freshRaw !== null ? json_decode($freshRaw, true) : null;
            if (is_array($fresh) && in_array((string) ($fresh['status'] ?? ''), ['done', 'failed', 'unsupported_operation'], true)) {
                continue;
            }
            $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
            $newRetries = $retries + 1;
            if (isset(ARON_BRIDGE_WORKFLOW_MAP[$jtype])) {
                $inputs = ['job_id' => $jid];
                if ($jtype === 'android_device_test') {
                    $inputs['api_level'] = (string) ($res['api_level'] ?? '35');
                }
                $dRes = aron_dispatch_github_workflow($owner, 'ChatGPT-Agent-Backup', ARON_BRIDGE_WORKFLOW_MAP[$jtype], $inputs, $ghFn);
                $triggered = !empty($dRes['ok']);
            } else {
                $triggered = aron_enqueue_build_trigger($jid, (string) ($res['variant'] ?? $jtype), $baseRoot);
            }
            $tl = is_array($res['timeline'] ?? null) ? $res['timeline'] : [];
            $tl[] = ['stage' => 'retry_dispatched', 'ts' => $nowIso, 'by' => 'ops-host-stall-monitor', 'retry' => $newRetries];
            $res['retry_count'] = $newRetries;
            $res['last_activity_utc'] = $nowIso;
            $res['processed_utc'] = $nowIso;
            $res['auto_dispatch_queued'] = $triggered;
            $res['message'] = "توقف بیش از ۲۵ دقیقه تشخیص داده شد؛ تلاش مجدد کنترل‌شده #{$newRetries} به دیسپچر ارسال شد.";
            $res['timeline'] = $tl;
            aron_gh_commit_files(
                $owner, 'ChatGPT-Agent-Backup',
                ["aron-workspace/ops-bridge/results/{$name}" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
                "ops-bridge: تلاش مجدد کنترل‌شده #{$newRetries} برای درخواست متوقف ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
                $ghFn
            );
            @ops_telegram("⚠️ هشدارِ طولانی‌شدنِ صفِ آرون: درخواست {$jid} ({$jtype}) بیش از " . round($age / 60) . " دقیقه در وضعیت {$st} ماند؛ تلاش مجدد #{$newRetries} ارسال شد.");
            $actions[] = ['job_id' => $jid, 'action' => 'retried', 'retry_count' => $newRetries, 'age_s' => $age];
        }
    }
    return ['active' => $active, 'actions' => $actions];
}

/** Process one pending request file end-to-end via GitHub API. */
function aron_process_one_request(string $owner, string $fileName, array $job, ?callable $ghFn = null): array {
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');
    $jtype = (string) ($job['job_type'] ?? '');
    $jid = (string) ($job['job_id'] ?? pathinfo($fileName, PATHINFO_FILENAME));
    $base = [
        'job_id' => $jid,
        'job_type' => $jtype,
        'queue_lane' => aron_job_lane($jtype),
        'estimated_duration_s' => aron_estimate_duration_s($jtype, $job),
        'received_utc' => $nowIso,
        'last_activity_utc' => $nowIso,
        'processed_utc' => $nowIso,
        'via' => 'ops-host-aron-bridge',
    ];

    if (!aron_validate_job_id($jid)) {
        $safe = substr((string) preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($fileName, PATHINFO_FILENAME)), 0, 60);
        $res = $base + ['status' => 'blocked_invalid_job_id', 'stage' => 'failed', 'error_reason' => 'شناسهٔ job_id نامعتبر و مسدود شد.'];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/blocked-{$safe}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: مسدودکردن شناسهٔ نامعتبر {$safe}\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }

    if (!in_array($jtype, ARON_BRIDGE_SUPPORTED_JOBS, true)) {
        $res = $base + [
            'ok' => false,
            'status' => 'unsupported_operation',
            'stage' => 'failed',
            'error_reason' => "نوعِ کارِ «{$jtype}» در پلِ ops-bridge پشتیبانی نمی‌شود. انواع مجاز: " . implode(', ', ARON_BRIDGE_SUPPORTED_JOBS),
            'timeline' => [
                ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
                ['stage' => 'failed', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
            ],
        ];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: اعلام صریح عملیات پشتیبانی‌نشده ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }

    if (in_array($jtype, ARON_BRIDGE_APPROVAL_JOBS, true) && ($job['owner_approved'] ?? false) !== true) {
        $res = $base + [
            'status' => 'awaiting_owner_approval',
            'stage' => 'failed',
            'message' => "کارِ پرریسک ({$jtype}) تا تأییدِ صریحِ کارفرما (owner_approved: true) اجرا نمی‌شود.",
        ];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: در انتظار تأیید کارفرما ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }

    if ($jtype === 'build_apk') {
        $receipt = aron_build_apk_receipt($job, $jid, $nowIso);
        if ($receipt['status'] === 'queued') {
            $triggered = aron_enqueue_build_trigger($jid, (string) ($receipt['variant'] ?? 'athlete'));
            $receipt['auto_dispatch_queued'] = $triggered;
            if ($triggered) {
                $receipt['message'] = 'درخواست ساخت APK روی دیده‌بان هاست آلمان دریافت و برای اجرای خودکار به دیسپچر ابری (routine.hohe1.ir → aron-build-apk) ارسال شد.';
            }
        }
        $statusLabel = $receipt['status'] === 'queued' ? 'ثبت رسید و ارسال به صف ساخت خودکار APK' : 'رد درخواست ساخت APK نامعتبر';
        [$okCgpt, $cErr] = aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: {$statusLabel} ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        if (!$okCgpt) {
            return $base + ['status' => 'transient_error', 'message' => "ثبت رسید build_apk ناموفق بود: {$cErr}"];
        }
        return $receipt;
    }

    if (in_array($jtype, ARON_BRIDGE_RUNNER_JOBS, true)) {
        $receipt = aron_runner_job_receipt($job, $jid, $jtype, $nowIso);
        $workflow = ARON_BRIDGE_WORKFLOW_MAP[$jtype] ?? null;
        if (($receipt['status'] ?? '') === 'queued') {
            if ($workflow !== null) {
                $receipt['dispatch_target'] = "github-actions:{$owner}/ChatGPT-Agent-Backup/{$workflow}";
                $receipt['message'] = "درخواست {$jtype} روی دیده‌بان هاست آلمان دریافت و به مجریِ اختصاصی ({$workflow}) ارسال شد.";
            } else {
                $triggered = aron_enqueue_build_trigger($jid, $jtype);
                $receipt['auto_dispatch_queued'] = $triggered;
                if ($triggered) {
                    $receipt['message'] = "درخواست {$jtype} روی دیده‌بان هاست آلمان دریافت و برای اجرای خودکار به دیسپچر ابری ارسال شد.";
                }
            }
        }
        $statusLabel = ($receipt['status'] ?? '') === 'queued' ? "ثبت رسید و صف‌بندی {$jtype}" : "رد یا مسدودسازی {$jtype}";
        [$okCgpt, $cErr] = aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: {$statusLabel} ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        if (!$okCgpt) {
            return $base + ['status' => 'transient_error', 'message' => "ثبت رسید {$jtype} ناموفق بود: {$cErr}"];
        }
        if (($receipt['status'] ?? '') === 'queued' && $workflow !== null) {
            $dInputs = ['job_id' => $jid];
            if ($jtype === 'android_device_test') {
                $dInputs['api_level'] = (string) ($job['api_level'] ?? '35');
            }
            $dRes = aron_dispatch_github_workflow($owner, 'ChatGPT-Agent-Backup', $workflow, $dInputs, $ghFn);
            $receipt['auto_dispatch_queued'] = !empty($dRes['ok']);
            $receipt['workflow_dispatch'] = $dRes;
            if (empty($dRes['ok'])) {
                ops_log("aron-bridge workflow dispatch failed for {$jid} ({$workflow}): " . ($dRes['error'] ?? 'unknown'));
            }
        }
        return $receipt;
    }

    if ($jtype !== 'sync_and_draft' && $jtype !== 'sync_and_approve') {
        $res = $base + [
            'status' => 'queued_for_host_bridge',
            'stage' => 'queued',
            'message' => "درخواستِ تأییدشدهٔ {$jtype} دریافت و برای مجریِ هاست صف‌بندی شد.",
        ];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: صف‌بندی درخواست {$jtype} ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }

    $hubRaw = aron_gh_get_raw($owner, 'Agent-Project-Backup', 'Memory-Workflow/projects-hub/hub.json', $ghFn);
    $stepsMdRaw = aron_gh_get_raw($owner, 'Agent-Project-Backup', 'Memory-Workflow/projects-hub/STEPS.md', $ghFn);
    $hubData = $hubRaw !== null ? json_decode($hubRaw, true) : null;
    if (!is_array($hubData) || $stepsMdRaw === null) {
        return $base + ['status' => 'transient_error', 'message' => 'خواندن hub.json یا STEPS.md از گیت‌هاب ناموفق بود.'];
    }

    $stepNum = (int) ($job['step'] ?? 0);
    $resolved = aron_resolve_step_in_hub($hubData, $stepNum);
    if ($resolved === null || $resolved[0] !== 'aron-club') {
        $res = $base + ['status' => 'blocked_invalid_step', 'step' => $stepNum, 'message' => "شمارهٔ گام ({$stepNum}) در aron-club معتبر نیست."];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: رد درخواست با شماره گام نامعتبر ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }
    $code = $resolved[1];

    $repRaw = aron_gh_get_raw($owner, 'Agent-Project-Backup', "Memory-Workflow/projects-hub/aron-club/chapters/{$code}/REPORT.md", $ghFn);
    $stRaw = aron_gh_get_raw($owner, 'Agent-Project-Backup', "Memory-Workflow/projects-hub/aron-club/chapters/{$code}/steps.json", $ghFn);
    $logRaw = aron_gh_get_raw($owner, 'Agent-Project-Backup', "Memory-Workflow/projects-hub/aron-club/chapters/{$code}/log.jsonl", $ghFn) ?? '';
    $stData = $stRaw !== null ? json_decode($stRaw, true) : null;
    if ($repRaw === null || !is_array($stData)) {
        return $base + ['status' => 'transient_error', 'message' => "خواندن فایل‌های فصلِ {$code} از گیت‌هاب ناموفق بود."];
    }

    $applied = aron_apply_step_files($job, $hubData, $repRaw, $stData, $logRaw, $stepsMdRaw);
    if (empty($applied['ok'])) {
        $res = $base + [
            'status' => (string) ($applied['status'] ?? 'error'),
            'step' => $stepNum,
            'message' => (string) ($applied['message'] ?? 'خطای اعتبارسنجی'),
        ];
        aron_gh_commit_files(
            $owner, 'ChatGPT-Agent-Backup',
            ["aron-workspace/ops-bridge/results/{$jid}.json" => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"],
            "ops-bridge: خطای اعتبارسنجی در {$jid}\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api",
            $ghFn
        );
        return $res;
    }

    // Optional safe sync of outputs.md from ChatGPT-Agent-Backup -> Agent-Project-Backup
    $apbFiles = $applied['files'];
    $wsOutputs = aron_gh_get_raw($owner, 'ChatGPT-Agent-Backup', "aron-workspace/hub/chapters/{$code}/outputs.md", $ghFn);
    if ($wsOutputs !== null && trim($wsOutputs) !== '') {
        $apbOutputs = aron_gh_get_raw($owner, 'Agent-Project-Backup', "Memory-Workflow/projects-hub/aron-club/chapters/{$code}/outputs.md", $ghFn);
        if ($apbOutputs !== $wsOutputs) {
            $apbFiles["Memory-Workflow/projects-hub/aron-club/chapters/{$code}/outputs.md"] = $wsOutputs;
        }
    }

    $verb = $applied['mode'] === 'approve' ? 'سبزکردن' : 'زردکردن';
    $apbMsg = "feat(aron-club): {$verb} خودکار گام {$stepNum} ({$code}) از پل ops-bridge\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api";
    [$okApb, $shaOrErr] = aron_gh_commit_files($owner, 'Agent-Project-Backup', $apbFiles, $apbMsg, $ghFn);
    if (!$okApb) {
        return $base + ['status' => 'transient_error', 'step' => $stepNum, 'message' => "ثبت در Agent-Project-Backup ناموفق بود: {$shaOrErr}"];
    }

    $summaryOut = json_encode([
        'ok' => true,
        'project' => 'aron-club',
        'code' => $code,
        'step' => $stepNum,
        'mode' => $applied['mode'],
        'status' => $applied['status'],
        'employee' => $applied['employee'],
        'model' => $applied['model'],
        'date' => $applied['date'],
        'lines' => $applied['lines'],
        'central_commit' => substr($shaOrErr, 0, 10),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    $doneIso = gmdate('Y-m-d\TH:i:s\Z');
    $resultObj = $base + [
        'status' => 'done',
        'stage' => 'done',
        'step' => $stepNum,
        'step_status' => $applied['status'],
        'rc' => 0,
        'central_commit' => substr($shaOrErr, 0, 10),
        'finished_utc' => $doneIso,
        'output' => $summaryOut,
        'stderr' => '',
        'timeline' => [
            ['stage' => 'received', 'ts' => $nowIso, 'by' => 'ops-host-aron-bridge'],
            ['stage' => 'central_synced', 'ts' => $doneIso, 'by' => 'ops-host-aron-bridge', 'commit' => substr($shaOrErr, 0, 10)],
            ['stage' => 'done', 'ts' => $doneIso, 'by' => 'ops-host-aron-bridge'],
        ],
    ];
    $resultObj['last_activity_utc'] = $doneIso;
    $resultObj['processed_utc'] = $doneIso;

    $cgptFiles = $applied['chapter_files'];
    $cgptFiles["aron-workspace/ops-bridge/results/{$jid}.json"] = json_encode($resultObj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    $cgptMsg = "chore(aron-workspace): ثبت نتیجهٔ خودکار {$verb} گام {$stepNum} ({$jid})\n\nEmployee-Type: ops-host\nWriter: system-scaffolder · ci\nVia: api";
    [$okCgpt, $cErr] = aron_gh_commit_files($owner, 'ChatGPT-Agent-Backup', $cgptFiles, $cgptMsg, $ghFn);
    if (!$okCgpt) {
        ops_log("aron-bridge cgpt result commit failed for {$jid}: {$cErr}");
        $resultObj['result_commit_error'] = $cErr;
    }
    return $resultObj;
}

/** Partition and order pending jobs so lightweight fast-lane ops (sync_and_draft/sync_and_approve/bazaar_status) always run before heavy jobs. */
function aron_order_pending_jobs(array $jobsByName): array {
    $fast = [];
    $heavy = [];
    foreach ($jobsByName as $name => $job) {
        $jt = is_array($job) ? (string) ($job['job_type'] ?? '') : '';
        if (aron_job_lane($jt) === 'fast') {
            $fast[$name] = $job;
        } else {
            $heavy[$name] = $job;
        }
    }
    ksort($fast);
    ksort($heavy);
    return $fast + $heavy;
}

/** Decide whether ETag If-None-Match may be used (MUST bypass when pending items remain to prevent 304 starvation deadlock). */
function aron_effective_req_etag(array $prev, bool $force): string {
    if ($force) return '';
    if (!empty($prev['pending']) || ((int) ($prev['pending_count'] ?? 0)) > 0) return '';
    return (string) ($prev['req_etag'] ?? '');
}

/** Fast ETag poll + automated executor. Safe to call every ~10s from bus_tick() or immediately from webhook. */
function ops_aron_bridge_watch_tick(bool $force = false): array {
    $statePath = ops_var('aron-bridge-watch.json');
    $prev = @json_decode((string) @file_get_contents($statePath), true);
    if (!is_array($prev)) $prev = [];
    $now = time();

    if (!$force && isset($prev['checked_at']) && ($now - (int) $prev['checked_at']) < ARON_BRIDGE_POLL_MIN_S) {
        return $prev;
    }

    // Dual-bridge guard: Bridge 1 (ops.hohe1.ir) is primary; Bridge 2 (ops.hohedoc.ir) stays silent while Bridge 1 is healthy
    $sb = $prev['standby'] ?? null;
    if (!is_array($sb) || ($now - (int) ($sb['checked_at'] ?? 0)) >= 120 || $force) {
        $sb = ops_routing_standby_check();
    }
    if (!empty($sb['standby'])) {
        $out = $prev;
        $out['checked_at'] = $now;
        $out['status'] = 'standby';
        $out['standby'] = $sb;
        @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $out;
    }

    $lock = @fopen(ops_var('aron-bridge.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return $prev + ['status' => 'busy'];
    }

    try {
        $t0 = microtime(true);
        $token = ops_github_token();
        $owner = function_exists('hv_owner') ? hv_owner(__DIR__ . '/..') : '';
        if ($token === '' || $owner === '') {
            $out = $prev + ['checked_at' => $now, 'status' => 'skipped_no_token_or_owner', 'standby' => $sb];
            @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return $out;
        }

        // ETag check on requests directory (304 Not Modified = zero GitHub API rate cost!)
        // Bypass ETag whenever pending items exist so a transient error can never deadlock behind 304.
        $etag = aron_effective_req_etag($prev, $force);
        $reqUrl = "https://api.github.com/repos/{$owner}/ChatGPT-Agent-Backup/contents/aron-workspace/ops-bridge/requests?ref=main";
        $hdrs = [
            "Authorization: Bearer {$token}",
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: holding-ops-aron-bridge/2.1',
        ];
        if ($etag !== '') $hdrs[] = "If-None-Match: {$etag}";
        $newEtag = '';
        $ch = curl_init($reqUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$newEtag) {
                if (stripos($line, 'etag:') === 0) $newEtag = trim(substr($line, 5));
                return strlen($line);
            },
        ]);
        $body = (string) curl_exec($ch);
        $rc1 = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rc1 === 304) {
            $out = $prev;
            $out['checked_at'] = $now;
            $out['status'] = 'ok_304';
            $out['standby'] = $sb;
            $out['etag_304_hits'] = (int) ($prev['etag_304_hits'] ?? 0) + 1;
            if ($force || ($now - (int) ($prev['stall_checked_at'] ?? 0)) >= ARON_BRIDGE_STALL_CHECK_S) {
                [$rcS, $ressS] = ops_gh('GET', "/repos/{$owner}/ChatGPT-Agent-Backup/contents/aron-workspace/ops-bridge/results?ref=main");
                if ($rcS === 200 && is_array($ressS)) {
                    $rNames = array_values(array_filter(array_map(fn($x) => is_array($x) ? (string) ($x['name'] ?? '') : '', $ressS)));
                    $stall = aron_check_stalled_results($owner, $rNames, $now);
                    $out['stall_checked_at'] = $now;
                    $out['active_queue'] = $stall['active'];
                    if (!empty($stall['actions'])) {
                        $out['last_stall_actions'] = $stall['actions'];
                    }
                }
            }
            @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return $out;
        }
        if ($rc1 !== 200) {
            $out = $prev;
            $out['checked_at'] = $now;
            $out['status'] = "github_http_{$rc1}";
            $out['standby'] = $sb;
            @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return $out;
        }

        $reqs = json_decode($body, true);
        if (!is_array($reqs)) $reqs = [];
        [$rc2, $ress] = ops_gh('GET', "/repos/{$owner}/ChatGPT-Agent-Backup/contents/aron-workspace/ops-bridge/results?ref=main");
        $doneSet = [];
        if ($rc2 === 200 && is_array($ress)) {
            foreach ($ress as $item) {
                if (is_array($item) && isset($item['name'])) $doneSet[(string) $item['name']] = true;
            }
        }

        $pendingNames = [];
        foreach ($reqs as $item) {
            if (!is_array($item) || !isset($item['name'])) continue;
            $name = (string) $item['name'];
            if (!str_ends_with($name, '.json') || str_ends_with($name, '.template.json')) continue;
            if (!isset($doneSet[$name])) $pendingNames[] = $name;
        }
        sort($pendingNames);

        // Preload pending JSONs so fast-lane ops (sync_and_draft, sync_and_approve, bazaar_status) ALWAYS run before heavy ops.
        $loadedJobs = [];
        $stillPending = [];
        $transientErrors = [];
        foreach ($pendingNames as $name) {
            $raw = aron_gh_get_raw($owner, 'ChatGPT-Agent-Backup', "aron-workspace/ops-bridge/requests/{$name}");
            $job = $raw !== null ? json_decode($raw, true) : null;
            if (!is_array($job)) {
                $stillPending[] = $name;
                $transientErrors[] = ['file' => $name, 'error' => 'failed_to_read_request_json', 'at' => gmdate('c')];
                continue;
            }
            $loadedJobs[$name] = $job;
        }
        $orderedJobs = aron_order_pending_jobs($loadedJobs);

        $processedNow = [];
        $deferredAlerts = [];
        $alerted = is_array($prev['alerted'] ?? null) ? $prev['alerted'] : [];
        $processedTotal = (int) ($prev['processed_total'] ?? 0);

        foreach ($orderedJobs as $name => $job) {
            $r = aron_process_one_request($owner, $name, $job);
            $st = (string) ($r['status'] ?? '');
            if ($st === 'deferred_non_step_job') {
                $stillPending[] = $name;
                if (!in_array($name, $alerted, true)) $deferredAlerts[] = $name;
            } elseif ($st === 'transient_error') {
                $stillPending[] = $name;
                $errMsg = (string) ($r['message'] ?? 'transient_error');
                $transientErrors[] = ['file' => $name, 'error' => $errMsg, 'at' => gmdate('c')];
                ops_log("aron-bridge transient error on {$name}: {$errMsg}");
            } else {
                $processedNow[] = [
                    'file' => $name,
                    'job_id' => $r['job_id'] ?? $name,
                    'lane' => $r['queue_lane'] ?? aron_job_lane((string) ($r['job_type'] ?? '')),
                    'status' => $st,
                    'step' => $r['step'] ?? null,
                ];
                $processedTotal++;
                $doneSet[$name] = true;
                $elapsed = round(microtime(true) - $t0, 2);
                ops_log("aron-bridge processed {$name} status={$st} in {$elapsed}s");
                if ($st === 'done' && !empty($r['step'])) {
                    $badge = ($r['step_status'] ?? '') === 'done' ? '🟢 سبز (done)' : '🟡 زرد (doing)';
                    @ops_telegram("✅ پلِ خودکارِ آرون: گامِ {$r['step']} در {$elapsed} ثانیه {$badge} شد.\nدرخواست: {$name}");
                } elseif ($st === 'queued' && in_array((string) ($r['job_type'] ?? ''), ARON_BRIDGE_RUNNER_JOBS, true)) {
                    $jt = (string) ($r['job_type'] ?? 'job');
                    @ops_telegram("📦 درخواست {$jt} دریافت و در results/{$name} صف‌بندی شد.\nاجرا: python3 Application-Backup/Sys.scripts/aron_glass_room_sync.py process-ops");
                }
            }
        }

        if ($deferredAlerts) {
            $msg = "🔔 درخواستِ غیرگامی در پلِ اتاقکِ شیشه‌ایِ آرون:\n• "
                 . implode("\n• ", $deferredAlerts)
                 . "\nاجرا: python3 Sys.scripts/aron_glass_room_sync.py process-ops";
            if (@ops_telegram($msg)) {
                $alerted = array_values(array_unique(array_merge($alerted, $deferredAlerts)));
            }
        }

        $stallInfo = ['active' => $prev['active_queue'] ?? [], 'actions' => []];
        $stallCheckedAt = (int) ($prev['stall_checked_at'] ?? 0);
        if ($force || ($now - $stallCheckedAt) >= ARON_BRIDGE_STALL_CHECK_S) {
            $stallInfo = aron_check_stalled_results($owner, array_keys($doneSet), $now);
            $stallCheckedAt = $now;
        }

        $latency = round(microtime(true) - $t0, 2);
        // Never persist req_etag if any pending items remain; otherwise next poll gets 304 and starves them.
        $savedEtag = empty($stillPending) ? ($newEtag !== '' ? $newEtag : $etag) : '';
        $out = [
            'checked_at' => $now,
            'status' => 'ok',
            'standby' => $sb,
            'req_etag' => $savedEtag,
            'etag_304_hits' => (int) ($prev['etag_304_hits'] ?? 0),
            'pending_count' => count($stillPending),
            'pending' => $stillPending,
            'last_transient_error' => !empty($transientErrors) ? end($transientErrors) : ($prev['last_transient_error'] ?? null),
            'active_queue' => $stallInfo['active'],
            'stall_checked_at' => $stallCheckedAt,
            'last_stall_actions' => !empty($stallInfo['actions']) ? $stallInfo['actions'] : ($prev['last_stall_actions'] ?? []),
            'alerted' => array_slice($alerted, -50),
            'processed_total' => $processedTotal,
            'last_processed' => $processedNow ? $processedNow : ($prev['last_processed'] ?? []),
            'last_processed_utc' => $processedNow ? gmdate('c') : ($prev['last_processed_utc'] ?? null),
            'last_latency_s' => $latency,
        ];
        @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $out;
    } finally {
        flock($lock, LOCK_UN);
    }
}
