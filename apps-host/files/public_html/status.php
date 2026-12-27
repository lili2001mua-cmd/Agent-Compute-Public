<?php
// Public health endpoint (JSON): versions and booleans only, never a secret value or a queue argument.
require __DIR__ . '/../app/jobs.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$deployed = @json_decode((string) @file_get_contents(apps_var('deployed.json')), true) ?: null;
$lastTick = (int) @file_get_contents(apps_var('last-tick.txt'));
$present = [];
foreach (['ADMIN_KEY', 'RELAY_SECRET', 'GROK_BUILD_API_KEY'] as $k) $present[$k] = apps_secret($k) !== '';
// vault: state + key NAMES only (never a value) — lets the holding compare the two bridges' vaults by name.
$vj = @json_decode((string) @file_get_contents(apps_var('vault.json')), true);
$vault = is_array($vj) ? ['state' => $vj['state'] ?? null, 'keys' => array_values(array_filter((array) ($vj['keys'] ?? []), 'is_string'))] : null;
$states = [];
foreach (glob(queue_dir() . '/*.json') ?: [] as $p) { $s = json_decode((string) file_get_contents($p), true)['state'] ?? '?'; $states[$s] = ($states[$s] ?? 0) + 1; }
echo json_encode([
    'php' => PHP_VERSION,
    'vault' => $vault,
    'deployed' => $deployed,
    'last_tick_age_s' => $lastTick ? time() - $lastTick : null,
    'secrets_present' => $present,
    'secrets_present_cron' => @json_decode((string) @file_get_contents(apps_var('cli-secrets.json')), true),
    'fileinfo' => class_exists('finfo'),
    'zip' => class_exists('ZipArchive'),
    'queue' => $states,
    'drive_trash' => (function () { $x = @json_decode((string) @file_get_contents(apps_var('drive-trash.json')), true); if (!$x) return null; return ['total' => $x['total'] ?? 0, 'trashed' => $x['trashed'] ?? 0, 'failed' => count($x['failed'] ?? []), 'failed_sample' => array_slice($x['failed'] ?? [], 0, 3, true), 'note' => $x['note'] ?? null, 'last' => $x['last'] ?? null]; })(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
