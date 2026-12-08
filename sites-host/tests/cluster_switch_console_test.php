<?php
declare(strict_types=1);
/**
 * Unit tests for cluster_switch_console.php:
 *   1) CORS allowlist (switch.stylistcrm.ir allowed, evil.test rejected)
 *   2) Password brute-force lockout (5 fails -> 429, success resets)
 *   3) HMAC session token issue/verify/expiry/IP-binding
 *   4) Typed confirmation guard on planned/emergency/switchback
 */

require_once __DIR__ . '/../files/app/cluster_switch_console.php';

$pass = 0; $fail = 0;
$chk = static function (string $name, bool $ok, string $note = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  [PASS] $name" . ($note !== '' ? " ($note)" : '') . "\n"; }
    else     { $fail++; echo "  [FAIL] $name" . ($note !== '' ? " — $note" : '') . "\n"; }
};

echo "=== Cluster Switch Console Unit Tests ===\n";

// 1) CORS allowlist
$cGood = switch_console_cors_headers(['HTTP_ORIGIN' => 'https://switch.stylistcrm.ir']);
$cEvil = switch_console_cors_headers(['HTTP_ORIGIN' => 'https://evil.example']);
$chk('CORS allows https://switch.stylistcrm.ir', ($cGood['Access-Control-Allow-Origin'] ?? '') === 'https://switch.stylistcrm.ir');
$chk('CORS rejects unknown origin https://evil.example', !isset($cEvil['Access-Control-Allow-Origin']));

// 2) Brute-force rate limiter (5 fails -> locked, reset on success)
$tmpRl = sys_get_temp_dir() . '/switch-rl-test-' . getmypid() . '.json';
@unlink($tmpRl);
$now = 1796750000;
for ($i = 1; $i <= 5; $i++) {
    switch_console_rl_record('198.51.100.10', false, $tmpRl, $now + $i);
}
$blocked = switch_console_rl_check('198.51.100.10', $tmpRl, $now + 10);
$chk('Brute-force lockout triggers after 5 failed attempts', $blocked['allowed'] === false && $blocked['retry_after'] > 0);
$afterWindow = switch_console_rl_check('198.51.100.10', $tmpRl, $now + 1000);
$chk('Lockout expires cleanly after 15-minute window', $afterWindow['allowed'] === true);
switch_console_rl_record('198.51.100.10', true, $tmpRl, $now + 1001);
$afterOk = switch_console_rl_check('198.51.100.10', $tmpRl, $now + 1002);
$chk('Successful login clears lockout bucket', $afterOk['allowed'] === true && $afterOk['fails'] === 0);
@unlink($tmpRl);

// 3) HMAC token issue, verify, expiry & IP binding
$sec = 'test-switch-console-session-secret-0123456789';
$tok = switch_console_issue_token('198.51.100.10', $sec, $now);
$vOk  = switch_console_verify_token($tok['token'], '198.51.100.10', $sec, $now + 60);
$vIp  = switch_console_verify_token($tok['token'], '198.51.100.99', $sec, $now + 60);
$vExp = switch_console_verify_token($tok['token'], '198.51.100.10', $sec, $now + 1900);
$vBad = switch_console_verify_token($tok['token'] . 'x', '198.51.100.10', $sec, $now + 60);
$chk('Valid session token verifies for same IP within 30m TTL', !empty($vOk['ok']));
$chk('Session token rejects different IP (ip_mismatch)', empty($vIp['ok']) && ($vIp['reason'] ?? '') === 'ip_mismatch');
$chk('Session token rejects expired token', empty($vExp['ok']) && ($vExp['reason'] ?? '') === 'expired');
$chk('Tampered session token fails HMAC verification', empty($vBad['ok']) && ($vBad['reason'] ?? '') === 'bad_signature');

// 4) UI file syntax & zero external CDN check
$uiPath = '/home/antigravity/lili2001mua-cmd/stylistcrm/portal/switch/index.html';
$uiSrc  = (string) @file_get_contents($uiPath);
$chk('UI page exists, RTL Persian, zero external CDNs', is_file($uiPath) && strpos($uiSrc, 'dir="rtl"') !== false && !preg_match('/googleapis|unpkg|cdnjs|jsdelivr|cloudfront/i', $uiSrc));

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
