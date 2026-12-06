<?php
// Tests for universal app key authentication (ctl_app_key_raw + ctl_auth).
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/ctl-univ-key-' . bin2hex(random_bytes(4));
mkdir($tmp . '/var', 0700, true);
define('CTL_ROOT', $tmp);
define('DEVICE_KEYS', ['phone1' => base64_encode(str_repeat('A', 32))]);
require_once __DIR__ . '/../files/app/lib.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $msg\n"; }
    else { $fail++; echo "FAIL: $msg\n"; }
}

$door = 'test-door-secret-0123456789abcdef';
$appKey = ctl_app_key_raw($door);
ok(is_string($appKey) && strlen($appKey) === 32, 'ctl_app_key_raw derives 32-byte key');

// Deterministic test vector (must match Kotlin/Gradle HmacSHA256("my-control-app/v1", door))
$expectedHex = hash_hmac('sha256', 'my-control-app/v1', $door);
ok(bin2hex($appKey) === $expectedHex, 'derived key matches HMAC-SHA256 vector');

function sign_req(string $dev, string $op, string $body, string $rawKey, ?string $nonce = null, ?int $ts = null): void {
    $ts = $ts ?? time();
    $nonce = $nonce ?? bin2hex(random_bytes(12));
    $payload = $op . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    $_SERVER['HTTP_X_HC_DEVICE'] = $dev;
    $_SERVER['HTTP_X_HC_TS'] = (string) $ts;
    $_SERVER['HTTP_X_HC_NONCE'] = $nonce;
    $_SERVER['HTTP_X_HC_SIG'] = hash_hmac('sha256', $payload, $rawKey);
}

// 1. Universal app key works for phone1 even when DEVICE_KEYS['phone1'] holds a DIFFERENT key
sign_req('phone1', 'germany-secrets', '', $appKey);
ok(ctl_auth('germany-secrets', '', $door) === null, 'universal app key succeeds for phone1 despite different DEVICE_KEYS');

// 2. Universal app key works for any new device id (e.g. tablet2) not listed in DEVICE_KEYS
sign_req('tablet2', 'status', '', $appKey);
ok(ctl_auth('status', '', $door) === null, 'universal app key succeeds for unregistered device id (tablet2)');

// 3. Legacy DEVICE_KEYS['phone1'] still works for backward compatibility
sign_req('phone1', 'status', '', str_repeat('A', 32));
ok(ctl_auth('status', '', $door) === null, 'legacy DEVICE_KEYS still works');

// 4. Wrong key is still rejected
sign_req('phone1', 'status', '', str_repeat('Z', 32));
ok(ctl_auth('status', '', $door) === 'bad signature', 'wrong key for phone1 rejected with bad signature');

sign_req('tablet9', 'status', '', str_repeat('Z', 32));
ok(ctl_auth('status', '', $door) === 'bad device or nonce', 'wrong key for unknown device rejected');

// 5. Replay guard still rejects reused nonce
$fixedNonce = 'abcdef0123456789abcdef01';
sign_req('tablet3', 'status', '', $appKey, $fixedNonce);
ok(ctl_auth('status', '', $door) === null, 'first request with nonce accepted');
sign_req('tablet3', 'status', '', $appKey, $fixedNonce);
ok(ctl_auth('status', '', $door) === 'replay', 'replayed nonce rejected');

// 6. Web-shared var files are aligned to 0640 (readable by www-data when cron runs as root)
$cacheFile = $tmp . '/var/app-door-key.json';
file_put_contents($cacheFile, json_encode(['k' => $door, 'at' => time()]));
chmod($cacheFile, 0600);
$fromCache = ctl_app_key_raw();
ok($fromCache === $appKey, 'ctl_app_key_raw reads cached door key');
clearstatcache(true, $cacheFile);
ok((fileperms($cacheFile) & 0777) === 0640, 'app-door-key.json aligned to 0640 for www-data');

ctl_json_write('vault.json', ['state' => 'ok', 'at' => time()]);
clearstatcache(true, $tmp . '/var/vault.json');
ok((fileperms($tmp . '/var/vault.json') & 0777) === 0640, 'ctl_json_write aligns vault.json to 0640');

// Cleanup
foreach (glob($tmp . '/var/*') ?: [] as $f) @unlink($f);
@rmdir($tmp . '/var'); @rmdir($tmp);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
