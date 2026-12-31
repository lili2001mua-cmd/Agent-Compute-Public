<?php
declare(strict_types=1);
// prompts.php — مولدِ زندهٔ پرامپت‌های درختِ پیشرفت، شاخه‌های ابزارهای پیشنهادی و برداشتِ روزانه (گامِ ۱ و ۲).
// منبعِ حقیقتِ قابلِ ویرایش روی main: Agent-Project-Backup/Memory-Workflow/trainer-prompts/templates.json
// هر تغییر در آن فایل بدونِ نیاز به ساختِ APK تازه یا دیپلویِ دوباره، ظرفِ حداکثر ۶۰ ثانیه برای اپ فعال می‌شود.

const CTL_PROMPT_STAGES = [
    'daily_harvest' => 'برداشتِ روزانه (گامِ ۱ و ۲)',
    'analyze'       => '۳ · تحلیل و نگاشت',
    'apply_branch'  => 'اعمالِ یک شاخه از ابزارهای پیشنهادی',
    'apply_mapping' => 'اعمالِ کاملِ نگاشت',
    'step36'        => '۳٫۶ · آزمونِ سه‌گانه و پذیرش',
    'step38'        => '۳٫۸ · مسیریابیِ آینده و قفل‌ساز',
    'step4'         => '۴ · بستن و پاک‌کردن',
];

const CTL_PROMPT_TEMPLATES_REPO_PATH = 'Memory-Workflow/trainer-prompts/templates.json';

/** Extract concise archive summary (chat + message ids) from status.json for Step 4 Telegram purge instructions. */
function ctl_prompt_archive_hint(array $st): string {
    $arch = is_array($st['archive'] ?? null) ? $st['archive'] : [];
    if (!$arch) return 'در status.json هنوز فیلد archive ثبت نشده؛ در صورتِ وجود، پیام‌های بسته در کانالِ «Routine Trainer 1 & 2» را با step4_purge_channel بررسی کن.';
    $chat = trim((string) ($arch['chat_title'] ?? 'Routine Trainer 1 & 2'));
    $ids = [];
    foreach ((array) ($arch['message_ids'] ?? []) as $m) { if ((int) $m > 0) $ids[(int) $m] = true; }
    foreach ((array) ($arch['forwarded_ids'] ?? []) as $m) { if ((int) $m > 0) $ids[(int) $m] = true; }
    if (!empty($arch['analysis_message_id'])) $ids[(int) $arch['analysis_message_id']] = true;
    $idList = array_keys($ids);
    sort($idList);
    $link = trim((string) ($arch['link'] ?? ''));
    return "کانالِ «{$chat}»" . ($idList ? ' · شناسه‌های پیام: [' . implode(', ', $idList) . ']' : '') . ($link !== '' ? " · لینک: {$link}" : '');
}

/** Load live editable templates.json from Agent-Project-Backup@main (cached 60s on control-host). */
function ctl_load_prompt_templates(?callable $fetchFn = null): array {
    $cacheFile = function_exists('ctl_var') ? ctl_var('stage-prompts-cache.json') : null;
    if ($fetchFn === null && $cacheFile !== null && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 60) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && is_array($cached['stages'] ?? null)) return $cached;
    }
    $raw = $fetchFn !== null
        ? $fetchFn(CTL_PROMPT_TEMPLATES_REPO_PATH)
        : (function_exists('gh_file') ? gh_file(CTL_PROMPT_TEMPLATES_REPO_PATH) : null);
    if (is_string($raw) && trim($raw) !== '') {
        $doc = json_decode($raw, true);
        if (is_array($doc) && is_array($doc['stages'] ?? null)) {
            if ($fetchFn === null && $cacheFile !== null) {
                @file_put_contents($cacheFile . '.tmp', $raw, LOCK_EX);
                @rename($cacheFile . '.tmp', $cacheFile);
            }
            return $doc;
        }
    }
    return ['version' => 0, 'stages' => []];
}

/** Compute next Gregorian YYYY-MM-DD day safely. */
function ctl_prompt_next_day(string $date): string {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    if (!$dt) return $date;
    return $dt->modify('+1 day')->format('Y-m-d');
}

/**
 * Build a complete, self-contained Persian prompt from live editable templates.json (with built-in fallback).
 * Supports: daily_harvest (with Gregorian date), apply_branch (with branch metadata), and all bundle stages.
 */
function ctl_build_stage_prompt(
    string $key,
    string $stage,
    array $st = [],
    string $titleHint = '',
    array $extra = [],
    ?callable $fetchFn = null
): array {
    if (!isset(CTL_PROMPT_STAGES[$stage])) {
        throw new InvalidArgumentException('unsupported prompt stage');
    }
    if ($stage !== 'daily_harvest' && !preg_match('/^b[0-9]{1,8}$/', $key)) {
        throw new InvalidArgumentException('bad bundle key');
    }

    $tplDoc = ctl_load_prompt_templates($fetchFn);
    $stageNode = is_array($tplDoc['stages'][$stage] ?? null) ? $tplDoc['stages'][$stage] : [];
    $stageTitle = trim((string) ($stageNode['title'] ?? CTL_PROMPT_STAGES[$stage]));
    $tpl = (string) ($stageNode['template'] ?? '');

    $arch = is_array($st['archive'] ?? null) ? $st['archive'] : [];
    $topic = trim($titleHint !== '' ? $titleHint : (string) ($arch['topic'] ?? $st['topic'] ?? ''));
    $topicLine = $topic !== '' ? "موضوعِ بسته: «{$topic}»\n" : '';

    $date = trim((string) ($extra['date'] ?? ''));
    if ($stage === 'daily_harvest') {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) {
            $date = (new DateTimeImmutable('now', new DateTimeZone('+03:30')))->format('Y-m-d');
        }
    }
    $endDate = $date !== '' ? ctl_prompt_next_day($date) : '';
    $since = $date !== '' ? "{$date}T00:00:00+03:30" : '';
    $until = $endDate !== '' ? "{$endDate}T00:00:00+03:30" : '';

    $branchIndex  = trim((string) ($extra['branch_index'] ?? '1'));
    $branchTitle  = trim((string) ($extra['branch_title'] ?? 'شاخهٔ انتخاب‌شده'));
    $branchTarget = trim((string) ($extra['branch_target'] ?? 'طبقِ گزارشِ نگاشت'));
    $branchDesc   = trim((string) ($extra['branch_desc'] ?? 'طبقِ شرحِ همین شاخه در گزارشِ نگاشت'));

    $vars = [
        '{{key}}'           => $key,
        '{{stage}}'         => $stage,
        '{{stage_title}}'   => $stageTitle,
        '{{topic}}'         => $topic,
        '{{topic_line}}'    => $topicLine,
        '{{archive_hint}}'  => ctl_prompt_archive_hint($st),
        '{{date}}'          => $date,
        '{{end_date}}'      => $endDate,
        '{{since}}'         => $since,
        '{{until}}'         => $until,
        '{{branch_index}}'  => $branchIndex,
        '{{branch_title}}'  => $branchTitle,
        '{{branch_target}}' => $branchTarget,
        '{{branch_desc}}'   => $branchDesc,
    ];

    if ($tpl === '') {
        // Minimal resilient fallback if templates.json is temporarily unreadable
        if ($stage === 'daily_harvest') {
            $tpl = "⛔ فرمانِ مستقیمِ مالک: اجرای کاملِ گامِ ۱ و ۲ برای روزِ {{date}} (از {{since}} تا {{until}} تهران)، انتقال به Routine Trainer 1 & 2، پاک‌سازیِ منبع از Instant Saver، و هم‌گام‌سازیِ صفِ انتظار با `python3 Sys.scripts/nightly_pool.py index && python3 Sys.scripts/pool_reindex.py`.\n";
        } else {
            $tpl = "⛔ فرمانِ مستقیمِ مالک برای اجرای «{{stage_title}}» روی بستهٔ `{{key}}`\n{{topic_line}}۱. اول `python3 Sys.scripts/review_ledger.py start {{key}} {{stage}} --actor \"<نامِ هوشِ مصنوعی>\" --push`\n۲. فایل‌های `Memory-Workflow/intake-pool/reports/{{key}}.md` و `status.json` را بخوان و مرحله را کامل اجرا کن.\n۳. در پایان `python3 Sys.scripts/review_ledger.py done {{key}} {{stage}} --actor \"<نامِ هوشِ مصنوعی>\" --summary \"<خلاصه>\" --push`\n";
        }
    }

    $prompt = strtr($tpl, $vars);
    return [
        'ok' => true,
        'key' => $key,
        'stage' => $stage,
        'stage_title' => $stageTitle,
        'template_source' => !empty($stageNode['template']) ? 'repo:templates.json' : 'fallback',
        'prompt' => $prompt,
    ];
}
