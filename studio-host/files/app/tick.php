<?php
// Cron, every minute: /usr/local/bin/php /home/<user>/domains/studio.hohedoc.ir/app/tick.php
// Runs queued jobs one after another for up to ~50 s under one lock (two ticks never take the same job),
// then cleans expired outputs. CLI only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/jobs.php';
require_once __DIR__ . '/drive_migrate.php';
set_time_limit(0);
ini_set('memory_limit', '512M');
file_put_contents(studio_var('last-tick.txt'), (string) time());
foreach (['secrets.php', 'secrets-extra.php'] as $f) if (is_file(STUDIO_ROOT . "/$f")) @chmod(STUDIO_ROOT . "/$f", 0600);   // no manual chmod step
$lock = fopen(studio_var('tick.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;   // a long job from an earlier tick is still running
$start = time();
while (time() - $start < 50 && queue_run_one() !== null) {}
try { drive_migrate_step(max(10, 45 - (time() - $start))); } catch (Throwable $e) { studio_log('drive-migrate', 'step failed: ' . $e->getMessage()); }
try { if (function_exists('drive_mirror_cron')) drive_mirror_cron(); } catch (Throwable $e) { studio_log('drive-mirror', 'cron failed: ' . $e->getMessage()); }
if (is_file(__DIR__ . '/drive_sorkh_mirror.php')) {
    try {
        require_once __DIR__ . '/drive_sorkh_mirror.php';
        drive_sorkh_mirror_step(max(10, 45 - (time() - $start)));
        drive_sorkh_mirror_cron();
    } catch (Throwable $e) {
        studio_log('drive-sorkh-mirror', 'tick failed: ' . $e->getMessage());
    }
}
// hourly, see link_sweep.php — loaded only if present, so a missing/rejected file can never stop the tick
if (is_file(__DIR__ . '/link_sweep.php')) { try { require_once __DIR__ . '/link_sweep.php'; link_sweep_step(); } catch (Throwable $e) { studio_log('link-sweep', 'step failed: ' . $e->getMessage()); } }
// Ensure My-Sites RSA public key exists for sibling sites-host daily encrypted DB backups
if (!is_file(studio_var('my-sites-pub.json')) && function_exists('job_mysites_pubkey')) {
    try { job_mysites_pubkey([]); } catch (Throwable $e) { studio_log('my-sites', 'pubkey init failed: ' . $e->getMessage()); }
}
queue_cleanup();
