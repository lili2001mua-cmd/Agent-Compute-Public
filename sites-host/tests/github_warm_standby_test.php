<?php
// End-to-end & security-lock test suite for sites-host/files/app/github_warm_standby.php
// Verifies all 4 security locks with real git bundles and bare repositories.

declare(strict_types=1);

$pass = 0; $fail = 0;
function ok(string $msg): void { global $pass; $pass++; echo "  PASS: $msg\n"; }
function no(string $msg): void { global $fail; $fail++; echo "  FAIL: $msg\n"; }
function assert_true(bool $cond, string $msg): void { $cond ? ok($msg) : no($msg); }

$tmpRoot = sys_get_temp_dir() . '/gws-test-' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/var', 0700, true);
mkdir($tmpRoot . '/vault', 0700, true);
mkdir($tmpRoot . '/work', 0700, true);
mkdir($tmpRoot . '/src', 0700, true);
mkdir($tmpRoot . '/dest', 0700, true);

// Minimal stubs for sites-host environment
define('DH_ROOT', $tmpRoot);
function dh_var(string $name): string { return DH_ROOT . '/var/' . $name; }
function dh_log(string $msg): void {}
$STATE = [];
function dh_state_set(string $k, $v): void { global $STATE; $STATE[$k] = $v; }
function dh_secret(string $k): string { return ''; }
function dh_http(string $m, string $u, array $h = [], ?string $b = null, int $t = 30): array { return [500, '']; }
function mys_self_host(): string { return 'sites.hohedoc.ir'; }
function mys_is_primary_writer(string $h): bool { return true; }
function mys_drive(string $m, string $u, $b = null, array $h = [], int $t = 30): array { return [200, '{}']; }
function mys_drive_token(): string { return 'dummy'; }

// Load vault-sync (for hv_owner_valid) and github_warm_standby (bypassing mysites require by defining guard)
require_once __DIR__ . '/../files/app/vault-sync.php';

// Load only github_warm_standby helpers cleanly (override require_once by pre-declaring ghm helpers)
// Create lightweight shim so github_warm_standby.php runs standalone without live Drive/mysites secrets
$gwsCode = file_get_contents(__DIR__ . '/../files/app/github_warm_standby.php');
$gwsCode = str_replace("require_once __DIR__ . '/github_mirror.php';", '', $gwsCode);
function ghm_find_git(): string {
    $out = []; $rc = 1;
    @exec('command -v git 2>/dev/null', $out, $rc);
    return ($rc === 0 && !empty($out[0])) ? trim($out[0]) : '/usr/bin/git';
}
function ghm_rmdir_rf(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir() && !$item->isLink()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}
$evalFile = $tmpRoot . '/gws_loaded.php';
file_put_contents($evalFile, $gwsCode);
require_once $evalFile;

function run_git(string $cmd, string $cwd): string {
    $out = []; $rc = 0;
    exec('git -C ' . escapeshellarg($cwd) . ' ' . $cmd . ' 2>&1', $out, $rc);
    if ($rc !== 0) throw new RuntimeException("git failed ($cmd): " . implode("\n", $out));
    return trim(implode("\n", $out));
}

try {
    $now = 1797800000;

    // Test 1: Disabled cleanly when gh-standby.json is absent
    $r1 = dh_github_warm_standby(true, [
        'vault_dir' => $tmpRoot . '/vault',
        'now' => $now,
        'no_state' => true,
    ]);
    assert_true($r1['ok'] === true && $r1['enabled'] === false && $r1['reason'] === 'not_configured',
        'Disabled cleanly when holding-vault/gh-standby.json is absent');

    // Test 2: Same-owner guard blocks standby == primary
    $blocked = false;
    try {
        gws_assert_distinct_owner('SameOwner', 'sameowner');
    } catch (RuntimeException $e) {
        $blocked = ($e->getMessage() === 'standby_owner_equals_primary');
    }
    assert_true($blocked, 'Same-owner guard rejects standby owner equal to primary owner (case-insensitive)');

    // Test 3: Token sanitization redacts secrets
    $tok = 'ghs_SuperSecretStandbyToken1234567890';
    $clean = gws_sanitize_err("fatal: auth failed for $tok and " . base64_encode('x-access-token:' . $tok), $tok);
    assert_true(!str_contains($clean, $tok) && !str_contains($clean, 'SuperSecret'),
        'Error sanitizer redacts raw and base64-encoded tokens');

    // Prepare real source repo & create v1 bundle
    $srcRepo = $tmpRoot . '/src/demo-repo';
    mkdir($srcRepo, 0700, true);
    run_git('init -b main', $srcRepo);
    run_git('config user.email "test@example.com"', $srcRepo);
    run_git('config user.name "Test"', $srcRepo);
    file_put_contents($srcRepo . '/README.md', "v1\n");
    run_git('add README.md', $srcRepo);
    run_git('commit -m "initial commit"', $srcRepo);
    run_git('tag v1.0', $srcRepo);
    $sha1 = run_git('rev-parse HEAD', $srcRepo);
    $bundle1 = $tmpRoot . '/work/demo-repo-v1.bundle';
    run_git('bundle create ' . escapeshellarg($bundle1) . ' --all', $srcRepo);
    $md5_1 = md5_file($bundle1);

    // Prepare destination bare repo simulating standby GitHub account
    $destBare1 = $tmpRoot . '/dest/standby-one-demo-repo.git';
    mkdir($destBare1, 0700, true);
    run_git('init --bare', $destBare1);

    // Configure holding-vault/gh-standby.json for standby-one (simulating Lilium Sorkh)
    file_put_contents($tmpRoot . '/vault/gh-standby.json', json_encode([
        'enabled' => true,
        'owner' => 'standby-one',
        'auth_mode' => 'token',
        'token' => $tok,
        'interval_sec' => 43200,
        'min_delay_sec' => 21600,
        'public_repos' => [],
        'force_disable_actions' => true,
    ]));

    $apiCalls = [];
    $reposExisting = [];
    $mockApi = function (string $method, string $path, string $t, ?array $payload) use (&$apiCalls, &$reposExisting): array {
        $apiCalls[] = [$method, $path, $payload];
        if ($method === 'GET' && str_starts_with($path, '/repos/')) {
            return ['http' => isset($reposExisting[$path]) ? 200 : 404, 'json' => null, 'raw' => ''];
        }
        if ($method === 'POST' && $path === '/user/repos') {
            $reposExisting['/repos/standby-one/' . $payload['name']] = true;
            $reposExisting['/repos/standby-two/' . $payload['name']] = true;
            return ['http' => 201, 'json' => ['name' => $payload['name'], 'private' => $payload['private']], 'raw' => ''];
        }
        if ($method === 'PUT' && str_ends_with($path, '/actions/permissions')) {
            return ['http' => 204, 'json' => null, 'raw' => ''];
        }
        return ['http' => 404, 'json' => null, 'raw' => ''];
    };

    // Test 4: Safety delay holds brand-new bundle (< 6h old)
    $rDelay = dh_github_warm_standby(false, [
        'vault_dir' => $tmpRoot . '/vault',
        'primary_owner' => 'primary-acct',
        'now' => $now,
        'no_state' => true,
        'meta_fn' => fn() => [],
        'stamp_fn' => fn($p) => null,
        'list_bundles_fn' => fn() => [
            'demo-repo.bundle' => [
                'id' => 'f1', 'md5Checksum' => $md5_1,
                'modifiedTime' => gmdate('c', $now - 600), // only 10 min old
            ],
        ],
        'download_fn' => fn($id, $dst, $m) => copy($bundle1, $dst),
        'api_fn' => $mockApi,
        'remote_url_fn' => fn($o, $r) => $destBare1,
    ]);
    assert_true($rDelay['ok'] === true && $rDelay['delayed'] === 1 && $rDelay['synced'] === 0,
        'Safety delay holds bundles younger than min_delay_sec (6h)');

    // Test 5: Eligible bundle (> 6h old) creates private repo, disables Actions, pushes commit + tag
    $rSync = dh_github_warm_standby(false, [
        'vault_dir' => $tmpRoot . '/vault',
        'primary_owner' => 'primary-acct',
        'now' => $now + 400, // past probe cooldown
        'no_state' => true,
        'meta_fn' => fn() => [],
        'stamp_fn' => fn($p) => null,
        'list_bundles_fn' => fn() => [
            'demo-repo.bundle' => [
                'id' => 'f1', 'md5Checksum' => $md5_1,
                'modifiedTime' => gmdate('c', $now - 25000), // > 6h old
            ],
        ],
        'download_fn' => fn($id, $dst, $m) => copy($bundle1, $dst),
        'api_fn' => $mockApi,
        'remote_url_fn' => fn($o, $r) => $destBare1,
    ]);
    assert_true($rSync['ok'] === true && $rSync['synced'] === 1 && $rSync['actions_disabled'] === 1,
        'Eligible bundle synced to standby with Actions disabled');

    $createdPrivate = false; $disabledActions = false;
    foreach ($apiCalls as [$m, $p, $pl]) {
        if ($m === 'POST' && $p === '/user/repos' && ($pl['private'] ?? false) === true) $createdPrivate = true;
        if ($m === 'PUT' && $p === '/repos/standby-one/demo-repo/actions/permissions' && ($pl['enabled'] ?? true) === false) $disabledActions = true;
    }
    assert_true($createdPrivate, 'New standby repository created as private=true by default');
    assert_true($disabledActions, 'GitHub Actions explicitly disabled via /actions/permissions');

    $destHead = run_git('rev-parse refs/heads/main', $destBare1);
    $destTag  = run_git('rev-parse refs/tags/v1.0', $destBare1);
    assert_true($destHead === $sha1 && $destTag === $sha1,
        'Standby bare repository has exact HEAD commit SHA and v1.0 tag');

    // Test 6: Unchanged md5 skips re-push
    $rSkip = dh_github_warm_standby(true, [
        'vault_dir' => $tmpRoot . '/vault',
        'primary_owner' => 'primary-acct',
        'now' => $now + 1000,
        'no_state' => true,
        'meta_fn' => fn() => [],
        'stamp_fn' => fn($p) => null,
        'list_bundles_fn' => fn() => [
            'demo-repo.bundle' => [
                'id' => 'f1', 'md5Checksum' => $md5_1,
                'modifiedTime' => gmdate('c', $now - 25000),
            ],
        ],
        'download_fn' => fn($id, $dst, $m) => copy($bundle1, $dst),
        'api_fn' => $mockApi,
        'remote_url_fn' => fn($o, $r) => $destBare1,
    ]);
    assert_true($rSkip['ok'] === true && $rSkip['skipped'] === 1 && $rSkip['synced'] === 0,
        'Unchanged bundle md5 is skipped without redundant GitHub traffic');

    // Test 7: Anti-corruption lock — simulated force-push/divergent rewrite on primary NEVER overwrites standby main
    run_git('checkout --orphan rewritten-main', $srcRepo);
    file_put_contents($srcRepo . '/README.md', "CORRUPTED REWRITE\n");
    run_git('add README.md', $srcRepo);
    run_git('commit -m "divergent force push"', $srcRepo);
    run_git('branch -M rewritten-main main', $srcRepo);
    $shaCorrupt = run_git('rev-parse HEAD', $srcRepo);
    $bundle2 = $tmpRoot . '/work/demo-repo-v2-corrupt.bundle';
    run_git('bundle create ' . escapeshellarg($bundle2) . ' --all', $srcRepo);
    $md5_2 = md5_file($bundle2);

    $rQuar = dh_github_warm_standby(true, [
        'vault_dir' => $tmpRoot . '/vault',
        'primary_owner' => 'primary-acct',
        'now' => $now + 2000,
        'no_state' => true,
        'meta_fn' => fn() => [],
        'stamp_fn' => fn($p) => null,
        'list_bundles_fn' => fn() => [
            'demo-repo.bundle' => [
                'id' => 'f1', 'md5Checksum' => $md5_2,
                'modifiedTime' => gmdate('c', $now - 25000),
            ],
        ],
        'download_fn' => fn($id, $dst, $m) => copy($bundle2, $dst),
        'api_fn' => $mockApi,
        'remote_url_fn' => fn($o, $r) => $destBare1,
    ]);
    $destHeadAfter = run_git('rev-parse refs/heads/main', $destBare1);
    $qRefName = 'refs/heads/quarantine/main-' . gmdate('Ymd', $now + 2000);
    $destQuarHead = run_git('rev-parse ' . escapeshellarg($qRefName), $destBare1);
    assert_true($destHeadAfter === $sha1,
        'Anti-corruption lock preserved original standby main untouched on non-fast-forward');
    assert_true($destQuarHead === $shaCorrupt && count($rQuar['quarantined']) === 1,
        'Divergent history safely quarantined under refs/heads/quarantine/main-YYYYMMDD');

    // Test 8: Phase-2 standby owner rotation (standby-one -> standby-two) auto-resets md5 cache & syncs fresh
    $destBare2 = $tmpRoot . '/dest/standby-two-demo-repo.git';
    mkdir($destBare2, 0700, true);
    run_git('init --bare', $destBare2);
    file_put_contents($tmpRoot . '/vault/gh-standby.json', json_encode([
        'enabled' => true,
        'owner' => 'standby-two',
        'auth_mode' => 'token',
        'token' => $tok,
        'interval_sec' => 43200,
        'min_delay_sec' => 21600,
        'public_repos' => [],
        'force_disable_actions' => true,
    ]));
    $rRotate = dh_github_warm_standby(true, [
        'vault_dir' => $tmpRoot . '/vault',
        'primary_owner' => 'standby-one', // standby-one is now primary!
        'now' => $now + 3000,
        'no_state' => true,
        'meta_fn' => fn() => [],
        'stamp_fn' => fn($p) => null,
        'list_bundles_fn' => fn() => [
            'demo-repo.bundle' => [
                'id' => 'f1', 'md5Checksum' => $md5_1,
                'modifiedTime' => gmdate('c', $now - 25000),
            ],
        ],
        'download_fn' => fn($id, $dst, $m) => copy($bundle1, $dst),
        'api_fn' => $mockApi,
        'remote_url_fn' => fn($o, $r) => $destBare2,
    ]);
    $dest2Head = run_git('rev-parse refs/heads/main', $destBare2);
    assert_true($rRotate['ok'] === true && $rRotate['synced'] === 1 && $dest2Head === $sha1,
        'Phase-2 standby rotation (Lilium Sorkh -> Lili) resets cache and mirrors cleanly');

} finally {
    ghm_rmdir_rf($tmpRoot);
}

echo "\nSUMMARY: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
