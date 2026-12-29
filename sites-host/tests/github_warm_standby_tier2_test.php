<?php
// Offline unit & real-git integration test for sites-host/files/app/github_warm_standby_tier2.php
declare(strict_types=1);

require_once __DIR__ . '/../files/app/github_warm_standby_tier2.php';

$pass = 0; $fail = 0;
function ok2(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS: $label\n"; }
    else { $fail++; echo "  FAIL: $label\n"; }
}

$tmp = sys_get_temp_dir() . '/gws2-sim-' . bin2hex(random_bytes(4));
$vault = $tmp . '/holding-vault';
@mkdir($vault, 0700, true);

// 1. Disabled cleanly when gh-standby-tier2.json is absent
$r0 = dh_github_warm_standby_tier2(false, ['vault_dir' => $vault, 'now' => 1798300000]);
ok2(($r0['ok'] ?? false) === true && ($r0['enabled'] ?? true) === false && ($r0['reason'] ?? '') === 'not_configured',
    'Disabled cleanly when holding-vault/gh-standby-tier2.json is absent');

// 2. 3-way distinct-owner lock
$threwSrc = false;
try { gws2_assert_distinct_owners('liliumesorkh-art', 'LILIUMESORKH-ART', 'lili2001mua-cmd'); } catch (RuntimeException $e) { $threwSrc = str_contains($e->getMessage(), 'equals_source'); }
ok2($threwSrc, '3-way owner lock rejects target == source (case-insensitive)');

$threwPri = false;
try { gws2_assert_distinct_owners('lili2001mua-cmd', 'liliumesorkh-art', 'LILI2001MUA-CMD'); } catch (RuntimeException $e) { $threwPri = str_contains($e->getMessage(), 'equals_primary'); }
ok2($threwPri, '3-way owner lock rejects target == primary (case-insensitive)');

// 3. Token sanitizer redacts BOTH source and target tokens (raw + base64)
$srcTok = 'github_pat_SOURCE_SECRET_1111111111111111';
$dstTok = 'github_pat_TARGET_SECRET_2222222222222222';
$dirty = "err $srcTok and $dstTok and " . base64_encode('x-access-token:' . $dstTok);
$clean = gws2_sanitize_err($dirty, $srcTok, $dstTok);
ok2(!str_contains($clean, $srcTok) && !str_contains($clean, $dstTok) && !str_contains($clean, base64_encode('x-access-token:' . $dstTok)),
    'Error sanitizer redacts both source and target tokens (raw & base64)');

// 4. Anti-burst cooldown defers if Tier-1 ran < 30 min ago
$now = 1798300000;
$cfg = [
    'enabled'                 => true,
    'owner'                   => 'lili2026mua-create',
    'token'                   => $dstTok,
    'source_from'             => 'explicit',
    'interval_sec'            => 86400,
    'min_delay_sec'           => 21600,
    'min_gap_after_tier1_sec' => 1800,
    'pace_min_sec'            => 0,
    'pace_max_sec'            => 0,
    'public_repos'            => [],
    'force_disable_actions'   => true,
    'vault_dir'               => $vault,
];
$rCool = dh_github_warm_standby_tier2(false, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'tier1_state'   => ['utc' => gmdate('c', $now - 600)], // 10 min ago
    'cache_path'    => $tmp . '/cache.json',
    'now'           => $now,
]);
ok2(($rCool['skipped'] ?? '') === 'tier1_cooldown', 'Anti-burst cooldown defers Tier-2 when Tier-1 ran < 30 min ago');

// 5. Real-git end-to-end test: bare source -> bundle verify -> additive push to bare target
$git = trim((string) shell_exec('which git'));
$srcWork = $tmp . '/src-work';
$srcBare = $tmp . '/src-bare.git';
$dstBare = $tmp . '/dst-bare.git';
@mkdir($srcWork, 0700, true);
exec("git -c init.defaultBranch=main init -q " . escapeshellarg($srcWork));
exec("git -C " . escapeshellarg($srcWork) . " config user.email t@example.com && git -C " . escapeshellarg($srcWork) . " config user.name Test");
file_put_contents($srcWork . '/README.md', "hello tier2\n");
exec("git -C " . escapeshellarg($srcWork) . " add README.md && git -C " . escapeshellarg($srcWork) . " commit -q -m init && git -C " . escapeshellarg($srcWork) . " tag v1.0");
$srcSha = trim((string) shell_exec("git -C " . escapeshellarg($srcWork) . " rev-parse HEAD"));
exec("git clone -q --bare " . escapeshellarg($srcWork) . " " . escapeshellarg($srcBare));
exec("git init -q --bare " . escapeshellarg($dstBare));

$apiCalls = [];
$fakeApi = function (string $m, string $p, string $t, ?array $body) use (&$apiCalls): array {
    $apiCalls[] = [$m, $p, $body];
    if ($m === 'GET' && str_contains($p, '/repos/lili2026mua-create/demo-repo')) return ['http' => 404, 'json' => null, 'err' => null];
    if ($m === 'POST' && $p === '/user/repos') return ['http' => 201, 'json' => ['private' => $body['private'] ?? true], 'err' => null];
    if ($m === 'PUT' && str_contains($p, '/actions/permissions')) return ['http' => 204, 'json' => null, 'err' => null];
    return ['http' => 200, 'json' => [], 'err' => null];
};

$oldPushed = gmdate('c', $now - 30000); // > 6h old
$freshPushed = gmdate('c', $now - 1000); // < 6h old (should be delayed!)
$mirrorCalls = 0;

$rSync = dh_github_warm_standby_tier2(false, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'tier1_state'   => ['utc' => gmdate('c', $now - 7200)],
    'cache_path'    => $tmp . '/cache.json',
    'now'           => $now,
    'api_fn'        => $fakeApi,
    'list_fn'       => fn() => [
        ['name' => 'demo-repo', 'pushed_at' => $oldPushed, 'default_branch' => 'main', 'size' => 10],
        ['name' => 'too-fresh', 'pushed_at' => $freshPushed, 'default_branch' => 'main', 'size' => 10],
    ],
    'mirror_fn'     => function ($sUrl, $sTok, $dUrl, $dTok, $name) use ($srcBare, $dstBare, $git, &$mirrorCalls) {
        $mirrorCalls++;
        return gws2_mirror_repo_via_bundle($srcBare, '', $dstBare, '', $git, '20261226');
    },
]);

ok2(($rSync['ok'] ?? false) === true && ($rSync['repos_synced'] ?? 0) === 1 && ($rSync['repos_delayed'] ?? 0) === 1,
    'Syncs eligible repo (>6h) and delays fresh repo (<6h)');

$createdPrivate = false; $disabledActions = false;
foreach ($apiCalls as [$m, $p, $b]) {
    if ($m === 'POST' && $p === '/user/repos' && ($b['private'] ?? false) === true) $createdPrivate = true;
    if ($m === 'PUT' && str_contains($p, '/actions/permissions') && ($b['enabled'] ?? true) === false) $disabledActions = true;
}
ok2($createdPrivate, 'Created Tier-2 repo with private=true by default');
ok2($disabledActions, 'Explicitly disabled GitHub Actions on Tier-2 repo');

$dstSha = trim((string) shell_exec("git --git-dir=" . escapeshellarg($dstBare) . " rev-parse refs/heads/main"));
$dstTag = trim((string) shell_exec("git --git-dir=" . escapeshellarg($dstBare) . " tag -l v1.0"));
ok2($dstSha === $srcSha && $dstTag === 'v1.0', 'Tier-2 bare repo has exact HEAD commit SHA and v1.0 tag');

// 6. Second run skips unchanged repo via delta cache (zero clone/push traffic)
$rSkip = dh_github_warm_standby_tier2(true, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'cache_path'    => $tmp . '/cache.json',
    'now'           => $now + 90000,
    'api_fn'        => $fakeApi,
    'list_fn'       => fn() => [['name' => 'demo-repo', 'pushed_at' => $oldPushed, 'default_branch' => 'main', 'size' => 10]],
    'mirror_fn'     => function () use (&$mirrorCalls) { $mirrorCalls++; return ['ok' => true]; },
]);
ok2(($rSkip['repos_skipped'] ?? 0) === 1 && $mirrorCalls === 1, 'Delta cache skips unchanged repo with zero clone/push traffic');

// 7. Non-fast-forward divergence quarantined without overwriting Tier-2 main
$divWork = $tmp . '/div-work';
$divBare = $tmp . '/div-bare.git';
@mkdir($divWork, 0700, true);
exec("git -c init.defaultBranch=main init -q " . escapeshellarg($divWork));
exec("git -C " . escapeshellarg($divWork) . " config user.email t@example.com && git -C " . escapeshellarg($divWork) . " config user.name Test");
file_put_contents($divWork . '/README.md', "divergent history\n");
exec("git -C " . escapeshellarg($divWork) . " add README.md && git -C " . escapeshellarg($divWork) . " commit -q -m diverge");
exec("git clone -q --bare " . escapeshellarg($divWork) . " " . escapeshellarg($divBare));

$resDiv = gws2_mirror_repo_via_bundle($divBare, '', $dstBare, '', $git, '20261226');
$dstMainAfter = trim((string) shell_exec("git --git-dir=" . escapeshellarg($dstBare) . " rev-parse refs/heads/main"));
$qRef = trim((string) shell_exec("git --git-dir=" . escapeshellarg($dstBare) . " show-ref --heads quarantine/main-20261226"));
ok2($dstMainAfter === $srcSha, 'Anti-corruption lock kept Tier-2 main untouched on non-fast-forward');
ok2(!empty($resDiv['quarantined']) && $qRef !== '', 'Divergent tip quarantined under refs/heads/quarantine/main-20261226');

// 8. Failure retry backoff: failed run defers for 1h, then retries before 24h cadence
$errCache = $tmp . '/err-cache.json';
$rFail = dh_github_warm_standby_tier2(false, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'tier1_state'   => ['utc' => gmdate('c', $now - 7200)],
    'cache_path'    => $errCache,
    'now'           => $now,
    'api_fn'        => $fakeApi,
    'list_fn'       => fn() => [['name' => 'demo-repo', 'pushed_at' => $oldPushed, 'default_branch' => 'main', 'size' => 10]],
    'mirror_fn'     => fn() => ['ok' => false, 'errors' => ['simulated_failure']],
]);
ok2(($rFail['repos_failed'] ?? 0) === 1, 'Simulated failure records repos_failed=1');

$rBackoff = dh_github_warm_standby_tier2(false, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'tier1_state'   => ['utc' => gmdate('c', $now - 7200)],
    'cache_path'    => $errCache,
    'now'           => $now + 1800, // 30m later (< 1h)
    'api_fn'        => $fakeApi,
    'list_fn'       => fn() => [['name' => 'demo-repo', 'pushed_at' => $oldPushed, 'default_branch' => 'main', 'size' => 10]],
    'mirror_fn'     => fn() => ['ok' => true],
]);
ok2(($rBackoff['skipped'] ?? '') === 'error_backoff', 'Failed run defers within 1h error backoff window');

$rRetry = dh_github_warm_standby_tier2(false, [
    'config'        => $cfg,
    'primary_owner' => 'lili2001mua-cmd',
    'source'        => ['owner' => 'liliumesorkh-art', 'token' => $srcTok],
    'target_token'  => $dstTok,
    'tier1_state'   => ['utc' => gmdate('c', $now - 7200)],
    'cache_path'    => $errCache,
    'now'           => $now + 3700, // > 1h later, still < 24h
    'api_fn'        => $fakeApi,
    'list_fn'       => fn() => [['name' => 'demo-repo', 'pushed_at' => $oldPushed, 'default_branch' => 'main', 'size' => 10]],
    'mirror_fn'     => fn() => ['ok' => true],
]);
ok2(($rRetry['ok'] ?? false) === true && ($rRetry['repos_synced'] ?? 0) === 1 && ($rRetry['repos_failed'] ?? 0) === 0,
    'Failed run retries after 1h backoff without waiting 24h');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\nSUMMARY: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
