<?php
// The only door of control.hohedoc.ir. Every call is signed by the phone (see app/lib.php ctl_auth).
//   GET  api.php?op=status                       → cached live state of every workflow
//   GET  api.php?op=ping                         → unsigned, booleans + vault state/age only (no data, no listing — v64)
//   POST api.php?op=toggle-request  {workflow, action: enable|disable, reason}  → challenge
//   POST api.php?op=toggle-confirm  {challenge}  → runs it: GitHub state + registry rows in one [skip ci] commit
//   POST api.php?op=backup-request  {target: redlilium-db} → one DB dump to the Telegram backup channel (sites cron runs it)
//   GET  api.php?op=backup-status                 → last backup result + pending count
//   GET  api.php?op=projects                      → «پروژه‌ها»: orchestras by category (app/projects.php, cron) — live, no app rebuild
//   GET  api.php?op=trainer-board                 → trainer project-control board (app/board.php, cron) + fire states
//   POST api.php?op=step3-fire     {key}         → routine.hohedoc.ir opens a step-3 session for that bundle
//   POST api.php?op=session-command {task, text} → writes the command into the bundle's live-session inbox on GitHub + drops a sc-req so routine.hohedoc.ir fires a session
//        (task t-intake = the «بستهٔ تازه» button: dispatches the private repo's button-chain.yml instead — no Claude session)
//   GET  api.php?op=hub                           → «پروژه‌های جدید»: hub.json ِ سشنِ مدیریت + نشانیِ سشنِ t-projects-hub (کش ۶۰ ثانیه)
//   GET  api.php?op=sessions                      → «سشن‌ها»: read-only rows of the live-session ledgers (app/sessions.php, cron)
//   GET  api.php?op=sizes                         → «حجمِ واقعی» of repos, hosts and Drive accounts (app/sizes.php, cron: 1 h / 6 h)
//   POST api.php?op=cover          {key}         → image/jpeg: the bundle's cover frame (app/board.php board_cover_file), 404 when none
// Two steps on purpose: the phone asks, shows the summary, the user confirms again (all workflows are critical).
require __DIR__ . '/../app/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function out(int $code, array $x): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$op = (string) ($_GET['op'] ?? '');
$secrets = ctl_secrets_loaded();
if ($op === 'ping') { if (($_GET['diag'] ?? '') === 'cover') { require_once __DIR__ . '/../app/board.php'; out(200, ['ok' => true, 'photo_cover' => board_photo_cover_diag(), 'photo_cover_cron' => board_read('photo-cover-diag.json', ['at' => null])]); }
    out(200, ctl_ping_payload($secrets, defined('DEVICE_KEYS'), ctl_gh_token() !== null, ctl_json_read('vault.json', ['state' => 'tick never ran']), time())); }
if (!$secrets) out(503, ['ok' => false, 'error' => 'secrets missing on host: ' . (defined('DEVICE_KEYS') ? 'GitHub token (vault)' : 'secrets.php')]);

$body = (string) file_get_contents('php://input');
if (strlen($body) > 4096) out(413, ['ok' => false, 'error' => 'too large']);
$why = ctl_auth($op, $body);
if ($why !== null) { ctl_log("auth fail op=$op $why"); out(401, ['ok' => false, 'error' => $why]); }

if ($op === 'cover') {
    require_once __DIR__ . '/../app/board.php';
    $k = (string) ((json_decode($body, true) ?: [])['key'] ?? '');
    $f = board_cover_file($k);
    if ($f === null) out(404, ['ok' => false, 'error' => 'no cover']);
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=86400');
    readfile($f); exit;
}
if ($op === 'projects' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // computed every 5 minutes by the cron from the IDEA-ORCH docs on GitHub (app/projects.php); never written by a session
    $d = ctl_var('projects');
    $p = @json_decode((string) @file_get_contents($d . '/projects.json'), true);
    $st = @json_decode((string) @file_get_contents($d . '/state.json'), true);
    out(200, ['ok' => is_array($p), 'state' => $st, 'at' => $p['at'] ?? null, 'orch_groups' => $p['orch_groups'] ?? []]);
}
if ($op === 'hub' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // «پروژه‌های جدید» (ارکستر projects-hub ، ۱۴۰۵-۰۸-۲۰): فهرستِ ماشین‌خوانِ پروژه‌ها، برچسب‌ها و درخت‌ها که سشنِ مدیریت
    // در Memory-Workflow/projects-hub/hub.json نگه می‌دارد + نشانیِ همان سشن. فقط‌خواندنی؛ کشِ ۶۰ ثانیه‌ای تا هر بازکردنِ اپ
    // دو فراخوانِ گیت‌هاب نسازد. سشن نوشته نمی‌شود، چیزی ساخته نمی‌شود.
    $c = ctl_json_read('hub.json', null);
    $forceHub = !empty($_GET['refresh']);
    if ($forceHub || !is_array($c) || (time() - (int) ($c['fetched'] ?? 0)) > 10) {
        $raw = gh_file('Memory-Workflow/projects-hub/hub.json');
        $hub = $raw === null ? null : json_decode($raw, true);
        $ses = @json_decode((string) gh_file('Memory-Workflow/live-sessions/t-projects-hub/session.json'), true);
        $url = is_array($ses) ? (string) ($ses['url'] ?? '') : '';
        if (!preg_match('#^https://claude\.ai/code/session_[A-Za-z0-9]+$#', $url)) $url = '';
        if ($raw === null && is_array($c)) {
            $c['stale'] = true; // گیت‌هاب جواب نداد: آخرین پاسخِ درست با نشانِ کهنگی
        } else {
            $c = ['fetched' => time(), 'hub' => is_array($hub) ? $hub : null, 'session_url' => $url, 'stale' => false];
            ctl_json_write('hub.json', $c);
        }
    }
    // ⛔ نشانیِ سشنِ فصل همان لحظهٔ شلیک (۱۴۰۵-۰۸-۲۲ · خواستِ کاربر: «اگر دستوری در حالِ ران است بتوانم محیطِ سشن را ببینم»):
    //    routine.hohedoc.ir نشانیِ سشنِ آتش‌شده را همان ثانیه در var/sc-fire-state.json ِ همین هاست می‌نویسد. گره‌ای که هنوز
    //    session_url ندارد نشانیِ آخرین شلیکِ کارِ خودش را می‌گیرد، پس اپ بی انتظار برای ثبتِ سشن روی گیت‌هاب بازش می‌کند.
    $hub = $c['hub'] ?? null;
    $fs = @json_decode((string) @file_get_contents(ctl_var('sc-fire-state.json')), true);
    if (is_array($hub) && is_array($fs)) {
        foreach ($hub['projects'] ?? [] as $pi => $p) {
            foreach ($p['nodes'] ?? [] as $ni => $n) {
                $t = (string) ($n['session'] ?? '');
                if ($t === '' || (string) ($n['session_url'] ?? '') !== '') continue;
                $u = (string) ($fs[$t]['session'] ?? '');
                // شناسهٔ سشنِ آتش‌شده گاهی با پیشوندِ cse_ برمی‌گردد؛ نشانیِ بازشدنی همیشه session_ است.
                if (preg_match('#^https://claude\.ai/code/(?:session|cse)_([A-Za-z0-9]+)$#', $u, $m))
                    $hub['projects'][$pi]['nodes'][$ni]['session_url'] = 'https://claude.ai/code/session_' . $m[1];
            }
        }
    }
    out(200, ['ok' => is_array($hub), 'at' => $c['fetched'] ?? null, 'stale' => (bool) ($c['stale'] ?? false),
        'hub' => $hub, 'session_url' => $c['session_url'] ?? '']);
}
if ($op === 'holding_apps' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // «اپلیکیشن‌های من» (اپ v95): فهرستِ زندهٔ همهٔ اپ‌های هلدینگ از Memory-Software-Builder/holding-apps.json (کشِ ۶۰ ثانیه‌ای)
    $c = ctl_json_read('holding-apps.json', null);
    if (!is_array($c) || (time() - (int) ($c['fetched'] ?? 0)) > 60) {
        $raw = gh_file('Memory-Software-Builder/holding-apps.json');
        $doc = $raw === null ? null : json_decode($raw, true);
        if ($raw === null && is_array($c)) {
            $c['stale'] = true;
        } else {
            $c = ['fetched' => time(), 'apps' => is_array($doc['apps'] ?? null) ? $doc['apps'] : [], 'updated_utc' => (string) ($doc['updated_utc'] ?? ''), 'stale' => false];
            ctl_json_write('holding-apps.json', $c);
        }
    }
    out(200, ['ok' => true, 'at' => $c['fetched'] ?? null, 'stale' => (bool) ($c['stale'] ?? false),
        'updated_utc' => $c['updated_utc'] ?? '', 'apps' => $c['apps'] ?? []]);
}
if ($op === 'trainer-board' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Rebuild live when cached board is older than 30s so tapping Refresh (↻) immediately reflects finished steps
    // instead of waiting up to 5 minutes for cron (board_tick uses non-blocking flock + SHA caching).
    $st = @json_decode((string) @file_get_contents(ctl_var('trainer-board') . '/board-state.json'), true);
    if (!is_array($st) || (time() - (int) ($st['at'] ?? 0)) >= 30) {
        require_once __DIR__ . '/../app/board.php';
        board_tick();
    }
    $b = @json_decode((string) @file_get_contents(ctl_var('trainer-board') . '/board.json'), true);
    $st = @json_decode((string) @file_get_contents(ctl_var('trainer-board') . '/board-state.json'), true);
    $fire = @json_decode((string) @file_get_contents(ctl_var('fire-state.json')), true);   // written by routine.hohedoc.ir
    require_once __DIR__ . '/../app/button.php';
    out(200, ['ok' => true, 'state' => $st, 'board' => $b, 'fire' => is_array($fire) ? $fire : (object) [], 'button' => btn_public()]);
}

function ctl_drive_db_backup_status(): ?array {
    $root = (string) (realpath(CTL_ROOT) ?: CTL_ROOT);
    $parent = dirname($root);
    $base = basename($root);
    $cands = [];
    if (preg_match('/^control\.(.+)$/', $base, $m)) {
        $cands[] = $parent . '/sites.' . $m[1] . '/var/state.json';
    }
    $cands[] = $parent . '/sites.hohedoc.ir/var/state.json';
    $cands[] = $parent . '/sites.hohe1.ir/var/state.json';
    $st = null;
    foreach (array_values(array_unique($cands)) as $p) {
        if (!@is_file($p)) continue;
        $j = @json_decode((string) @file_get_contents($p), true);
        if (is_array($j) && (!empty($j['mysites_inc']) || !empty($j['mysites']))) {
            $st = $j;
            break;
        }
    }
    if (!is_array($st)) return null;
    $now = time();
    $norm = function (?array $row, ?string $topErr) use ($now): ?array {
        if (!is_array($row) || !$row) return $topErr ? ['ok' => false, 'error' => $topErr] : null;
        $ts = !empty($row['utc']) ? (strtotime((string) $row['utc']) ?: 0) : 0;
        return [
            'ok'       => !empty($row['ok']),
            'utc'      => (string) ($row['utc'] ?? ''),
            'at'       => $ts,
            'age_s'    => $ts > 0 ? max(0, $now - $ts) : null,
            'day'      => (string) ($row['day'] ?? ''),
            'mode'     => (string) ($row['mode'] ?? ''),
            'last_seq' => isset($row['last_seq']) ? (int) $row['last_seq'] : null,
            'rows'     => isset($row['rows']) ? (int) $row['rows'] : null,
            'bytes'    => isset($row['bytes']) ? (int) $row['bytes'] : null,
            'tables'   => isset($row['tables']) ? (int) $row['tables'] : null,
            'skipped'  => (string) ($row['skipped'] ?? ''),
            'standby'  => !empty($row['standby']),
            'error'    => (string) ($row['error'] ?? ($topErr ?? '')),
        ];
    };
    $incRow  = is_array($st['mysites_inc']['stylistcrm/pwa'] ?? null) ? $st['mysites_inc']['stylistcrm/pwa'] : null;
    $fullRow = is_array($st['mysites']['stylistcrm/pwa'] ?? null) ? $st['mysites']['stylistcrm/pwa'] : null;
    return [
        'inc'  => $norm($incRow, is_string($st['mysites_inc_error'] ?? null) ? $st['mysites_inc_error'] : null),
        'full' => $norm($fullRow, is_string($st['mysites_error'] ?? null) ? $st['mysites_error'] : null),
    ];
}

if ($op === 'backup-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // written by the sites.hohedoc.ir cron (app/phone-backup.php) into our var/ + My-Sites Drive backup state
    $pending = count(glob(ctl_var('backup-req') . '/*.json') ?: []);
    out(200, [
        'ok'      => true,
        'pending' => $pending,
        'last'    => ctl_json_read('backup-state.json', null),
        'drive'   => ctl_drive_db_backup_status(),
    ]);
}

if ($op === 'stylist-admin-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Unified Stylist Admin snapshot published by sites.hohedoc.ir cron (app/stylist_admin_bridge.php + db_parity_audit.php)
    $pendingBackup  = count(glob(ctl_var('backup-req') . '/*.json') ?: []);
    $pendingActions = count(glob(ctl_var('stylist-admin-req') . '/*.json') ?: []);
    out(200, [
        'ok'              => true,
        'state'           => ctl_json_read('stylist-admin-state.json', null),
        'db_parity'       => ctl_json_read('db-parity-state.json', null),
        'db_parity_7day'  => ctl_json_read('db-parity-7day.json', null),
        'code_parity'     => ctl_json_read('code-parity-state.json', null),
        'backup'          => [
            'pending' => $pendingBackup,
            'last'    => ctl_json_read('backup-state.json', null),
            'drive'   => ctl_drive_db_backup_status(),
        ],
        'last_action'     => ctl_json_read('stylist-admin-last-action.json', null),
        'pending_actions' => $pendingActions,
    ]);
}

if ($op === 'sessions' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // «سشن‌ها» (app v64): read-only rows of Memory-Workflow/live-sessions, built by the cron (app/sessions.php)
    $d = ctl_var('sessions');
    $p = @json_decode((string) @file_get_contents($d . '/sessions.json'), true);
    $st = @json_decode((string) @file_get_contents($d . '/state.json'), true);
    out(200, ['ok' => is_array($p), 'state' => $st, 'at' => $p['at'] ?? null, 'sessions' => $p['sessions'] ?? []]);
}
if ($op === 'sizes' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // measured by the cron (app/sizes.php); the phone never measures anything itself
    out(200, ['ok' => true, 'now' => time()] + ctl_json_read('sizes.json', ['error' => 'no sizes yet']));
}
if ($op === 'germany-secrets' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $cached = ctl_json_read('germany-secrets.json', null);
    if (is_array($cached) && !empty($cached['ok'])) {
        out(200, $cached);
    }
    require_once __DIR__ . '/../app/germany_secrets.php';
    out(200, gs_scan_germany());
}
if ($op === 'infra' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $cached = ctl_json_read('infra.json', null);
    if (!is_array($cached) || empty($cached['ok'])) {
        out(200, ['ok' => false, 'now' => time(), 'error' => 'no_infra_yet']);
    }
    // Always overlay live AI executors & accounts so changes made in the app appear immediately.
    require_once __DIR__ . '/../app/ai-routing.php';
    require_once __DIR__ . '/../app/infra.php';
    $exec = ai_load_executors();
    $cat = ai_load_catalog();
    foreach (['timed', 'manual'] as $bucket) {
        if (!is_array($cached['workflows'][$bucket] ?? null)) continue;
        foreach ($cached['workflows'][$bucket] as &$w) {
            if (!empty($w['ai_configurable']) && !empty($w['process_key'])) {
                $pk = (string) $w['process_key'];
                $al = (string) ($exec['processes'][$pk]['account_alias'] ?? $w['executor_alias'] ?? 'acct-claude-main');
                $w['executor_alias'] = $al;
                $w['executor_name'] = infra_account_name($al, $cat);
            }
        }
        unset($w);
    }
    $cached['now'] = time();
    $cached['accounts'] = array_values(array_filter($cat['accounts'] ?? [], fn($a) => is_array($a) && !empty($a['enabled'])));
    out(200, $cached);
}

if ($op === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    out(200, ['ok' => true] + ctl_json_read('status.json', ['error' => 'no status yet']));
}
if ($op === 'anchor-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/primary_anchor.php';
    out(200, anchor_status((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? '')));
}
if ($op === 'backup-manifest' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/backup_stream.php';
    [$code, $res] = backup_manifest_for_device((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), isset($_GET['source']) ? (string) $_GET['source'] : null);
    out($code, $res);
}
if ($op === 'github-backup-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/github_backup.php';
    [$code, $res] = gh_backup_status((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''));
    out($code, $res);
}
if ($op === 'github-migrate-info' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/github_migrate.php';
    [$code, $res] = gh_migrate_info((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''));
    out($code, $res);
}
if ($op === 'github-warm-standby-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/github_warm_standby_ctl.php';
    [$code, $res] = gws_ctl_status((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''));
    out($code, $res);
}
if ($op === 'ai-accounts-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $cat = ai_load_catalog();
    out(200, ['ok' => true, 'accounts' => $cat['accounts'] ?? [], 'updated_utc' => $cat['updated_utc'] ?? null]);
}
if ($op === 'process-executors-get' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $exec = ai_load_executors();
    $cat = ai_load_catalog();
    out(200, ['ok' => true, 'processes' => $exec['processes'] ?? (object) [], 'accounts' => $cat['accounts'] ?? [], 'updated_utc' => $exec['updated_utc'] ?? null]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['ok' => false]);
$in = json_decode($body, true);
if (!is_array($in)) out(400, ['ok' => false, 'error' => 'bad json']);

if ($op === 'chapter-report') {
    // گزارشِ پیشرفتِ فصل (app v65): خواندنِ REPORT.md ِ فصل از کشِ کرون یا مستقیم از گیت‌هاب (امضادار، هم آلمان هم رلهٔ ایران)
    require_once __DIR__ . '/../app/reports.php';
    $code = strtoupper(trim((string) ($in['code'] ?? '')));
    $path = trim((string) ($in['path'] ?? ''));
    if (!report_code_ok($code)) out(400, ['ok' => false, 'error' => 'bad code']);
    $rep = report_get($code, $path);
    if ($rep === null) out(404, ['ok' => false, 'error' => 'no report']);
    out(200, ['ok' => true, 'report' => $rep]);
}
if ($op === 'bundle-report') {
    // گزارشِ تحلیلِ بسته (app v69): خواندنِ Memory-Workflow/intake-pool/reports/<key>.md مستقیم از گیت‌هاب با کشِ ۵دقیقه‌ای
    require_once __DIR__ . '/../app/reports.php';
    $key = strtolower(trim((string) ($in['key'] ?? '')));
    if (!bundle_report_key_ok($key)) out(400, ['ok' => false, 'error' => 'bad key']);
    $rep = bundle_report_get($key, !empty($in['force']));
    if ($rep === null) out(404, ['ok' => false, 'error' => 'no bundle report']);
    out(200, ['ok' => true, 'report' => $rep]);
}
if ($op === 'ai-account-save') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $res = ai_handle_account_save($in);
    out($res['code'], $res['body']);
}
if ($op === 'ai-account-delete') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $res = ai_handle_account_delete($in);
    out($res['code'], $res['body']);
}
if ($op === 'ai-account-test') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $res = ai_handle_account_test($in);
    out($res['code'], $res['body']);
}
if ($op === 'process-executors-set') {
    require_once __DIR__ . '/../app/ai-routing.php';
    $res = ai_handle_executors_set($in);
    out($res['code'], $res['body']);
}

if ($op === 'toggle-request') {
    $wf = (string) ($in['workflow'] ?? '');
    $action = (string) ($in['action'] ?? '');
    $reason = trim((string) ($in['reason'] ?? ''));
    if (!preg_match('/^[a-z0-9._-]+\.ya?ml$/', $wf) || !in_array($action, ['enable', 'disable'], true)) out(400, ['ok' => false, 'error' => 'bad workflow or action']);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 200) out(400, ['ok' => false, 'error' => 'reason 3-200 chars']);
    $st = ctl_json_read('status.json', []);
    $row = null;
    foreach (($st['workflows'] ?? []) as $w) if ($w['file'] === $wf) $row = $w;
    if (!$row) out(404, ['ok' => false, 'error' => 'unknown workflow']);
    if ($action === 'enable' && !empty($row['retired_to'])) out(409, ['ok' => false, 'error' => 'retired workflow — its work moved to ' . $row['retired_to'] . '; it is never re-enabled']);
    $id = bin2hex(random_bytes(12));
    $ch = ctl_json_read('challenges.json', []);
    foreach ($ch as $k => $c) if ($c['exp'] < time()) unset($ch[$k]);
    $ch[$id] = ['workflow' => $wf, 'action' => $action, 'reason' => $reason, 'exp' => time() + CTL_CHALLENGE_TTL,
                'device' => (string) $_SERVER['HTTP_X_HC_DEVICE']];
    ctl_json_write('challenges.json', $ch);
    out(200, ['ok' => true, 'challenge' => $id, 'expires_in' => CTL_CHALLENGE_TTL,
              'summary' => ['workflow' => $wf, 'action' => $action, 'reason' => $reason, 'state_now' => $row['state']]]);
}

if ($op === 'backup-request') {
    // One press = one dump of the redlilium database into the private Telegram backup channel.
    if (($in['target'] ?? '') !== 'redlilium-db') out(400, ['ok' => false, 'error' => 'unknown target']);
    $dir = ctl_var('backup-req');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    if (glob($dir . '/*.json')) out(409, ['ok' => false, 'error' => 'a backup is already waiting']);
    $st = ctl_json_read('backup-state.json', []);
    if (($st['state'] ?? '') === 'running' && time() - (int) ($st['started_at'] ?? 0) < 1200) out(409, ['ok' => false, 'error' => 'a backup is running']);
    $id = bin2hex(random_bytes(6));
    file_put_contents($dir . '/' . time() . '-' . $id . '.json', json_encode(['id' => $id, 'target' => 'redlilium-db', 'at' => time(),
        'device' => (string) $_SERVER['HTTP_X_HC_DEVICE']]), LOCK_EX);
    ctl_log("backup-request $id");
    out(200, ['ok' => true, 'id' => $id, 'note' => 'the sites.hohedoc.ir cron picks it up within a minute']);
}

if ($op === 'stylist-admin-action') {
    // Signed owner operations for Stylist Admin screen in My-Control-Project (queued for sites.hohedoc.ir cron).
    $allowed = ['release_status', 'release_assign_900', 'release_promote', 'release_rollback', 'db_parity_now', 'code_parity_now'];
    $action = trim((string) ($in['action'] ?? ''));
    $rid    = strtoupper(trim((string) ($in['release_id'] ?? '')));
    $reason = trim((string) ($in['reason'] ?? 'control-app'));
    if (!in_array($action, $allowed, true)) out(400, ['ok' => false, 'error' => 'unknown action']);
    if (in_array($action, ['release_assign_900', 'release_promote'], true) && !preg_match('/^R\d{4}$/', $rid)) {
        out(400, ['ok' => false, 'error' => 'release_id must match R####']);
    }
    if ($action === 'release_rollback' && $rid !== '' && !preg_match('/^R\d{4}$/', $rid)) {
        out(400, ['ok' => false, 'error' => 'release_id must match R####']);
    }
    $dir = ctl_var('stylist-admin-req');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    if (count(glob($dir . '/*.json') ?: []) >= 5) out(409, ['ok' => false, 'error' => 'too many pending stylist actions']);
    $id = bin2hex(random_bytes(6));
    $req = [
        'id'         => $id,
        'action'     => $action,
        'release_id' => $rid,
        'reason'     => mb_substr($reason, 0, 120),
        'at'         => time(),
        'device'     => (string) $_SERVER['HTTP_X_HC_DEVICE'],
    ];
    file_put_contents($dir . '/' . time() . '-' . $id . '.json', json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    ctl_log("stylist-admin-action $id $action $rid");
    out(200, ['ok' => true, 'id' => $id, 'action' => $action, 'release_id' => $rid !== '' ? $rid : null,
        'note' => 'the sites.hohedoc.ir cron picks it up within a minute']);
}

if ($op === 'hub-gate-ticket') {
    // Signed short-lived ticket for My-Control-Project's built-in Hub browser (dynamic primary/standby host).
    require_once __DIR__ . '/../app/hub_gate.php';
    $dev = (string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? 'phone1');
    $res = hub_gate_issue($in, $dev);
    ctl_log("hub-gate-ticket dev=$dev code=" . $res['code'] . ' role=' . (string) ($res['body']['role'] ?? ''));
    out($res['code'], $res['body']);
}

if ($op === 'step3-fire') {
    // «سشن بساز و اجرا کن»: one bundle waiting in step 3 without a session → routine.hohedoc.ir fires the
    // account's dispatcher with job=step3-bundle (Memory-Routine-Runbook/step3-bundle.md). We only drop a file.
    $key = (string) ($in['key'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) out(400, ['ok' => false, 'error' => 'bad key']);
    $b = @json_decode((string) @file_get_contents(ctl_var('trainer-board') . '/board.json'), true) ?: [];
    $row = null; foreach (($b['bundles'] ?? []) as $x) if (($x['key'] ?? '') === $key) $row = $x;
    // allowed: a board bundle waiting in step 3 without a session, or a queue bundle (Routine Trainer List) not yet mapped
    $ok = $row ? (($row['kind'] ?? '') === 'nightly') : isset($b['queue']['items'][$key]);
    if (!$ok) out(409, ['ok' => false, 'error' => 'bundle has a session or is not waiting in step 3']);
    $dir = ctl_var('fire-req');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    if (glob($dir . '/*.json')) out(409, ['ok' => false, 'error' => 'a session request is already waiting']);
    $fs = @json_decode((string) @file_get_contents(ctl_var('fire-state.json')), true) ?: [];
    if (($fs[$key]['state'] ?? '') === 'fired' && time() - (int) ($fs[$key]['at'] ?? 0) < 3600) out(409, ['ok' => false, 'error' => 'a session for this bundle was started less than an hour ago']);
    file_put_contents($dir . '/' . time() . '-' . $key . '.json', json_encode(['key' => $key, 'at' => time(),
        'device' => (string) $_SERVER['HTTP_X_HC_DEVICE']]), LOCK_EX);
    // «در حال ساخت» survives a reload of the app: the request is in fire-state until routine.hohedoc.ir writes
    // fired/failed over it (user ask 1405-08-18: the button must stay «در حال ساخت» until the bundle moves on)
    $fs[$key] = ['key' => $key, 'state' => 'requested', 'at' => time()];
    $ff = ctl_var('fire-state.json');
    file_put_contents($ff . '.tmp', json_encode($fs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($ff . '.tmp', 0600);
    rename($ff . '.tmp', $ff);
    ctl_log("step3-fire request $key");
    out(200, ['ok' => true, 'key' => $key, 'note' => 'routine.hohedoc.ir fires it within 5 minutes']);
}

if ($op === 'session-command') {
    // فرمانِ مستقیمِ کاربر از نرم‌افزار: روی گیت‌هاب در دفترِ زندهٔ بسته (inbox) نوشته می‌شود (ارکستر github-backed-session-ledger).
    require_once __DIR__ . '/../app/toggle.php';
    $in = json_decode($body, true) ?: [];
    $task = (string) ($in['task'] ?? '');
    $text = trim((string) ($in['text'] ?? ''));
    if (!preg_match('/^(b[0-9]{1,8}|t-[a-z0-9-]{1,40})$/', $task)) out(400, ['ok' => false, 'error' => 'bad task']);
    if ($text === '' || mb_strlen($text) > 2000) out(400, ['ok' => false, 'error' => 'empty or too long']);
    $ts = gmdate('Ymd-His');
    $base = 'Memory-Workflow/live-sessions/' . $task;
    $path = $base . '/inbox/' . $ts . '.json';
    // ⛔ دکمهٔ «بستهٔ تازه» (t-intake) دیگر سشنِ کلاد را شلیک نمی‌کند (۱۴۰۵-۰۸-۱۸ · زنجیرهٔ مستقلِ دکمه): گام‌های ۱ و ۲ را
    // ورک‌فلوی button-chain.yml ِ مخزنِ خصوصی روی رانرِ گیت‌هاب اجرا می‌کند و گامِ ۳ را از راهِ runner.php درخواست می‌دهد.
    $button = $task === 't-intake';
    if ($button) {
        // ⛔ فشارِ دوم وقتی بستهٔ قبلی هنوز در راه است رد می‌شود (app/button.php)؛ اپ همان حالتِ در راه را نشان می‌دهد
        require_once __DIR__ . '/../app/button.php';
        [$fresh, $bs] = btn_press();
        if (!$fresh) out(409, ['ok' => false, 'error' => 'بستهٔ تازهٔ قبلی هنوز در راه است', 'button' => btn_public()]);
    }
    $files = [$path => json_encode(['text' => $text, 'at' => time(), 'device' => (string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), 'status' => $button ? 'button-chain' : 'pending'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    // بستهٔ تازه دفتر ندارد (op فقط inbox می‌نوشت) — state.json/TASK.md را فقط اگر نبود بذر کن تا سشن مثلِ هر بستهٔ دیگر راه بیفتد.
    $seeded = false;
    if (gh_file($base . '/state.json') === null) {
        $iso = gmdate('c');
        $files[$base . '/state.json'] = json_encode(['stage' => '', 'status' => 'idle',
            'cursor' => 'دفترِ تازه از نرم‌افزار؛ گام را از تابلو بخوان و فرمانِ inbox را اجرا کن', 'holder' => null, 'updated_utc' => $iso],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $files[$base . '/TASK.md'] = "# کارِ زنده — $task\n\n| قلم | مقدار |\n|---|---|\n| کلیدِ کار | `$task` |\n"
            . "| سازنده | نرم‌افزارِ My-Control-Project (op=session-command) |\n| ساخته‌شده | $iso |\n\n"
            . "> دفترِ زندهٔ این کار (ارکستر github-backed-session-ledger). سشن این‌جا را می‌خواند، یک گام جلو می‌رود و چک‌پوینت می‌زند.\n";
        $seeded = true;
    }
    [$ok, $sha] = ctl_commit($files, 'live-session ' . $task . ': فرمانِ مستقیم' . ($seeded ? ' + بذرِ دفتر' : '') . ' از نرم‌افزار [skip ci]');
    if (!$ok) {
        if ($button) btn_update(fn(array $x) => btn_set($x, 'failed', ['error' => 'ثبتِ فرمان روی گیت‌هاب نشد', 'note' => 'queued', 'at_stage' => 'queued']));
        out(502, ['ok' => false, 'error' => 'commit failed: ' . $sha]);
    }
    if ($button) {
        // ⛔ ۱۴۰۵-۱۰-۰۸ (دستورِ مالک): دکمهٔ «بستهٔ تازه» دیگر اکشنِ مخزنِ خصوصی (button-chain.yml) را دیسپچ نمی‌کند؛
        //    درخواست مستقیم به صفِ پلِ هاستِ تلگرام (var/intake-req) می‌رود (صفر دقیقه GitHub Actionsِ خصوصی).
        $rk = (string) ($in['key'] ?? '');
        $wantKey = preg_match('/^b[0-9]{1,8}$/', $rk) ? $rk : '';
        $dir = ctl_var('intake-req');
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        if (function_exists('hv_align_web_owner')) hv_align_web_owner($dir, 0750);
        $reqFile = $dir . '/' . time() . '-' . ($bs['id'] ?? gmdate('YmdHis')) . '.json';
        $reqData = [
            'id' => (string) ($bs['id'] ?? ''),
            'key' => $wantKey,
            'at' => time(),
            'device' => (string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''),
        ];
        $written = @file_put_contents($reqFile . '.tmp', json_encode($reqData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false
            && @rename($reqFile . '.tmp', $reqFile);
        if ($written && function_exists('hv_align_web_owner')) hv_align_web_owner($reqFile, 0640);
        ctl_log("session-command $task -> host-bridge intake-req written=" . ($written ? '1' : '0') . ($wantKey !== '' ? " key=$wantKey" : ''));
        if (!$written) {
            btn_update(fn(array $x) => btn_set($x, 'failed', ['error' => 'ثبتِ درخواست روی صفِ هاستِ تلگرام نشد', 'note' => 'queued', 'at_stage' => 'queued']));
            out(502, ['ok' => false, 'error' => 'failed to write intake-req', 'button' => btn_public()]);
        }
        out(200, ['ok' => true, 'task' => $task, 'path' => $path, 'commit' => $sha, 'fire' => 'host-bridge', 'button' => btn_public()]);
    }
    // درخواستِ آتش: routine.hohedoc.ir (session-command-fire.php) سشن را با job=session-command اجرا می‌کند.
    // coalesce: اگر برای همین task درخواستی در صف است، دوباره نگذار — سشنِ آتش‌شده همهٔ inbox را می‌خواند.
    $dir = ctl_var('sc-req');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $pending = false;
    foreach (glob($dir . '/*.json') ?: [] as $f) { $r = @json_decode((string) @file_get_contents($f), true) ?: []; if (($r['task'] ?? '') === $task) { $pending = true; break; } }
    if (!$pending) file_put_contents($dir . '/' . time() . '-' . $task . '.json', json_encode(['task' => $task, 'at' => time(),
        'device' => (string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? '')]), LOCK_EX);
    ctl_log("session-command $task <- " . mb_substr($text, 0, 40) . ($pending ? ' (fire pending)' : ' (fire queued)'));
    out(200, ['ok' => true, 'task' => $task, 'path' => $path, 'commit' => $sha, 'fire' => $pending ? 'pending' : 'queued']);
}

if ($op === 'stage-prompt') {
    // معماریِ پرامپت‌محور (اپ v128/v129): خواندنِ زنده از Memory-Workflow/trainer-prompts/templates.json روی main (بی نیاز به آپدیتِ APK)
    require_once __DIR__ . '/../app/prompts.php';
    $in = json_decode($body, true) ?: [];
    $task = trim((string) ($in['task'] ?? ($_GET['task'] ?? '')));
    $stage = trim((string) ($in['stage'] ?? ($_GET['stage'] ?? '')));
    $titleHint = trim((string) ($in['title'] ?? ''));
    if (!isset(CTL_PROMPT_STAGES[$stage])) out(400, ['ok' => false, 'error' => 'bad stage']);
    if ($stage !== 'daily_harvest' && !preg_match('/^b[0-9]{1,8}$/', $task)) out(400, ['ok' => false, 'error' => 'bad task']);
    $stObj = [];
    if ($stage !== 'daily_harvest') {
        $stRaw = gh_file("Memory-Workflow/intake-pool/state/telegram/{$task}/status.json");
        $dec = is_string($stRaw) ? json_decode($stRaw, true) : null;
        if (is_array($dec)) $stObj = $dec;
    }
    $extra = [
        'date'          => (string) ($in['date'] ?? ''),
        'branch_index'  => (string) ($in['branch_index'] ?? ''),
        'branch_title'  => (string) ($in['branch_title'] ?? ''),
        'branch_target' => (string) ($in['branch_target'] ?? ''),
        'branch_desc'   => (string) ($in['branch_desc'] ?? ''),
    ];
    out(200, ctl_build_stage_prompt($task !== '' ? $task : 'daily', $stage, $stObj, $titleHint, $extra));
}

if ($op === 'session-chat') {
    // دفترِ بررسی و گفتگوی زندهٔ بسته (اپ v122/v128): خواندنِ رویدادهای ساختارمندِ log.jsonl + state.json + inbox/ + نتیجهٔ تستِ سه‌مرحله‌ای و ۳٫۸
    require_once __DIR__ . '/../app/board.php';
    $in = json_decode($body, true) ?: [];
    $task = trim((string) ($in['task'] ?? ($_GET['task'] ?? '')));
    if (!preg_match('/^(b[0-9]{1,8}|t-[a-z0-9-]{1,40})$/', $task)) out(400, ['ok' => false, 'error' => 'bad task']);
    $base = 'Memory-Workflow/live-sessions/' . $task;
    $stRaw = gh_raw($base . '/state.json');
    $st = is_string($stRaw) ? (json_decode($stRaw, true) ?: []) : [];
    $msgs = [];

    // 1) User messages from inbox/ (up to last 8, fetched in parallel via curl_multi to stay <1s)
    [$ic, $il] = gh('GET', '/repos/' . CTL_REPO . '/contents/' . $base . '/inbox?ref=' . CTL_BRANCH);
    if ($ic === 200 && is_array($il)) {
        $jfiles = array_values(array_filter($il, fn($f) => is_array($f) && str_ends_with((string) ($f['name'] ?? ''), '.json')));
        usort($jfiles, fn($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        $slice = array_slice($jfiles, -8);
        $mh = curl_multi_init();
        $chs = [];
        $tok = ctl_gh_token();
        foreach ($slice as $idx => $f) {
            $ch = curl_init('https://api.github.com/repos/' . CTL_REPO . '/contents/' . rawurlencode_path($base . '/inbox/' . $f['name']) . '?ref=' . CTL_BRANCH);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $tok,
                    'Accept: application/vnd.github.raw',
                    'X-GitHub-Api-Version: 2022-11-28',
                    'User-Agent: control-hohedoc',
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $chs[$idx] = $ch;
        }
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh, 0.2);
        } while ($active && $mrc === CURLM_OK);
        foreach ($chs as $idx => $ch) {
            $raw = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($code !== 200 || !is_string($raw)) continue;
            $j = json_decode($raw, true);
            if (!is_array($j) || empty($j['text'])) continue;
            if ((string) ($j['status'] ?? '') === 'cancelled') continue;
            $msgs[] = [
                'role' => 'user',
                'text' => (string) $j['text'],
                'at' => (int) ($j['at'] ?? 0),
                'status' => (string) ($j['status'] ?? 'pending'),
            ];
        }
        curl_multi_close($mh);
    }

    // 2) Structured Review Ledger events & AI replies from log.jsonl (up to last 40 lines; skip raw command echo lines)
    $logRaw = gh_raw($base . '/log.jsonl');
    if (is_string($logRaw) && trim($logRaw) !== '') {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $logRaw)), fn($x) => $x !== ''));
        foreach (array_slice($lines, -40) as $ln) {
            $j = json_decode($ln, true);
            if (!is_array($j)) continue;
            $kind = (string) ($j['kind'] ?? 'note');
            if ($kind === 'command') continue;
            $txt = trim((string) ($j['msg'] ?? $j['text'] ?? $j['note'] ?? $j['cursor'] ?? ''));
            if ($txt === '') continue;
            $at = isset($j['at']) && is_numeric($j['at']) ? (int) $j['at'] : (strtotime((string) ($j['at'] ?? $j['ts'] ?? $j['utc'] ?? '')) ?: 0);
            $row = [
                'role' => 'ai',
                'text' => $txt,
                'at' => $at,
                'kind' => $kind,
            ];
            foreach (['event', 'step', 'step_title', 'title', 'actor'] as $fk) {
                if (!empty($j[$fk]) && is_string($j[$fk])) $row[$fk] = $j[$fk];
            }
            if (!empty($j['artifacts']) && is_array($j['artifacts'])) {
                $row['artifacts'] = array_values(array_filter($j['artifacts'], 'is_string'));
            }
            $msgs[] = $row;
        }
    }

    // 3) If state.json has a cursor not already echoed as the last AI message, append it
    $cursor = trim((string) ($st['cursor'] ?? ''));
    if ($cursor !== '') {
        $stAt = strtotime((string) ($st['updated_utc'] ?? '')) ?: 0;
        $dup = false;
        foreach ($msgs as $m) {
            if ($m['role'] === 'ai' && $m['text'] === $cursor) { $dup = true; break; }
        }
        if (!$dup) {
            $msgs[] = [
                'role' => 'ai',
                'text' => $cursor,
                'at' => $stAt,
                'kind' => (string) ($st['status'] ?? 'state'),
            ];
        }
    }

    usort($msgs, fn($a, $b) => ($a['at'] <=> $b['at']));

    // 4) Three-way comparative test benchmark (if present for this bundle)
    $twRaw = gh_raw('Memory-Workflow/upgrade-benchmarks/' . $task . '/three-way-test.json');
    $tw = is_string($twRaw) ? json_decode($twRaw, true) : null;
    if (!is_array($tw)) $tw = null;

    // 5) Step 3.8 future-routing + discipline-monitor test (if present for this bundle)
    $s38Raw = gh_raw('Memory-Workflow/upgrade-routing-tests/' . $task . '/step38-routing-test.json');
    $s38 = is_string($s38Raw) ? json_decode($s38Raw, true) : null;
    if (!is_array($s38)) $s38 = null;

    out(200, [
        'ok' => true,
        'task' => $task,
        'state' => [
            'status' => (string) ($st['status'] ?? ''),
            'stage' => (string) ($st['stage'] ?? ''),
            'cursor' => $cursor,
            'updated_utc' => (string) ($st['updated_utc'] ?? ''),
        ],
        'messages' => $msgs,
        'three_way' => $tw,
        'step38' => $s38,
    ]);
}

if ($op === 'toggle-confirm') {
    $id = (string) ($in['challenge'] ?? '');
    $ch = ctl_json_read('challenges.json', []);
    $c = $ch[$id] ?? null;
    unset($ch[$id]);
    ctl_json_write('challenges.json', $ch);
    if (!$c || $c['exp'] < time() || $c['device'] !== (string) $_SERVER['HTTP_X_HC_DEVICE']) out(410, ['ok' => false, 'error' => 'challenge expired or unknown']);
    require __DIR__ . '/../app/toggle.php';
    $r = ctl_toggle($c['workflow'], $c['action'], $c['reason']);
    ctl_log('toggle ' . $c['action'] . ' ' . $c['workflow'] . ' => ' . json_encode($r));
    out($r['ok'] ? 200 : 502, $r);
}

if ($op === 'anchor-register') {
    require_once __DIR__ . '/../app/primary_anchor.php';
    [$code, $res] = anchor_register((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'anchor-transfer-request') {
    require_once __DIR__ . '/../app/primary_anchor.php';
    [$code, $res] = anchor_transfer_request((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'anchor-transfer-confirm') {
    require_once __DIR__ . '/../app/primary_anchor.php';
    [$code, $res] = anchor_transfer_confirm((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'backup-chunk') {
    require_once __DIR__ . '/../app/backup_stream.php';
    [$code, $res] = backup_chunk_for_device((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-backup-start') {
    require_once __DIR__ . '/../app/github_backup.php';
    [$code, $res] = gh_backup_request((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-migrate-discover') {
    require_once __DIR__ . '/../app/github_migrate.php';
    [$code, $res] = gh_migrate_discover((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-migrate-preview') {
    require_once __DIR__ . '/../app/github_migrate.php';
    [$code, $res] = gh_migrate_preview((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-migrate-execute') {
    require_once __DIR__ . '/../app/github_migrate.php';
    [$code, $res] = gh_migrate_execute((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-warm-standby-save') {
    require_once __DIR__ . '/../app/github_warm_standby_ctl.php';
    [$code, $res] = gws_ctl_save((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''), $in);
    out($code, $res);
}
if ($op === 'github-warm-standby-trigger') {
    require_once __DIR__ . '/../app/github_warm_standby_ctl.php';
    [$code, $res] = gws_ctl_trigger((string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? ''));
    out($code, $res);
}

out(404, ['ok' => false, 'error' => 'unknown op']);
