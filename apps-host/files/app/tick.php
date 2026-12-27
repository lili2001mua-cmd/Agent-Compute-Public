<?php
// Cron, every minute: /usr/local/bin/php /home/<user>/domains/apps.hohedoc.ir/app/tick.php
// Runs queued jobs one after another for up to ~50 s under one lock (two ticks never take the same job),
// then cleans expired outputs. CLI only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/jobs.php';
hv_sync(APPS_ROOT, ['GH_TOKEN' => 'gh-write-host.php', 'GROK_BUILD_API_KEY' => 'grok-build-api-key.php']);   // holding-vault -> ../secrets-extra-vault.php
set_time_limit(0);
ini_set('memory_limit', '512M');
file_put_contents(apps_var('last-tick.txt'), (string) time());
// What the cron itself can see — the Drive leg runs here, not on the web side (booleans only, never a value).
$cli = [];
foreach (['ADMIN_KEY', 'RELAY_SECRET', 'GROK_BUILD_API_KEY'] as $k) $cli[$k] = apps_secret($k) !== '';
file_put_contents(apps_var('cli-secrets.json'), json_encode($cli));
foreach (['secrets.php', 'secrets-extra.php'] as $f) if (is_file(APPS_ROOT . "/$f")) @chmod(APPS_ROOT . "/$f", 0600);   // no manual chmod step
try { apps_refresh_drive_mirror(); } catch (Throwable $e) { apps_log('drive-mirror', $e->getMessage()); }
$lock = fopen(apps_var('tick.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;   // a long job from an earlier tick is still running
$start = time();
while (time() - $start < 50 && queue_run_one() !== null) {}
require_once __DIR__ . '/drive-trash.php';
try { drive_trash_tick(); } catch (Throwable $e) { apps_log('drive-trash', $e->getMessage()); }
require_once __DIR__ . '/relay_bridge_backup.php';
try { relay_bridge_backup_tick(); } catch (Throwable $e) { apps_log('relay-bridge-backup', $e->getMessage()); }
queue_cleanup();
try { app_fetch_cleanup(); } catch (Throwable $e) { apps_log('app-fetch', $e->getMessage()); }   // expired download links
try { relay_dl_gc_tick(); } catch (Throwable $e) { apps_log('relay-dl-gc', $e->getMessage()); }   // 24h auto-purge on Iran relay
