<?php
// End-to-end unit & simulation test for One-Click Zero-PAT GitHub Backup & Account Migration (R15/R16).
// Tests: dynamic owner resolution, primary anchor gate, real git bundle + HBV1 seal/unseal,
//        installation auto-discovery, Dry-Run preview + challenge, full mirror migration + 6-subdomain vault switch,
//        and zero-secret leakage.
declare(strict_types=1);

$passCount = 0;
$failCount = 0;
function ok(bool $cond, string $msg): void {
    global $passCount, $failCount;
    if ($cond) { $passCount++; echo "  PASS: $msg\n"; }
    else { $failCount++; echo "  FAIL: $msg\n"; }
}

$tmp = sys_get_temp_dir() . '/test-gh-bkp-mig-' . bin2hex(random_bytes(4));
$home = $tmp . '/home';
$vault = $home . '/holding-vault';
$domains = $home . '/domains';
$ctlRoot = $domains . '/control.hohedoc.ir';
$stageDir = $tmp . '/stage';
$srcReposDir = $tmp . '/src-repos';
$dstReposDir = $tmp . '/dst-repos';
@mkdir($vault, 0700, true);
@mkdir($ctlRoot . '/var', 0700, true);
@mkdir($stageDir, 0700, true);
@mkdir($srcReposDir, 0700, true);
@mkdir($dstReposDir, 0700, true);

// Generate a real ephemeral RSA keypair for RS256 JWT testing
$rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($rsa, $testPem);
file_put_contents($vault . '/gh-app.pem', $testPem);
file_put_contents($vault . '/gh-app.json', json_encode([
    'app_id' => '999001',
    'app_slug' => 'holding-control-app',
    'installation_id' => '111222',
    'owner' => 'old-owner-test',
], JSON_PRETTY_PRINT));
$testPassphrase = 'TestMasterPassphrase-2026-Strong!';
file_put_contents($vault . '/master-passphrase.php', "<?php return " . var_export($testPassphrase, true) . ";\n");

// Point CTL_ROOT to isolated temp domain before loading libs
putenv('HOLDING_GH_OWNER='); // ensure env does not override vault
require_once __DIR__ . '/../files/app/vault-sync.php';

// 1) Dynamic owner resolution tests
ok(hv_owner($ctlRoot) === 'old-owner-test', 'hv_owner reads owner from holding-vault/gh-app.json');
ok(hv_repo('Agent-Project-Backup', $ctlRoot) === 'old-owner-test/Agent-Project-Backup', 'hv_repo builds dynamic owner/repo');

// Test owner.conf fallback when gh-app.json has no owner
$tmpConf = $tmp . '/conf-only';
@mkdir($tmpConf . '/holding-vault', 0700, true);
@mkdir($tmpConf . '/domains/ops.hohedoc.ir', 0700, true);
file_put_contents($tmpConf . '/holding-vault/owner.conf', "# comment\nconf-owner-99\n");
ok(hv_owner($tmpConf . '/domains/ops.hohedoc.ir') === 'conf-owner-99', 'hv_owner falls back to holding-vault/owner.conf');

// Load control-host modules (using temp var/ by overriding anchor/backup files in real var or restoring after)
require_once __DIR__ . '/../files/app/lib.php';
require_once __DIR__ . '/../files/app/primary_anchor.php';
require_once __DIR__ . '/../files/app/backup_stream.php';
require_once __DIR__ . '/../files/app/github_backup.php';
require_once __DIR__ . '/../files/app/github_migrate.php';

// Preserve any existing real control-host/var files by backing up and restoring at end
$varDir = CTL_ROOT . '/var';
$backupVar = [];
foreach ([ANCHOR_STATE_FILE, GH_BKP_REQ_FILE, GH_BKP_STATE_FILE, GH_MIG_CHALLENGES_FILE, GH_MIG_JOB_FILE, GH_MIG_STATE_FILE, GH_MIG_DISCOVER_CACHE, 'gh-owner.txt', 'gh-app-meta.json'] as $fn) {
    $p = $varDir . '/' . $fn;
    if (is_file($p)) $backupVar[$fn] = file_get_contents($p);
    @unlink($p);
}

try {
    // Register primary anchor device
    [$rc0] = anchor_register('phone-primary', ['label' => 'گوشی اصلی تست']);
    ok($rc0 === 200, 'primary anchor registered for test');

    // 2) Non-primary device blocked (HTTP 403)
    [$cDeny1] = gh_backup_request('phone-other', []);
    [$cDeny2] = gh_migrate_discover('phone-other', ['new_owner' => 'new-owner-2026']);
    [$cDeny3] = gh_migrate_preview('phone-other', ['new_owner' => 'new-owner-2026', 'installation_id' => '555666']);
    [$cDeny4] = gh_migrate_execute('phone-other', ['challenge' => 'abc']);
    ok($cDeny1 === 403 && $cDeny2 === 403 && $cDeny3 === 403 && $cDeny4 === 403, 'all 4 mutation endpoints reject non-primary device with HTTP 403');

    // 3) Create two real local git repos (one private, one public) with commits & tags
    $makeRepo = function (string $name) use ($srcReposDir): array {
        $work = $srcReposDir . '/' . $name . '-work';
        $bare = $srcReposDir . '/' . $name . '.git';
        @mkdir($work, 0700, true);
        exec('git init -q -b main ' . escapeshellarg($work));
        exec('git -C ' . escapeshellarg($work) . ' config user.email test@holding.local');
        exec('git -C ' . escapeshellarg($work) . ' config user.name Tester');
        file_put_contents($work . '/README.md', "# $name\n");
        exec('git -C ' . escapeshellarg($work) . ' add README.md && git -C ' . escapeshellarg($work) . ' commit -q -m init');
        exec('git -C ' . escapeshellarg($work) . ' tag v1.0');
        $head = trim((string) shell_exec('git -C ' . escapeshellarg($work) . ' rev-parse HEAD'));
        exec('git clone --bare -q ' . escapeshellarg($work) . ' ' . escapeshellarg($bare));
        return ['bare' => $bare, 'head' => $head];
    };
    $r1 = $makeRepo('Agent-Project-Backup');
    $r2 = $makeRepo('Agent-Compute-Public');

    // 4) Run one-click GitHub backup (using real git bundle + real HBV1 encryption with fast test PBKDF2 iters)
    $fakeListApi = function (string $method, string $path) use ($r1, $r2): array {
        if (str_starts_with($path, '/installation/repositories')) {
            return [200, ['repositories' => [
                ['name' => 'Agent-Project-Backup', 'full_name' => 'old-owner-test/Agent-Project-Backup', 'private' => true, 'description' => 'Private holding repo', 'default_branch' => 'main', 'clone_url' => $r1['bare'], 'owner' => ['login' => 'old-owner-test']],
                ['name' => 'Agent-Compute-Public', 'full_name' => 'old-owner-test/Agent-Compute-Public', 'private' => false, 'description' => 'Public host code', 'default_branch' => 'main', 'clone_url' => $r2['bare'], 'owner' => ['login' => 'old-owner-test']],
            ]], ''];
        }
        return [404, null, ''];
    };
    $localBundleFn = function (array $repo, string $workDir): array {
        $bundlePath = $workDir . '/' . $repo['name'] . '.bundle';
        exec('git --git-dir=' . escapeshellarg($repo['clone_url']) . ' bundle create ' . escapeshellarg($bundlePath) . ' --all --quiet');
        $refs = [];
        exec('git --git-dir=' . escapeshellarg($repo['clone_url']) . ' show-ref', $refs);
        $head = trim((string) shell_exec('git --git-dir=' . escapeshellarg($repo['clone_url']) . ' rev-parse refs/heads/main'));
        return ['ok' => true, 'bundle_bytes' => (string) file_get_contents($bundlePath), 'refs_count' => count($refs), 'head_sha' => $head, 'error' => null];
    };

    $bkpState = gh_backup_run_now(
        ['id' => 'bkp001', 'owner' => 'old-owner-test'],
        $fakeListApi,
        $localBundleFn,
        $stageDir,
        $testPassphrase,
        1000
    );
    ok($bkpState['state'] === 'ready', 'one-click GitHub backup reached state=ready');
    ok($bkpState['repos_count'] === 2, 'backed up both repos (private + public)');
    ok(strlen((string) $bkpState['sha256']) === 64, 'HBV1 sha256 recorded');
    ok(is_file($stageDir . '/github/' . GH_BKP_ARTIFACT), 'HBV1 artifact written to backup-stage/github');
    ok(is_file($stageDir . '/github/' . GH_BKP_MANIFEST), 'repos-manifest.json written to backup-stage/github');

    // Verify backup_stream.php sees the artifact for resumable 8MiB download
    [$mc, $man] = backup_manifest_for_device('phone-primary', 'github', $stageDir);
    ok($mc === 200 && !empty($man['sources']['github']['ready']), 'backup-manifest exposes GitHub HBV1 for Primary Anchor');

    // 5) Auto-discover installation_id for new_owner via RS256 JWT
    $jwt = hv_app_jwt('999001', $testPem);
    ok(is_string($jwt) && substr_count($jwt, '.') === 2, 'RS256 JWT generated with 3 segments');
    [$dc, $disc] = gh_migrate_discover('phone-primary', ['new_owner' => 'new-owner-2026'], function (string $j): array {
        return ['http' => 200, 'installations' => [
            ['id' => 111222, 'account' => ['login' => 'old-owner-test', 'type' => 'User']],
            ['id' => 777888, 'account' => ['login' => 'new-owner-2026', 'type' => 'User']],
        ], 'err' => null];
    }, $vault);
    ok($dc === 200 && !empty($disc['found']) && $disc['installation_id'] === '777888', 'auto-discovered installation_id=777888 for new-owner-2026');

    // 6) Dry-Run preview (zero mutations)
    [$pc, $prev] = gh_migrate_preview('phone-primary', ['new_owner' => 'new-owner-2026', 'installation_id' => '777888'], $stageDir);
    ok($pc === 200 && !empty($prev['dry_run']) && !empty($prev['challenge']), 'Dry-Run preview returned challenge and plan');
    ok($prev['repos_count'] === 2 && count($prev['subdomains_to_switch']) === 6, 'Dry-Run lists 2 repos and all 6 Germany subdomains');
    $cfgBefore = json_decode((string) file_get_contents($vault . '/gh-app.json'), true);
    ok($cfgBefore['owner'] === 'old-owner-test', 'Dry-Run made zero mutations to holding-vault/gh-app.json');

    // 7) Consume challenge & execute full migration end-to-end
    [$ec, $execRes] = gh_migrate_execute('phone-primary', ['challenge' => $prev['challenge']]);
    ok($ec === 200 && $execRes['state'] === 'queued', 'execute accepted valid challenge');
    [$ecReplay] = gh_migrate_execute('phone-primary', ['challenge' => $prev['challenge']]);
    ok($ecReplay === 410, 'challenge is single-use (replay rejected with HTTP 410)');

    $createdRepos = [];
    $fakeMint = fn(string $j, string $instId): array => [
        'http' => 201, 'token' => 'ghs_testSimulatedTokenForInst' . $instId . 'ABCDEF', 'expires_at' => time() + 3600, 'err' => null,
    ];
    $fakeNewGhApi = function (string $method, string $path, $body, string $tok) use (&$createdRepos, $dstReposDir, $r1, $r2): array {
        if ($method === 'POST' && $path === '/user/repos') {
            $name = $body['name'];
            $createdRepos[$name] = $body;
            $dstBare = $dstReposDir . '/' . $name . '.git';
            exec('git init --bare -q ' . escapeshellarg($dstBare));
            return [201, ['name' => $name, 'private' => $body['private']], ''];
        }
        if ($method === 'GET' && preg_match('#^/repos/new-owner-2026/([^/]+)/branches/main$#', $path, $m)) {
            $dstBare = $dstReposDir . '/' . $m[1] . '.git';
            $sha = trim((string) shell_exec('git --git-dir=' . escapeshellarg($dstBare) . ' rev-parse refs/heads/main'));
            return [200, ['commit' => ['sha' => $sha]], ''];
        }
        return [404, null, ''];
    };
    $localPushFn = function (string $bundlePath, string $newOwner, string $repoName, string $tok, string $workDir) use ($dstReposDir): array {
        $tmpMirror = $workDir . '/m-' . $repoName . '.git';
        $dstBare = $dstReposDir . '/' . $repoName . '.git';
        exec('git clone --mirror -q ' . escapeshellarg($bundlePath) . ' ' . escapeshellarg($tmpMirror));
        exec('git --git-dir=' . escapeshellarg($tmpMirror) . ' push --mirror -q ' . escapeshellarg($dstBare));
        $refs = [];
        exec('git --git-dir=' . escapeshellarg($dstBare) . ' show-ref', $refs);
        return ['ok' => true, 'pushed_refs' => count($refs), 'error' => null];
    };

    $job = ctl_json_read(GH_MIG_JOB_FILE, []);
    $migDone = gh_migrate_run_job($job, $fakeMint, $fakeNewGhApi, $localPushFn, $vault, $stageDir, $testPassphrase, 1000);
    ok($migDone['state'] === 'done', 'full migration job completed with state=done');
    ok($createdRepos['Agent-Project-Backup']['private'] === true && $createdRepos['Agent-Compute-Public']['private'] === false, 'recreated repos with exact private/public visibility');
    ok($migDone['migrated_repos'][0]['verified'] === true && $migDone['migrated_repos'][1]['verified'] === true, 'verified commit SHA match on migrated repos');

    // Verify real git tag and commit arrived in destination bare repo
    $dstHead1 = trim((string) shell_exec('git --git-dir=' . escapeshellarg($dstReposDir . '/Agent-Project-Backup.git') . ' rev-parse refs/heads/main'));
    $dstTag1 = trim((string) shell_exec('git --git-dir=' . escapeshellarg($dstReposDir . '/Agent-Project-Backup.git') . ' tag'));
    ok($dstHead1 === $r1['head'] && $dstTag1 === 'v1.0', 'destination bare repo has exact HEAD commit and v1.0 tag');

    // Verify holding-vault/gh-app.json switched & token refreshed
    $cfgAfter = json_decode((string) file_get_contents($vault . '/gh-app.json'), true);
    ok($cfgAfter['owner'] === 'new-owner-2026' && $cfgAfter['installation_id'] === '777888', 'holding-vault/gh-app.json switched to new-owner-2026 / 777888');
    ok(hv_owner($ctlRoot) === 'new-owner-2026', 'hv_owner() immediately resolves new-owner-2026 across subdomains');
    ok(is_file($vault . '/gh-write-host.php') && str_contains((string) file_get_contents($vault . '/gh-write-host.php'), 'ghs_testSimulatedTokenForInst777888'), 'ghs_ token refreshed in holding-vault for new installation');
    ok(count($migDone['ai_ready_urls']) === 2 && $migDone['ai_ready_urls'][0]['url'] === 'https://github.com/new-owner-2026/Agent-Compute-Public', 'AI-ready URLs produced for Claude/Gemini/Codex');

    // 8) Zero-secret leak audit on all public API outputs
    $allJson = json_encode([$bkpState, $disc, $prev, $migDone]);
    foreach (['BEGIN PRIVATE KEY', 'ghs_testSimulatedToken', $testPassphrase] as $secret) {
        ok(!str_contains($allJson, $secret), "zero secret leak ($secret)");
    }
} finally {
    foreach ([ANCHOR_STATE_FILE, GH_BKP_REQ_FILE, GH_BKP_STATE_FILE, GH_MIG_CHALLENGES_FILE, GH_MIG_JOB_FILE, GH_MIG_STATE_FILE, GH_MIG_DISCOVER_CACHE, 'gh-owner.txt', 'gh-app-meta.json'] as $fn) {
        $p = $varDir . '/' . $fn;
        if (isset($backupVar[$fn])) file_put_contents($p, $backupVar[$fn]);
        else @unlink($p);
    }
    gh_bkp_rm_rf($tmp);
}

echo "\nSUMMARY: $passCount passed, $failCount failed\n";
exit($failCount > 0 ? 1 : 0);
