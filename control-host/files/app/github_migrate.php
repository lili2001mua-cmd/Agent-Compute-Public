<?php
// github_migrate.php — One-click Zero-PAT GitHub account migration engine (GitHub App RS256 JWT).
// Holding-backup BKP-08 / R15 / R16.
//
// Flow:
//   1. GET  api.php?op=github-migrate-info      -> current owner, app install URL, readiness & 6 subdomains
//   2. POST api.php?op=github-migrate-discover  -> auto-discover installation_id for new_owner via RS256 JWT
//   3. POST api.php?op=github-migrate-preview   -> Dry-Run preview (repos to create, subdomains to switch, challenge)
//   4. POST api.php?op=github-migrate-execute   -> consumes challenge & queues full migration job
//   5. CLI cron gh_migrate_tick()               -> creates repos, pushes --mirror, verifies refs/SHAs, switches
//                                                  holding-vault/gh-app.json across all 6 subdomains, publishes AI URLs.
//
// Zero secrets (private key, ghs_ token, master passphrase) are ever returned or logged.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/primary_anchor.php';
require_once __DIR__ . '/github_backup.php';

const GH_MIG_CHALLENGES_FILE = 'gh-migrate-challenges.json';
const GH_MIG_JOB_FILE = 'gh-migrate-job.json';
const GH_MIG_STATE_FILE = 'gh-migrate-state.json';
const GH_MIG_DISCOVER_REQ = 'gh-migrate-discover-req.json';
const GH_MIG_DISCOVER_CACHE = 'gh-migrate-discover-cache.json';
const GH_MIG_SUBDOMAINS = ['ops', 'control', 'sites', 'trainer', 'routine', 'tg'];

function gh_mig_read_app_cfg(?string $vaultDirOverride = null): array {
    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    if ($vdir !== null && @is_file($vdir . '/gh-app.json')) {
        $cfg = @json_decode((string) @file_get_contents($vdir . '/gh-app.json'), true);
        if (is_array($cfg)) return $cfg;
    }
    // Cached public metadata (never contains .pem or token) synced by CLI cron for web open_basedir
    $cached = ctl_json_read('gh-app-meta.json', []);
    return is_array($cached) ? $cached : [];
}

/** Cron helper: mirror non-secret gh-app metadata (app_id, app_slug, owner, has_pem) to var/gh-app-meta.json. */
function gh_mig_sync_app_meta(?string $vaultDirOverride = null): void {
    if (PHP_SAPI !== 'cli' && $vaultDirOverride === null) return;
    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    if ($vdir === null) return;
    $cfg = @json_decode((string) @file_get_contents($vdir . '/gh-app.json'), true);
    if (!is_array($cfg)) return;
    $meta = [
        'app_id' => trim((string) ($cfg['app_id'] ?? '')),
        'app_slug' => trim((string) ($cfg['app_slug'] ?? 'holding-control-app')),
        'owner' => trim((string) ($cfg['owner'] ?? ctl_gh_owner())),
        'installation_id' => trim((string) ($cfg['installation_id'] ?? '')),
        'has_pem' => @is_file($vdir . '/gh-app.pem'),
        'updated_at' => time(),
    ];
    ctl_json_write('gh-app-meta.json', $meta);
}

/** GET api.php?op=github-migrate-info — safe status & one-click install URL. */
function gh_migrate_info(string $callerDevice, ?string $vaultDirOverride = null): array {
    $cfg = gh_mig_read_app_cfg($vaultDirOverride);
    $slug = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($cfg['app_slug'] ?? 'holding-control-app')) ?: 'holding-control-app';
    $bkp = ctl_json_read(GH_BKP_STATE_FILE, []);
    $mig = ctl_json_read(GH_MIG_STATE_FILE, ['state' => 'idle']);
    $disc = ctl_json_read(GH_MIG_DISCOVER_CACHE, null);

    return [200, [
        'ok' => true,
        'current_owner' => ctl_gh_owner(),
        'is_primary' => anchor_require_primary($callerDevice) === null,
        'app_id_configured' => !empty($cfg['app_id']),
        'has_pem' => (bool) ($cfg['has_pem'] ?? ($vaultDirOverride !== null && @is_file($vaultDirOverride . '/gh-app.pem'))),
        'app_slug' => $slug,
        'install_url' => 'https://github.com/apps/' . $slug . '/installations/new',
        'subdomains' => GH_MIG_SUBDOMAINS,
        'backup_ready' => ($bkp['state'] ?? '') === 'ready' && (int) ($bkp['repos_count'] ?? 0) > 0,
        'backup_repos_count' => (int) ($bkp['repos_count'] ?? 0),
        'backup_updated_utc' => $bkp['updated_utc'] ?? null,
        'discovered' => is_array($disc) ? $disc : null,
        'migration' => $mig,
    ]];
}

/**
 * POST api.php?op=github-migrate-discover — auto-discover installation_id for new_owner using GitHub App RS256 JWT.
 * If running under web open_basedir (cannot read holding-vault/gh-app.pem directly), queues a fast CLI discovery
 * and returns state=queued unless already discovered in cache.
 */
function gh_migrate_discover(
    string $callerDevice,
    array $in,
    ?callable $listInstFn = null,
    ?string $vaultDirOverride = null
): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $newOwner = trim((string) ($in['new_owner'] ?? ''));
    if (!hv_owner_valid($newOwner)) {
        return [400, ['ok' => false, 'error' => 'نامِ کاربریِ گیت‌هاب معتبر نیست']];
    }

    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    $canDirect = ($vdir !== null && @is_file($vdir . '/gh-app.json') && @is_file($vdir . '/gh-app.pem')) || $listInstFn !== null;

    if (!$canDirect) {
        // Check fresh cache first (e.g., filled by CLI cron)
        $cached = ctl_json_read(GH_MIG_DISCOVER_CACHE, null);
        if (is_array($cached) && strcasecmp((string) ($cached['new_owner'] ?? ''), $newOwner) === 0
            && (time() - (int) ($cached['checked_at'] ?? 0)) < 120) {
            return [200, ['ok' => true] + $cached];
        }
        ctl_json_write(GH_MIG_DISCOVER_REQ, ['new_owner' => $newOwner, 'device' => $callerDevice, 'at' => time()]);
        return [200, [
            'ok' => true,
            'state' => 'queued',
            'found' => false,
            'new_owner' => $newOwner,
            'note' => 'درخواستِ شناساییِ خودکارِ نصب ثبت شد؛ تا یک دقیقهٔ دیگر نتیجه آماده می‌شود.',
        ]];
    }

    $res = gh_mig_discover_direct($newOwner, $listInstFn, $vdir);
    ctl_json_write(GH_MIG_DISCOVER_CACHE, $res);
    return [$res['http_code'] ?? 200, $res];
}

function gh_mig_discover_direct(string $newOwner, ?callable $listInstFn = null, ?string $vaultDir = null): array {
    $vdir = $vaultDir ?? hv_vault_dir(CTL_ROOT);
    $jwt = 'test-jwt';
    if ($listInstFn === null) {
        if ($vdir === null || !@is_file($vdir . '/gh-app.json') || !@is_file($vdir . '/gh-app.pem')) {
            return ['ok' => false, 'http_code' => 503, 'found' => false, 'new_owner' => $newOwner, 'error' => 'GitHub App config or .pem missing in holding-vault'];
        }
        $cfg = @json_decode((string) @file_get_contents($vdir . '/gh-app.json'), true);
        $appId = trim((string) ($cfg['app_id'] ?? ''));
        $pem = (string) @file_get_contents($vdir . '/gh-app.pem');
        $jwt = hv_app_jwt($appId, $pem);
        if ($jwt === null) {
            return ['ok' => false, 'http_code' => 500, 'found' => false, 'new_owner' => $newOwner, 'error' => 'RS256 JWT signing failed'];
        }
        $listInstFn = 'hv_app_list_installations';
    }

    $resp = $listInstFn($jwt);
    if ((int) ($resp['http'] ?? 0) !== 200) {
        return ['ok' => false, 'http_code' => 502, 'found' => false, 'new_owner' => $newOwner, 'error' => 'GitHub API HTTP ' . (int) ($resp['http'] ?? 0)];
    }

    foreach (($resp['installations'] ?? []) as $inst) {
        if (!is_array($inst)) continue;
        $login = (string) ($inst['account']['login'] ?? '');
        if (strcasecmp($login, $newOwner) === 0) {
            return [
                'ok' => true,
                'http_code' => 200,
                'state' => 'found',
                'found' => true,
                'new_owner' => $login,
                'installation_id' => (string) ($inst['id'] ?? ''),
                'account_type' => (string) ($inst['account']['type'] ?? 'User'),
                'checked_at' => time(),
            ];
        }
    }

    return [
        'ok' => true,
        'http_code' => 200,
        'state' => 'not_found',
        'found' => false,
        'new_owner' => $newOwner,
        'installation_id' => null,
        'checked_at' => time(),
        'error' => 'اپلیکیشن هنوز روی اکانتِ ' . $newOwner . ' نصب نشده است.',
    ];
}

/**
 * POST api.php?op=github-migrate-preview — Dry-Run preview with zero mutations + 10-min confirmation challenge.
 */
function gh_migrate_preview(string $callerDevice, array $in, ?string $stageBaseOverride = null, ?int $now = null): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $now = $now ?? time();
    $newOwner = trim((string) ($in['new_owner'] ?? ''));
    $newInstId = trim((string) ($in['installation_id'] ?? ''));
    $accountType = trim((string) ($in['account_type'] ?? 'User'));
    if (!hv_owner_valid($newOwner)) return [400, ['ok' => false, 'error' => 'نامِ اکانتِ جدید معتبر نیست']];
    if (!preg_match('/^[0-9]{1,20}$/', $newInstId)) return [400, ['ok' => false, 'error' => 'شناسهٔ نصب (installation_id) معتبر نیست']];

    $curOwner = ctl_gh_owner();
    if (strcasecmp($curOwner, $newOwner) === 0) {
        return [400, ['ok' => false, 'error' => 'اکانتِ جدید نمی‌تواند همان اکانتِ فعلی باشد']];
    }

    // Load verified backup manifest
    $mfPath = backup_stage_dir('github', $stageBaseOverride) . '/' . GH_BKP_MANIFEST;
    $manifest = is_file($mfPath) ? @json_decode((string) file_get_contents($mfPath), true) : null;
    if (!is_array($manifest) || empty($manifest['repos'])) {
        return [409, ['ok' => false, 'error' => 'ابتدا دکمهٔ «پشتیبانِ یک‌کلیکیِ گیت‌هاب» را بزن تا بکاپِ تأییدشده آماده شود']];
    }

    $reposPreview = [];
    $aiUrls = [];
    foreach ($manifest['repos'] as $r) {
        if (!is_array($r) || empty($r['name'])) continue;
        $rName = (string) $r['name'];
        $reposPreview[] = [
            'name' => $rName,
            'private' => (bool) ($r['private'] ?? true),
            'description' => (string) ($r['description'] ?? ''),
            'default_branch' => (string) ($r['default_branch'] ?? 'main'),
            'bundle_sha256' => (string) ($r['bundle_sha256'] ?? ''),
            'refs_count' => (int) ($r['refs_count'] ?? 0),
        ];
        $aiUrls[] = [
            'name' => $rName,
            'full_name' => $newOwner . '/' . $rName,
            'url' => 'https://github.com/' . $newOwner . '/' . $rName,
            'private' => (bool) ($r['private'] ?? true),
        ];
    }

    $challengeId = bin2hex(random_bytes(12));
    $ch = ctl_json_read(GH_MIG_CHALLENGES_FILE, []);
    foreach ($ch as $k => $c) {
        if ((int) ($c['exp'] ?? 0) < $now) unset($ch[$k]);
    }
    $ch[$challengeId] = [
        'from_owner' => $curOwner,
        'new_owner' => $newOwner,
        'installation_id' => $newInstId,
        'account_type' => ($accountType === 'Organization') ? 'Organization' : 'User',
        'repos_count' => count($reposPreview),
        'device' => $callerDevice,
        'exp' => $now + CTL_CHALLENGE_TTL,
    ];
    ctl_json_write(GH_MIG_CHALLENGES_FILE, $ch);

    return [200, [
        'ok' => true,
        'dry_run' => true,
        'challenge' => $challengeId,
        'expires_in' => CTL_CHALLENGE_TTL,
        'from_owner' => $curOwner,
        'to_owner' => $newOwner,
        'new_installation_id' => $newInstId,
        'repos_count' => count($reposPreview),
        'repos' => $reposPreview,
        'subdomains_to_switch' => GH_MIG_SUBDOMAINS,
        'ai_ready_urls' => $aiUrls,
    ]];
}

/** POST api.php?op=github-migrate-execute — consumes single-use challenge and queues atomic migration. */
function gh_migrate_execute(string $callerDevice, array $in, ?int $now = null): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $now = $now ?? time();
    $cid = trim((string) ($in['challenge'] ?? ''));
    if ($cid === '') return [400, ['ok' => false, 'error' => 'challenge required']];

    $ch = ctl_json_read(GH_MIG_CHALLENGES_FILE, []);
    $c = $ch[$cid] ?? null;
    unset($ch[$cid]);
    ctl_json_write(GH_MIG_CHALLENGES_FILE, $ch);

    if (!is_array($c) || (int) ($c['exp'] ?? 0) < $now || !hash_equals((string) ($c['device'] ?? ''), $callerDevice)) {
        return [410, ['ok' => false, 'error' => 'چالشِ تأیید منقضی شده یا نامعتبر است؛ دوباره پیش‌نمایش بگیر']];
    }

    $jobId = bin2hex(random_bytes(6));
    $job = [
        'id' => $jobId,
        'from_owner' => (string) $c['from_owner'],
        'new_owner' => (string) $c['new_owner'],
        'installation_id' => (string) $c['installation_id'],
        'account_type' => (string) ($c['account_type'] ?? 'User'),
        'device' => $callerDevice,
        'requested_at' => $now,
    ];
    ctl_json_write(GH_MIG_JOB_FILE, $job);
    ctl_json_write(GH_MIG_STATE_FILE, [
        'id' => $jobId,
        'state' => 'queued',
        'from_owner' => $job['from_owner'],
        'to_owner' => $job['new_owner'],
        'new_installation_id' => $job['installation_id'],
        'started_at' => $now,
        'updated_at' => $now,
        'updated_utc' => gmdate('c', $now),
        'migrated_repos' => [],
        'subdomains_switched' => [],
        'ai_ready_urls' => [],
        'error' => null,
    ]);
    ctl_log("github-migrate-execute id=$jobId from={$job['from_owner']} to={$job['new_owner']}");
    return [200, ['ok' => true, 'id' => $jobId, 'state' => 'queued', 'to_owner' => $job['new_owner']]];
}

/** Extract files from a USTAR tar.gz archive (pure PHP, zero shell dependency). */
function gh_mig_extract_tar_gz(string $tarGzBytes): array {
    $tar = @gzdecode($tarGzBytes);
    if (!is_string($tar)) return [];
    $out = [];
    $len = strlen($tar);
    $pos = 0;
    while ($pos + 512 <= $len) {
        $hdr = substr($tar, $pos, 512);
        $pos += 512;
        if (trim($hdr, "\0") === '') break;
        $name = rtrim(substr($hdr, 0, 100), "\0");
        $sizeOct = trim(substr($hdr, 124, 12), "\0 ");
        $prefix = rtrim(substr($hdr, 345, 155), "\0");
        $full = $prefix !== '' ? ($prefix . '/' . $name) : $name;
        $size = (int) octdec($sizeOct);
        $data = $size > 0 ? substr($tar, $pos, $size) : '';
        $out[$full] = $data;
        $pos += $size;
        $rem = $size % 512;
        if ($rem !== 0) $pos += (512 - $rem);
    }
    return $out;
}

/** Default git mirror push from a bundle to the new repo (never logs token). */
function gh_mig_git_push_bundle(string $bundlePath, string $newOwner, string $repoName, string $token, string $workDir): array {
    $tmpRepo = $workDir . '/push-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $repoName) . '.git';
    $authB64 = base64_encode('x-access-token:' . $token);
    $remoteUrl = 'https://github.com/' . $newOwner . '/' . $repoName . '.git';

    if (filesize($bundlePath) === 0) {
        return ['ok' => true, 'pushed_refs' => 0, 'error' => null];
    }
    $out1 = [];
    $rc1 = 0;
    @exec('git clone --mirror --quiet ' . escapeshellarg($bundlePath) . ' ' . escapeshellarg($tmpRepo) . ' 2>&1', $out1, $rc1);
    if ($rc1 !== 0 || !is_dir($tmpRepo)) {
        return ['ok' => false, 'pushed_refs' => 0, 'error' => 'clone from bundle failed'];
    }
    $refs = [];
    @exec('git --git-dir=' . escapeshellarg($tmpRepo) . ' show-ref 2>/dev/null', $refs);

    $out2 = [];
    $rc2 = 0;
    $cmd = sprintf(
        'git --git-dir=%s -c http.extraheader=%s push --mirror --quiet %s 2>&1',
        escapeshellarg($tmpRepo),
        escapeshellarg('AUTHORIZATION: basic ' . $authB64),
        escapeshellarg($remoteUrl)
    );
    @exec($cmd, $out2, $rc2);
    if ($rc2 !== 0) {
        return ['ok' => false, 'pushed_refs' => 0, 'error' => 'git push --mirror failed'];
    }
    return ['ok' => true, 'pushed_refs' => count($refs), 'error' => null];
}

/**
 * Execute the full 4-step migration job (CLI cron or end-to-end simulation test).
 * Steps:
 *   1. Mint installation token for new_owner + create all repos & push --mirror + verify refs/SHAs.
 *   2. Atomically switch holding-vault/gh-app.json (owner + installation_id) + refresh ghs_ for all 6 subdomains.
 *   3. Sync var/gh-owner.txt so control-host & all subdomains serve the new account immediately.
 *   4. Produce AI-ready repo list for Claude, Gemini, Codex.
 */
function gh_migrate_run_job(
    array $job,
    ?callable $mintFn = null,
    ?callable $apiFn = null,
    ?callable $pushFn = null,
    ?string $vaultDirOverride = null,
    ?string $stageBaseOverride = null,
    ?string $passphraseOverride = null,
    int $pbkdf2Iters = HBV1_PBKDF2_ITERS
): array {
    $now = time();
    $id = (string) ($job['id'] ?? bin2hex(random_bytes(6)));
    $fromOwner = (string) ($job['from_owner'] ?? ctl_gh_owner());
    $newOwner = (string) ($job['new_owner'] ?? '');
    $newInstId = (string) ($job['installation_id'] ?? '');
    $accountType = (string) ($job['account_type'] ?? 'User');

    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    $workDir = sys_get_temp_dir() . '/gh-mig-' . $id;
    @mkdir($workDir, 0700, true);

    try {
        if ($vdir === null || !@is_file($vdir . '/gh-app.json') || !@is_file($vdir . '/gh-app.pem')) {
            throw new RuntimeException('holding-vault/gh-app.json or gh-app.pem missing');
        }
        $cfg = @json_decode((string) @file_get_contents($vdir . '/gh-app.json'), true);
        if (!is_array($cfg) || empty($cfg['app_id'])) {
            throw new RuntimeException('gh-app.json invalid');
        }
        $appId = (string) $cfg['app_id'];
        $pem = (string) @file_get_contents($vdir . '/gh-app.pem');

        // 1) Mint installation token for NEW account
        $jwt = $mintFn !== null ? 'injected-jwt' : hv_app_jwt($appId, $pem);
        if ($jwt === null) throw new RuntimeException('RS256 JWT signing failed');
        $mintRes = ($mintFn ?? 'hv_app_mint_http')($jwt, $newInstId);
        $newToken = (string) ($mintRes['token'] ?? '');
        if ((int) ($mintRes['http'] ?? 0) !== 201 || $newToken === '') {
            throw new RuntimeException('failed to mint token for new installation (HTTP ' . (int) ($mintRes['http'] ?? 0) . ')');
        }

        // 2) Unseal verified HBV1 backup from stage
        $hbvPath = backup_stage_dir('github', $stageBaseOverride) . '/' . GH_BKP_ARTIFACT;
        if (!is_file($hbvPath)) throw new RuntimeException('verified HBV1 github backup missing');
        $pass = $passphraseOverride !== null ? trim($passphraseOverride) : gh_bkp_master_passphrase($vdir);
        if (strlen($pass) < 12) throw new RuntimeException('master passphrase missing');
        $tarGz = gh_bkp_hbv1_unseal((string) file_get_contents($hbvPath), $pass, $pbkdf2Iters);
        if ($tarGz === null) throw new RuntimeException('HBV1 integrity check or decryption failed');
        $files = gh_mig_extract_tar_gz($tarGz);
        $manifest = isset($files[GH_BKP_MANIFEST]) ? @json_decode($files[GH_BKP_MANIFEST], true) : null;
        if (!is_array($manifest) || empty($manifest['repos'])) {
            throw new RuntimeException('repos-manifest.json missing inside HBV1');
        }

        // Helper for GitHub REST calls authenticated as the NEW installation token
        $callNewGh = function (string $method, string $path, $body = null) use ($apiFn, $newToken): array {
            if ($apiFn !== null) return $apiFn($method, $path, $body, $newToken);
            $ch = curl_init('https://api.github.com' . $path);
            $h = ['Authorization: Bearer ' . $newToken, 'Accept: application/vnd.github+json',
                  'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: control-hohedoc-migrate'];
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method];
            if ($body !== null) {
                $h[] = 'Content-Type: application/json';
                $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            }
            $opt[CURLOPT_HTTPHEADER] = $h;
            curl_setopt_array($ch, $opt);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$code, is_string($raw) ? json_decode($raw, true) : null, is_string($raw) ? $raw : ''];
        };

        // 3) Recreate every repository & push full mirror + verify SHA/refs
        $migrated = [];
        $aiReadyUrls = [];
        foreach ($manifest['repos'] as $r) {
            $rName = (string) ($r['name'] ?? '');
            $bundleRel = (string) ($r['bundle_file'] ?? '');
            $wantSha = (string) ($r['bundle_sha256'] ?? '');
            if ($rName === '' || !isset($files[$bundleRel])) {
                throw new RuntimeException("bundle missing for $rName");
            }
            $bundleBytes = $files[$bundleRel];
            if ($wantSha !== '' && hash('sha256', $bundleBytes) !== $wantSha) {
                throw new RuntimeException("bundle sha256 mismatch for $rName");
            }

            $createEndpoint = ($accountType === 'Organization') ? ('/orgs/' . rawurlencode($newOwner) . '/repos') : '/user/repos';
            [$cCreate] = $callNewGh('POST', $createEndpoint, [
                'name' => $rName,
                'private' => (bool) ($r['private'] ?? true),
                'description' => (string) ($r['description'] ?? ''),
                'auto_init' => false,
            ]);
            if (!in_array($cCreate, [201, 422], true)) {
                throw new RuntimeException("create repo $rName failed (HTTP $cCreate)");
            }

            $tmpBundle = $workDir . '/' . basename($bundleRel);
            file_put_contents($tmpBundle, $bundleBytes, LOCK_EX);
            $pushRes = $pushFn !== null
                ? $pushFn($tmpBundle, $newOwner, $rName, $newToken, $workDir)
                : gh_mig_git_push_bundle($tmpBundle, $newOwner, $rName, $newToken, $workDir);
            if (empty($pushRes['ok'])) {
                throw new RuntimeException("mirror push failed for $rName: " . (string) ($pushRes['error'] ?? 'unknown'));
            }

            // Verify remote branch head matches backup manifest when non-empty
            $verified = true;
            if (!empty($r['head_sha'])) {
                [$cRef, $refData] = $callNewGh('GET', '/repos/' . rawurlencode($newOwner) . '/' . rawurlencode($rName) . '/branches/' . rawurlencode((string) ($r['default_branch'] ?? 'main')));
                $remoteSha = is_array($refData) ? (string) ($refData['commit']['sha'] ?? '') : '';
                if ($cRef === 200 && $remoteSha !== '' && $remoteSha !== (string) $r['head_sha']) {
                    $verified = false;
                }
            }

            $migrated[] = [
                'name' => $rName,
                'private' => (bool) ($r['private'] ?? true),
                'created_http' => $cCreate,
                'pushed_refs' => (int) ($pushRes['pushed_refs'] ?? 0),
                'verified' => $verified,
            ];
            $aiReadyUrls[] = [
                'name' => $rName,
                'full_name' => $newOwner . '/' . $rName,
                'url' => 'https://github.com/' . $newOwner . '/' . $rName,
                'private' => (bool) ($r['private'] ?? true),
            ];
        }

        // 4) Atomically switch holding-vault/gh-app.json & refresh ghs_ token across all 6 subdomains
        $prevBackup = $vdir . '/gh-app.json.prev-' . $now;
        @copy($vdir . '/gh-app.json', $prevBackup);
        @chmod($prevBackup, 0600);

        $newCfg = $cfg;
        $newCfg['owner'] = $newOwner;
        $newCfg['installation_id'] = $newInstId;
        $newCfg['switched_at'] = gmdate('c');
        $newCfg['previous_owner'] = $fromOwner;
        $cfgBody = json_encode($newCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($vdir . '/gh-app.json.tmp', $cfgBody, LOCK_EX);
        @chmod($vdir . '/gh-app.json.tmp', 0600);
        rename($vdir . '/gh-app.json.tmp', $vdir . '/gh-app.json');

        // Force immediate token refresh with new installation_id
        @unlink($vdir . '/.gh-app-cache.json');
        $refreshStatus = hv_app_refresh_if_needed($vdir, $mintFn);
        file_put_contents(ctl_var('gh-owner.txt') . '.tmp', $newOwner . "\n", LOCK_EX);
        @chmod(ctl_var('gh-owner.txt') . '.tmp', 0600);
        rename(ctl_var('gh-owner.txt') . '.tmp', ctl_var('gh-owner.txt'));
        gh_mig_sync_app_meta($vdir);

        $done = [
            'id' => $id,
            'state' => 'done',
            'from_owner' => $fromOwner,
            'to_owner' => $newOwner,
            'new_installation_id' => $newInstId,
            'vault_refresh' => $refreshStatus,
            'started_at' => $now,
            'updated_at' => time(),
            'updated_utc' => gmdate('c'),
            'repos_count' => count($migrated),
            'migrated_repos' => $migrated,
            'subdomains_switched' => GH_MIG_SUBDOMAINS,
            'ai_ready_urls' => $aiReadyUrls,
            'ai_instructions_fa' => "اکانتِ {$newOwner} آماده است؛ فقط در ابزارهای هوشِ مصنوعی (Claude، Gemini، Codex) اکانتِ جدیدِ گیت‌هاب را وصل کن تا بدونِ تنظیمِ اضافه کار ادامه یابد.",
            'error' => null,
        ];
        ctl_json_write(GH_MIG_STATE_FILE, $done);
        ctl_log("github-migrate done id=$id from=$fromOwner to=$newOwner repos=" . count($migrated));
        return $done;
    } catch (Throwable $e) {
        $fail = [
            'id' => $id,
            'state' => 'failed',
            'from_owner' => $fromOwner,
            'to_owner' => $newOwner,
            'new_installation_id' => $newInstId,
            'started_at' => $now,
            'updated_at' => time(),
            'updated_utc' => gmdate('c'),
            'repos_count' => 0,
            'migrated_repos' => [],
            'subdomains_switched' => [],
            'ai_ready_urls' => [],
            'error' => substr($e->getMessage(), 0, 200),
        ];
        ctl_json_write(GH_MIG_STATE_FILE, $fail);
        ctl_log('github-migrate failed: ' . substr($e->getMessage(), 0, 200));
        return $fail;
    } finally {
        gh_bkp_rm_rf($workDir);
    }
}

/** Cron tick entry (CLI only): syncs app meta, processes pending discover & migration jobs. */
function gh_migrate_tick(): void {
    if (PHP_SAPI !== 'cli') return;
    gh_mig_sync_app_meta();

    $dReqPath = ctl_var(GH_MIG_DISCOVER_REQ);
    if (is_file($dReqPath)) {
        $dReq = @json_decode((string) @file_get_contents($dReqPath), true);
        @unlink($dReqPath);
        if (is_array($dReq) && !empty($dReq['new_owner'])) {
            $res = gh_mig_discover_direct((string) $dReq['new_owner']);
            ctl_json_write(GH_MIG_DISCOVER_CACHE, $res);
        }
    }

    $jobPath = ctl_var(GH_MIG_JOB_FILE);
    if (!is_file($jobPath)) return;
    $lk = @fopen(ctl_var('gh-migrate.lock'), 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) return;
    try {
        $job = @json_decode((string) @file_get_contents($jobPath), true);
        @unlink($jobPath);
        if (!is_array($job)) return;
        gh_migrate_run_job($job);
    } finally {
        flock($lk, LOCK_UN);
    }
}
