<?php
// Status tick — run after deploy.php by the same 5-minute cron. Builds var/status.json:
// every workflow of the private repo with its live state and its latest run, plus the declared
// expected state from Sys.registry/workflow-state.yaml. The app reads only this cached file, so
// the phone never costs a GitHub request and never holds a GitHub token.
require_once __DIR__ . '/lib.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$vault = ctl_vault_sync();
$vf = ctl_vault_file(); $vd = dirname($vf);
// v64: booleans only — the home folder listing, vault file names and open_basedir are no longer collected
ctl_json_write('vault.json', ['state' => $vault, 'at' => time(),   // state only, never the token
    'dir' => @is_dir($vd), 'file' => @is_file($vf), 'readable' => @is_readable($vf)]);
ctl_json_write('last-tick.json', ['at' => time()]);   // age shown by public_html/status.php (v64)
if (!ctl_secrets_loaded()) { ctl_json_write('status.json', ['at' => time(), 'error' => 'secrets missing (vault: ' . $vault . ')']); return; }
try { ctl_app_key_raw(); } catch (Throwable $e) { ctl_log('app key cache: ' . substr($e->getMessage(), 0, 120)); }

$lock = fopen(ctl_var('tick.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;

[$c1, $wf] = gh('GET', '/repos/' . CTL_REPO . '/actions/workflows?per_page=100');
[$c2, $runs] = gh('GET', '/repos/' . CTL_REPO . '/actions/runs?per_page=100');
if ($c1 !== 200) {
    ctl_json_write('status.json', ['at' => time(), 'error' => 'github ' . $c1]);
    ctl_log("tick github $c1");
    return;
}
$last = [];
foreach (($runs['workflow_runs'] ?? []) as $r) {
    $id = $r['workflow_id'] ?? 0;
    if (!isset($last[$id])) {
        $last[$id] = ['status' => $r['status'] ?? null, 'conclusion' => $r['conclusion'] ?? null,
                      'at' => $r['created_at'] ?? null, 'event' => $r['event'] ?? null];
    }
}
// declared expected states (text parse of the registry rows "  - file: X" + "    expected_state: Y")
$declared = [];
$yaml = gh_file('Sys.registry/workflow-state.yaml') ?? '';
if (preg_match_all('/^  - file: (\S+)\n((?:    .*\n)+)/m', $yaml, $m, PREG_SET_ORDER)) {
    foreach ($m as $row) {
        preg_match('/^    expected_state: (\S+)/m', $row[2], $e);
        preg_match('/^    retired_to: (\S+)/m', $row[2], $rt);
        $declared[$row[1]] = ['expected' => $e[1] ?? null, 'retired_to' => $rt[1] ?? null];
    }
}
$out = [];
foreach (($wf['workflows'] ?? []) as $w) {
    $file = basename((string) ($w['path'] ?? ''));
    $out[] = ['file' => $file, 'name' => $w['name'] ?? $file, 'state' => $w['state'] ?? null,
              'expected' => $declared[$file]['expected'] ?? 'active',
              'retired_to' => $declared[$file]['retired_to'] ?? null,
              'last_run' => $last[$w['id'] ?? 0] ?? null];
}
ctl_json_write('status.json', ['at' => time(), 'repo' => CTL_REPO, 'workflows' => $out]);
flock($lock, LOCK_UN);
require_once __DIR__ . '/board.php';
board_tick();   // trainer project-control board (separate lock; its error never stops the status above)
require_once __DIR__ . '/button.php';
try { btn_tick(); } catch (Throwable $e) { ctl_log('button tick ' . substr($e->getMessage(), 0, 200)); }   // نگهبانِ دکمهٔ «بستهٔ تازه»
// ⛔ در مرحله‌های step3 و delivering نگهبان هر ۳۰ ثانیه تا ۲۴۰ ثانیه دوباره می‌سنجد (دفترچهٔ بهینه‌سازی ۱۴۰۵-۰۸-۱۹، بندِ ۲):
//    فاصلهٔ شلیکِ الف تا ب و تلاشِ دوباره از «تا ۵ دقیقه» به «تا ۳۰ ثانیه». همان الگوی R_POLL_SECONDS ِ هاستِ روتین؛ قفلِ خودش
//    دو کرونِ هم‌پوشان را یکی می‌کند و بررسیِ «$same» در btn_tick از دو بار شلیک جلوگیری می‌کند. C_POLL_SECONDS=0 ⇒ رفتارِ قبلی.
$__bpoll = (int) (getenv('C_POLL_SECONDS') !== false ? getenv('C_POLL_SECONDS') : 240);
$__blk = @fopen(ctl_var('button-poll.lock'), 'c');
if ($__bpoll > 0 && $__blk && flock($__blk, LOCK_EX | LOCK_NB)) {
    for ($__t = 30; $__t <= $__bpoll; $__t += 30) {
        if (!in_array(btn_read()['stage'] ?? '', ['queued', 'step1', 'step2', 'step3', 'delivering'], true)) break;
        sleep(30);
        try { btn_tick(); } catch (Throwable $e) { ctl_log('button tick(poll) ' . substr($e->getMessage(), 0, 200)); }
    }
    flock($__blk, LOCK_UN);
}
require_once __DIR__ . '/projects.php';
try { projects_tick(); } catch (Throwable $e) { ctl_log('projects tick: ' . $e->getMessage()); }   // «پروژه‌ها» of the app, live from the IDEA-ORCH docs (own lock; its error never stops the rest)
require_once __DIR__ . '/sessions.php';
try { sessions_tick(); } catch (Throwable $e) { ctl_log('sessions tick: ' . substr($e->getMessage(), 0, 200)); }   // «سشن‌ها» of the app (v64), read-only (own lock)
require_once __DIR__ . '/reports.php';
try { reports_tick(); } catch (Throwable $e) { ctl_log('reports tick: ' . substr($e->getMessage(), 0, 200)); }   // «گزارشِ پیشرفتِ فصل» (v65), read-only (own lock)
require_once __DIR__ . '/sizes.php';
try { sizes_tick(); } catch (Throwable $e) { ctl_log('sizes tick: ' . substr($e->getMessage(), 0, 200)); }   // «حجمِ واقعی» of repos, hosts and Drive (own lock, own periods: 1 h / 6 h)
require_once __DIR__ . '/backup_stream.php';
try { backup_catalog_tick(); } catch (Throwable $e) { ctl_log('backup catalog tick: ' . substr($e->getMessage(), 0, 200)); }   // 4-source backup manifest (BKP-05 Step 184)
require_once __DIR__ . '/germany_secrets.php';
try { germany_secrets_tick(); } catch (Throwable $e) { ctl_log('germany secrets tick: ' . substr($e->getMessage(), 0, 200)); }   // فهرستِ زندهٔ رمزهای همهٔ زیرشاخه‌های آلمان (بی محدودیتِ open_basedir وب)
require_once __DIR__ . '/ai-routing.php';
try { ai_routing_tick(); } catch (Throwable $e) { ctl_log('ai routing tick: ' . substr($e->getMessage(), 0, 200)); }   // هم‌گام‌سازیِ دوره‌ایِ کاتالوگ و مجریانِ هوش مصنوعی از main
require_once __DIR__ . '/infra.php';
try { infra_tick(); } catch (Throwable $e) { ctl_log('infra tick: ' . substr($e->getMessage(), 0, 200)); }   // ورک‌فلوهای زمان‌دار/دستی/خاموش + فرایندها و رده‌های زنده (قفلِ ضدکهنگی)
require_once __DIR__ . '/github_backup.php';
try { gh_backup_tick(); } catch (Throwable $e) { ctl_log('gh backup tick: ' . substr($e->getMessage(), 0, 200)); }   // پشتیبانِ یک‌کلیکیِ اکانتِ گیت‌هاب (R15/R16)
require_once __DIR__ . '/github_migrate.php';
try { gh_migrate_tick(); } catch (Throwable $e) { ctl_log('gh migrate tick: ' . substr($e->getMessage(), 0, 200)); }   // انتقالِ یک‌کلیکی به اکانتِ جدیدِ گیت‌هاب (R15/R16)
require_once __DIR__ . '/github_warm_standby_ctl.php';
try { gws_ctl_tick(); } catch (Throwable $e) { ctl_log('gws ctl tick: ' . substr($e->getMessage(), 0, 200)); }   // تنظیم و اجرای پشتیبانِ گرمِ گیت‌هاب در گاوصندوق (gh-standby.json)


