<?php
// github_backup.php — One-click full GitHub account mirror backup engine (Zero-PAT via GitHub App).
// Holding-backup BKP-06 / BKP-08 / R15 / R16.
//
// Produces:
//   - var/backup-stage/github/repos-manifest.json (name, private, description, default_branch, refs_count, head_sha, bundle_sha256)
//   - var/backup-stage/github/github-account-latest.hbv1 (master-passphrase encrypted HBV1 tar.gz of all git bundles + manifest)
//
// Never prints or logs any token, private key, or master passphrase.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/primary_anchor.php';
require_once __DIR__ . '/backup_stream.php';

const GH_BKP_REQ_FILE = 'gh-backup-req.json';
const GH_BKP_STATE_FILE = 'gh-backup-state.json';
const GH_BKP_ARTIFACT = 'github-account-latest.hbv1';
const GH_BKP_MANIFEST = 'repos-manifest.json';

if (!defined('HBV1_MAGIC')) define('HBV1_MAGIC', 'HBV1');
if (!defined('HBV1_FLAG_TAR_GZ')) define('HBV1_FLAG_TAR_GZ', 1);
if (!defined('HBV1_PBKDF2_ITERS')) define('HBV1_PBKDF2_ITERS', 600000);

/** Pure-PHP POSIX USTAR tar.gz builder (matches ops-host/vault_capsule.php and holding_vault_crypto.py). */
function gh_bkp_pack_tar_gz(array $entries): string {
    $tar = '';
    $now = time();
    ksort($entries);
    foreach ($entries as $relPath => $data) {
        $relPath = ltrim(str_replace('\\', '/', (string) $relPath), '/');
        if ($relPath === '' || str_contains($relPath, '..')) continue;
        $prefix = '';
        $name = $relPath;
        if (strlen($name) > 100) {
            $pos = strrpos(substr($name, 0, 155), '/');
            if ($pos === false) continue;
            $prefix = substr($name, 0, $pos);
            $name = substr($name, $pos + 1);
            if (strlen($name) > 100) continue;
        }
        $size = strlen($data);
        $hdr = pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $name, sprintf('%07o', 0600), sprintf('%07o', 0), sprintf('%07o', 0),
            sprintf('%011o', $size), sprintf('%011o', $now), '        ', '0', '',
            'ustar', '00', 'root', 'root', sprintf('%07o', 0), sprintf('%07o', 0), $prefix, ''
        );
        $sum = 0;
        for ($i = 0; $i < 512; $i++) $sum += ord($hdr[$i]);
        $hdr = substr($hdr, 0, 148) . sprintf("%06o\0 ", $sum) . substr($hdr, 156);
        $tar .= $hdr . $data;
        $rem = $size % 512;
        if ($rem !== 0) $tar .= str_repeat("\0", 512 - $rem);
    }
    $tar .= str_repeat("\0", 1024);
    $gz = gzencode($tar, 6);
    if (!is_string($gz)) throw new RuntimeException('gzencode failed');
    return $gz;
}

/** Seal bytes into HBV1 format (PBKDF2-HMAC-SHA256 + AES-256-CBC + HMAC-SHA256). */
function gh_bkp_hbv1_seal(string $tarGzBytes, string $passphrase, int $iters = HBV1_PBKDF2_ITERS): string {
    $passphrase = trim($passphrase);
    if (strlen($passphrase) < 12) throw new RuntimeException('Master passphrase must be >= 12 bytes');
    $salt = random_bytes(16);
    $iv = random_bytes(16);
    $dk = hash_pbkdf2('sha256', $passphrase, $salt, $iters, 64, true);
    $encKey = substr($dk, 0, 32);
    $macKey = substr($dk, 32, 32);
    $ciphertext = openssl_encrypt($tarGzBytes, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
    if (!is_string($ciphertext)) throw new RuntimeException('openssl_encrypt failed');
    $header = HBV1_MAGIC . chr(HBV1_FLAG_TAR_GZ) . $salt . $iv;
    $mac = hash_hmac('sha256', $header . $ciphertext, $macKey, true);
    return $header . $ciphertext . $mac;
}

/** Unseal HBV1 bytes (verifies HMAC before decrypting). */
function gh_bkp_hbv1_unseal(string $blob, string $passphrase, int $iters = HBV1_PBKDF2_ITERS): ?string {
    $passphrase = trim($passphrase);
    if (strlen($blob) < 4 + 1 + 16 + 16 + 32 + 16) return null;
    if (substr($blob, 0, 4) !== HBV1_MAGIC) return null;
    $salt = substr($blob, 5, 16);
    $iv = substr($blob, 21, 16);
    $mac = substr($blob, -32);
    $headerAndCt = substr($blob, 0, -32);
    $ct = substr($blob, 37, -32);
    $dk = hash_pbkdf2('sha256', $passphrase, $salt, $iters, 64, true);
    $encKey = substr($dk, 0, 32);
    $macKey = substr($dk, 32, 32);
    $wantMac = hash_hmac('sha256', $headerAndCt, $macKey, true);
    if (!hash_equals($wantMac, $mac)) return null;
    $plain = openssl_decrypt($ct, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
    return is_string($plain) ? $plain : null;
}

function gh_bkp_master_passphrase(?string $vaultDir = null): string {
    $vdir = $vaultDir ?? hv_vault_dir(CTL_ROOT);
    if ($vdir !== null && @is_file($vdir . '/master-passphrase.php')) {
        $p = @include $vdir . '/master-passphrase.php';
        if (is_string($p) && strlen(trim($p)) >= 12) return trim($p);
    }
    $env = getenv('HOLDING_VAULT_PASSPHRASE');
    if (is_string($env) && strlen(trim($env)) >= 12) return trim($env);
    return '';
}

/** GET api.php?op=github-backup-status — safe public status (zero secrets). */
function gh_backup_status(string $callerDevice): array {
    $st = ctl_json_read(GH_BKP_STATE_FILE, null);
    $vaultMeta = ctl_json_read('vault.json', []);
    $owner = ctl_gh_owner();
    $isPrimary = anchor_require_primary($callerDevice) === null;
    if (!is_array($st)) {
        $st = [
            'state' => 'idle',
            'owner' => $owner,
            'repos_count' => 0,
            'total_bytes' => 0,
            'artifact' => null,
            'sha256' => null,
            'updated_at' => null,
            'updated_utc' => null,
            'repos' => [],
            'error' => null,
        ];
    }
    return [200, [
        'ok' => true,
        'owner' => $owner,
        'is_primary' => $isPrimary,
        'auth_mode' => str_starts_with((string) ($vaultMeta['mode'] ?? ''), 'app-') ? 'github-app' : 'pat-fallback',
        'backup' => $st,
    ]];
}

/** POST api.php?op=github-backup-start — queue a one-click full GitHub account backup (Primary Anchor only). */
function gh_backup_request(string $callerDevice, array $in, ?int $now = null): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $now = $now ?? time();
    $cur = ctl_json_read(GH_BKP_STATE_FILE, []);
    if (($cur['state'] ?? '') === 'running' && ($now - (int) ($cur['started_at'] ?? 0)) < 1800) {
        return [409, ['ok' => false, 'error' => 'پشتیبان‌گیریِ گیت‌هاب هم‌اکنون در حالِ اجراست']];
    }

    $id = bin2hex(random_bytes(6));
    $req = [
        'id' => $id,
        'owner' => ctl_gh_owner(),
        'device' => $callerDevice,
        'requested_at' => $now,
    ];
    ctl_json_write(GH_BKP_REQ_FILE, $req);
    ctl_json_write(GH_BKP_STATE_FILE, [
        'id' => $id,
        'state' => 'queued',
        'owner' => $req['owner'],
        'started_at' => $now,
        'updated_at' => $now,
        'updated_utc' => gmdate('c', $now),
        'repos_count' => (int) ($cur['repos_count'] ?? 0),
        'total_bytes' => (int) ($cur['total_bytes'] ?? 0),
        'artifact' => $cur['artifact'] ?? null,
        'sha256' => $cur['sha256'] ?? null,
        'repos' => is_array($cur['repos'] ?? null) ? $cur['repos'] : [],
        'error' => null,
    ]);
    ctl_log("github-backup-start id=$id owner={$req['owner']} dev=$callerDevice");
    return [200, ['ok' => true, 'id' => $id, 'state' => 'queued', 'owner' => $req['owner']]];
}

/**
 * List all repositories for the active GitHub App installation (or owner fallback).
 * @return array{ok:bool, repos:array<int,array<string,mixed>>, error:?string}
 */
function gh_backup_list_repos(string $owner, ?callable $apiFn = null): array {
    $call = $apiFn ?? 'gh';
    $repos = [];
    // Prefer GitHub App installation endpoint (zero PAT)
    for ($page = 1; $page <= 10; $page++) {
        [$code, $j] = $call('GET', '/installation/repositories?per_page=100&page=' . $page);
        if ($code === 200 && is_array($j) && isset($j['repositories']) && is_array($j['repositories'])) {
            foreach ($j['repositories'] as $r) {
                if (!is_array($r) || empty($r['name'])) continue;
                $rOwner = (string) ($r['owner']['login'] ?? $owner);
                if (strcasecmp($rOwner, $owner) !== 0) continue;
                $repos[] = [
                    'name' => (string) $r['name'],
                    'full_name' => (string) ($r['full_name'] ?? ($owner . '/' . $r['name'])),
                    'private' => (bool) ($r['private'] ?? true),
                    'description' => (string) ($r['description'] ?? ''),
                    'default_branch' => (string) ($r['default_branch'] ?? 'main'),
                    'clone_url' => (string) ($r['clone_url'] ?? ('https://github.com/' . $owner . '/' . $r['name'] . '.git')),
                ];
            }
            if (count($j['repositories']) < 100) break;
            continue;
        }
        // Fallback when running with transition token instead of installation token
        if ($page === 1) {
            [$c2, $j2] = $call('GET', '/user/repos?per_page=100&affiliation=owner');
            if ($c2 === 200 && is_array($j2)) {
                foreach ($j2 as $r) {
                    if (!is_array($r) || empty($r['name'])) continue;
                    $rOwner = (string) ($r['owner']['login'] ?? $owner);
                    if (strcasecmp($rOwner, $owner) !== 0) continue;
                    $repos[] = [
                        'name' => (string) $r['name'],
                        'full_name' => (string) ($r['full_name'] ?? ($owner . '/' . $r['name'])),
                        'private' => (bool) ($r['private'] ?? true),
                        'description' => (string) ($r['description'] ?? ''),
                        'default_branch' => (string) ($r['default_branch'] ?? 'main'),
                        'clone_url' => (string) ($r['clone_url'] ?? ('https://github.com/' . $owner . '/' . $r['name'] . '.git')),
                    ];
                }
                break;
            }
            return ['ok' => false, 'repos' => [], 'error' => "GitHub list repos failed (HTTP $code / $c2)"];
        }
        break;
    }
    usort($repos, fn($a, $b) => strcmp($a['name'], $b['name']));
    return ['ok' => true, 'repos' => $repos, 'error' => null];
}

/**
 * Default git mirror + bundle builder for one repository (never logs token).
 * @return array{ok:bool, bundle_bytes:?string, refs_count:int, head_sha:string, error:?string}
 */
function gh_backup_git_bundle_repo(array $repo, string $token, string $workDir): array {
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $repo['name']);
    $mirrorDir = $workDir . '/' . $name . '.git';
    $bundleFile = $workDir . '/' . $name . '.bundle';
    $authB64 = base64_encode('x-access-token:' . $token);
    $cloneUrl = (string) ($repo['clone_url'] ?? ('https://github.com/' . $repo['full_name'] . '.git'));

    $cmd = sprintf(
        'git -c http.extraheader=%s clone --mirror --quiet %s %s 2>&1',
        escapeshellarg('AUTHORIZATION: basic ' . $authB64),
        escapeshellarg($cloneUrl),
        escapeshellarg($mirrorDir)
    );
    $out = [];
    $rc = 0;
    @exec($cmd, $out, $rc);
    if ($rc !== 0 || !is_dir($mirrorDir)) {
        return ['ok' => false, 'bundle_bytes' => null, 'refs_count' => 0, 'head_sha' => '', 'error' => 'git clone --mirror failed'];
    }

    $refsOut = [];
    @exec('git --git-dir=' . escapeshellarg($mirrorDir) . ' show-ref 2>/dev/null', $refsOut);
    $refsCount = count($refsOut);
    $headSha = '';
    $defBranch = (string) ($repo['default_branch'] ?? 'main');
    foreach ($refsOut as $ln) {
        if (str_ends_with($ln, ' refs/heads/' . $defBranch)) {
            $headSha = explode(' ', $ln)[0];
            break;
        }
    }
    if ($headSha === '' && !empty($refsOut)) {
        $headSha = explode(' ', $refsOut[0])[0];
    }

    $bOut = [];
    $bRc = 0;
    if ($refsCount > 0) {
        @exec(
            'git --git-dir=' . escapeshellarg($mirrorDir) . ' bundle create ' . escapeshellarg($bundleFile) . ' --all --quiet 2>&1',
            $bOut,
            $bRc
        );
    } else {
        // Empty repository: store zero-byte placeholder so metadata is preserved
        file_put_contents($bundleFile, '');
        $bRc = 0;
    }

    if ($bRc !== 0 || !is_file($bundleFile)) {
        return ['ok' => false, 'bundle_bytes' => null, 'refs_count' => $refsCount, 'head_sha' => $headSha, 'error' => 'git bundle create failed'];
    }
    $bytes = (string) file_get_contents($bundleFile);
    return ['ok' => true, 'bundle_bytes' => $bytes, 'refs_count' => $refsCount, 'head_sha' => $headSha, 'error' => null];
}

function gh_bkp_rm_rf(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir()) @rmdir($f->getPathname());
        else @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/**
 * Execute a queued one-click GitHub account backup job (CLI cron or unit/e2e test).
 * @return array<string,mixed> final state written to gh-backup-state.json
 */
function gh_backup_run_now(
    ?array $req = null,
    ?callable $apiFn = null,
    ?callable $bundleFn = null,
    ?string $stageBaseOverride = null,
    ?string $passphraseOverride = null,
    int $pbkdf2Iters = HBV1_PBKDF2_ITERS
): array {
    $now = time();
    $owner = (string) ($req['owner'] ?? ctl_gh_owner());
    $id = (string) ($req['id'] ?? bin2hex(random_bytes(6)));

    ctl_json_write(GH_BKP_STATE_FILE, [
        'id' => $id,
        'state' => 'running',
        'owner' => $owner,
        'started_at' => $now,
        'updated_at' => $now,
        'updated_utc' => gmdate('c', $now),
        'repos_count' => 0,
        'total_bytes' => 0,
        'artifact' => null,
        'sha256' => null,
        'repos' => [],
        'error' => null,
    ]);

    $pass = $passphraseOverride !== null ? trim($passphraseOverride) : gh_bkp_master_passphrase();
    if (strlen($pass) < 12) {
        $fail = [
            'id' => $id, 'state' => 'failed', 'owner' => $owner, 'started_at' => $now,
            'updated_at' => time(), 'updated_utc' => gmdate('c'),
            'repos_count' => 0, 'total_bytes' => 0, 'artifact' => null, 'sha256' => null,
            'repos' => [], 'error' => 'master_passphrase_not_set',
        ];
        ctl_json_write(GH_BKP_STATE_FILE, $fail);
        return $fail;
    }

    $listed = gh_backup_list_repos($owner, $apiFn);
    if (!$listed['ok'] || empty($listed['repos'])) {
        $fail = [
            'id' => $id, 'state' => 'failed', 'owner' => $owner, 'started_at' => $now,
            'updated_at' => time(), 'updated_utc' => gmdate('c'),
            'repos_count' => 0, 'total_bytes' => 0, 'artifact' => null, 'sha256' => null,
            'repos' => [], 'error' => $listed['error'] ?? 'no repositories found',
        ];
        ctl_json_write(GH_BKP_STATE_FILE, $fail);
        return $fail;
    }

    $workDir = sys_get_temp_dir() . '/gh-bkp-' . $id;
    @mkdir($workDir, 0700, true);
    $token = (string) (ctl_gh_token() ?? '');
    $entries = [];
    $manifestRepos = [];

    try {
        foreach ($listed['repos'] as $r) {
            $res = $bundleFn !== null
                ? $bundleFn($r, $workDir)
                : gh_backup_git_bundle_repo($r, $token, $workDir);
            if (empty($res['ok']) || !is_string($res['bundle_bytes'] ?? null)) {
                throw new RuntimeException('bundle failed for ' . $r['name'] . ': ' . (string) ($res['error'] ?? 'unknown'));
            }
            $bundleName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $r['name']) . '.bundle';
            $bytes = $res['bundle_bytes'];
            $entries['bundles/' . $bundleName] = $bytes;
            $manifestRepos[] = [
                'name' => $r['name'],
                'private' => (bool) $r['private'],
                'description' => (string) $r['description'],
                'default_branch' => (string) $r['default_branch'],
                'bundle_file' => 'bundles/' . $bundleName,
                'bundle_bytes' => strlen($bytes),
                'bundle_sha256' => hash('sha256', $bytes),
                'refs_count' => (int) ($res['refs_count'] ?? 0),
                'head_sha' => (string) ($res['head_sha'] ?? ''),
            ];
        }

        $manifest = [
            'schema' => 'holding-backup-vault/v1/github-account',
            'crypto_format' => 'HBV1',
            'backup_id' => $id,
            'owner' => $owner,
            'created_at' => time(),
            'created_utc' => gmdate('c'),
            'repos_count' => count($manifestRepos),
            'repos' => $manifestRepos,
        ];
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entries[GH_BKP_MANIFEST] = $manifestJson;

        $tarGz = gh_bkp_pack_tar_gz($entries);
        $sealed = gh_bkp_hbv1_seal($tarGz, $pass, $pbkdf2Iters);
        $sealedSha = hash('sha256', $sealed);

        $stageDir = backup_stage_dir('github', $stageBaseOverride);
        $hbvPath = $stageDir . '/' . GH_BKP_ARTIFACT;
        file_put_contents($hbvPath . '.tmp', $sealed, LOCK_EX);
        @chmod($hbvPath . '.tmp', 0600);
        rename($hbvPath . '.tmp', $hbvPath);

        $mfPath = $stageDir . '/' . GH_BKP_MANIFEST;
        file_put_contents($mfPath . '.tmp', $manifestJson, LOCK_EX);
        @chmod($mfPath . '.tmp', 0600);
        rename($mfPath . '.tmp', $mfPath);

        $done = [
            'id' => $id,
            'state' => 'ready',
            'owner' => $owner,
            'started_at' => $now,
            'updated_at' => time(),
            'updated_utc' => gmdate('c'),
            'repos_count' => count($manifestRepos),
            'total_bytes' => strlen($sealed),
            'artifact' => GH_BKP_ARTIFACT,
            'sha256' => $sealedSha,
            'repos' => $manifestRepos,
            'error' => null,
        ];
        ctl_json_write(GH_BKP_STATE_FILE, $done);
        ctl_log("github-backup ready id=$id owner=$owner repos=" . count($manifestRepos) . " bytes=" . strlen($sealed));
        return $done;
    } catch (Throwable $e) {
        $fail = [
            'id' => $id, 'state' => 'failed', 'owner' => $owner, 'started_at' => $now,
            'updated_at' => time(), 'updated_utc' => gmdate('c'),
            'repos_count' => count($manifestRepos), 'total_bytes' => 0,
            'artifact' => null, 'sha256' => null, 'repos' => $manifestRepos,
            'error' => substr($e->getMessage(), 0, 200),
        ];
        ctl_json_write(GH_BKP_STATE_FILE, $fail);
        ctl_log('github-backup failed: ' . substr($e->getMessage(), 0, 200));
        return $fail;
    } finally {
        gh_bkp_rm_rf($workDir);
    }
}

/** Cron tick entry (CLI only): picks up queued one-click GitHub backup request. */
function gh_backup_tick(): void {
    if (PHP_SAPI !== 'cli') return;
    $reqPath = ctl_var(GH_BKP_REQ_FILE);
    if (!is_file($reqPath)) return;
    $lk = @fopen(ctl_var('gh-backup.lock'), 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) return;
    try {
        $req = @json_decode((string) @file_get_contents($reqPath), true);
        @unlink($reqPath);
        if (!is_array($req)) return;
        gh_backup_run_now($req);
        backup_catalog_tick(true);
    } finally {
        flock($lk, LOCK_UN);
    }
}
