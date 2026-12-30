<?php
// Unit tests for zero-Actions host-bridge one-button pipeline (control-host + tg-host phase11).
declare(strict_types=1);

$fail = 0;
function ok(bool $cond, string $label): void {
    global $fail;
    if ($cond) { echo "PASS: {$label}\n"; }
    else { echo "FAIL: {$label}\n"; $fail++; }
}

$root = dirname(__DIR__, 2);

// 1) Static guard: zero private button-chain.yml dispatches in control-host api.php and button.php
$apiCode = (string) file_get_contents($root . '/control-host/files/public_html/api.php');
$btnCode = (string) file_get_contents($root . '/control-host/files/app/button.php');
ok(!str_contains($apiCode, 'button-chain.yml/dispatches'), 'api.php has zero button-chain.yml dispatches');
ok(!str_contains($btnCode, 'button-chain.yml/dispatches'), 'button.php has zero button-chain.yml dispatches');
ok(str_contains($apiCode, "ctl_var('intake-req')"), 'api.php enqueues into var/intake-req');
ok(str_contains($btnCode, 'btn_consume_pulled'), 'button.php consumes intake-pulled handoffs');
ok(str_contains($btnCode, 'btn_watch_enrich'), 'button.php watches free public enrich.yml');
ok(str_contains($btnCode, 'btn_land_step3_branch'), 'button.php lands step3 branch reports without private Actions');
ok(str_contains($btnCode, 'btn_consume_delivered'), 'button.php consumes deliver-done handoffs');

// 2) tg-host registry + tick wiring
$reg = include $root . '/tg-host/files/app/jobs/registry.php';
ok(isset($reg['button_intake']) && $reg['button_intake']['roles'] === [], 'tg-host registers internal button_intake');
ok(isset($reg['button_deliver']) && $reg['button_deliver']['roles'] === [], 'tg-host registers internal button_deliver');
ok(isset($reg['button_revoke_drive']) && $reg['button_revoke_drive']['roles'] === [], 'tg-host registers internal button_revoke_drive');

// 3) Pure bundle picker & button-state progression test (isolated tmp dir)
require_once $root . '/tg-host/files/app/lib.php';
require_once $root . '/tg-host/files/app/jobs/phase3.php';
require_once $root . '/tg-host/files/app/jobs/phase8.php';
require_once $root . '/tg-host/files/app/jobs/phase11.php';

$msgs = [
    // Newest-first order (1000s apart so they form two separate bundles)
    ['_' => 'message', 'id' => 9502, 'date' => 1700001200, 'message' => 'new video caption https://www.instagram.com/reel/ABC123/', 'media' => ['_' => 'messageMediaDocument', 'document' => ['_' => 'document', 'mime_type' => 'video/mp4', 'size' => 1024, 'attributes' => [['_' => 'documentAttributeVideo']]]]],
    ['_' => 'message', 'id' => 9501, 'date' => 1700000100, 'message' => 'older photo', 'media' => ['_' => 'messageMediaPhoto', 'photo' => ['_' => 'photo', 'id' => 1]]],
];
$picked = tg_button_pick_latest_bundle($msgs, fn(string $k) => $k === 'b9502');
ok($picked !== null && $picked['key'] === 'b9501', 'picker skips already-pulled b9502 and picks b9501');

$pickedLatest = tg_button_pick_latest_bundle($msgs, fn(string $k) => false);
ok($pickedLatest !== null && $pickedLatest['key'] === 'b9502' && str_contains((string) $pickedLatest['source_url'], 'instagram.com'), 'picker selects newest unpulled bundle b9502 with source_url');

$tmpCtl = sys_get_temp_dir() . '/ctl-test-' . getmypid();
@mkdir($tmpCtl, 0700, true);
$GLOBALS['tg_control_var_override'] = $tmpCtl;
file_put_contents($tmpCtl . '/button-state.json', json_encode(['id' => '20261229144500', 'pressed_at' => time(), 'stage' => 'queued', 'stage_at' => time(), 'retries' => 0, 'history' => []]));
tg_button_mark('step1', ['key' => 'b9502', 'note' => 'test']);
$st = json_decode((string) file_get_contents($tmpCtl . '/button-state.json'), true);
ok(($st['stage'] ?? '') === 'step1' && ($st['key'] ?? '') === 'b9502', 'tg_button_mark advances queued -> step1 with key');

// 4) board.php content link guard: never fall back to Instagram source_url for Telegram «محتوا» button
require_once $root . '/control-host/files/app/board.php';
ok(board_telegram_link('https://t.me/c/3977407606/1808') === 'https://t.me/c/3977407606/1808', 'board_telegram_link accepts t.me/c archive link');
ok(board_telegram_link('https://www.instagram.com/reel/DhXyihKRBY0/') === '', 'board_telegram_link rejects Instagram URL');
ok(board_telegram_link(null, 'https://www.instagram.com/reel/X/', 'https://t.me/c/3977407606/1808') === 'https://t.me/c/3977407606/1808', 'board_telegram_link skips non-Telegram URLs and picks Telegram link');
$boardCode = (string) file_get_contents($root . '/control-host/files/app/board.php');
ok(!str_contains($boardCode, "\$s['source_url']"), 'board.php does not fall back to pool source_url (Instagram)');
$p11Code = (string) file_get_contents($root . '/tg-host/files/app/jobs/phase11.php');
ok(str_contains($p11Code, 'deleteMessages') && str_contains($p11Code, 'source_purged'), 'phase11.php purges source messages after verified archive forward');

// Cleanup
@unlink($tmpCtl . '/button-state.json');
@unlink($tmpCtl . '/button.lock');
@rmdir($tmpCtl);

echo $fail === 0 ? "ALL_PASS\n" : "FAILED={$fail}\n";
exit($fail === 0 ? 0 : 1);
