<?php
// Unit tests for control-host/files/app/github_warm_standby_ctl.php
declare(strict_types=1);

$tmpBase = sys_get_temp_dir() . '/gws-ctl-test-' . bin2hex(random_bytes(4));
$vaultDir = $tmpBase . '/holding-vault';
$sitesVar = $tmpBase . '/domains/sites.hohe1.ir/var';
@mkdir($vaultDir, 0700, true);
@mkdir($sitesVar, 0700, true);

define('AI_VAULT_KEY', 'test-master-key-for-warm-standby-unit-tests-123456');
define('DEVICE_KEYS', ['phone1' => 'k1', 'phone2' => 'k2']);

require_once __DIR__ . '/../files/app/github_warm_standby_ctl.php';

$pass = 0; $fail = 0;
function t_ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $label\n"; }
    else { $fail++; echo "FAIL: $label\n"; }
}

// Register phone1 as primary anchor cleanly
@unlink(ctl_var('primary-anchor.json'));
@unlink(ctl_var(GWS_CTL_META_FILE));
@unlink(ctl_var(GWS_CTL_TRIGGER_FILE));
ai_vault_delete(ai_vault_dir(), GWS_CTL_VAULT_ALIAS);
[$rc, $rr] = anchor_register('phone1', ['label' => 'Test Primary Phone']);
t_ok($rc === 200 && !empty($rr['ok']), 'registered phone1 as primary anchor');

// 1. Unauthenticated / empty device rejected (401)
[$c, $r] = gws_ctl_save('', ['owner' => 'liliumesorkh-art', 'token' => 'github_pat_1111111111111111111111'], null, $vaultDir);
t_ok($c === 401 && !$r['ok'], 'empty caller device blocked with 401');

// 2. Lock 1: standby owner == primary owner rejected (400)
[$c, $r] = gws_ctl_save('phone1', ['owner' => 'lili2001mua-cmd', 'token' => 'github_pat_1111111111111111111111'], null, $vaultDir);
t_ok($c === 400 && !$r['ok'], 'standby owner equal to primary rejected');

// 3. Invalid token format rejected (400)
[$c, $r] = gws_ctl_save('phone1', ['owner' => 'liliumesorkh-art', 'token' => 'not-a-token'], null, $vaultDir);
t_ok($c === 400 && !$r['ok'], 'invalid token format rejected');

// 4. Token belonging to wrong GitHub account rejected (400)
$wrongVerify = fn(string $tok) => ['ok' => true, 'http' => 200, 'login' => 'someone-else', 'error' => null];
[$c, $r] = gws_ctl_save('phone1', ['owner' => 'liliumesorkh-art', 'token' => 'github_pat_1111111111111111111111'], $wrongVerify, $vaultDir);
t_ok($c === 400 && !$r['ok'], 'token owner mismatch rejected');

// 5. Valid save writes holding-vault/gh-standby.json (0600), deletes encrypted queue, never leaks token
$fakeToken = 'github_pat_11ABCDEFGH223344556677889900ZZZZ';
$okVerify = fn(string $tok) => ['ok' => true, 'http' => 200, 'login' => 'liliumesorkh-art', 'error' => null];
$spawned = 0;
$spawnFn = function () use (&$spawned): bool { $spawned++; return true; };

[$c, $r] = gws_ctl_save('phone1', [
    'owner' => 'liliumesorkh-art',
    'token' => $fakeToken,
    'enabled' => true,
    'run_now' => true,
], $okVerify, $vaultDir, $spawnFn);

t_ok($c === 200 && !empty($r['ok']) && $r['state'] === 'applied', 'valid save applied cleanly');
t_ok($spawned === 1, 'run_now spawned sites warm-standby sync');
t_ok(strpos(json_encode($r), $fakeToken) === false, 'save response does NOT leak token');
t_ok(($r['token_hint'] ?? '') === '…ZZZZ', 'save response returns last-4 token hint');
t_ok(!is_file((string) ai_vault_file(ai_vault_dir(), GWS_CTL_VAULT_ALIAS)), 'encrypted queue file deleted after apply');

$vaultFile = $vaultDir . '/gh-standby.json';
t_ok(is_file($vaultFile), 'holding-vault/gh-standby.json created');
$perms = fileperms($vaultFile) & 0777;
t_ok($perms === 0600, 'holding-vault/gh-standby.json has mode 0600');
$written = json_decode((string) file_get_contents($vaultFile), true);
t_ok(($written['owner'] ?? '') === 'liliumesorkh-art' && ($written['auth_mode'] ?? '') === 'token', 'vault json owner & auth_mode valid');
t_ok(($written['force_disable_actions'] ?? false) === true, 'Lock 3 force_disable_actions enforced true');
t_ok(($written['token'] ?? '') === $fakeToken, 'vault json contains exact token');

// 6. Status endpoint reads meta + sibling sites state and NEVER leaks token
file_put_contents($sitesVar . '/state.json', json_encode([
    'github_warm_standby' => [
        'ok' => true,
        'utc' => '2026-12-25T20:30:00+00:00',
        'host' => 'sites.hohe1.ir',
        'owner' => 'liliumesorkh-art',
        'repos_synced' => 12,
        'repos_skipped' => 0,
        'repos_quarantined' => 0,
        'repos_failed' => 0,
    ],
]));
[$c, $st] = gws_ctl_status('phone1', $tmpBase . '/domains');
t_ok($c === 200 && !empty($st['ok']), 'status endpoint returns 200 ok');
t_ok(($st['bridge'] ?? '') === 'hohe1.ir', 'status identifies bridge domain hohe1.ir');
t_ok(($st['config']['configured'] ?? false) === true && ($st['config']['owner'] ?? '') === 'liliumesorkh-art', 'status config reflects saved owner');
t_ok(($st['runtime']['repos_synced'] ?? 0) === 12, 'status includes sibling sites runtime state');
t_ok(strpos(json_encode($st), $fakeToken) === false, 'status response NEVER leaks token');
$metaRaw = (string) file_get_contents(ctl_var(GWS_CTL_META_FILE));
t_ok(strpos($metaRaw, $fakeToken) === false, 'var/gh-standby-meta.json NEVER contains token');

// 7. Trigger endpoint + CLI tick spawns sync and removes trigger file
[$c, $tr] = gws_ctl_trigger('phone1');
t_ok($c === 200 && !empty($tr['ok']) && is_file(ctl_var(GWS_CTL_TRIGGER_FILE)), 'trigger queued cleanly');
gws_ctl_tick($okVerify, $vaultDir, $spawnFn);
t_ok($spawned === 2 && !is_file(ctl_var(GWS_CTL_TRIGGER_FILE)), 'gws_ctl_tick processed trigger and cleared file');

// Cleanup
exec('rm -rf ' . escapeshellarg($tmpBase));

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
