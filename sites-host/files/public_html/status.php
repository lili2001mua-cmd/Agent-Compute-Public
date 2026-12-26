<?php
// Public health endpoint (JSON): versions, booleans and status codes only — never a secret, a body
// or a queue argument. This is how the user and Claude see that the channel is alive.
require __DIR__ . '/../app/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$st = dh_state();
$present = [];
foreach (array_merge(['GITHUB_TOKEN'], array_column(dh_sites(), 'secret'), array_column(dh_sites(), 'stamp')) as $k) $present[$k] = trim((string) (dh_secrets()[$k] ?? '')) !== '';
$lastTick = (int) @file_get_contents(dh_var('last-tick.txt'));
echo json_encode([
    'php' => PHP_VERSION,
    'vault' => @json_decode((string) @file_get_contents(DH_ROOT . '/var/vault.json'), true) ?: null,   // state + key names only
    'deployed' => @json_decode((string) @file_get_contents(dh_var('deployed.json')), true) ?: null,
    'last_tick_age_s' => $lastTick ? time() - $lastTick : null,
    'secrets_present' => $present,
    'ping' => $st['ping'] ?? null,
    'last_ok' => $st['last_ok'] ?? null,
    'last_error' => $st['last_error'] ?? null,
    'last_run' => $st['last_run'] ?? null,
    'waiting_for_approval' => $st['waiting_for_approval'] ?? [],
    'jobs' => $st['jobs'] ?? (object) [],
    'editbus' => $st['editbus'] ?? (object) [],
    'mysites' => $st['mysites'] ?? (object) [],          // daily/weekly encrypted DB backup to My-Sites (app/mysites.php)
    'mysites_error' => $st['mysites_error'] ?? null,
    'mysites_inc' => $st['mysites_inc'] ?? (object) [],  // 5-minute incremental DB backup to My-Sites (app/mysites.php)
    'mysites_inc_error' => $st['mysites_inc_error'] ?? null,
    'github_mirror' => $st['github_mirror'] ?? (object) [],  // 6h dual-bridge GitHub mirror -> LILI/Mirror-GitHub (app/github_mirror.php)
    'github_mirror_error' => $st['github_mirror_error'] ?? null,
    'github_warm_standby' => $st['github_warm_standby'] ?? null,
    'github_warm_standby_error' => $st['github_warm_standby_error'] ?? null,
    'github_warm_standby_tier2' => $st['github_warm_standby_tier2'] ?? null,
    'github_warm_standby_tier2_error' => $st['github_warm_standby_tier2_error'] ?? null,
    'de_mirror_error' => $st['de_mirror_error'] ?? null,
    'db_parity_error' => $st['db_parity_error'] ?? null,
    'stylist_admin_error' => $st['stylist_admin_error'] ?? null,
    'da_provision_error' => $st['da_provision_error'] ?? null,
    'requests_seen' => count($st['done'] ?? []),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
