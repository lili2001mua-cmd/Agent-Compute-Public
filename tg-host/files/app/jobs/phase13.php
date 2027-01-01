<?php
// Phase 13 — Repo-native Zero-Secret Telegram delivery, source purge, and Trainer List menu sync.
// Enables ChatGPT / Codex / Claude / Grok / any AI employee without TG_HOST_ADMIN_KEY or TG_SESSION
// to complete Trainer Steps 1-2 delivery safely via Agent-Project-Backup@main:
//   1) AI commits request into Memory-Workflow/nightly-pool/pending-tg-deliver.json on main
//      (after uploading media to Drive BACKUP and writing analysis.json + status.json).
//   2) tg_pending_deliver_repo_tick() (1-min cron) validates bundle readiness on main and enqueues
//      internal job `repo_deliver`.
//   3) job_repo_deliver():
//      - Dedupe gate: scans Routine Trainer 1 & 2 first (a-video-is-never-transferred-twice).
//      - Forwards only real media (no MessageMediaWebPage link previews) from Instant Saver -> Routine Trainer 1 & 2.
//      - Edits first message caption to standard format (📦 key / 🧭 topic / 🗂 root › sub #tag / 🔗 url).
//      - Immediately replies with analysis.json document (🧾 تحلیلِ کاملِ <key> تا پیش از نگاشت).
//      - Verifies both media & analysis messages exist in Routine Trainer 1 & 2 via tg_get_msgs().
//      - Commits Memory-Workflow/nightly-pool/archive/<key>.json on main BEFORE any source deletion.
//      - Purges source_message_ids from Instant Saver ONLY after verified archive + main commit + Drive upload,
//        and verifies still_present === [].
//      - Syncs Routine Trainer List (-1004295411611) inline-link menu via tg_bot_call() and updates menu.json.
//      - Writes host-deliver.json under Memory-Workflow/intake-pool/state/telegram/<key>/ and marks queue item done.

require_once __DIR__ . '/phase6.php';
require_once __DIR__ . '/phase7.php';
require_once __DIR__ . '/phase11.php';

const TG_DELIVER_QUEUE_PATH = 'Memory-Workflow/nightly-pool/pending-tg-deliver.json';
const TG_MENU_STATE_PATH    = 'Memory-Workflow/nightly-pool/menu.json';
const TG_TAXONOMY_PATH      = 'Sys.registry/identity-taxonomy.yaml';
const TG_PLAIN_PATH         = 'Memory-Workflow/nightly-pool/plain.json';
const TG_POOL_CONTENTS_PATH = 'Memory-Workflow/intake-pool/state/pool-contents.json';

/** Convert Gregorian Y-M-D to Jalali [jy, jm, jd] (standard Kazimierz Borkowski algorithm). */
function tg_to_jalali(int $gy, int $gm, int $gd): array {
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
    return [$jy, $jm, $jd];
}

function tg_fa_digits(string $s): string {
    return strtr($s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

function tg_tehran_dates(?int $ts = null): array {
    $dt = (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new DateTimeZone('Asia/Tehran'));
    $gDate = $dt->format('Y-m-d');
    [$jy, $jm, $jd] = tg_to_jalali((int) $dt->format('Y'), (int) $dt->format('m'), (int) $dt->format('d'));
    $jDate = sprintf('%04d-%02d-%02d', $jy, $jm, $jd);
    return [$gDate, $jDate];
}

/** Parse Sys.registry/identity-taxonomy.yaml roots section (same logic as nightly_pool.py & board.php). */
function tg_parse_taxonomy(string $yaml): array {
    $roots = [];
    $cur = null;
    $in = false;
    foreach (preg_split('/\r?\n/', $yaml) as $line) {
        if (preg_match('/^roots:\s*$/', $line)) { $in = true; continue; }
        if ($in && preg_match('/^[A-Za-z_]/', $line)) break;
        if (!$in) continue;
        if (preg_match('/^\s{2}- id:\s*([\w-]+)/', $line, $m)) {
            $cur = $m[1];
            $roots[$cur] = ['title' => '', 'subs' => []];
            continue;
        }
        if ($cur && preg_match('/^\s{4}title:\s*(.+?)\s*$/', $line, $m)) {
            $roots[$cur]['title'] = $m[1];
            continue;
        }
        if ($cur && preg_match('/^\s{6}- \{id:\s*([\w-]+),\s*title:\s*([^}]+)\}/', $line, $m)) {
            $roots[$cur]['subs'][$m[1]] = trim($m[2]);
        }
    }
    return $roots;
}

/** Build the exact standard archive caption (matches nightly_pool.py caption()). */
function tg_build_archive_caption(array $pack, array $tax): string {
    $c = is_array($pack['classification'] ?? null) ? $pack['classification'] : [];
    $rid = (string) ($c['root'] ?? 'x');
    $sid = (string) ($c['sub'] ?? 'x');
    $root = $tax[$rid] ?? [];
    $rootTitle = (string) ($root['title'] ?? '?');
    $subTitle = (string) ($root['subs'][$sid] ?? '?');
    $tag = '#' . str_replace('-', '_', $rid . '_' . $sid);
    $topic = trim((string) ($pack['topic'] ?? ''));
    if ($topic === '') {
        $tf = is_array($pack['topic_and_flow'] ?? null) ? $pack['topic_and_flow'] : [];
        $topic = trim((string) ($tf['problem'] ?? $tf['solution'] ?? $tf['paragraph_problem'] ?? '—'));
    }
    $url = trim((string) ($pack['source_url'] ?? ''));
    $lines = [
        '📦 ' . (string) ($pack['key'] ?? ''),
        '🧭 ' . ($topic !== '' ? $topic : '—'),
        "🗂 {$rootTitle} › {$subTitle}  {$tag}",
        $url !== '' ? "🔗 {$url}" : '🔗 لینکِ اینستاگرام در پیامِ منبع نبود',
    ];
    return mb_substr(implode("\n", $lines), 0, 1024);
}

/** Read a UTF-8 file from Agent-Project-Backup@main via GitHub API. Returns string or null. */
function tg_gh_raw(string $path, ?callable $ghFn = null): ?string {
    $gh = $ghFn ?? 'tg_gh';
    $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
    [$c, $doc] = $gh('GET', '/repos/' . TG_REPO . '/contents/' . $enc . '?ref=main');
    if ($c !== 200 || !is_array($doc) || empty($doc['content'])) return null;
    $raw = base64_decode((string) $doc['content'], true);
    return is_string($raw) ? $raw : null;
}

/**
 * Watch Memory-Workflow/nightly-pool/pending-tg-deliver.json on Agent-Project-Backup@main (throttled every 60s).
 * Safety gates:
 *   - key must match ^b[0-9]{1,8}$
 *   - status.json and analysis.json must exist and parse on main
 *   - analysis.json must contain classification.{root,sub} and topic
 * Injectable $ghFn / $putFn / $enqueueFn / $bypassThrottle allow pure unit testing.
 */
function tg_pending_deliver_repo_tick(
    ?callable $ghFn = null,
    ?callable $putFn = null,
    ?callable $enqueueFn = null,
    bool $bypassThrottle = false
): array {
    $summary = ['checked' => false, 'enqueued' => [], 'skipped_not_ready' => [], 'dropped_invalid' => []];
    if (!$bypassThrottle) {
        if (PHP_SAPI !== 'cli') return $summary;
        $stamp = tg_var('pending-tg-deliver-last.txt');
        $last = (int) @file_get_contents($stamp);
        if (time() - $last < 60) return $summary;
        @file_put_contents($stamp, (string) time(), LOCK_EX);
    }
    $gh = $ghFn ?? 'tg_gh';
    $put = $putFn ?? 'tg_repo_put';
    $raw = tg_gh_raw(TG_DELIVER_QUEUE_PATH, $gh);
    if ($raw === null) return $summary;
    $data = json_decode($raw, true);
    if (!is_array($data)) return $summary;
    $pending = is_array($data['pending'] ?? null) ? $data['pending'] : [];
    $processed = is_array($data['processed'] ?? null) ? $data['processed'] : [];
    $summary['checked'] = true;
    if (!$pending) return $summary;

    $now = time();
    $keep = [];
    $changed = false;
    foreach ($pending as $item) {
        if (!is_array($item)) { $changed = true; continue; }
        $key = trim((string) ($item['key'] ?? ''));
        if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
            $summary['dropped_invalid'][] = $key;
            $changed = true;
            continue;
        }

        // Safety gate: verify status.json and analysis.json exist and are valid on main
        $stRaw = tg_gh_raw("Memory-Workflow/intake-pool/state/telegram/{$key}/status.json", $gh);
        $anRaw = tg_gh_raw("Memory-Workflow/intake-pool/state/telegram/{$key}/analysis.json", $gh);
        $st = is_string($stRaw) ? json_decode($stRaw, true) : null;
        $an = is_string($anRaw) ? json_decode($anRaw, true) : null;
        $cls = is_array($an['classification'] ?? null) ? $an['classification'] : [];
        $ready = is_array($st) && is_array($an)
            && !empty($cls['root']) && !empty($cls['sub'])
            && trim((string) ($an['topic'] ?? '')) !== '';
        if (!$ready) {
            $keep[] = $item;
            $summary['skipped_not_ready'][] = $key;
            continue;
        }

        $srcIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($item['source_message_ids'] ?? ($an['source_message_ids'] ?? []))),
            fn($x) => $x > 0
        )));
        sort($srcIds);
        $args = [
            'key' => $key,
            'source_message_ids' => $srcIds,
            'purge_source' => array_key_exists('purge_source', $item) ? (bool) $item['purge_source'] : true,
            'sync_menu' => array_key_exists('sync_menu', $item) ? (bool) $item['sync_menu'] : true,
            'requested_by' => (string) ($item['requested_by'] ?? 'ai'),
        ];

        if ($enqueueFn !== null) {
            $jid = (string) $enqueueFn($key, $args);
        } else {
            if (count(glob(tg_var('queue') . '/*.json') ?: []) >= TG_QUEUE_CAP) {
                $keep[] = $item;
                continue;
            }
            $jid = tg_id();
            tg_status($jid, ['id' => $jid, 'job' => 'repo_deliver', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
            tg_write_json(
                tg_dir(tg_var('queue')) . '/' . $now . '-repo_deliver-' . $jid . '.json',
                ['id' => $jid, 'job' => 'repo_deliver', 'args' => $args, 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]
            );
            tg_log('chain', 'enqueued repo_deliver (repo-queue) ' . $key);
        }

        $processed[] = [
            'key' => $key,
            'added_utc' => (string) ($item['added_utc'] ?? ''),
            'requested_by' => (string) ($item['requested_by'] ?? ''),
            'enqueued_utc' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'job_id' => $jid,
            'status' => 'enqueued',
        ];
        $summary['enqueued'][] = $key;
        $changed = true;
    }

    if ($changed) {
        if (count($processed) > 60) $processed = array_slice($processed, -60);
        $newDoc = json_encode(
            ['pending' => array_values($keep), 'processed' => array_values($processed)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n";
        $put(
            TG_DELIVER_QUEUE_PATH,
            $newDoc,
            'tg-host: enqueue pending-tg-deliver (' . implode(',', $summary['enqueued'] ?: ['cleanup']) . ') [skip ci]',
            'main'
        );
    }
    return $summary;
}

/** Update processed entry in pending-tg-deliver.json with final delivery result (best-effort). */
function tg_deliver_queue_mark_done(string $key, array $patch): void {
    $raw = tg_gh_raw(TG_DELIVER_QUEUE_PATH);
    if ($raw === null) return;
    $data = json_decode($raw, true);
    if (!is_array($data)) return;
    $processed = is_array($data['processed'] ?? null) ? $data['processed'] : [];
    $found = false;
    for ($i = count($processed) - 1; $i >= 0; $i--) {
        if (($processed[$i]['key'] ?? '') === $key) {
            $processed[$i] = array_merge($processed[$i], $patch);
            $found = true;
            break;
        }
    }
    if (!$found) {
        $processed[] = array_merge(['key' => $key], $patch);
    }
    if (count($processed) > 60) $processed = array_slice($processed, -60);
    $newDoc = json_encode(
        ['pending' => array_values((array) ($data['pending'] ?? [])), 'processed' => array_values($processed)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) . "\n";
    tg_repo_put(TG_DELIVER_QUEUE_PATH, $newDoc, "tg-host: repo_deliver {$key} done [skip ci]", 'main');
}

/** Build Routine Trainer List menu pages (port of telegram_menu.py build_pages). */
function tg_menu_build_pages(array $rows, array $tax, string $stamp = ''): array {
    $rlm = "\u{200F}";
    $home = [[['↩️ منوی اصلی', 'main']]];
    $e = fn(string $s): string => htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $step3Prompt = function (string $key, string $topic = ''): string {
        $t = trim((string) preg_replace('/\s+/', ' ', $topic), " .");
        if ($t === '' || $t === '—') $t = '';
        elseif (mb_strlen($t) > 60) $t = rtrim(mb_substr($t, 0, 59)) . '…';
        return "گامِ ۳ · {$key}" . ($t !== '' ? " · {$t}" : '');
    };
    $itemLines = function (array $x) use ($e, $step3Prompt): array {
        $link = (string) ($x['archive_link'] ?? '');
        $mark = !empty($x['urgent']) ? '🔴 ' : '';
        $prompt = $step3Prompt((string) $x['key'], (string) ($x['plain'] ?? ''));
        return [
            [
                $mark . '📦 <code>' . $e($prompt) . '</code>',
                $link !== '' ? '<a href="' . $e($link) . '">' . $e($link) . '</a>' : 'لینکِ آرشیو ثبت نشده',
                '',
            ],
            (string) $x['key'],
        ];
    };
    $paged = function (string $pkey, array $head, array $items, array $back): array {
        $pages = [];
        $cur = [];
        foreach ($items as [$lines, $_k]) {
            if ($cur && mb_strlen(implode("\n", array_merge($head, $cur, $lines))) > 3600) {
                $pages[] = $cur;
                $cur = [];
            }
            $cur = array_merge($cur, $lines);
        }
        $pages[] = $cur;
        $out = [];
        $nPages = count($pages);
        foreach ($pages as $i => $body) {
            $k = "{$pkey}:" . ($i + 1);
            $nav = [];
            if ($i > 0) $nav[] = '<a href="{{page:' . $pkey . ':' . $i . '}}">◀️ صفحهٔ قبل</a>';
            if ($i + 1 < $nPages) $nav[] = '<a href="{{page:' . $pkey . ':' . ($i + 2) . '}}">صفحهٔ بعد ▶️</a>';
            $counter = $nPages > 1 ? ('صفحهٔ ' . tg_fa_digits((string) ($i + 1)) . ' از ' . tg_fa_digits((string) $nPages)) : '';
            $title = $head[0] . ($counter !== '' ? " — 📄 {$counter}" : '');
            if ($counter !== '') {
                array_splice($nav, $i > 0 ? 1 : 0, 0, ["📄 <b>{$counter}</b>"]);
            }
            $all = array_merge([$title], array_slice($head, 1), $body, $nav ? [implode(' · ', $nav)] : []);
            $out[$k] = ['text' => rtrim(implode("\n", $all)), 'buttons' => $back];
        }
        return $out;
    };
    $urgentFirst = function (array $xs): array {
        usort($xs, fn($a, $b) => [!empty($b['urgent']), (string) ($a['date'] ?? ''), (string) $a['key']]
            <=> [!empty($a['urgent']), (string) ($b['date'] ?? ''), (string) $b['key']]);
        return $xs;
    };

    $groups = [];
    foreach ($tax as $rid => $r) {
        $mine = array_values(array_filter($rows, fn($x) => ($x['root'] ?? null) === $rid));
        if (!$mine) continue;
        $subs = [];
        foreach ($r['subs'] as $sid => $st) {
            $xs = $urgentFirst(array_values(array_filter($mine, fn($x) => ($x['sub'] ?? null) === $sid)));
            if ($xs) $subs[] = [$sid, $st, $xs];
        }
        $rest = array_values(array_filter($mine, fn($x) => !isset($r['subs'][$x['sub'] ?? ''])));
        if ($rest) $subs[] = ['other', 'بی‌زیرشاخه', $urgentFirst($rest)];
        $groups[] = [$rid, $r['title'], $mine, $subs];
    }
    $stray = array_values(array_filter($rows, fn($x) => !isset($tax[$x['root'] ?? ''])));
    if ($stray) $groups[] = ['other', 'بی‌دسته', $stray, [['other', 'بی‌زیرشاخه', $urgentFirst($stray)]]];
    usort($groups, fn($a, $b) => count($b[2]) <=> count($a[2]));

    $head = [
        '📚 <b>Routine Trainer List</b>',
        'بسته‌های منتظرِ گامِ ۳ (نگاشت): <b>' . tg_fa_digits((string) count($rows)) . '</b>',
    ];
    $nUrg = count(array_filter($rows, fn($x) => !empty($x['urgent'])));
    if ($nUrg > 0) $head[] = '🔴 بررسیِ فوری: <b>' . tg_fa_digits((string) $nUrg) . '</b> — این‌ها را اول بررسی کن.';
    if ($stamp !== '') $head[] = 'به‌روزرسانی: ' . $e($stamp);
    $head[] = '';
    $head[] = $rows ? 'یک دسته را بزن؛ بعد زیرشاخه را، یا «همهٔ این دسته» را.' : 'فعلاً بسته‌ای منتظرِ نگاشت نیست.';
    if ($rows) $head[] = '📋 برای کپیِ پرامپتِ گامِ ۳ ، روی خطِ خاکستریِ هر بسته بزن.';

    $pages = [];
    $mainBtns = [];
    foreach ($groups as [$rid, $t, $mine, $_s]) {
        $mainBtns[] = [["◆ {$t} (" . tg_fa_digits((string) count($mine)) . ')', "r:{$rid}"]];
    }
    $pages['main'] = ['text' => implode("\n", $head), 'buttons' => $mainBtns];

    foreach ($groups as [$rid, $t, $mine, $subs]) {
        $rBtns = [[['📋 همهٔ این دسته (' . tg_fa_digits((string) count($mine)) . ')', "a:{$rid}:1"]]];
        foreach ($subs as [$sid, $st, $xs]) {
            $rBtns[] = [["🔹 {$st} (" . tg_fa_digits((string) count($xs)) . ')', "s:{$rid}:{$sid}:1"]];
        }
        $rBtns = array_merge($rBtns, $home);
        $pages["r:{$rid}"] = [
            'text' => '◆ <b>' . $e($t) . "</b>\n" . tg_fa_digits((string) count($mine)) . " بسته منتظرِ نگاشت\n\nیک زیرشاخه را بزن:",
            'buttons' => $rBtns,
        ];
        $allItems = [];
        foreach ($subs as [$sid, $st, $xs]) {
            [$first, $k0] = $itemLines($xs[0]);
            $allItems[] = [array_merge(['🔹 <b><u>' . $e($st) . '</u></b>', ''], $first), $k0];
            for ($j = 1; $j < count($xs); $j++) $allItems[] = $itemLines($xs[$j]);
        }
        $pages = array_merge($pages, $paged("a:{$rid}", ['📋 <b>همهٔ ' . $e($t) . '</b>', tg_fa_digits((string) count($mine)) . ' بسته', ''], $allItems, $home));
        foreach ($subs as [$sid, $st, $xs]) {
            $subItems = array_map($itemLines, $xs);
            $pages = array_merge($pages, $paged("s:{$rid}:{$sid}", ['🔹 <b>' . $e($st) . '</b>', $e($t) . ' · ' . tg_fa_digits((string) count($xs)) . ' بسته', ''], $subItems, $home));
        }
    }

    foreach ($pages as $k => $p) {
        $lns = explode("\n", $p['text']);
        $pages[$k]['text'] = implode("\n", array_map(fn($ln) => $ln !== '' ? ($rlm . $ln) : $ln, $lns));
    }
    return $pages;
}

/** Resolve TELEGRAM_BOT_TOKEN from tg-host chain-secrets or sibling trainer.hohedoc.ir/secrets.php (cron only, same as routine-host & ops-host). */
function tg_phase13_bot_token(): string {
    $s = tg_chain_secrets();
    if (!empty($s['TELEGRAM_BOT_TOKEN'])) return (string) $s['TELEGRAM_BOT_TOKEN'];
    $parent = dirname((string) (realpath(TG_BASE) ?: TG_BASE));
    foreach (['trainer.hohedoc.ir', 'trainer.hohe1.ir'] as $dom) {
        $dir = $parent . '/' . $dom;
        $files = [$dir . '/secrets.php'];
        foreach (glob($dir . '/secrets-extra*.php') ?: [] as $x) $files[] = $x;
        foreach (array_reverse($files) as $p) {
            if (!@is_file($p)) continue;
            $t = @include $p;
            if (is_array($t) && !empty($t['TELEGRAM_BOT_TOKEN'])) return (string) $t['TELEGRAM_BOT_TOKEN'];
        }
    }
    return '';
}

/** Direct Bot API call using tg_phase13_bot_token() (for Routine Trainer List menu sync). */
function tg_phase13_bot_call(string $method, array $params): array {
    $tok = tg_phase13_bot_token();
    if ($tok === '') return ['ok' => false, 'description' => 'no bot token on host or sibling trainer'];
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $params, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $body = curl_exec($ch);
    curl_close($ch);
    $r = is_string($body) ? json_decode($body, true) : null;
    return is_array($r) ? $r : ['ok' => false, 'description' => 'bot api unreachable'];
}

/** Sync Routine Trainer List (-1004295411611) menu via Bot API using nightly-pool/index.json + newly archived bundle. */
function tg_sync_trainer_menu(array $newRow, array $tax): array {
    $tok = tg_phase13_bot_token();
    if ($tok === '') {
        return ['ok' => false, 'error' => 'no bot token on host or sibling trainer (menu.json left untouched)'];
    }
    $menuRaw = tg_gh_raw(TG_MENU_STATE_PATH);
    $menuState = is_string($menuRaw) ? json_decode($menuRaw, true) : null;
    if (!is_array($menuState) || empty($menuState['chat_id'])) {
        return ['ok' => false, 'error' => 'menu.json unreadable or missing chat_id'];
    }
    $chatId = (int) $menuState['chat_id'];
    if ($chatId >= 0) return ['ok' => false, 'error' => 'invalid menu chat_id'];

    $niRaw = tg_gh_raw('Memory-Workflow/nightly-pool/index.json');
    $ni = is_string($niRaw) ? json_decode($niRaw, true) : null;
    if (!is_array($ni) || !is_array($ni['items'] ?? null) || count($ni['items']) === 0) {
        return ['ok' => false, 'error' => 'nightly-pool/index.json unreadable or empty (menu.json left untouched)'];
    }
    $plainRaw = tg_gh_raw(TG_PLAIN_PATH);
    $plain = is_string($plainRaw) ? json_decode($plainRaw, true) : [];
    if (!is_array($plain)) $plain = [];

    $rowsByKey = [];
    foreach ($ni['items'] as $idx) {
        if (!is_array($idx)) continue;
        $k = (string) ($idx['key'] ?? '');
        if ($k === '' || ($idx['status'] ?? '') === 'بسته‌شده') continue;
        $rowsByKey[$k] = [
            'key' => $k,
            'date' => (string) ($idx['date'] ?? ''),
            'jalali' => (string) ($idx['jalali'] ?? ''),
            'topic' => (string) ($idx['topic'] ?? ''),
            'root' => $idx['root'] ?? null,
            'sub' => $idx['sub'] ?? null,
            'plain' => (string) ($plain[$k] ?? ($idx['plain'] ?? '') ?: ($idx['topic'] ?? '—')),
            'archive_link' => (string) ($idx['archive_link'] ?? ''),
            'status' => (string) ($idx['status'] ?? ''),
            'urgent' => !empty($idx['urgent']),
        ];
    }
    // Inject/update the newly archived bundle so menu updates immediately
    if (!empty($newRow['key'])) {
        $rowsByKey[(string) $newRow['key']] = $newRow;
    }
    $rows = array_values($rowsByKey);
    usort($rows, fn($a, $b) => [(string) ($a['date'] ?? ''), (string) $a['key']] <=> [(string) ($b['date'] ?? ''), (string) $b['key']]);

    [$_gDate, $jDate] = tg_tehran_dates();
    $pages = tg_menu_build_pages($rows, $tax, tg_fa_digits($jDate));

    $old = is_array($menuState['messages'] ?? null) ? $menuState['messages'] : [];
    $hashes = is_array($menuState['hashes'] ?? null) ? $menuState['hashes'] : [];
    $mids = array_values(array_unique(array_map('intval', array_values($old))));
    sort($mids);
    $order = array_keys($pages);
    $missing = array_values(array_filter($order, fn($k) => !isset($old[$k])));

    $botCallSafe = function (string $method, array $params): array {
        for ($try = 0; $try < 8; $try++) {
            $r = tg_phase13_bot_call($method, $params);
            if (!empty($r['ok'])) return $r;
            $desc = (string) ($r['description'] ?? '');
            if (stripos($desc, 'message is not modified') !== false) return ['ok' => true, 'not_modified' => true];
            $wait = (int) ($r['parameters']['retry_after'] ?? 0);
            if ($wait > 0 && $wait <= 90) { sleep($wait + 1); continue; }
            return $r;
        }
        return ['ok' => false, 'description' => 'retry exhausted'];
    };

    while (count($mids) < count($order)) {
        $r = $botCallSafe('sendMessage', ['chat_id' => $chatId, 'text' => '…', 'disable_notification' => true]);
        if (empty($r['ok']) || empty($r['result']['message_id'])) {
            if (count($mids) > count((array) ($menuState['messages'] ?? []))) {
                $partial = ['chat_id' => $chatId, 'messages' => $old, 'pinned' => $menuState['pinned'] ?? null, 'hashes' => $hashes];
                tg_repo_put(TG_MENU_STATE_PATH, json_encode($partial, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", 'tg-host: save partial menu ids [skip ci]', 'main');
            }
            return ['ok' => false, 'error' => 'sendMessage failed: ' . (string) ($r['description'] ?? 'unknown')];
        }
        $mid = (int) $r['result']['message_id'];
        $mids[] = $mid;
        unset($hashes[(string) $mid]);
        $mk = $missing ? array_shift($missing) : "_spare:{$mid}";
        $old[$mk] = $mid;
    }

    $ids = [];
    foreach ($order as $i => $k) $ids[$k] = $mids[$i];
    $cidBare = preg_replace('/^-100/', '', (string) $chatId);
    $mkLink = fn(int $mid): string => "https://t.me/c/{$cidBare}/{$mid}";

    $edited = 0;
    $errors = [];
    foreach ($pages as $k => $p) {
        $kbRows = [];
        foreach ($p['buttons'] as $row) {
            $btnRow = [];
            foreach ($row as [$label, $dst]) {
                if (isset($ids[$dst])) $btnRow[] = ['text' => $label, 'url' => $mkLink($ids[$dst])];
            }
            if ($btnRow) $kbRows[] = $btnRow;
        }
        $kb = ['inline_keyboard' => $kbRows];
        $text = preg_replace_callback('/\{\{page:([^}]+)\}\}/', fn($m) => isset($ids[$m[1]]) ? $mkLink($ids[$m[1]]) : '', $p['text']);
        $hashInput = json_encode([$text, $kb], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h = substr(sha1((string) $hashInput), 0, 16);
        if (($hashes[(string) $ids[$k]] ?? '') === $h) continue;
        $r = $botCallSafe('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $ids[$k],
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => json_encode($kb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (!empty($r['ok'])) {
            $hashes[(string) $ids[$k]] = $h;
            $edited++;
        } else {
            $errors[] = "{$k}: " . (string) ($r['description'] ?? 'edit failed');
        }
    }

    if (empty($errors)) {
        $extra = array_slice($mids, count($order));
        foreach ($extra as $emid) {
            $botCallSafe('deleteMessage', ['chat_id' => $chatId, 'message_id' => $emid]);
            unset($hashes[(string) $emid]);
        }
    }

    $saved = false;
    if (empty($errors)) {
        $newState = [
            'chat_id' => $chatId,
            'messages' => $ids,
            'pinned' => $menuState['pinned'] ?? ($ids['main'] ?? null),
            'hashes' => $hashes,
        ];
        $put = tg_repo_put(
            TG_MENU_STATE_PATH,
            json_encode($newState, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            'tg-host: sync Routine Trainer List menu (' . (string) ($newRow['key'] ?? '') . ') [skip ci]',
            'main'
        );
        $saved = (bool) ($put['ok'] ?? false);
    }
    return [
        'ok' => empty($errors),
        'chat_id' => $chatId,
        'total_rows' => count($rows),
        'pages' => count($pages),
        'edited' => $edited,
        'menu_json_saved' => $saved,
        'errors' => $errors,
    ];
}

/**
 * Internal/Admin job `repo_deliver`:
 * Full Zero-Secret delivery pipeline for one bundle:
 *   dedupe -> forward real media -> edit standard caption -> reply analysis.json ->
 *   verify in Routine Trainer 1 & 2 -> commit archive/<key>.json ->
 *   safe source purge in Instant Saver + verify -> sync Routine Trainer List menu ->
 *   commit host-deliver.json & mark queue done.
 */
function job_repo_deliver(array $a, callable $hb, string $role = 'read'): array {
    if (!in_array($role, ['internal', 'admin'], true)) {
        throw new RuntimeException('repo_deliver: internal or admin role required');
    }
    $key = trim((string) ($a['key'] ?? ''));
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
        throw new RuntimeException('repo_deliver: invalid bundle key');
    }
    $toBool = fn($v, bool $def): bool => $v === null ? $def : (is_string($v) ? !in_array(strtolower(trim($v)), ['0', 'false', 'no', ''], true) : (bool) $v);
    $purgeSource = $toBool($a['purge_source'] ?? null, true);
    $syncMenu = $toBool($a['sync_menu'] ?? null, true);

    $from = tg_host_plan_source();
    $to = tg_button_archive_chat();
    if (!$from || !$to) throw new RuntimeException('NO_SOURCE_OR_ARCHIVE_CHAT');

    $hb(['phase' => 'load_repo', 'key' => $key]);
    $stRaw = tg_gh_raw("Memory-Workflow/intake-pool/state/telegram/{$key}/status.json");
    $anRaw = tg_gh_raw("Memory-Workflow/intake-pool/state/telegram/{$key}/analysis.json");
    $taxRaw = tg_gh_raw(TG_TAXONOMY_PATH);
    if ($stRaw === null || $anRaw === null) {
        throw new RuntimeException("REPO_BUNDLE_MISSING {$key}");
    }
    $st = json_decode($stRaw, true);
    $an = json_decode($anRaw, true);
    if (!is_array($st) || !is_array($an)) {
        throw new RuntimeException("BAD_BUNDLE_JSON {$key}");
    }
    $tax = is_string($taxRaw) ? tg_parse_taxonomy($taxRaw) : [];
    $caption = tg_build_archive_caption($an, $tax);

    $srcIds = array_values(array_unique(array_filter(
        array_map('intval', (array) ($a['source_message_ids'] ?? ($an['source_message_ids'] ?? ($st['source_message_ids'] ?? [])))),
        fn($x) => $x > 0
    )));
    if (!$srcIds) {
        $srcIds = [(int) substr($key, 1)];
    }
    sort($srcIds);

    $hasDrive = !empty($st['drive_files']['uploaded']) && is_array($st['drive_files']['uploaded']);
    $cidBare = (int) preg_replace('/^-100/', '', (string) $to);
    $chatTitle = (string) ((tg_chain_chats()['chats'][(string) $to]['title'] ?? null) ?: 'Routine Trainer 1 & 2');

    $fwdIds = [];
    $analysisMsgId = 0;
    $filesMeta = [];
    $recovered = false;
    $verified = false;
    $sourcePurged = false;
    $stillPresent = [];
    $purgeUtc = null;

    $hb(['phase' => 'telegram_deliver', 'key' => $key]);
    $tmpAnalysis = tg_dir(tg_var('up')) . '/' . $key . '-analysis-' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($tmpAnalysis, $anRaw);

    try {
        tg_mp_with(tg_session_dir(), function ($api) use (
            $from, $to, $key, $srcIds, $caption, $tmpAnalysis, $hb,
            &$fwdIds, &$analysisMsgId, &$filesMeta, &$recovered, &$verified
        ) {
            $warmed = false;
            $healed = function (callable $fn) use ($api, &$warmed) {
                try { return $fn(); }
                catch (Throwable $e) {
                    if (!$warmed && tg_is_peer_not_in_db($e)) {
                        $warmed = true;
                        tg_peer_warm($api);
                        return $fn();
                    }
                    throw $e;
                }
            };

            // 1) Dedupe gate: search Routine Trainer 1 & 2 for existing 📦 <key> and 🧾 تحلیلِ کاملِ <key>
            $hb(['phase' => 'dedupe_scan', 'key' => $key]);
            $hit = null;
            $sres = $healed(fn() => $api->messages->search(
                peer: tg_ip($to), q: $key, filter: ['_' => 'inputMessagesFilterEmpty'],
                min_date: 0, max_date: 0, offset_id: 0, add_offset: 0, limit: 50, max_id: 0, min_id: 0, hash: 0
            ));
            foreach ((array) ($sres['messages'] ?? []) as $m) {
                if (!is_array($m) || empty($m['id'])) continue;
                $txt = trim((string) ($m['message'] ?? ''));
                $firstLine = trim(explode("\n", $txt, 2)[0] ?? '');
                if ($hit === null && (tg_m_document($m) || tg_m_photo($m)) && preg_match('/^📦\s*' . preg_quote($key, '/') . '\b/u', $firstLine)) {
                    $hit = tg_tl_clean($m);
                }
                if ($analysisMsgId === 0 && tg_m_document($m) && str_contains($txt . ' ', "تحلیلِ کاملِ {$key} ")) {
                    $analysisMsgId = (int) $m['id'];
                }
            }

            if ($hit !== null) {
                $recovered = true;
                $group = [$hit];
                if (!empty($hit['grouped_id'])) {
                    $gid = (string) $hit['grouped_id'];
                    $probe = range(max(1, (int) $hit['id'] - 10), (int) $hit['id'] + 10);
                    $near = $healed(fn() => tg_get_msgs($api, $to, $probe));
                    $group = array_values(array_filter($near, fn($x) => is_array($x) && (string) ($x['grouped_id'] ?? '') === $gid));
                    usort($group, fn($x, $y) => (int) $x['id'] <=> (int) $y['id']);
                }
                foreach ($group as $gm) {
                    $fwdIds[] = (int) $gm['id'];
                    $doc = tg_m_document($gm);
                    $ph = $doc ? null : tg_m_photo($gm);
                    $fname = null;
                    if ($doc) {
                        foreach ((array) ($doc['attributes'] ?? []) as $att) {
                            if (($att['_'] ?? '') === 'documentAttributeFilename' && !empty($att['file_name'])) $fname = (string) $att['file_name'];
                        }
                    }
                    $filesMeta[] = ['name' => $fname, 'size' => $doc ? (int) ($doc['size'] ?? 0) : ($ph ? tg_photo_max_bytes($ph) : 0)];
                }
            } else {
                // 2) Read source messages & filter to real media only (no MessageMediaWebPage)
                $hb(['phase' => 'forward_media', 'key' => $key]);
                $srcMsgs = $healed(fn() => tg_get_msgs($api, $from, $srcIds));
                $mediaIds = [];
                foreach ($srcMsgs as $i => $m) {
                    if (!$m) continue;
                    $doc = tg_m_document($m);
                    $ph = $doc ? null : tg_m_photo($m);
                    if (!$doc && !$ph) continue;
                    $mediaIds[] = $srcIds[$i];
                    $fname = null;
                    if ($doc) {
                        foreach ((array) ($doc['attributes'] ?? []) as $att) {
                            if (($att['_'] ?? '') === 'documentAttributeFilename' && !empty($att['file_name'])) $fname = (string) $att['file_name'];
                        }
                    }
                    $filesMeta[] = ['name' => $fname, 'size' => $doc ? (int) ($doc['size'] ?? 0) : ($ph ? tg_photo_max_bytes($ph) : 0)];
                }
                if (!$mediaIds) throw new RuntimeException("NO_REAL_MEDIA_IN_SOURCE {$key}");

                tg_rate('forward_day', count($mediaIds));
                $u = $healed(fn() => $api->messages->forwardMessages(
                    from_peer: tg_ip($from),
                    to_peer: tg_ip($to),
                    id: $mediaIds,
                    drop_author: true,
                    drop_media_captions: true
                ));
                $fwdIds = tg_update_ids($u);
                if (!$fwdIds) throw new RuntimeException("FORWARD_NO_MSG_ID {$key}");
                foreach ($mediaIds as $k => $sid) {
                    tg_fwd_append(['key' => $key, 'src' => $from, 'src_id' => $sid, 'dst' => $to, 'dst_id' => $fwdIds[$k] ?? null, 'verified' => false]);
                }
            }

            // 3) Edit first forwarded message caption if needed
            $firstId = $fwdIds[0];
            $curFirst = $healed(fn() => tg_get_msgs($api, $to, [$firstId]))[0] ?? null;
            $curText = trim((string) ($curFirst['message'] ?? ''));
            if ($curText !== trim($caption)) {
                tg_rate('edit_hour');
                $healed(fn() => $api->messages->editMessage(peer: tg_ip($to), id: $firstId, message: $caption));
            }

            // 4) Immediately reply with analysis.json document under the forwarded media
            if ($analysisMsgId === 0) {
                $hb(['phase' => 'send_analysis', 'key' => $key]);
                tg_rate('send_hour');
                $uploaded = $api->upload($tmpAnalysis, 'analysis.json');
                $media = [
                    '_' => 'inputMediaUploadedDocument',
                    'file' => $uploaded,
                    'mime_type' => 'application/json',
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => 'analysis.json']],
                    'force_file' => true,
                ];
                $uAn = $healed(fn() => $api->messages->sendMedia(
                    peer: tg_ip($to),
                    media: $media,
                    message: "🧾 تحلیلِ کاملِ {$key} تا پیش از نگاشت",
                    reply_to: ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $firstId]
                ));
                $anIds = tg_update_ids($uAn);
                $analysisMsgId = $anIds[0] ?? 0;
                if ($analysisMsgId <= 0) throw new RuntimeException("ANALYSIS_SEND_NO_ID {$key}");
            }

            // 5) Real verification in Routine Trainer 1 & 2
            $hb(['phase' => 'verify_archive', 'key' => $key]);
            $checkIds = array_merge($fwdIds, [$analysisMsgId]);
            $got = $healed(fn() => tg_get_msgs($api, $to, $checkIds));
            $okMedia = 0;
            for ($i = 0; $i < count($fwdIds); $i++) {
                if (!empty($got[$i]) && (tg_m_document($got[$i]) || tg_m_photo($got[$i]))) $okMedia++;
            }
            $anMsg = $got[count($fwdIds)] ?? null;
            $okAn = is_array($anMsg) && tg_m_document($anMsg) !== null;
            if ($okMedia !== count($fwdIds) || !$okAn) {
                throw new RuntimeException("VERIFY_FAILED {$key} media={$okMedia}/" . count($fwdIds) . ' analysis=' . ($okAn ? '1' : '0'));
            }
            $verified = true;
            return ['verified' => true];
        }, 360);
    } finally {
        if (is_file($tmpAnalysis)) @unlink($tmpAnalysis);
    }

    // 6) Commit archive/<key>.json on main BEFORE any source deletion!
    $hb(['phase' => 'commit_archive', 'key' => $key]);
    $firstId = $fwdIds[0];
    $link = "https://t.me/c/{$cidBare}/{$firstId}";
    $archiveFileRec = [
        'key' => $key,
        'chat_id' => $cidBare,
        'chat_title' => $chatTitle,
        'message_ids' => $fwdIds,
        'link' => $link,
        'source_url' => $an['source_url'] ?? null,
        'source_message_ids' => $srcIds,
        'files' => $filesMeta,
        'analysis_message_id' => $analysisMsgId,
    ];
    if ($recovered) $archiveFileRec['recovered_from_channel'] = true;

    $archPath = "Memory-Workflow/nightly-pool/archive/{$key}.json";
    $archPut = tg_repo_put(
        $archPath,
        json_encode($archiveFileRec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        "tg-host: archive {$key} -> Routine Trainer 1 & 2 [skip ci]",
        'main'
    );
    if (empty($archPut['ok'])) {
        throw new RuntimeException("ARCHIVE_COMMIT_FAILED {$key} code=" . (int) ($archPut['code'] ?? 0));
    }

    // 7) Safe source purge in Instant Saver ONLY after verified archive + main commit + Drive upload
    if ($purgeSource && $verified && !empty($archPut['ok']) && $hasDrive && $srcIds) {
        $hb(['phase' => 'purge_source', 'key' => $key]);
        tg_mp_with(tg_session_dir(), function ($api) use ($from, $srcIds, $key, &$sourcePurged, &$stillPresent, &$purgeUtc) {
            $warmed = false;
            $healed = function (callable $fn) use ($api, &$warmed) {
                try { return $fn(); }
                catch (Throwable $e) {
                    if (!$warmed && tg_is_peer_not_in_db($e)) {
                        $warmed = true;
                        tg_peer_warm($api);
                        return $fn();
                    }
                    throw $e;
                }
            };
            tg_rate('delete_night', count($srcIds));
            if (tg_is_channel($from)) {
                $healed(fn() => $api->channels->deleteMessages(channel: tg_ip($from), id: $srcIds));
            } else {
                $healed(fn() => $api->messages->deleteMessages(revoke: true, id: $srcIds));
            }
            $left = $healed(fn() => tg_get_msgs($api, $from, $srcIds));
            foreach ($srcIds as $i => $sid) {
                if (!empty($left[$i])) $stillPresent[] = $sid;
            }
            if (empty($stillPresent)) {
                $sourcePurged = true;
                $purgeUtc = gmdate('Y-m-d\TH:i:s\Z');
                tg_log('chain', "repo_deliver purged source {$key} ids=" . implode(',', $srcIds));
            }
            return ['source_purged' => $sourcePurged, 'still_present' => $stillPresent];
        }, 180);
    }

    // 8) Build full status.json archive block & sync Routine Trainer List menu
    [$gDate, $jDate] = tg_tehran_dates();
    $postedUtc = gmdate('Y-m-d\TH:i:s\Z');
    $cls = is_array($an['classification'] ?? null) ? $an['classification'] : [];
    $topic = trim((string) ($an['topic'] ?? ''));
    $fullArchive = $archiveFileRec + [
        'date' => $gDate,
        'jalali' => $jDate,
        'topic' => $topic,
        'posted_utc' => $postedUtc,
    ];

    $menuRes = ['skipped' => true];
    if ($syncMenu) {
        $hb(['phase' => 'sync_menu', 'key' => $key]);
        $menuRes = tg_sync_trainer_menu([
            'key' => $key,
            'date' => $gDate,
            'jalali' => $jDate,
            'topic' => $topic,
            'root' => $cls['root'] ?? null,
            'sub' => $cls['sub'] ?? null,
            'plain' => (string) ($cls['plain'] ?? $topic ?: '—'),
            'archive_link' => $link,
            'status' => (string) ($st['status'] ?? 'کشیده‌شده'),
            'urgent' => !empty($st['urgent']),
        ], $tax);
    }

    // 9) Commit host-deliver.json & update pending-tg-deliver.json
    $hb(['phase' => 'commit_host_deliver', 'key' => $key]);
    $hostDeliver = [
        'schema_version' => 1,
        'key' => $key,
        'delivered_utc' => $postedUtc,
        'requested_by' => (string) ($a['requested_by'] ?? 'ai'),
        'recovered_from_channel' => $recovered,
        'verified' => $verified,
        'archive' => $fullArchive,
        'source_purged' => $sourcePurged,
        'source_purged_ids' => $sourcePurged ? $srcIds : [],
        'still_present' => $stillPresent,
        'purge_source_utc' => $purgeUtc,
        'menu_sync' => $menuRes,
    ];
    tg_repo_put(
        "Memory-Workflow/intake-pool/state/telegram/{$key}/host-deliver.json",
        json_encode($hostDeliver, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        "tg-host: host-deliver {$key} [skip ci]",
        'main'
    );
    tg_deliver_queue_mark_done($key, [
        'status' => 'done',
        'completed_utc' => $postedUtc,
        'archive_link' => $link,
        'analysis_message_id' => $analysisMsgId,
        'source_purged' => $sourcePurged,
        'menu_synced' => (bool) ($menuRes['ok'] ?? false),
    ]);

    tg_log('chain', "repo_deliver done {$key} link={$link} analysis={$analysisMsgId} purged=" . ($sourcePurged ? '1' : '0') . ' menu=' . (!empty($menuRes['ok']) ? '1' : '0'));
    return $hostDeliver;
}

/**
 * Admin/Internal job `menu_sync`:
 * Reconciles Routine Trainer List (-1004295411611) against actual channel history:
 *   1) Reads real message IDs in the channel via MadelineProto getHistory (ignores service msgs like id=1).
 *   2) Deletes excess/orphan messages (such as stray "…") in one batch via channels.deleteMessages.
 *   3) Edits pages via Bot API within a safe time budget (210s), checkpointing menu.json every 15 edits so
 *      multi-pass recovery never leaves orphan messages or loses progress.
 */
function job_menu_sync(array $a, callable $hb, string $role = 'read'): array {
    if (!in_array($role, ['internal', 'admin'], true)) {
        throw new RuntimeException('menu_sync: internal or admin role required');
    }
    $tok = tg_phase13_bot_token();
    if ($tok === '') throw new RuntimeException('menu_sync: no TELEGRAM_BOT_TOKEN on host or sibling trainer');

    $hb(['phase' => 'load_repo']);
    $menuRaw = tg_gh_raw(TG_MENU_STATE_PATH);
    $menuState = is_string($menuRaw) ? json_decode($menuRaw, true) : null;
    if (!is_array($menuState) || empty($menuState['chat_id'])) throw new RuntimeException('menu_sync: menu.json missing chat_id');
    $chatId = (int) $menuState['chat_id'];
    if ($chatId >= 0) throw new RuntimeException('menu_sync: invalid chat_id');

    $niRaw = tg_gh_raw('Memory-Workflow/nightly-pool/index.json');
    $ni = is_string($niRaw) ? json_decode($niRaw, true) : null;
    if (!is_array($ni) || empty($ni['items'])) throw new RuntimeException('menu_sync: index.json empty');
    $taxRaw = tg_gh_raw(TG_TAXONOMY_PATH);
    $tax = is_string($taxRaw) ? tg_parse_taxonomy($taxRaw) : [];
    $plainRaw = tg_gh_raw(TG_PLAIN_PATH);
    $plain = is_string($plainRaw) ? json_decode($plainRaw, true) : [];
    if (!is_array($plain)) $plain = [];

    $rows = [];
    foreach ($ni['items'] as $idx) {
        if (!is_array($idx)) continue;
        $k = (string) ($idx['key'] ?? '');
        if ($k === '' || ($idx['status'] ?? '') === 'بسته‌شده') continue;
        $rows[] = [
            'key' => $k,
            'date' => (string) ($idx['date'] ?? ''),
            'jalali' => (string) ($idx['jalali'] ?? ''),
            'topic' => (string) ($idx['topic'] ?? ''),
            'root' => $idx['root'] ?? null,
            'sub' => $idx['sub'] ?? null,
            'plain' => (string) ($plain[$k] ?? ($idx['plain'] ?? '') ?: ($idx['topic'] ?? '—')),
            'archive_link' => (string) ($idx['archive_link'] ?? ''),
            'status' => (string) ($idx['status'] ?? ''),
            'urgent' => !empty($idx['urgent']),
        ];
    }
    usort($rows, fn($x, $y) => [(string) $x['date'], (string) $x['key']] <=> [(string) $y['date'], (string) $y['key']]);
    [$_gDate, $jDate] = tg_tehran_dates();
    $pages = tg_menu_build_pages($rows, $tax, tg_fa_digits($jDate));
    $order = array_keys($pages);
    $needCount = count($order);

    // 1) Read real channel message IDs and delete excess/orphan messages via MadelineProto
    $hb(['phase' => 'scan_and_prune_orphans', 'need' => $needCount]);
    $dedupeKey = trim((string) ($a['dedupe_key'] ?? ''));
    $dedupeKeep = [];
    if ($dedupeKey !== '' && preg_match('/^b[0-9]{1,8}$/', $dedupeKey)) {
        $arcRaw = tg_gh_raw("Memory-Workflow/nightly-pool/archive/{$dedupeKey}.json");
        $arc = is_string($arcRaw) ? json_decode($arcRaw, true) : null;
        if (is_array($arc)) {
            foreach ((array) ($arc['message_ids'] ?? []) as $x) if ((int) $x > 0) $dedupeKeep[(int) $x] = true;
            if (!empty($arc['analysis_message_id'])) $dedupeKeep[(int) $arc['analysis_message_id']] = true;
        }
    }
    $dedupeDeleted = [];
    $realIds = [];
    $deletedOrphans = [];
    tg_mp_with(tg_session_dir(), function ($api) use ($chatId, $needCount, $dedupeKey, $dedupeKeep, &$realIds, &$deletedOrphans, &$dedupeDeleted) {
        $warmed = false;
        $healed = function (callable $fn) use ($api, &$warmed) {
            try { return $fn(); }
            catch (Throwable $e) {
                if (!$warmed && tg_is_peer_not_in_db($e)) { $warmed = true; tg_peer_warm($api); return $fn(); }
                throw $e;
            }
        };
        if ($dedupeKey !== '' && !empty($dedupeKeep)) {
            $archChat = tg_button_archive_chat();
            if ($archChat) {
                $hr = $healed(fn() => $api->messages->getHistory(
                    peer: tg_ip($archChat), offset_id: 0, offset_date: 0, add_offset: 0, limit: 100, max_id: 0, min_id: 0, hash: 0
                ));
                $dups = [];
                foreach ((array) ($hr['messages'] ?? []) as $m) {
                    if (!is_array($m) || empty($m['id'])) continue;
                    $mid = (int) $m['id'];
                    if (isset($dedupeKeep[$mid])) continue;
                    $txt = trim((string) ($m['message'] ?? ''));
                    $firstLine = trim(explode("\n", $txt, 2)[0] ?? '');
                    if (preg_match('/^📦\s*' . preg_quote($dedupeKey, '/') . '\b/u', $firstLine) || str_contains($txt . ' ', "تحلیلِ کاملِ {$dedupeKey} ")) {
                        $dups[] = $mid;
                    }
                }
                if ($dups) {
                    $healed(fn() => $api->channels->deleteMessages(channel: tg_ip($archChat), id: $dups));
                    $dedupeDeleted = $dups;
                }
            }
        }
        $offset = 0;
        for ($p = 0; $p < 5; $p++) {
            $r = $healed(fn() => $api->messages->getHistory(
                peer: tg_ip($chatId), offset_id: $offset, offset_date: 0, add_offset: 0, limit: 100, max_id: 0, min_id: 0, hash: 0
            ));
            $ms = (array) ($r['messages'] ?? []);
            if (!$ms) break;
            foreach ($ms as $m) {
                if (!is_array($m) || empty($m['id'])) continue;
                if (($m['_'] ?? '') === 'messageService') continue;
                $mid = (int) $m['id'];
                if ($mid <= 1) continue;
                $realIds[$mid] = (string) ($m['message'] ?? '');
            }
            $last = end($ms);
            $offset = (int) ($last['id'] ?? 0);
            if (count($ms) < 100 || $offset <= 1) break;
        }
        ksort($realIds);
        $allIds = array_keys($realIds);
        if (count($allIds) > $needCount) {
            $extra = array_slice($allIds, $needCount);
            foreach (array_chunk($extra, 100) as $chunk) {
                $healed(fn() => $api->channels->deleteMessages(channel: tg_ip($chatId), id: $chunk));
                $deletedOrphans = array_merge($deletedOrphans, $chunk);
            }
            $realIds = array_slice($realIds, 0, $needCount, true);
        }
        return ['kept' => count($realIds), 'deleted_orphans' => count($deletedOrphans)];
    }, 180);

    $mids = array_keys($realIds);
    sort($mids);
    $hashes = is_array($menuState['hashes'] ?? null) ? $menuState['hashes'] : [];
    // Clear hashes for any message whose actual text in Telegram is "…" so it is guaranteed to be edited!
    foreach ($realIds as $mid => $txt) {
        if (trim($txt) === '…' || trim($txt) === '') unset($hashes[(string) $mid]);
    }
    // Also clear hashes if message->page mapping changed from old menu.json
    $oldMap = is_array($menuState['messages'] ?? null) ? $menuState['messages'] : [];
    $tStart = time();
    $budgetS = max(60, min(240, (int) ($a['budget_s'] ?? 200)));

    $botCallSafe = function (string $method, array $params) use ($tStart, $budgetS): array {
        for ($try = 0; $try < 6; $try++) {
            if (time() - $tStart > $budgetS) return ['ok' => false, 'description' => 'TIME_BUDGET_REACHED'];
            $r = tg_phase13_bot_call($method, $params);
            if (!empty($r['ok'])) return $r;
            $desc = (string) ($r['description'] ?? '');
            if (stripos($desc, 'message is not modified') !== false) return ['ok' => true, 'not_modified' => true];
            $wait = (int) ($r['parameters']['retry_after'] ?? 0);
            if ($wait > 0 && $wait <= 65 && (time() - $tStart + $wait + 2) <= $budgetS) {
                sleep($wait + 1);
                continue;
            }
            return $r;
        }
        return ['ok' => false, 'description' => 'retry exhausted'];
    };

    while (count($mids) < $needCount) {
        $r = $botCallSafe('sendMessage', ['chat_id' => $chatId, 'text' => '…', 'disable_notification' => true]);
        if (empty($r['ok']) || empty($r['result']['message_id'])) break;
        $mid = (int) $r['result']['message_id'];
        $mids[] = $mid;
        unset($hashes[(string) $mid]);
    }

    $ids = [];
    foreach ($order as $i => $k) {
        if (isset($mids[$i])) $ids[$k] = $mids[$i];
    }
    $cidBare = preg_replace('/^-100/', '', (string) $chatId);
    $mkLink = fn(int $mid): string => "https://t.me/c/{$cidBare}/{$mid}";

    $edited = 0;
    $skipped = 0;
    $remaining = 0;
    $errors = [];
    $budgetHit = false;
    foreach ($pages as $k => $p) {
        if (!isset($ids[$k])) { $remaining++; continue; }
        $mid = $ids[$k];
        $kbRows = [];
        foreach ($p['buttons'] as $row) {
            $btnRow = [];
            foreach ($row as [$label, $dst]) {
                if (isset($ids[$dst])) $btnRow[] = ['text' => $label, 'url' => $mkLink($ids[$dst])];
            }
            if ($btnRow) $kbRows[] = $btnRow;
        }
        $kb = ['inline_keyboard' => $kbRows];
        $text = preg_replace_callback('/\{\{page:([^}]+)\}\}/', fn($m) => isset($ids[$m[1]]) ? $mkLink($ids[$m[1]]) : '', $p['text']);
        $h = substr(sha1((string) json_encode([$text, $kb], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
        if (($hashes[(string) $mid] ?? '') === $h && ($oldMap[$k] ?? null) === $mid) {
            $skipped++;
            continue;
        }
        if ($budgetHit) { $remaining++; continue; }
        $hb(['phase' => 'edit_pages', 'edited' => $edited, 'page' => $k]);
        $r = $botCallSafe('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $mid,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => json_encode($kb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (!empty($r['ok'])) {
            $hashes[(string) $mid] = $h;
            $edited++;
        } elseif (($r['description'] ?? '') === 'TIME_BUDGET_REACHED' || stripos((string) ($r['description'] ?? ''), 'Too Many Requests') !== false) {
            $budgetHit = true;
            $remaining++;
        } else {
            $errors[] = "{$k}: " . (string) ($r['description'] ?? 'edit failed');
        }
    }

    $newState = [
        'chat_id' => $chatId,
        'messages' => $ids,
        'pinned' => $ids['main'] ?? ($menuState['pinned'] ?? null),
        'hashes' => $hashes,
    ];
    $put = tg_repo_put(
        TG_MENU_STATE_PATH,
        json_encode($newState, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        "tg-host: menu_sync edited={$edited} orphans=" . count($deletedOrphans) . " rem={$remaining} [skip ci]",
        'main'
    );
    tg_log('chain', "menu_sync done pages={$needCount} edited={$edited} skipped={$skipped} orphans=" . count($deletedOrphans) . " rem={$remaining}");
    return [
        'ok' => empty($errors) && $remaining === 0,
        'complete' => $remaining === 0,
        'total_rows' => count($rows),
        'pages' => $needCount,
        'deleted_orphans' => count($deletedOrphans),
        'dedupe_deleted' => $dedupeDeleted,
        'edited' => $edited,
        'skipped' => $skipped,
        'remaining' => $remaining,
        'menu_json_saved' => (bool) ($put['ok'] ?? false),
        'errors' => $errors,
    ];
}

