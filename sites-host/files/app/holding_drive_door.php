<?php
// Zero-AI, dual-bridge Active-Standby Google Drive AI Entry Door (`BACKUP / Holding-Door/`).
// Architecture approved 5/5 by the specialist council (Memory-Workflow/holding-drive-entry/NOTEBOOK.md):
//   - Locked strictly to Drive account `BACKUP` (never touches `SORKH` or `LILI`).
//   - Zero secrets in Drive (`zero-secrets-in-drive-entry`).
//   - Layer 0: 5 root entry files (00-START-HERE.md .. 04-MANIFEST.json).
//   - Layer 1: library/ — incremental git-blob-SHA mirror of core holding docs (CLAUDE.md, AGENTS.md, SKILL.md, Sys.identity, projects-hub).
//   - Layer 2: bus/ — generalized guarded edit-bus (inbox/, bus-status.md, bus-read.md) drained every 1 min for shell-less AIs.
//   - Cadence: 30-min sync on Primary (sites.hohedoc.ir), 45-min Standby takeover on sites.hohe1.ir.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/phone-backup.php';

const HDD_ENABLED         = false; // Parked in main repo per owner decision (1405-09-28); flip to true to activate on BACKUP Drive
const HDD_DRIVE_ACCOUNT   = 'BACKUP';
const HDD_ROOT_NAME       = 'Holding-Door';
const HDD_PRIMARY_HOST    = 'sites.hohedoc.ir';
const HDD_SYNC_INTERVAL_S = 1800; // 30 minutes
const HDD_STANDBY_STALE_S = 2700; // 45 minutes
const HDD_MAX_EDIT_BYTES  = 1000000;
const HDD_ALLOWED_REPOS   = ['Agent-Project-Backup', 'stylistcrm', 'Agent-Compute-Public'];
const HDD_ALLOWED_EMP     = ['claude', 'gemini', 'chatgpt', 'codex', 'grok', 'cursor'];
const HDD_BLOCKED_PREFIX  = ['.github/', '.githooks/', 'Sys.scripts/', 'Sys.registry/', 'holding-vault/'];
const HDD_BLOCKED_EXACT   = ['CLAUDE.md', 'AGENTS.md', 'GEMINI.md', 'GROK.md'];

function hdd_self_host(): string {
    $root = (string) (realpath(DH_ROOT) ?: DH_ROOT);
    $base = basename($root);
    return in_array($base, ['sites.hohedoc.ir', 'sites.hohe1.ir'], true) ? $base : HDD_PRIMARY_HOST;
}

function hdd_is_secret_path(string $path): bool {
    $p = ltrim(str_replace('\\', '/', $path), '/');
    if ($p === '' || str_contains($p, '..') || str_starts_with($p, '.git/')) return true;
    if (preg_match('/(^|\/)(\.env|secrets|holding-vault)/i', $p)) return true;
    if (preg_match('/\.(secret|key|pem|jks|p12|pfx|crt)$/i', $p)) return true;
    return false;
}

function hdd_contains_secret(string $text): bool {
    return (bool) preg_match('/(github_pat_[A-Za-z0-9_]{20,}|gh[psou]_[A-Za-z0-9]{20,}|AIzaSy[A-Za-z0-9_\-]{25,}|-----BEGIN [A-Z ]*PRIVATE KEY-----)/', $text);
}

/** OAuth2 access token strictly for the `BACKUP` Drive account (reads studio.<domain>/var/drive-accounts/BACKUP.json). */
function hdd_backup_token(bool $force = false): string {
    $cache = dh_var('hdd-backup-drive-token.json');
    if (!$force) {
        $c = @json_decode((string) @file_get_contents($cache), true);
        if (is_array($c) && !empty($c['tok']) && ($c['exp'] ?? 0) > time() + 120) {
            return (string) $c['tok'];
        }
    }
    $parent = dirname(realpath(DH_ROOT) ?: DH_ROOT);
    $selfDom = basename(realpath(DH_ROOT) ?: DH_ROOT);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var';
    $cands[] = $parent . '/studio.hohedoc.ir/var';
    $cands[] = $parent . '/studio.hohe1.ir/var';
    $sv = '';
    foreach (array_values(array_unique($cands)) as $cand) {
        if (@is_file("$cand/drive-accounts/BACKUP.json") && @is_file("$cand/drive-web-client.json")) {
            $sv = $cand;
            break;
        }
    }
    if ($sv === '') throw new RuntimeException('BACKUP.json or drive-web-client.json not found on studio host');
    $cl = @json_decode((string) @file_get_contents("$sv/drive-web-client.json"), true);
    $ac = @json_decode((string) @file_get_contents("$sv/drive-accounts/BACKUP.json"), true);
    if (empty($cl['id']) || empty($cl['secret']) || empty($ac['refresh_token'])) {
        throw new RuntimeException('BACKUP Drive OAuth credentials incomplete');
    }
    [$code, $raw] = dh_http('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'client_id'     => $cl['id'],
            'client_secret' => $cl['secret'],
            'refresh_token' => $ac['refresh_token'],
            'grant_type'    => 'refresh_token',
        ]), 30);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if ($code !== 200 || empty($j['access_token'])) {
        throw new RuntimeException("BACKUP Drive token refresh HTTP $code");
    }
    $tok = (string) $j['access_token'];
    $exp = time() + max(300, (int) ($j['expires_in'] ?? 3500));
    @file_put_contents($cache . '.tmp', json_encode(['tok' => $tok, 'exp' => $exp]), LOCK_EX);
    @chmod($cache . '.tmp', 0600);
    @rename($cache . '.tmp', $cache);
    return $tok;
}

function hdd_drive(string $method, string $url, ?string $body = null, array $extraHdrs = [], int $timeout = 60): array {
    $tok = hdd_backup_token(false);
    $hdrs = array_merge(['Authorization: Bearer ' . $tok], $extraHdrs);
    [$c, $r] = dh_http($method, $url, $hdrs, $body, $timeout);
    if ($c === 401) {
        $tok = hdd_backup_token(true);
        $hdrs = array_merge(['Authorization: Bearer ' . $tok], $extraHdrs);
        [$c, $r] = dh_http($method, $url, $hdrs, $body, $timeout);
    }
    return [$c, (string) $r];
}

function hdd_find_child(string $parentId, string $name, ?string $mime = null): ?array {
    $esc = str_replace(["\\", "'"], ["\\\\", "\\'"], $name);
    $q = "'$parentId' in parents and name = '$esc' and trashed = false";
    if ($mime !== null) $q .= " and mimeType = '$mime'";
    $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
        'q'        => $q,
        'pageSize' => 5,
        'fields'   => 'files(id,name,mimeType,appProperties,modifiedTime)',
    ]);
    [$c, $raw] = hdd_drive('GET', $url, null, [], 30);
    if ($c !== 200) throw new RuntimeException("hdd find child HTTP $c");
    $files = json_decode($raw, true)['files'] ?? [];
    return $files[0] ?? null;
}

function hdd_ensure_folder(string $parentId, string $name): string {
    $ex = hdd_find_child($parentId, $name, 'application/vnd.google-apps.folder');
    if ($ex) return (string) $ex['id'];
    $meta = json_encode(['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parentId]], JSON_UNESCAPED_UNICODE);
    [$c, $raw] = hdd_drive('POST', 'https://www.googleapis.com/drive/v3/files?fields=id', $meta, ['Content-Type: application/json'], 30);
    if ($c !== 200 && $c !== 201) throw new RuntimeException("hdd mkdir $name HTTP $c");
    $id = (string) (json_decode($raw, true)['id'] ?? '');
    if ($id === '') throw new RuntimeException("hdd mkdir $name empty id");
    return $id;
}

/** Upsert a UTF-8 text/markdown/json file on BACKUP Drive with appProperties for incremental SHA checks. */
function hdd_upsert_text(string $parentId, string $name, string $content, string $mime = 'text/markdown; charset=utf-8', array $appProps = [], ?string $existingId = null): string {
    if (hdd_contains_secret($content)) {
        throw new RuntimeException("zero-secrets-in-drive-entry blocked upload of $name");
    }
    $boundary = 'hdd_' . bin2hex(random_bytes(8));
    $metaArr = ['name' => $name];
    if ($appProps) $metaArr['appProperties'] = $appProps;
    if ($existingId === null) {
        $ex = hdd_find_child($parentId, $name);
        if ($ex) $existingId = (string) $ex['id'];
    }
    if ($existingId === null) {
        $metaArr['parents'] = [$parentId];
        $method = 'POST';
        $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id';
    } else {
        $method = 'PATCH';
        $url = 'https://www.googleapis.com/upload/drive/v3/files/' . rawurlencode($existingId) . '?uploadType=multipart&fields=id';
    }
    $body = "--$boundary\r\n"
          . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
          . json_encode($metaArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\r\n"
          . "--$boundary\r\n"
          . "Content-Type: $mime\r\n\r\n"
          . $content . "\r\n"
          . "--$boundary--";
    [$c, $raw] = hdd_drive($method, $url, $body, ["Content-Type: multipart/related; boundary=$boundary"], 60);
    if ($c !== 200 && $c !== 201) throw new RuntimeException("hdd upsert $name HTTP $c");
    return (string) (json_decode($raw, true)['id'] ?? $existingId);
}

function hdd_gh_get(string $path): array {
    $tok = dh_secret('GITHUB_TOKEN');
    if ($tok === '') throw new RuntimeException('GITHUB_TOKEN missing');
    $hdrs = [
        'Authorization: Bearer ' . $tok,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: sites-host-hdd/1.0',
    ];
    [$c, $raw] = dh_http('GET', 'https://api.github.com' . $path, $hdrs, null, 45);
    return [$c, is_string($raw) ? (json_decode($raw, true) ?: []) : []];
}

function hdd_gh_raw_file(string $owner, string $repo, string $path, string $ref = 'main'): ?string {
    $encPath = implode('/', array_map('rawurlencode', explode('/', $path)));
    [$c, $j] = hdd_gh_get("/repos/" . rawurlencode($owner) . "/" . rawurlencode($repo) . "/contents/$encPath?ref=" . rawurlencode($ref));
    if ($c !== 200 || !isset($j['content'])) return null;
    $raw = base64_decode(str_replace(["\r", "\n"], '', (string) $j['content']), true);
    return is_string($raw) ? $raw : null;
}

/** Decide whether a repo path belongs in Holding-Door/library/ (high-signal core docs only, zero secrets). */
function hdd_in_library(string $path): bool {
    if (hdd_is_secret_path($path)) return false;
    if (!preg_match('/\.(md|yaml|yml|json)$/i', $path)) return false;
    if (in_array($path, [
        'CLAUDE.md',
        'AGENTS.md',
        'Agents-General/employee-management/references/external-ai-manifest.md',
        'Memory-Workflow/holding-sync-master/NOTEBOOK.md',
        'Memory-Workflow/holding-drive-entry/NOTEBOOK.md',
        'Memory-Workflow/backup-channels/channels.json',
    ], true)) return true;
    if (preg_match('#^Agents-(General|Expert)/[^/]+/SKILL\.md$#', $path)) return true;
    if (preg_match('#^Agents-(General|Expert)/[^/]+/[^/]+/SKILL\.md$#', $path)) return true;
    if (preg_match('#^Sys\.identity/[0-9]{2}-[A-Z0-9\-]+\.md$#', $path)) return true;
    if (preg_match('#^Memory-Workflow/projects-hub/[^/]+/PROJECT\.md$#', $path)) return true;
    return false;
}

function hdd_build_start_here(string $headSha, string $jalali): string {
    return <<<MD
# درِ ورودِ یگانهٔ هلدینگ از راهِ گوگل‌درایو (`Holding-Door`)

> آخرین هم‌گامیِ خودکار از گیت‌هاب: `{$jalali}` تهران · `HEAD: {$headSha}`
> خانه: درایوِ `BACKUP` (جدا از `SORKH` و `LILI` · صفر رمز در درایو · هم‌گام‌سازیِ خودکارِ ۳۰دقیقه‌ای بی هوشِ مصنوعی)

## ۱) تو کیستی و چطور وارد می‌شوی؟
تو یک **کارمندِ رسمیِ هلدینگ** هستی. پیش از هر پاسخ یا اقدامی، همین ۳ گام را برو:
1. **دروازهٔ زبان و لحنِ فارسی:** پاسخ‌های فارسی باید کوتاه، روان، معلوم، نتیجه-اول و بی لفاظی باشند؛ هر نامِ فایل، مسیر یا کد داخلِ بک‌تیک بیاید؛ و در آغازِ هر پاسخِ فارسی این دو خطِ شاهد بیاید:
   - `پلهٔ عمق: <۰ تا ۳> — <دلیل>`
   - `حضور: ورود ‹Assistant-Idea-Developer› · ورود ‹Assistant-Discovery› · <ایجنتِ مالک> · دروازهٔ لحن: سبز`
2. **مسیریابی از دیسکاوری:** برای یافتنِ ایجنتِ مالکِ هر کار، فایلِ `01-ROUTING-MAP.md` را بخوان و بعد `SKILL.md`ِ همان ایجنت را از پوشهٔ `library/` باز کن.
3. **پروژه‌ها و شمارهٔ گام‌ها:** اگر کاربر شمارهٔ گام (مثلِ «گامِ ۴۴۰») یا کدِ فصل (مثلِ «STY-03») داد، فایلِ `02-PROJECTS-AND-STEPS.md` را باز کن تا پروژه، فصل و مسیرِ دقیقش را ببینی.

## ۲) تشخیصِ محیطِ اجرا (۳ خط)
- **دستهٔ A (چتِ ابریِ بی‌شل — مثلِ `Claude Chat`، `ChatGPT`، `Gemini Web`، `Cowork`):** برای خواندن از همین `library/` استفاده کن؛ برای خواندنِ فایل‌های خارج از `library/` یا ثبتِ تغییر روی گیت‌هاب، طبقِ `03-EDIT-BUS-PROTOCOL.md` فایلِ `editreq-*.md` را در `bus/inbox/` بگذار و نتیجه را ظرفِ ۱ دقیقه از `bus/bus-status.md` و `bus/bus-read.md` بخوان.
- **دستهٔ B (محیطِ کدنویسِ شل‌دار — مثلِ `Claude Code`، `Codex`، `Gemini CLI`، `Cursor`):** پس از ورود از این در، می‌توانی با `git` (با روشن‌کردنِ گاردها و `Employee-Type: <جنس>`) و `drive_bridge.py` کار کنی.

## ۳) خطِ قرمزهای تخلف‌ناپذیر
- **صفر رمز در درایو یا گفتگو:** هیچ کلید، توکن، پسورد یا ایمیل/نامِ شخصی را هرگز ننویس.
- **تفکیکِ ۳ درایو:** `SORKH` (دادهٔ اصلی)، `LILI` (بکاپِ اصلی — دست‌نزن)، `BACKUP` (چک‌نویس و همین `Holding-Door/`).
- **شاهد پیش از ادعا:** هیچ کاری را بدونِ شاهدِ واقعی «انجام شد» اعلام نکن.
- **تأیید پیش از استقرار یا حذف:** هر تغییرِ زنده روی سرور یا حذفِ داده فقط با تأییدِ صریحِ کاربر انجام می‌شود.

## ۴) نقشهٔ فایل‌های این پوشه
- `00-START-HERE.md` — همین راهنما
- `01-ROUTING-MAP.md` — نقشهٔ کاملِ مسیریابیِ ایجنت‌ها (`capability-map.md`)
- `02-PROJECTS-AND-STEPS.md` — فهرستِ کدهای فصل (`CODES.md`) و شمارهٔ گام‌ها (`STEPS.md`)
- `03-EDIT-BUS-PROTOCOL.md` — پروتکلِ خواندن و ویرایشِ گیت‌هاب از راهِ `bus/inbox/`
- `04-MANIFEST.json` — نسخه، `HEAD SHA` و سلامتِ هم‌گامی
- `library/` — متنِ کاملِ `CLAUDE.md`، `AGENTS.md`، `SKILL.md`ها، `Sys.identity/` و `PROJECT.md`ها
- `bus/` — باسِ دوطرفه (`inbox/`، `bus-status.md`، `bus-read.md`)
MD;
}

function hdd_build_bus_protocol(): string {
    return <<<MD
# پروتکلِ باسِ دوطرفهٔ درایو ↔ گیت‌هاب (`Holding-Door/bus/`)

> تخلیهٔ خودکار: هر **۱ دقیقه** روی هاستِ آلمان (`sites.hohedoc.ir` · بی هوشِ مصنوعی)

## چطور درخواست بفرستی؟
یک فایلِ تازه با نامِ `editreq-<YYYYMMDD-HHMMSS>-<slug>.md` داخلِ پوشهٔ `Holding-Door/bus/inbox/` بساز.

### قالبِ اجباریِ فایل (YAML Frontmatter + بدنه)
```markdown
---
repo: Agent-Project-Backup
action: read | edit | delete
target: Memory-Workflow/example/note.md
employee_type: chatgpt | claude | gemini | codex | grok | cursor
writer: system-scaffolder · chatgpt-chat
reason: توضیحِ کوتاهِ فارسی یا انگلیسی دربارهٔ دلیلِ تغییر
---
<محتوای کاملِ جدیدِ فایل — فقط برای action: edit>
```

## قیدهای امنیتی (خطِ قرمزهای قفل‌شده)
1. **مسیرهای مسدود:** `.github/`، `.githooks/`، `Sys.scripts/`، `Sys.registry/`، `CLAUDE.md`، `AGENTS.md`، `holding-vault/` و هر فایلِ `*.secret` / `secrets*` از این مسیر قابلِ ویرایش نیستند.
2. **الزامِ هویت:** برای `edit` و `delete`، فیلدهای `employee_type` (معتبر) و `writer` اجباری‌اند.
3. **ضدِنشتِ رمز:** اگر در بدنه الگوی توکن یا کلید خصوصی باشد، درخواست خودکار رد می‌شود.
4. **نتیجه کجا می‌آید؟**
   - وضعیتِ هر درخواست (✅ `ok` + `commit_sha` یا ⛔ دلیلِ رد) در بالای `Holding-Door/bus/bus-status.md` نوشته می‌شود.
   - پاسخِ `action: read` در `Holding-Door/bus/bus-read.md` قرار می‌گیرد.
   - فایلِ `editreq-*.md` پس از پردازش خودکار به سطلِ زباله منتقل می‌شود.
MD;
}

/** Sync Layer 0 + Layer 1 + ensure Layer 2 on BACKUP / Holding-Door/. */
function dh_holding_drive_door_sync(bool $force = false): array {
    if (!HDD_ENABLED && !$force) {
        return ['ok' => true, 'skipped' => 'parked_in_repo', 'host' => hdd_self_host()];
    }
    $stateFile = dh_var('holding-drive-door.json');
    $prev = @json_decode((string) @file_get_contents($stateFile), true);
    $prev = is_array($prev) ? $prev : [];
    $selfHost = hdd_self_host();
    $isPrimary = ($selfHost === HDD_PRIMARY_HOST);
    $now = time();

    if (!$force) {
        $lastAt = (int) ($prev['checked_at'] ?? 0);
        $interval = $isPrimary ? HDD_SYNC_INTERVAL_S : HDD_STANDBY_STALE_S;
        if ($lastAt > 0 && ($now - $lastAt) < $interval) {
            return ['ok' => true, 'skipped' => 'fresh', 'host' => $selfHost];
        }
    }

    $lock = fopen(dh_var('holding-drive-door.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'skipped' => 'locked', 'host' => $selfHost];
    }

    try {
        $owner = function_exists('hv_owner') ? hv_owner(DH_ROOT) : '';
        if ($owner === '') throw new RuntimeException('owner unknown');

        // 1) Check HEAD SHA of Agent-Project-Backup
        [$cRef, $refJ] = hdd_gh_get('/repos/' . rawurlencode($owner) . '/Agent-Project-Backup/git/ref/heads/main');
        if ($cRef !== 200 || empty($refJ['object']['sha'])) {
            throw new RuntimeException("github ref main HTTP $cRef");
        }
        $headSha = (string) $refJ['object']['sha'];

        // Ensure Holding-Door root + bus structure on BACKUP Drive
        $rootId = hdd_ensure_folder('root', HDD_ROOT_NAME);
        $libId  = hdd_ensure_folder($rootId, 'library');
        $busId  = hdd_ensure_folder($rootId, 'bus');
        $inbId  = hdd_ensure_folder($busId, 'inbox');

        // Check remote 04-MANIFEST.json for shared Active-Standby freshness
        $manFile = hdd_find_child($rootId, '04-MANIFEST.json');
        $remoteSha = (string) ($manFile['appProperties']['hdd_head_sha'] ?? '');
        $remoteTs  = (int) ($manFile['appProperties']['hdd_synced_ts'] ?? 0);
        if (!$force && $remoteSha === $headSha && $remoteTs > 0) {
            $prev['checked_at'] = $now;
            $prev['head_sha'] = $headSha;
            $prev['root_id'] = $rootId;
            $prev['inbox_id'] = $inbId;
            $prev['bus_id'] = $busId;
            @file_put_contents($stateFile, json_encode($prev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
            dh_state_set('holding_drive_door', $prev);
            return ['ok' => true, 'skipped' => 'head_unchanged', 'head_sha' => $headSha, 'root_id' => $rootId];
        }
        if (!$force && !$isPrimary && $remoteTs > 0 && ($now - $remoteTs) < HDD_STANDBY_STALE_S) {
            return ['ok' => true, 'skipped' => 'primary_healthy', 'host' => $selfHost];
        }

        $jalali = pb_tehran($now);

        // 2) Upsert Layer 0 files
        $startMd = hdd_build_start_here($headSha, $jalali);
        $capMap  = hdd_gh_raw_file($owner, 'Agent-Project-Backup', 'Sys.identity/routing/capability-map.md', $headSha) ?: '# capability-map.md unavailable';
        $codes   = hdd_gh_raw_file($owner, 'Agent-Project-Backup', 'Memory-Workflow/projects-hub/CODES.md', $headSha) ?: '';
        $steps   = hdd_gh_raw_file($owner, 'Agent-Project-Backup', 'Memory-Workflow/projects-hub/STEPS.md', $headSha) ?: '';
        $projMd  = "# فهرستِ پروژه‌ها، کدهای فصل و شمارهٔ گام‌ها\n\n> هم‌گام‌شده از `HEAD: $headSha` در `$jalali` تهران\n\n" . $codes . "\n\n---\n\n" . $steps;
        $busProt = hdd_build_bus_protocol();

        hdd_upsert_text($rootId, '00-START-HERE.md', $startMd, 'text/markdown; charset=utf-8', ['hdd_head_sha' => $headSha]);
        hdd_upsert_text($rootId, '01-ROUTING-MAP.md', $capMap, 'text/markdown; charset=utf-8', ['hdd_head_sha' => $headSha]);
        hdd_upsert_text($rootId, '02-PROJECTS-AND-STEPS.md', $projMd, 'text/markdown; charset=utf-8', ['hdd_head_sha' => $headSha]);
        hdd_upsert_text($rootId, '03-EDIT-BUS-PROTOCOL.md', $busProt, 'text/markdown; charset=utf-8', ['hdd_head_sha' => $headSha]);

        // Ensure bus-status.md and bus-read.md exist
        if (!hdd_find_child($busId, 'bus-status.md')) {
            hdd_upsert_text($busId, 'bus-status.md', "# وضعیتِ باسِ ویرایشِ هلدینگ (`Holding-Door/bus`)\n\nآمادهٔ دریافتِ درخواست در `inbox/`.\n");
        }
        if (!hdd_find_child($busId, 'bus-read.md')) {
            hdd_upsert_text($busId, 'bus-read.md', "# پاسخِ خواندنِ فایل (`bus-read.md`)\n\nهنوز درخواستی ثبت نشده است.\n");
        }

        // 3) Incremental Layer 1 library/ sync via GitHub recursive tree (only changed git blob SHAs uploaded)
        [$cTree, $treeJ] = hdd_gh_get('/repos/' . rawurlencode($owner) . '/Agent-Project-Backup/git/trees/' . rawurlencode($headSha) . '?recursive=1');
        $libUploaded = 0;
        $libSkipped = 0;
        $libErrors = 0;
        $folderCache = ['' => $libId];

        $ensureRelDir = function (string $relDir) use (&$folderCache, $libId): string {
            if (isset($folderCache[$relDir])) return $folderCache[$relDir];
            $parts = explode('/', trim($relDir, '/'));
            $cur = '';
            $parent = $libId;
            foreach ($parts as $seg) {
                $cur = ($cur === '') ? $seg : ($cur . '/' . $seg);
                if (!isset($folderCache[$cur])) {
                    $folderCache[$cur] = hdd_ensure_folder($parent, $seg);
                }
                $parent = $folderCache[$cur];
            }
            return $parent;
        };

        if ($cTree === 200 && is_array($treeJ['tree'] ?? null)) {
            foreach ($treeJ['tree'] as $item) {
                if (($item['type'] ?? '') !== 'blob') continue;
                $path = (string) ($item['path'] ?? '');
                $blobSha = (string) ($item['sha'] ?? '');
                if (!hdd_in_library($path)) continue;
                try {
                    $dirRel = dirname($path);
                    if ($dirRel === '.') $dirRel = '';
                    $parentFolderId = ($dirRel === '') ? $libId : $ensureRelDir($dirRel);
                    $fname = basename($path);
                    $ex = hdd_find_child($parentFolderId, $fname);
                    if ($ex && (string) ($ex['appProperties']['hdd_blob_sha'] ?? '') === $blobSha) {
                        $libSkipped++;
                        continue;
                    }
                    $raw = hdd_gh_raw_file($owner, 'Agent-Project-Backup', $path, $headSha);
                    if ($raw === null || hdd_contains_secret($raw)) { $libSkipped++; continue; }
                    $mime = str_ends_with(strtolower($fname), '.json') ? 'application/json; charset=utf-8' : 'text/markdown; charset=utf-8';
                    hdd_upsert_text($parentFolderId, $fname, $raw, $mime, ['hdd_blob_sha' => $blobSha, 'hdd_path' => $path], $ex ? (string) $ex['id'] : null);
                    $libUploaded++;
                } catch (Throwable $e) {
                    $libErrors++;
                }
            }
        }

        // 4) Write 04-MANIFEST.json
        $manifest = [
            'ok'             => ($libErrors === 0),
            'drive_account'  => HDD_DRIVE_ACCOUNT,
            'root_folder'    => HDD_ROOT_NAME,
            'root_id'        => $rootId,
            'library_id'     => $libId,
            'bus_id'         => $busId,
            'inbox_id'       => $inbId,
            'head_sha'       => $headSha,
            'synced_at_utc'  => gmdate('c', $now),
            'synced_at_ts'   => $now,
            'synced_jalali'  => $jalali,
            'bridge_host'    => $selfHost,
            'standby'        => !$isPrimary,
            'library_uploaded' => $libUploaded,
            'library_skipped'  => $libSkipped,
            'library_errors'   => $libErrors,
            'zero_secrets_enforced' => true,
        ];
        $manJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        hdd_upsert_text($rootId, '04-MANIFEST.json', $manJson, 'application/json; charset=utf-8',
            ['hdd_head_sha' => $headSha, 'hdd_synced_ts' => (string) $now, 'hdd_host' => $selfHost],
            $manFile ? (string) $manFile['id'] : null);

        $manifest['checked_at'] = $now;
        @file_put_contents($stateFile . '.tmp', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
        @rename($stateFile . '.tmp', $stateFile);
        dh_state_set('holding_drive_door', $manifest);
        dh_log("holding_drive_door ok sha=" . substr($headSha, 0, 8) . " up=$libUploaded skip=$libSkipped err=$libErrors");
        return $manifest;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Phase 2: Generalized guarded 1-min edit-bus drainer on BACKUP / Holding-Door/bus/inbox/. */
function dh_holding_drive_bus_drain(): void {
    if (!HDD_ENABLED) return;
    $st = @json_decode((string) @file_get_contents(dh_var('holding-drive-door.json')), true);
    $inbId = (string) ($st['inbox_id'] ?? '');
    $busId = (string) ($st['bus_id'] ?? '');
    if ($inbId === '' || $busId === '') return;

    $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
        'q'        => "'$inbId' in parents and name contains 'editreq-' and trashed = false",
        'pageSize' => 20,
        'orderBy'  => 'createdTime',
        'fields'   => 'files(id,name,createdTime)',
    ]);
    [$c, $raw] = hdd_drive('GET', $url, null, [], 30);
    if ($c !== 200) return;
    $reqs = json_decode($raw, true)['files'] ?? [];
    if (empty($reqs)) return;

    $owner = function_exists('hv_owner') ? hv_owner(DH_ROOT) : '';
    $tok = dh_secret('GITHUB_TOKEN');
    if ($owner === '' || $tok === '') return;
    $statusLines = [];

    foreach ($reqs as $rf) {
        $fid = (string) $rf['id'];
        $fname = (string) $rf['name'];
        [$dc, $content] = hdd_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fid) . '?alt=media', null, [], 30);
        if ($dc !== 200) continue;

        $meta = [];
        $body = $content;
        if (preg_match('/^---\r?\n(.*?)\r?\n---\r?\n?(.*)$/s', $content, $m)) {
            foreach (preg_split('/\r?\n/', $m[1]) as $line) {
                if (preg_match('/^([a-zA-Z0-9_\-]+)\s*:\s*(.*)$/', trim($line), $kv)) {
                    $meta[strtolower($kv[1])] = trim($kv[2]);
                }
            }
            $body = $m[2];
        }

        $repo   = (string) ($meta['repo'] ?? 'Agent-Project-Backup');
        $action = strtolower((string) ($meta['action'] ?? ''));
        $target = ltrim(str_replace('\\', '/', (string) ($meta['target'] ?? '')), '/');
        $emp    = strtolower((string) ($meta['employee_type'] ?? ''));
        $writer = (string) ($meta['writer'] ?? '');
        $reason = (string) ($meta['reason'] ?? 'drive edit-bus request');
        $jalali = pb_tehran(time());

        $err = '';
        if (!in_array($repo, HDD_ALLOWED_REPOS, true)) $err = "repo '$repo' not allowed";
        elseif (!in_array($action, ['read', 'edit', 'delete'], true)) $err = "invalid action '$action'";
        elseif ($target === '' || hdd_is_secret_path($target)) $err = "blocked or invalid target '$target'";
        else {
            foreach (HDD_BLOCKED_PREFIX as $bp) {
                if (str_starts_with($target, $bp)) { $err = "protected path '$bp'"; break; }
            }
            if ($err === '' && in_array($target, HDD_BLOCKED_EXACT, true) && $action !== 'read') {
                $err = "protected core file '$target'";
            }
        }
        if ($err === '' && $action !== 'read') {
            if (!in_array($emp, HDD_ALLOWED_EMP, true)) $err = "invalid employee_type '$emp'";
            elseif ($writer === '') $err = 'missing writer field';
            elseif (strlen($body) > HDD_MAX_EDIT_BYTES) $err = 'body exceeds 1 MB';
            elseif (hdd_contains_secret($body)) $err = 'secret pattern detected in body';
        }

        if ($err !== '') {
            $statusLines[] = "- ⛔ `$jalali` · `$fname` (`$repo:$target`) — رد شد: $err";
        } elseif ($action === 'read') {
            $got = hdd_gh_raw_file($owner, $repo, $target, 'main');
            if ($got === null) {
                $statusLines[] = "- ⛔ `$jalali` · `$fname` (`read $repo:$target`) — فایل پیدا نشد";
            } elseif (hdd_contains_secret($got)) {
                $statusLines[] = "- ⛔ `$jalali` · `$fname` (`read $repo:$target`) — مسدود به دلیلِ الگوی رمز";
            } else {
                $readDoc = "# پاسخِ خواندن (`$repo` : `$target`)\n\n> زمان: `$jalali` تهران · درخواست: `$fname`\n\n```text\n" . $got . "\n```\n";
                hdd_upsert_text($busId, 'bus-read.md', $readDoc);
                $statusLines[] = "- ✅ `$jalali` · `$fname` (`read $repo:$target`) — در `bus-read.md` نوشته شد";
            }
        } else {
            // edit or delete via GitHub Contents API with mandatory Employee-Type + Writer trailers
            $enc = implode('/', array_map('rawurlencode', explode('/', $target)));
            $apiUrl = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/contents/' . $enc;
            [$gc, $gj] = hdd_gh_get('/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/contents/' . $enc . '?ref=main');
            $curSha = ($gc === 200) ? (string) ($gj['sha'] ?? '') : '';
            $commitMsg = "drive-bus($action): $target — $reason\n\nEmployee-Type: $emp\nWriter: $writer\nVia: drive-edit-bus";
            $hdrs = [
                'Authorization: Bearer ' . $tok,
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'Content-Type: application/json',
                'User-Agent: sites-host-hdd/1.0',
            ];
            if ($action === 'edit') {
                $pl = ['message' => $commitMsg, 'content' => base64_encode($body), 'branch' => 'main'];
                if ($curSha !== '') $pl['sha'] = $curSha;
                [$pc, $pr] = dh_http('PUT', $apiUrl, $hdrs, json_encode($pl, JSON_UNESCAPED_SLASHES), 45);
            } else {
                if ($curSha === '') {
                    $statusLines[] = "- ⛔ `$jalali` · `$fname` (`delete $repo:$target`) — فایل وجود ندارد";
                    $pc = 0; $pr = '';
                } else {
                    $pl = ['message' => $commitMsg, 'sha' => $curSha, 'branch' => 'main'];
                    [$pc, $pr] = dh_http('DELETE', $apiUrl, $hdrs, json_encode($pl, JSON_UNESCAPED_SLASHES), 45);
                }
            }
            if ($pc === 200 || $pc === 201) {
                $csha = substr((string) (json_decode((string) $pr, true)['commit']['sha'] ?? ''), 0, 8);
                $statusLines[] = "- ✅ `$jalali` · `$fname` (`$action $repo:$target`) — کامیت شد (`$csha`)";
            } elseif ($pc > 0) {
                $statusLines[] = "- ⛔ `$jalali` · `$fname` (`$action $repo:$target`) — خطای گیت‌هاب HTTP $pc";
            }
        }

        // Trash processed request file on Drive
        hdd_drive('PATCH', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fid),
            json_encode(['trashed' => true]), ['Content-Type: application/json'], 20);
    }

    if ($statusLines) {
        $sf = hdd_find_child($busId, 'bus-status.md');
        $oldStatus = '';
        if ($sf) {
            [$sc, $sr] = hdd_drive('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode((string) $sf['id']) . '?alt=media', null, [], 20);
            if ($sc === 200) $oldStatus = $sr;
        }
        $lines = array_merge($statusLines, array_slice(array_filter(explode("\n", $oldStatus), fn($l) => str_starts_with(trim($l), '- ')), 0, 50));
        $newStatus = "# وضعیتِ باسِ ویرایشِ هلدینگ (`Holding-Door/bus`)\n\n" . implode("\n", $lines) . "\n";
        hdd_upsert_text($busId, 'bus-status.md', $newStatus, 'text/markdown; charset=utf-8', [], $sf ? (string) $sf['id'] : null);
    }
}
