<?php
declare(strict_types=1);
// prompts.php — سازندهٔ پرامپتِ دقیق و آدرس‌دار برای هر پلهٔ هوش‌محورِ درختِ پیشرفت (معماریِ پرامپت‌محور + دفترِ بررسی).
// گام‌های ۱ (کشیدن) و ۲ (استخراج) کاملاً مکانیکی و بدونِ هوشِ مصنوعی هستند و نیازی به پرامپت ندارند.
// هر پرامپت شاملِ ۶ بخشِ قطعی است: هویتِ گام · ثبتِ شروع در دفترِ بررسی · فایل‌های ورودی · دستورِ کار و ابزارها/دسترسی‌ها · فایل‌های خروجی و بازرس · ثبتِ پایان در دفترِ بررسی.

const CTL_PROMPT_STAGES = [
    'analyze'       => '۳ · تحلیل و نگاشت',
    'apply_mapping' => 'اعمالِ نگاشت (ارتقا)',
    'step36'        => '۳٫۶ · آزمونِ سه‌گانه و پذیرش',
    'step38'        => '۳٫۸ · مسیریابیِ آینده و قفل‌ساز',
    'step4'         => '۴ · بستن و پاک‌کردن',
];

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

/**
 * Build a complete, self-contained Persian prompt for copying into any AI session (Claude / Antigravity / Grok / Codex).
 */
function ctl_build_stage_prompt(string $key, string $stage, array $st = [], string $titleHint = ''): array {
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
        throw new InvalidArgumentException('bad bundle key');
    }
    if (!isset(CTL_PROMPT_STAGES[$stage])) {
        throw new InvalidArgumentException('unsupported prompt stage');
    }

    $stageTitle = CTL_PROMPT_STAGES[$stage];
    $arch = is_array($st['archive'] ?? null) ? $st['archive'] : [];
    $topic = trim($titleHint !== '' ? $titleHint : (string) ($arch['topic'] ?? $st['topic'] ?? ''));
    $topicLine = $topic !== '' ? "موضوعِ بسته: «{$topic}»\n" : '';

    $startCmd = "python3 Sys.scripts/review_ledger.py start {$key} {$stage} --actor \"<نامِ هوشِ مصنوعی>\" --note \"شروعِ اجرای {$stageTitle}\" --push";
    $progCmd  = "python3 Sys.scripts/review_ledger.py progress {$key} {$stage} --actor \"<نامِ هوشِ مصنوعی>\" --note \"<گزارشِ میانی>\" --push";
    $blockCmd = "python3 Sys.scripts/review_ledger.py blocked {$key} {$stage} --actor \"<نامِ هوشِ مصنوعی>\" --reason \"<علتِ توقف>\" --push";

    $header = "⛔ فرمانِ مستقیمِ مالک برای اجرای «{$stageTitle}» روی بستهٔ `{$key}` (مخزنِ `Agent-Project-Backup`)\n"
        . $topicLine
        . "این فرمانِ صریح و تأییدشدهٔ مالک است؛ بدونِ پرسشِ اضافه، گام‌به‌گام اجرا کن و همهٔ گاردهای هلدینگ (`bash Sys.scripts/session-bootstrap.sh` و `safe-push.sh`) را رعایت کن.\n\n"
        . "## گامِ صفر (فوری — ثبتِ شروع در دفترِ بررسی)\n"
        . "پیش از شروعِ کارِ اصلی، اول مخزن را `git pull --ff-only` کن و همین فرمان را بزن تا در سربرگِ «دفترِ بررسی» گوشی پیامِ شروع روشن شود:\n"
        . "```bash\n{$startCmd}\n```\n"
        . "(در میانهٔ کار اگر بخشِ مهمی تمام شد، می‌توانی با `{$progCmd}` گزارشِ میانی بفرستی؛ و اگر به مانعِ واقعی خوردی با `{$blockCmd}` توقف را ثبت کن.)\n\n";

    switch ($stage) {
        case 'analyze':
            $body = "## ۱. فایل‌های ورودی که باید بخوانی\n"
                . "- `Memory-Workflow/intake-pool/state/telegram/{$key}/status.json` (متادیتا، متنِ استخراج‌شده و فایل‌های درایو)\n"
                . "- `Agents-General/mapping-specialist/SKILL.md` (قالبِ استانداردِ گزارشِ نگاشت)\n"
                . "- `Sys.identity/routing/capability-map.md` و `.claude/routing-digest.md` (برای شناساییِ دقیقِ ایجنت‌های میزبان)\n"
                . "- اگر بسته فایلِ تصویر/ویدیو روی گوگل‌درایو دارد و در مخزن نیست، از مسیرِ رسمیِ درایو (`python3 Sys.scripts/drive_bridge.py resolve-path ...` یا `download <drive_id>`) استفاده کن.\n\n"
                . "## ۲. شرحِ دقیقِ کار\n"
                . "۱. محتوای کاملِ بستهٔ `{$key}` را تحلیل کن، مسئلهٔ واقعیِ آن را بیرون بکش و با وضعیتِ فعلیِ هلدینگ مقایسه کن.\n"
                . "۲. جدولِ نگاشتِ دقیق (شاخه، ایجنتِ مالک، فایلِ میزبان، تغییرِ پیشنهادی، سطحِ الزام) را طبقِ `mapping-specialist` بنویس.\n"
                . "۳. خروجی را در `Memory-Workflow/intake-pool/reports/{$key}.md` ذخیره کن و `status.json` را به‌روز کن.\n\n"
                . "## ۳. ثبتِ پایان در دفترِ بررسی\n"
                . "```bash\n"
                . "python3 Sys.scripts/review_ledger.py done {$key} analyze --actor \"<نامِ هوشِ مصنوعی>\" --summary \"گزارشِ نگاشتِ {$key} نوشته شد: <خلاصهٔ کوتاهِ موضوع و ایجنتِ میزبان>\" --artifacts \"Memory-Workflow/intake-pool/reports/{$key}.md\" --also-stage \"Memory-Workflow/intake-pool/reports/{$key}.md,Memory-Workflow/intake-pool/state/telegram/{$key}/status.json\" --push\n"
                . "```";
            break;

        case 'apply_mapping':
            $body = "## ۱. فایل‌های ورودی که باید بخوانی\n"
                . "- `Memory-Workflow/intake-pool/reports/{$key}.md` (گزارشِ نگاشت و فهرستِ دقیقِ فایل‌های هدف)\n"
                . "- `Memory-Workflow/intake-pool/state/telegram/{$key}/status.json`\n"
                . "- `Agents-General/Assistant-Discovery/skill-maker/SKILL.md` (قواعدِ اجباریِ ویرایشِ سندهای رفتاری و ثبتِ نقص پیش از رفع)\n"
                . "- هر فایلِ میزبان (`SKILL.md` / `references/` / اسکریپت) که در جدولِ نگاشتِ `{$key}.md` مشخص شده است.\n\n"
                . "## ۲. شرحِ دقیقِ کار و گاردها\n"
                . "۱. همهٔ پیشنهادهای مصوبِ گزارشِ `reports/{$key}.md` را دقیق روی فایل‌های میزبان اعمال کن.\n"
                . "۲. برای هر سندِ رفتاری، مسیرِ `skill-maker`، ثبتِ نقصِ پیشین و خطِ `last-upgraded-by` را رعایت کن.\n"
                . "۳. پس از اعمال، تغییرات را با `bash Sys.scripts/safe-push.sh` و تریلرهای معتبر (`Employee-Type:` و `Writer:`) روی `main` بفرست.\n\n"
                . "## ۳. ثبتِ پایان در دفترِ بررسی\n"
                . "خلاصهٔ خیلی کوتاهِ «قبل از ارتقا چه بود ← بعد از ارتقا چه بهبود یافت» را در `--summary` بنویس:\n"
                . "```bash\n"
                . "python3 Sys.scripts/review_ledger.py done {$key} apply_mapping --actor \"<نامِ هوشِ مصنوعی>\" --summary \"اعمالِ نگاشتِ {$key} انجام شد. قبل: <وضعیتِ قبلی> ← بعد: <بهبودِ ایجادشده>\" --artifacts \"<فهرستِ فایل‌های ویرایش‌شده>\" --push\n"
                . "```";
            break;

        case 'step36':
            $body = "## ۱. فایل‌های ورودی که باید بخوانی\n"
                . "- `Memory-Workflow/intake-pool/reports/{$key}.md`\n"
                . "- `Memory-Workflow/intake-pool/state/telegram/{$key}/status.json`\n"
                . "- `Memory-Workflow/upgrade-three-way-tests/probes.yaml` (قالبِ ثبتِ verdict و تستِ سه‌گانه)\n"
                . "- فایل‌های ارتقایافتهٔ بسته در مخزن.\n\n"
                . "## ۲. شرحِ دقیقِ کار و خروجی‌ها\n"
                . "۱. آزمونِ سه‌مرحله‌ای (سنجشِ اثرِ ارتقا: قبل، بعد و مقایسهٔ واقعی با امتیازهای شفاف) را اجرا کن.\n"
                . "۲. نتیجه را در `Memory-Workflow/upgrade-three-way-tests/{$key}/three-way-test.json` بنویس و verdict را در `Memory-Workflow/upgrade-three-way-tests/probes.yaml` ثبت کن.\n"
                . "۳. در پایان یک گزارشِ خیلی کوتاهِ «چه ارتقا پیدا کرد · قبلش چه بود · بعدش چطور بهتر شد» آماده کن.\n\n"
                . "## ۳. ثبتِ پایان در دفترِ بررسی\n"
                . "```bash\n"
                . "python3 Sys.scripts/review_ledger.py done {$key} step36 --actor \"<نامِ هوشِ مصنوعی>\" --summary \"گامِ ۳٫۶ ({$key}) سبز شد. قبل: <شرایطِ قبلی> ← بعد: <بهبودِ حاصل‌شده> (امتیازها: ...)\" --artifacts \"Memory-Workflow/upgrade-three-way-tests/{$key}/three-way-test.json,Memory-Workflow/upgrade-three-way-tests/probes.yaml\" --also-stage \"Memory-Workflow/upgrade-three-way-tests/{$key}/three-way-test.json,Memory-Workflow/upgrade-three-way-tests/probes.yaml\" --push\n"
                . "```";
            break;

        case 'step38':
            $body = "## ۱. فایل‌های ورودی که باید بخوانی\n"
                . "- `Memory-Workflow/intake-pool/reports/{$key}.md`\n"
                . "- `Memory-Workflow/intake-pool/state/telegram/{$key}/status.json`\n"
                . "- `.claude/routing-digest.md` (یا `Sys.identity/routing/capability-map.md`) برای بررسیِ مسیرِ کشفِ `Assistant-Discovery`\n"
                . "- `Sys.registry/invariants.json` (فقط شناسه‌های واقعیِ ثبت‌شده در این فایل برای `lock_id` مجازند)\n"
                . "- `Sys.scripts/step38-routing-lock-audit.py` (قواعدِ دقیقِ بازرسِ ماشینی)\n\n"
                . "## ۲. شرحِ دقیقِ کار و بازرسِ الزامی\n"
                . "۱. ۳ سناریوی واقعی و متمایزِ کاربرِ آینده (`direct_need`، `implicit_symptom`، `edge_or_adversarial`) طراحی کن — بدونِ آوردنِ نامِ فایلِ میزبان یا `SKILL.md` در `user_prompt`.\n"
                . "۲. با حضورِ فعالِ `discipline-monitor`، سطحِ قفل (`enforcement_level`)، `verdict` (`locked` | `lock-added` | `exempt-with-reason`) و شناسهٔ معتبرِ `lock_id` از `invariants.json` را تعیین کن.\n"
                . "۳. پرونده را در `Memory-Workflow/upgrade-routing-tests/{$key}/step38-routing-test.json` بنویس و پیش از کامیت حتماً بازرسِ ماشینی را سبز کن:\n"
                . "```bash\n"
                . "python3 Sys.scripts/step38-routing-lock-audit.py verify Memory-Workflow/upgrade-routing-tests/{$key}/step38-routing-test.json\n"
                . "```\n\n"
                . "## ۳. ثبتِ پایان در دفترِ بررسی\n"
                . "```bash\n"
                . "python3 Sys.scripts/review_ledger.py done {$key} step38 --actor \"<نامِ هوشِ مصنوعی>\" --summary \"گامِ ۳٫۸ ({$key}) سبز شد: ۳ سناریو روی <ایجنتِ هدف> پاس شد و قفلِ <lock_id> با سطحِ <level> ثبت شد.\" --artifacts \"Memory-Workflow/upgrade-routing-tests/{$key}/step38-routing-test.json\" --also-stage \"Memory-Workflow/upgrade-routing-tests/{$key}/step38-routing-test.json\" --push\n"
                . "```";
            break;

        case 'step4':
            $archHint = ctl_prompt_archive_hint($st);
            $body = "## ۱. فایل‌های ورودی که باید بخوانی\n"
                . "- `Memory-Workflow/intake-pool/state/telegram/{$key}/status.json`\n"
                . "- `Memory-Workflow/intake-pool/reports/{$key}.md`\n"
                . "- `Memory-Workflow/upgrade-three-way-tests/{$key}/three-way-test.json` (در صورتِ وجود)\n"
                . "- `Memory-Workflow/upgrade-routing-tests/{$key}/step38-routing-test.json` (در صورتِ وجود)\n"
                . "- `Memory-Workflow/close-package/_runs.md` و `Memory-Workflow/close-package/pending-drive-prune.json`\n\n"
                . "## ۲. کارهای مخزن (`Agent-Project-Backup` روی `main`)\n"
                . "۱. بازخوردِ گامِ ۳ را در `Memory-Workflow/step3-feedback/{$key}.json` و گزارشِ اثربخشی را در `Memory-Workflow/close-package/audits/{$key}-step4-report.md` ثبت کن.\n"
                . "۲. در `status.json` مقدارِ `status` را به `بسته‌شده` (همراه با `closed_utc` و `closed_by`) تغییر بده.\n"
                . "۳. یک ردیفِ `success` در `Memory-Workflow/close-package/_runs.md` اضافه کن (`| <UTC> | session-step4 | {$key} | telegram | no | success |`) و `Memory-Workflow/close-package/request.json` را به‌روز کن.\n"
                . "۴. **درایو (`Google Drive`):** اگر قفلِ `idea-package-media-is-kept` (بستهٔ ایده) روی این بسته نیست، `{$key}` را در `Memory-Workflow/close-package/pending-drive-prune.json` ثبت کن (در صورتِ نیاز به بررسیِ مستقیمِ درایو: `python3 Sys.scripts/drive_bridge.py search {$key}`).\n\n"
                . "## ۳. دسترسی و پاک‌سازیِ زندهٔ کانالِ تلگرام (`tg.hohedoc.ir`)\n"
                . "اطلاعاتِ آرشیوِ این بسته: {$archHint}\n"
                . "برای پاک‌کردنِ واقعیِ پیام‌های `{$key}` از کانال‌های ترینر (`Routine Trainer 1 & 2` و `Routine Trainer List`)، از درِ رسمیِ `tg.hohedoc.ir/run.php` با متغیرِ محیطیِ `\$TG_HOST_ADMIN_KEY` (هرگز کلید را چاپ نکن!) کارِ `step4_purge_channel` را اجرا و نتیجه را زنده تأیید کن:\n"
                . "```bash\n"
                . "python3 - <<'PY'\n"
                . "import json, os, time, urllib.request, uuid\n"
                . "KEY = os.environ.get('TG_HOST_ADMIN_KEY', '')\n"
                . "assert KEY, 'TG_HOST_ADMIN_KEY در محیط نیست — اگر دسترسیِ تلگرام نداری، در دفترِ بررسی بنویس پاک‌سازیِ تلگرام باقی ماند'\n"
                . "def call(body):\n"
                . "    req = urllib.request.Request('https://tg.hohedoc.ir/run.php', data=json.dumps(body).encode(), method='POST')\n"
                . "    req.add_header('X-Tg-Key', KEY); req.add_header('User-Agent', 'holding-session/1.0'); req.add_header('Content-Type', 'application/json')\n"
                . "    with urllib.request.urlopen(req, timeout=30) as r: return json.loads(r.read().decode())\n"
                . "r = call({'action': 'submit', 'job': 'step4_purge_channel', 'args': {'key': '{$key}'}, 'idem': f'step4-{$key}-{uuid.uuid4().hex[:10]}'})\n"
                . "jid = r['id']\n"
                . "for _ in range(45):\n"
                . "    time.sleep(3)\n"
                . "    st = (call({'action': 'status', 'id': jid}).get('status') or {})\n"
                . "    if st.get('state') in ('done', 'failed', 'error'):\n"
                . "        print('TG_PURGE:', st.get('state'), call({'action': 'result', 'id': jid}) if st.get('state') == 'done' else st)\n"
                . "        break\n"
                . "PY\n"
                . "```\n\n"
                . "## ۴. ثبتِ پایان در دفترِ بررسی\n"
                . "در `--summary` دقیق بنویس چه فایل‌هایی بسته شدند، وضعیتِ درایو چه شد، و چند پیام از کدام کانالِ تلگرام پاک شد:\n"
                . "```bash\n"
                . "python3 Sys.scripts/review_ledger.py done {$key} step4 --actor \"<نامِ هوشِ مصنوعی>\" --summary \"گامِ ۴ ({$key}) کامل شد: بسته روی main بسته شد، درایو در صفِ پاک‌سازی رفت، و <N> پیام از کانالِ Routine Trainer 1 & 2 حذف شد.\" --artifacts \"Memory-Workflow/step3-feedback/{$key}.json,Memory-Workflow/close-package/audits/{$key}-step4-report.md,Memory-Workflow/close-package/_runs.md\" --also-stage \"Memory-Workflow/step3-feedback/{$key}.json,Memory-Workflow/close-package/audits/{$key}-step4-report.md,Memory-Workflow/close-package/_runs.md,Memory-Workflow/close-package/request.json,Memory-Workflow/close-package/pending-drive-prune.json,Memory-Workflow/intake-pool/state/telegram/{$key}/status.json\" --push\n"
                . "```";
            break;

        default:
            $body = '';
    }

    return [
        'ok' => true,
        'key' => $key,
        'stage' => $stage,
        'stage_title' => $stageTitle,
        'prompt' => $header . $body . "\n",
    ];
}
