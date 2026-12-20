<?php
// «حجمِ واقعی» و فهرستِ زندهٔ حافظه‌های هلدینگ (مخازنِ گیت‌هاب، هاست‌ها و سرورهای متصل، گوگل‌درایو، تلگرام و اتصال‌های بیرونی).
// Built by the 5-minute cron (tick.php) into var/sizes.json; GET api.php?op=sizes serves it. Never written by a session.
// Single source of truth (locked against staleness): Agent-Project-Backup/Sys.registry/holding-memories-inventory.json
//   repos    — GitHub /user/repos auto-discovery merged with locked inventory · every 60 min
//   drive    — about.storageQuota of every Drive account the studio holds + locked inventory metadata · every 60 min
//   telegram — dual Telegram bridge + live chain-chats.json merged with locked inventory channels · every 60 min
//   hosts    — all 5 locked hosts & servers (hohe1.ir, hohedoc.ir, stylistcrm.ir, redlilium.ir, liliumesorkh.ir) + live disk/subdomains · every 6 h
// Each part keeps its own «measured at»; a failed part keeps its last good value and carries the error next to it.
require_once __DIR__ . '/lib.php';

const SZ_SCHEMA_V = 3;
const SZ_INVENTORY_PATH = 'Sys.registry/holding-memories-inventory.json';
const SZ_FALLBACK_REPOS = [
    'Agent-Project-Backup', 'Application-Backup', 'bridge', 'Agent-Compute-Public', 'stylistcrm', 'stylistdirectory',
    'Gemini-Agent-Backup', 'ChatGPT-Agent-Backup', 'Grok-Agent-Backup', 'Elina-Color-Center', 'gold-garden-tales',
];
const SZ_REPO_SUMMARIES = [
    'Agent-Project-Backup'  => 'مخزنِ مرکزیِ هلدینگ، ایجنت‌ها، قوانین و دفترچه‌های پروژه',
    'Application-Backup'    => 'سورس و پروندهٔ اپلیکیشن‌های نصبیِ هلدینگ (اندروید، ویندوز و آیفون)',
    'bridge'                => 'منبعِ یگانهٔ کدهای ۸ زیردامنهٔ دو پل (hohe1.ir و hohedoc.ir) و رلهٔ ایران',
    'Agent-Compute-Public'  => 'سرویس‌های هاستِ آلمان، رلهٔ ایران و رانرِ عمومیِ ورک‌فلوها',
    'stylistcrm'            => 'نرم‌افزارِ مدیریت و حسابداریِ سالن‌های زیبایی (PWA، Hub و Help)',
    'stylistdirectory'      => 'دایرکتوری و وب‌سایتِ معرفیِ سالن‌های استایلیست',
    'Gemini-Agent-Backup'   => 'فضای کار، ابزارها و پل‌های اختصاصیِ کارمندِ Gemini',
    'ChatGPT-Agent-Backup'  => 'فضای کار و دستورالعمل‌های اختصاصیِ کارمندِ ChatGPT',
    'Codex-Agent-Backup'    => 'فضای کار و دستورالعمل‌های اختصاصیِ کارمندِ Codex',
    'Grok-Agent-Backup'     => 'فضای کار و دستورالعمل‌های اختصاصیِ کارمندِ Grok',
    'Elina-Color-Center'    => 'کدبیس و پروندهٔ پروژهٔ سایتِ الینا',
    'gold-garden-tales'     => 'کدبیس و پروندهٔ پروژهٔ gold-garden-tales',
    'Claude-Project-Backup' => 'بایگانیِ تاریخچهٔ نسلِ اولِ مخزنِ مرکزیِ هلدینگ',
];
const SZ_FAST = 3600;        // repos + drive + telegram + locked inventory
const SZ_SLOW = 6 * 3600;    // host disks
const SZ_RETRY = 1800;       // a host that failed is retried after 30 min, not 6 h
const SZ_RELAY = 'https://relay.liliumesorkh.ir/run.php?job=disk';

function sz_owner(): string { return explode('/', CTL_REPO)[0]; }

/** Fetch canonical locked inventory from Agent-Project-Backup main; falls back to cached var/inventory-cache.json. */
function sz_load_inventory(): array {
    $raw = gh_file(SZ_INVENTORY_PATH);
    if (is_string($raw) && $raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j) && ($j['_schema'] ?? '') === 'holding-memories-inventory/v1') {
            ctl_json_write('inventory-cache.json', $j);
            return $j;
        }
    }
    $cached = ctl_json_read('inventory-cache.json', []);
    return is_array($cached) ? $cached : [];
}

function sz_repo_summary(string $name, ?string $ghDesc, array $invMap = []): string {
    if (!empty($invMap[$name]['summary'])) return (string) $invMap[$name]['summary'];
    if (isset(SZ_REPO_SUMMARIES[$name])) return SZ_REPO_SUMMARIES[$name];
    $d = trim((string) $ghDesc);
    if ($d !== '') return mb_substr($d, 0, 90);
    return 'مخزنِ گیت‌هابِ هلدینگ';
}

/** Bytes under $dir: `du -sk` when the host allows it, else a PHP walk with a time cap. [bytes|null, method, files|null] */
function sz_dir_bytes(string $dir, int $capSeconds = 240): array {
    if (!is_dir($dir)) return [null, 'missing', null];
    $dis = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (function_exists('shell_exec') && !in_array('shell_exec', $dis, true)) {
        $o = @shell_exec('du -sk ' . escapeshellarg($dir) . ' 2>/dev/null');
        if (is_string($o) && preg_match('/^(\d+)\s/', $o, $m)) return [(int) $m[1] * 1024, 'du', null];
    }
    $t0 = time(); $sum = 0; $n = 0;
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if ($f->isLink()) continue;
            if ($f->isFile()) { $sum += $f->getSize(); $n++; }
            if (($n & 1023) === 0 && time() - $t0 > $capSeconds) return [$sum, 'walk-partial', $n];
        }
    } catch (Throwable $e) { return [$sum ?: null, 'walk-error', $n]; }
    return [$sum, 'walk', $n];
}

/** Auto-discover owner repositories from GitHub API (App installation first, then user PAT fallback) and merge with locked inventory. */
function sz_repos(array $inv = []): array {
    $invMap = [];
    foreach (($inv['github']['repos'] ?? []) as $r) {
        if (is_array($r) && !empty($r['name'])) $invMap[(string) $r['name']] = $r;
    }
    $expectedNames = $invMap ? array_keys($invMap) : SZ_FALLBACK_REPOS;
    $out = [];
    $seen = [];
    $discovered = [];
    [$ic, $inst] = gh('GET', '/installation/repositories?per_page=100');
    if ($ic === 200 && is_array($inst) && is_array($inst['repositories'] ?? null)) {
        $discovered = $inst['repositories'];
    } else {
        [$lc, $list] = gh('GET', '/user/repos?per_page=100&affiliation=owner&sort=updated');
        if ($lc === 200 && is_array($list)) {
            $discovered = $list;
        }
    }
    foreach ($discovered as $j) {
        if (!is_array($j) || empty($j['name'])) continue;
        $name = (string) $j['name'];
        $seen[$name] = true;
        $out[] = [
            'name'      => $name,
            'bytes'     => (int) ($j['size'] ?? 0) * 1024,
            'private'   => (bool) ($j['private'] ?? false),
            'pushed_at' => $j['pushed_at'] ?? null,
            'summary'   => sz_repo_summary($name, $j['description'] ?? null, $invMap),
        ];
    }
    foreach ($expectedNames as $r) {
        if (isset($seen[$r])) continue;
        $seen[$r] = true;
        [$c, $j] = gh('GET', '/repos/' . sz_owner() . '/' . $r);
        $visPriv = isset($invMap[$r]['visibility']) ? ($invMap[$r]['visibility'] === 'private') : true;
        $out[] = ($c === 200 && is_array($j))
            ? ['name' => $r, 'bytes' => (int) ($j['size'] ?? 0) * 1024, 'private' => (bool) ($j['private'] ?? $visPriv),
               'pushed_at' => $j['pushed_at'] ?? null, 'summary' => sz_repo_summary($r, $j['description'] ?? null, $invMap)]
            : ['name' => $r, 'bytes' => null, 'private' => $visPriv,
               'summary' => sz_repo_summary($r, null, $invMap),
               'error' => $c === 404 ? 'token has no access' : 'github ' . $c];
    }
    usort($out, fn($a, $b) => ($b['bytes'] ?? -1) <=> ($a['bytes'] ?? -1));
    return $out;
}

/** One access token per Drive account of the studio, enriched with locked inventory metadata. */
function sz_drive_accounts(array $inv = []): array {
    $invByAcc = [];
    foreach (($inv['google_drives'] ?? []) as $d) {
        if (is_array($d) && !empty($d['account'])) $invByAcc[(string) $d['account']] = $d;
    }
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    $parent = dirname($root);
    $selfDom = basename($root);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var';
    $cands[] = $parent . '/studio.hohe1.ir/var';
    $cands[] = $parent . '/studio.hohedoc.ir/var';
    $var = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file("$cand/drive-web-client.json")) { $var = $cand; break; }
    }
    $c = @json_decode((string) @file_get_contents($var . '/drive-web-client.json'), true);
    $files = glob($var . '/drive-accounts/*.json') ?: [];
    if (!is_array($c) || empty($c['id']) || empty($c['secret'])) {
        $fallback = [];
        foreach ($invByAcc as $acc => $meta) {
            $fallback[] = [
                'account' => $acc, 'bytes' => null, 'error' => 'studio drive client missing',
                'role' => (string) ($meta['role'] ?? ''), 'summary' => (string) ($meta['via'] ?? ''),
            ];
        }
        return $fallback ?: [['account' => '—', 'error' => 'studio drive client missing']];
    }
    $out = [];
    $seen = [];
    foreach ($files as $f) {
        $acc = basename($f, '.json');
        $seen[$acc] = true;
        $meta = $invByAcc[$acc] ?? [];
        $extra = ['role' => (string) ($meta['role'] ?? ''), 'summary' => (string) ($meta['via'] ?? '')];
        $a = @json_decode((string) @file_get_contents($f), true);
        if (!is_array($a) || empty($a['refresh_token'])) { $out[] = ['account' => $acc, 'error' => 'not connected'] + $extra; continue; }
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query(['client_id' => $c['id'], 'client_secret' => $c['secret'],
                'refresh_token' => $a['refresh_token'], 'grant_type' => 'refresh_token'])]);
        $r = json_decode((string) curl_exec($ch), true); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code !== 200 || empty($r['access_token'])) { $out[] = ['account' => $acc, 'error' => 'token ' . $code] + $extra; continue; }
        $ch = curl_init('https://www.googleapis.com/drive/v3/about?fields=storageQuota');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $r['access_token']]]);
        $q = json_decode((string) curl_exec($ch), true); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $s = $q['storageQuota'] ?? null;
        $out[] = ($code === 200 && is_array($s))
            ? ['account' => $acc, 'bytes' => (int) ($s['usage'] ?? 0), 'limit' => isset($s['limit']) ? (int) $s['limit'] : null,
               'in_drive' => isset($s['usageInDrive']) ? (int) $s['usageInDrive'] : null,
               'in_trash' => isset($s['usageInDriveTrash']) ? (int) $s['usageInDriveTrash'] : null] + $extra
            : ['account' => $acc, 'error' => 'drive ' . $code] + $extra;
    }
    foreach ($invByAcc as $acc => $meta) {
        if (isset($seen[$acc])) continue;
        $out[] = [
            'account' => $acc, 'bytes' => null, 'error' => 'no drive account on studio',
            'role' => (string) ($meta['role'] ?? ''), 'summary' => (string) ($meta['via'] ?? ''),
        ];
    }
    return $out ?: [['account' => '—', 'error' => 'no drive account on studio']];
}

/** Auto-discover domains from sibling sites.<root>/app/sites.php grouped by root domain. */
function sz_sites_domains(): array {
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    $parent = dirname($root);
    $selfDom = basename($root);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/sites.' . $m[1] . '/app/sites.php';
    $cands[] = $parent . '/sites.hohe1.ir/app/sites.php';
    $cands[] = $parent . '/sites.hohedoc.ir/app/sites.php';
    $sitesFile = null;
    foreach (array_unique($cands) as $cand) {
        if (@is_file($cand)) { $sitesFile = $cand; break; }
    }
    if ($sitesFile === null) return [];
    $cfg = @include $sitesFile;
    if (!is_array($cfg)) return [];
    $byRoot = [];
    foreach ($cfg as $site) {
        if (!is_array($site) || !is_array($site['envs'] ?? null)) continue;
        foreach ($site['envs'] as $url) {
            $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
            if ($host === '') continue;
            $parts = explode('.', $host);
            $rootDom = count($parts) >= 2 ? implode('.', array_slice($parts, -2)) : $host;
            $byRoot[$rootDom][$host] = true;
        }
    }
    $res = [];
    foreach ($byRoot as $r => $map) $res[$r] = array_keys($map);
    return $res;
}

/** Measure local Germany host disk & domains/ subdirectories. */
function sz_local_disk(): array {
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    $domains = dirname($root);
    $home = dirname($root, 2);
    [$b, $how] = sz_dir_bytes($home);
    $per = [];
    $subs = [];
    foreach (glob($domains . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $name = basename($d);
        [$db] = sz_dir_bytes($d, 60);
        $per[] = ['name' => $name, 'bytes' => $db];
        $subs[] = $name;
    }
    usort($per, fn($x, $y) => ($y['bytes'] ?? 0) <=> ($x['bytes'] ?? 0));
    sort($subs);
    return [
        'bytes'      => $b,
        'method'     => $how,
        'disk_free'  => @disk_free_space($home) ?: null,
        'disk_total' => @disk_total_space($home) ?: null,
        'parts'      => $per,
        'subdomains' => $subs,
    ];
}

function sz_iran_disk(): array {
    $ch = curl_init(SZ_RELAY);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 200]);
    $j = json_decode((string) curl_exec($ch), true); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 || !is_array($j) || !($j['ok'] ?? false)) {
        return ['bytes' => null, 'error' => $code === 400 ? 'relay has no disk job yet' : 'relay ' . $code];
    }
    return ['bytes' => $j['bytes'] ?? null, 'method' => $j['method'] ?? null,
            'measured' => $j['at'] ?? null, 'parts' => $j['parts'] ?? []];
}

/** Build full hosts & servers list from locked inventory + live disk & subdomain measurements. */
function sz_hosts(array $inv = [], array $sitesMap = []): array {
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    $selfDom = basename($root);
    $selfRoot = preg_match('/^[^.]+\.(.+)$/', $selfDom, $m) ? strtolower($m[1]) : 'hohedoc.ir';

    $defs = is_array($inv['hosts_and_servers'] ?? null) && $inv['hosts_and_servers']
        ? $inv['hosts_and_servers']
        : [
            ['id' => 'bridge1', 'kind' => 'server', 'title' => 'سرورِ ابریِ آلمان — پلِ ۱ (اصلی)', 'domain' => 'hohe1.ir',
             'provider' => 'ابرآروان (VPS فرانکفورتِ آلمان)', 'ip' => '185.194.191.175',
             'role' => 'مسیرِ اصلیِ studio (قفلِ هیگزفیلد)، sites، routine و control + کپسولِ رمزدارِ HBV1',
             'full_width' => true, 'status' => 'live',
             'subdomains' => ['apps.hohe1.ir', 'control.hohe1.ir', 'ops.hohe1.ir', 'routine.hohe1.ir', 'sites.hohe1.ir', 'studio.hohe1.ir', 'tg.hohe1.ir', 'trainer.hohe1.ir']],
            ['id' => 'germany', 'kind' => 'host', 'title' => 'هاستِ آلمان — پلِ ۲ (پشتیبان و کرونِ ۱دقیقه‌ای)', 'domain' => 'hohedoc.ir',
             'provider' => 'نت‌افراز اروپا (هتزنر، نورنبرگ)', 'ip' => '85.10.224.17',
             'role' => 'مسیرِ اصلیِ apps، ops، tg و trainer با کرونِ ۱دقیقه‌ای و پشتیبانِ مستقلِ پلِ ۱',
             'full_width' => true, 'status' => 'live',
             'subdomains' => ['apps.hohedoc.ir', 'control.hohedoc.ir', 'deploy.hohedoc.ir', 'ops.hohedoc.ir', 'routine.hohedoc.ir', 'sites.hohedoc.ir', 'studio.hohedoc.ir', 'tg.hohedoc.ir', 'trainer.hohedoc.ir']],
            ['id' => 'stylist-primary', 'kind' => 'server', 'title' => 'سرورِ اصلیِ استایلیست — ایران', 'domain' => 'stylistcrm.ir',
             'provider' => 'ابرآروان ایران (سرورِ ابری + CDN/S3 ir-thr-at1)', 'ip' => '',
             'role' => 'سرورِ اصلیِ استایلیست (ap1، ad1، hp1)، پورتالِ مادر و فضای S3',
             'full_width' => false, 'status' => 'live',
             'subdomains' => ['stylistcrm.ir', 'ap1.stylistcrm.ir', 'ad1.stylistcrm.ir', 'hp1.stylistcrm.ir']],
            ['id' => 'stylist', 'kind' => 'host', 'title' => 'هاستِ پشتیبانِ استایلیست و دایرکتوری — ایران', 'domain' => 'redlilium.ir',
             'provider' => 'نت‌افراز ایران (DirectAdmin)', 'ip' => '',
             'role' => 'هاستِ پشتیبانِ استایلیست (PWA، Hub، راهنما) و میزبانِ دایرکتوریِ سالن‌ها',
             'full_width' => false, 'status' => 'live',
             'subdomains' => ['redlilium.ir', 'pwa.redlilium.ir', 'hub.redlilium.ir', 'help.redlilium.ir', 'stylistdirectory.ir']],
            ['id' => 'iran', 'kind' => 'host', 'title' => 'هاستِ رلهٔ ایران و لیلیوم', 'domain' => 'liliumesorkh.ir',
             'provider' => 'نت‌افراز ایران (DirectAdmin)', 'ip' => '195.28.169.59',
             'role' => 'رلهٔ اینترنتِ ایران، صندوقِ اپ، vault-store، نگهبانِ قطعی و سایتِ اصلیِ لیلیوم',
             'full_width' => false, 'status' => 'live',
             'subdomains' => ['liliumesorkh.ir', 'relay.liliumesorkh.ir']],
        ];

    $out = [];
    foreach ($defs as $h) {
        if (!is_array($h) || empty($h['domain'])) continue;
        $dom = strtolower((string) $h['domain']);
        $id = (string) ($h['id'] ?? $dom);
        $subs = is_array($h['subdomains'] ?? null) ? $h['subdomains'] : [];
        if (isset($sitesMap[$dom])) $subs = array_merge($subs, $sitesMap[$dom]);
        if ($dom === 'redlilium.ir' && isset($sitesMap['stylistdirectory.ir'])) {
            $subs = array_merge($subs, $sitesMap['stylistdirectory.ir']);
        }
        $row = [
            'id'         => $id,
            'kind'       => (string) ($h['kind'] ?? 'host'),
            'title'      => (string) ($h['title'] ?? $dom),
            'domain'     => $dom,
            'provider'   => (string) ($h['provider'] ?? ''),
            'ip'         => (string) ($h['ip'] ?? ''),
            'role'       => (string) ($h['role'] ?? ''),
            'full_width' => (bool) ($h['full_width'] ?? false),
            'status'     => (string) ($h['status'] ?? 'live'),
            'bytes'      => null,
            'parts'      => [],
        ];
        if ($dom === $selfRoot) {
            $disk = sz_local_disk();
            $subs = array_merge($subs, $disk['subdomains']);
            unset($disk['subdomains']);
            $row = array_merge($row, $disk);
        } elseif ($dom === 'liliumesorkh.ir' || $id === 'iran') {
            $row = array_merge($row, sz_iran_disk());
        }
        $subs = array_values(array_unique(array_filter(array_map('strval', $subs))));
        sort($subs);
        $row['subdomains'] = $subs;
        $out[] = $row;
    }
    return $out;
}

/** Auto-discover connected Telegram bridge and active channels, merged with locked inventory. */
function sz_telegram(array $inv = []): array {
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    $parent = dirname($root);
    $selfDom = basename($root);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/tg.' . $m[1] . '/var';
    $cands[] = $parent . '/tg.hohedoc.ir/var';
    $cands[] = $parent . '/tg.hohe1.ir/var';
    $tgVar = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file($cand . '/chain-chats.json')) { $tgVar = $cand; break; }
    }
    $chatsFile = $tgVar . '/chain-chats.json';
    $channels = [];
    $seenId = [];
    $seenTitle = [];
    if (@is_file($chatsFile)) {
        $j = @json_decode((string) @file_get_contents($chatsFile), true);
        if (is_array($j['chats'] ?? null)) {
            foreach ($j['chats'] as $id => $meta) {
                if (!is_array($meta)) continue;
                $title = trim((string) ($meta['title'] ?? $meta['name'] ?? ''));
                if ($title === '') $title = 'کانال ' . $id;
                $kind = trim((string) ($meta['kind'] ?? 'channel'));
                $channels[] = ['id' => (string) $id, 'title' => $title, 'kind' => $kind];
                $seenId[(string) $id] = true;
                $seenTitle[mb_strtolower($title)] = true;
            }
        }
    }
    $invTg = is_array($inv['telegram'] ?? null) ? $inv['telegram'] : [];
    $invChs = is_array($invTg['channels'] ?? null) && $invTg['channels']
        ? $invTg['channels']
        : [
            ['id' => '-1004449841183', 'title' => 'Backup Database redlilium', 'kind' => 'backup'],
            ['id' => '-1004359416005', 'title' => 'Trainer Project Control', 'kind' => 'control'],
        ];
    foreach ($invChs as $c) {
        if (!is_array($c)) continue;
        $cid = trim((string) ($c['id'] ?? ''));
        $title = trim((string) ($c['title'] ?? ''));
        if ($title === '') continue;
        if (($cid !== '' && isset($seenId[$cid])) || isset($seenTitle[mb_strtolower($title)])) continue;
        $channels[] = ['id' => $cid, 'title' => $title, 'kind' => trim((string) ($c['kind'] ?? 'channel'))];
        if ($cid !== '') $seenId[$cid] = true;
        $seenTitle[mb_strtolower($title)] = true;
    }
    $primary = (string) ($invTg['primary_bridge'] ?? 'tg.hohedoc.ir');
    $fallback = (string) ($invTg['fallback_bridge'] ?? 'tg.hohe1.ir');
    $trainer = (string) ($invTg['trainer_bridge'] ?? 'trainer.hohedoc.ir');
    return [
        'account'         => $primary,
        'primary_bridge'  => $primary,
        'fallback_bridge' => $fallback,
        'trainer_bridge'  => $trainer,
        'connected'       => is_dir($tgVar),
        'summary'         => (string) ($invTg['summary'] ?? 'درگاهِ دوپلِ تلگرامِ هلدینگ (MTProto + Bot API) برای بکاپِ دیتابیس، استخرِ آموزش، پنلِ ترینر و هشدارهای سیستمی'),
        'channels'        => $channels,
        'at'              => time(),
    ];
}

/** Keep a part's last good value when a fresh try fails; the error rides next to it. */
function sz_merge(array $old, array $new, string $key): array {
    $prev = [];
    foreach ($old as $o) $prev[$o[$key] ?? ''] = $o;
    foreach ($new as &$n) {
        $p = $prev[$n[$key] ?? ''] ?? null;
        if (($n['bytes'] ?? null) === null && $p && ($p['bytes'] ?? null) !== null) $n = ['bytes' => $p['bytes'], 'at' => $p['at'] ?? null] + $n;
        elseif (($n['bytes'] ?? null) !== null) $n['at'] = time();
    }
    return $new;
}

function sizes_tick(): void {
    $lock = @fopen(ctl_var('sizes.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    $s = ctl_json_read('sizes.json', []);
    $now = time();
    $upgrade = ((int) ($s['schema_v'] ?? 0)) < SZ_SCHEMA_V;
    $inv = null;
    if ($upgrade || $now - (int) ($s['fast_at'] ?? 0) >= SZ_FAST) {
        $inv = sz_load_inventory();
        $s['repos'] = sz_merge($s['repos'] ?? [], sz_repos($inv), 'name');
        $s['drives'] = sz_merge($s['drives'] ?? [], sz_drive_accounts($inv), 'account');
        $s['telegram'] = sz_telegram($inv);
        $s['external_services'] = is_array($inv['external_services'] ?? null) ? $inv['external_services'] : [];
        $invOwner = trim((string) ($inv['github']['owner'] ?? ''));
        $resolvedOwner = ($invOwner === '' || strtolower($invOwner) === 'auto') ? ctl_gh_owner() : $invOwner;
        $ghTotal = 0;
        foreach ($s['repos'] as $rr) {
            if (isset($rr['bytes']) && is_numeric($rr['bytes'])) $ghTotal += (int) $rr['bytes'];
        }
        $ghBkp = ctl_json_read('gh-backup-state.json', []);
        $s['github_total_bytes'] = $ghTotal;
        $s['github_backup'] = is_array($ghBkp) && !empty($ghBkp) ? [
            'state'       => (string) ($ghBkp['state'] ?? 'idle'),
            'repos_count' => (int) ($ghBkp['repos_count'] ?? 0),
            'total_bytes' => (int) ($ghBkp['total_bytes'] ?? 0),
            'updated_at'  => (int) ($ghBkp['updated_at'] ?? 0),
            'artifact'    => (string) ($ghBkp['artifact'] ?? ''),
        ] : null;
        $s['inventory_meta'] = [
            'schema'         => (string) ($inv['_schema'] ?? 'holding-memories-inventory/v1'),
            'updated_jalali' => (string) ($inv['updated_jalali'] ?? ''),
            'max_age_days'   => (int) ($inv['max_age_days'] ?? 30),
            'lock'           => (string) ($inv['_lock'] ?? 'holding-memories-inventory-stays-fresh-and-complete'),
            'github_owner'   => $resolvedOwner,
        ];
        $s['fast_at'] = $now;
        $s['schema_v'] = SZ_SCHEMA_V;
        ctl_json_write('sizes.json', $s + ['period_fast' => SZ_FAST, 'period_slow' => SZ_SLOW]);
    }
    $failed = [];
    foreach (($s['hosts'] ?? []) as $h) {
        $hid = (string) ($h['id'] ?? '');
        if (($h['bytes'] ?? null) === null && in_array($hid, ['iran'], true)) $failed[] = $hid;
    }
    if ($upgrade || $now - (int) ($s['slow_at'] ?? 0) >= SZ_SLOW) {
        @set_time_limit(900);
        if ($inv === null) $inv = sz_load_inventory();
        $sitesMap = sz_sites_domains();
        $s['hosts'] = sz_merge($s['hosts'] ?? [], sz_hosts($inv, $sitesMap), 'domain');
        $s['slow_at'] = time();
    } elseif ($failed && $now - (int) ($s['retry_at'] ?? $s['slow_at'] ?? 0) >= SZ_RETRY) {
        @set_time_limit(900);
        if ($inv === null) $inv = sz_load_inventory();
        $sitesMap = sz_sites_domains();
        $freshAll = sz_hosts($inv, $sitesMap);
        $s['hosts'] = sz_merge($s['hosts'] ?? [], $freshAll, 'domain');
        $s['retry_at'] = time();
    }
    $s['period_fast'] = SZ_FAST; $s['period_slow'] = SZ_SLOW; $s['schema_v'] = SZ_SCHEMA_V;
    ctl_json_write('sizes.json', $s);
    flock($lock, LOCK_UN);
}
