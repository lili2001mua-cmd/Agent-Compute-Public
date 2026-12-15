<?php
// unified_capsule.php — Single-source encrypted HBV1 secret capsule & 3-way zero-AI sync:
//   Bridge 1 (hohe1.ir) <-> Private GitHub repo `bridge` (holding-vault/capsule.hbv1) <-> Bridge 2 (hohedoc.ir)
//
// Design (3-specialist council: Coding-Security + mcp-manager + sync-steward, 1405-09-25):
//   - Canonical domain-agnostic paths inside the capsule:
//       holding-vault/<file>              (shared bridge secrets; NEVER master-passphrase.php or ephemeral caches)
//       subdomains/<role>/<relpath>       (role in ops|sites|studio|apps|control|routine|tg|trainer)
//   - Crypto: HBV1 (PBKDF2-HMAC-SHA256 600k + AES-256-CBC + HMAC-SHA256 verify-then-decrypt).
//   - Master passphrase lives ONLY in <home>/holding-vault/master-passphrase.php (0600) on each bridge — NEVER in git.
//   - Every 15 minutes from ops-host/files/app/tick.php:
//       1) Collects local canonical secrets.
//       2) Fetches holding-vault/capsule-manifest.json from private repo `<owner>/bridge`.
//       3) Pulls & unseals capsule.hbv1 if `bridge` has missing or newer files (atomic 0600 write).
//       4) Writes unified local <home>/holding-vault/capsule.hbv1 + capsule-manifest.json (0600).
//       5) Pushes merged capsule.hbv1 + capsule-manifest.json to `<owner>/bridge` if input_hash changed.
// Never prints or logs any secret value or passphrase.
require_once __DIR__ . '/vault_capsule.php';

const UC_ROLES = ['ops', 'sites', 'studio', 'apps', 'control', 'routine', 'tg', 'trainer'];
const UC_SYNC_EVERY_S = 900;   // 15 minutes
const UC_BRIDGE_REPO  = 'bridge';
const UC_CAPSULE_PATH = 'holding-vault/capsule.hbv1';
const UC_MANIFEST_PATH = 'holding-vault/capsule-manifest.json';

/** Pure-PHP HBV1 verify-then-decrypt (inverse of hbv1_seal_bytes in vault_capsule.php). */
function hbv1_unseal_bytes(string $sealed, string $passphrase): string {
    $passphrase = trim($passphrase);
    if (strlen($passphrase) < 12) throw new RuntimeException('Master passphrase must be >= 12 bytes');
    // Header: 4 (HBV1) + 1 (flag) + 16 (salt) + 16 (iv) = 37 bytes; MAC: 32 bytes
    if (strlen($sealed) < 37 + 16 + 32) throw new RuntimeException('HBV1 capsule too short');
    if (substr($sealed, 0, 4) !== HBV1_MAGIC) throw new RuntimeException('Invalid HBV1 magic');
    $flag = ord($sealed[4]);
    if ($flag !== HBV1_FLAG_TAR_GZ) throw new RuntimeException("Unsupported HBV1 flag $flag");
    $salt = substr($sealed, 5, 16);
    $iv   = substr($sealed, 21, 16);
    $mac  = substr($sealed, -32);
    $body = substr($sealed, 0, -32);
    $ct   = substr($sealed, 37, -32);

    $dk = hash_pbkdf2('sha256', $passphrase, $salt, HBV1_PBKDF2_ITERS, 64, true);
    $encKey = substr($dk, 0, 32);
    $macKey = substr($dk, 32, 32);
    $expectMac = hash_hmac('sha256', $body, $macKey, true);
    if (!hash_equals($expectMac, $mac)) throw new RuntimeException('HBV1 HMAC verification failed (wrong passphrase or tampered capsule)');

    $plain = openssl_decrypt($ct, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
    if (!is_string($plain)) throw new RuntimeException('HBV1 AES-256-CBC decrypt failed');
    return $plain;
}

/** Pure-PHP POSIX USTAR tar.gz unpacker (inverse of hbv1_pack_tar_gz). */
function hbv1_unpack_tar_gz(string $tarGzBytes): array {
    $tar = @gzdecode($tarGzBytes);
    if (!is_string($tar)) throw new RuntimeException('gzdecode failed');
    $entries = [];
    $len = strlen($tar);
    $off = 0;
    while ($off + 512 <= $len) {
        $hdr = substr($tar, $off, 512);
        $off += 512;
        if ($hdr === str_repeat("\0", 512)) break;
        $name   = rtrim(substr($hdr, 0, 100), "\0");
        $sizeOct = trim(substr($hdr, 124, 12), "\0 ");
        $prefix = rtrim(substr($hdr, 345, 155), "\0");
        $size = (int) octdec($sizeOct);
        if ($size < 0 || $off + $size > $len) throw new RuntimeException('Truncated USTAR entry');
        $rel = ($prefix !== '' ? ($prefix . '/') : '') . $name;
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        $data = substr($tar, $off, $size);
        $off += $size;
        $rem = $size % 512;
        if ($rem !== 0) $off += (512 - $rem);
        if ($rel !== '' && !str_contains($rel, '..')) {
            $entries[$rel] = $data;
        }
    }
    return $entries;
}

function uc_bridge_domain(): string {
    $bn = strtolower(basename(realpath(OPS_ROOT) ?: OPS_ROOT));
    if (preg_match('/^ops\.(.+)$/', $bn, $m)) return $m[1];
    return 'hohedoc.ir';
}

function uc_is_excluded_vault_file(string $base): bool {
    if ($base === '' || $base[0] === '.') return true;
    return in_array($base, [
        'master-passphrase.php',
        'capsule.hbv1',
        'capsule-manifest.json',
        'gh-write-host.php',
        'gh-read-host.php',
    ], true);
}

/** Collect all local secrets on THIS bridge into domain-agnostic canonical paths. */
function uc_collect_local(): array {
    [$domainsDir, $vaultDir] = ops_vault_base_dirs();
    $bridgeDom = uc_bridge_domain();
    $entries = [];
    $meta = [];

    if ($vaultDir !== null) {
        foreach (glob($vaultDir . '/*') ?: [] as $p) {
            if (!@is_file($p)) continue;
            $base = basename($p);
            if (uc_is_excluded_vault_file($base)) continue;
            $raw = @file_get_contents($p);
            if (!is_string($raw)) continue;
            $rel = 'holding-vault/' . $base;
            $entries[$rel] = $raw;
            $meta[$rel] = ['path' => $rel, 'bytes' => strlen($raw), 'sha256' => hash('sha256', $raw), 'mtime' => (int) @filemtime($p)];
        }
    }

    foreach (UC_ROLES as $role) {
        $subDir = $domainsDir . '/' . $role . '.' . $bridgeDom;
        if (!@is_dir($subDir)) continue;
        $cands = [
            $subDir . '/secrets.php',
            $subDir . '/drive-sa.json',
            $subDir . '/drive-oauth.env',
            $subDir . '/drive-web-client.json',
            $subDir . '/var/drive-web-client.json',
            $subDir . '/var/drive-default.json',
            $subDir . '/var/my-sites-key.json',
            $subDir . '/var/my-sites-pub.json',
            $subDir . '/var/hub-gate.key',
        ];
        foreach (glob($subDir . '/secrets-extra*.php') ?: [] as $f) $cands[] = $f;
        foreach (glob($subDir . '/var/ai-vault/*.enc') ?: [] as $f) $cands[] = $f;
        foreach (glob($subDir . '/var/drive-accounts/*.json') ?: [] as $f) $cands[] = $f;
        foreach (glob($subDir . '/var/hf-*.json') ?: [] as $f) $cands[] = $f;
        foreach (glob($subDir . '/holding-vault/*') ?: [] as $f) {
            if (@is_file($f) && !uc_is_excluded_vault_file(basename($f))) $cands[] = $f;
        }
        foreach (array_unique($cands) as $p) {
            if (!@is_file($p)) continue;
            $raw = @file_get_contents($p);
            if (!is_string($raw)) continue;
            $subRel = ltrim(substr($p, strlen($subDir)), '/');
            $rel = 'subdomains/' . $role . '/' . $subRel;
            $entries[$rel] = $raw;
            $meta[$rel] = ['path' => $rel, 'bytes' => strlen($raw), 'sha256' => hash('sha256', $raw), 'mtime' => (int) @filemtime($p)];
        }
    }

    ksort($entries);
    ksort($meta);
    $inputHash = hash('sha256', json_encode(array_map(fn($f) => [$f['path'], $f['sha256']], array_values($meta))));
    return [$entries, $meta, $inputHash, $domainsDir, $vaultDir, $bridgeDom];
}

/** Map a canonical capsule path back to an absolute path on THIS bridge (or null if disallowed). */
function uc_resolve_local_path(string $rel, string $domainsDir, ?string $vaultDir, string $bridgeDom): ?string {
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    if ($rel === '' || str_contains($rel, '..')) return null;
    if (str_starts_with($rel, 'holding-vault/')) {
        if ($vaultDir === null) return null;
        $base = substr($rel, strlen('holding-vault/'));
        if (str_contains($base, '/') || uc_is_excluded_vault_file($base)) return null;
        return $vaultDir . '/' . $base;
    }
    if (preg_match('#^subdomains/([a-z]+)/(.+)$#', $rel, $m)) {
        $role = $m[1];
        $subRel = $m[2];
        if (!in_array($role, UC_ROLES, true)) return null;
        if (str_contains($subRel, 'master-passphrase.php')) return null;
        $subDir = $domainsDir . '/' . $role . '.' . $bridgeDom;
        if (!@is_dir($subDir)) return null;
        return $subDir . '/' . $subRel;
    }
    return null;
}

function uc_write_atomic_0600(string $path, string $bytes, ?int $mtime = null): void {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tmp = $path . '.uc.tmp.' . getmypid();
    if (file_put_contents($tmp, $bytes, LOCK_EX) === false) {
        throw new RuntimeException('write failed: ' . basename($path));
    }
    @chmod($tmp, 0600);
    if ($mtime && $mtime > 0) @touch($tmp, $mtime);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('rename failed: ' . basename($path));
    }
}

/** GitHub Contents API helper for private repo `<owner>/bridge`. */
function uc_gh_req(string $method, string $path, string $tok, ?array $json = null): array {
    $owner = function_exists('hv_owner') ? hv_owner(OPS_ROOT) : '';
    if ($owner === '') throw new RuntimeException('bridge owner unknown');
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode(UC_BRIDGE_REPO) . '/contents/' . $path;
    $hdrs = [
        'Authorization: Bearer ' . $tok,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: holding-unified-capsule/1.0',
    ];
    $body = null;
    if ($json !== null) {
        $hdrs[] = 'Content-Type: application/json';
        $body = json_encode($json, JSON_UNESCAPED_SLASHES);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => $hdrs,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return [$code, is_array($j) ? $j : null];
}

function uc_gh_get_file(string $path, string $tok): array {
    [$code, $j] = uc_gh_req('GET', $path, $tok);
    if ($code === 404) return [404, null, null];
    if ($code !== 200 || !is_array($j) || !isset($j['content'])) return [$code, null, null];
    $raw = base64_decode(str_replace(["\r", "\n"], '', (string) $j['content']), true);
    return [200, is_string($raw) ? $raw : null, (string) ($j['sha'] ?? '')];
}

function uc_gh_put_file(string $path, string $bytes, ?string $sha, string $msg, string $tok): int {
    $payload = ['message' => $msg, 'content' => base64_encode($bytes), 'branch' => 'main'];
    if ($sha) $payload['sha'] = $sha;
    [$code] = uc_gh_req('PUT', $path, $tok, $payload);
    return $code;
}

/** 3-way zero-AI sync tick: Bridge 1 <-> private repo `bridge` <-> Bridge 2. */
function ops_unified_capsule_sync_tick(): void {
    if (PHP_SAPI !== 'cli') return;
    $statePath = ops_var('unified-capsule-sync.json');
    $prev = @json_decode((string) @file_get_contents($statePath), true);
    $now = time();
    if (is_array($prev) && ($now - (int) ($prev['checked_at'] ?? 0)) < UC_SYNC_EVERY_S && !empty($prev['ok'])) {
        return;
    }

    $lk = @fopen(ops_var('unified-capsule.lock'), 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) return;

    $bridgeDom = uc_bridge_domain();
    $res = [
        'ok'                 => false,
        'bridge'             => $bridgeDom,
        'checked_at'         => $now,
        'updated_utc'        => gmdate('c', $now),
        'files_count'        => 0,
        'input_hash'         => null,
        'capsule_sha256'     => null,
        'capsule_bytes'      => 0,
        'pulled'             => 0,
        'pushed'             => false,
        'bridge_repo_synced' => false,
        'error'              => null,
    ];

    try {
        [$entries, $meta, $inputHash, $domainsDir, $vaultDir, $bridgeDom] = uc_collect_local();
        $pass = ops_vault_master_passphrase($vaultDir);
        if ($pass === '') throw new RuntimeException('master_passphrase_not_set');
        $tok = trim((string) ops_secret('OPS_GITHUB_TOKEN'));
        if ($tok === '') throw new RuntimeException('OPS_GITHUB_TOKEN_missing');

        // 1) Read remote manifest from private repo `bridge`
        [$mCode, $mRaw, $mSha] = uc_gh_get_file(UC_MANIFEST_PATH, $tok);
        $remoteManifest = ($mCode === 200 && is_string($mRaw)) ? @json_decode($mRaw, true) : null;
        if ($mCode !== 200 && $mCode !== 404) {
            throw new RuntimeException("bridge manifest GET HTTP $mCode");
        }

        // 2) Check if `bridge` has any missing or newer secret files -> pull & unseal
        $needPull = [];
        $remoteFiles = is_array($remoteManifest['files'] ?? null) ? $remoteManifest['files'] : [];
        foreach ($remoteFiles as $rf) {
            $p = (string) ($rf['path'] ?? '');
            $rSha = (string) ($rf['sha256'] ?? '');
            $rMtime = (int) ($rf['mtime'] ?? 0);
            if ($p === '' || $rSha === '') continue;
            $loc = $meta[$p] ?? null;
            if ($loc === null || ($loc['sha256'] !== $rSha && $rMtime > ($loc['mtime'] ?? 0))) {
                $needPull[$p] = $rMtime;
            }
        }

        $pulled = 0;
        if (!empty($needPull)) {
            [$cCode, $cRaw] = uc_gh_get_file(UC_CAPSULE_PATH, $tok);
            if ($cCode !== 200 || !is_string($cRaw)) throw new RuntimeException("bridge capsule GET HTTP $cCode");
            $tarGz = hbv1_unseal_bytes($cRaw, $pass);
            $unpacked = hbv1_unpack_tar_gz($tarGz);
            foreach ($needPull as $rel => $rMtime) {
                if (!isset($unpacked[$rel])) continue;
                $dest = uc_resolve_local_path($rel, $domainsDir, $vaultDir, $bridgeDom);
                if ($dest === null) continue;
                uc_write_atomic_0600($dest, $unpacked[$rel], $rMtime ?: null);
                $pulled++;
            }
            if ($pulled > 0) {
                [$entries, $meta, $inputHash, $domainsDir, $vaultDir, $bridgeDom] = uc_collect_local();
            }
        }

        // 3) Seal unified local capsule in <home>/holding-vault/capsule.hbv1
        $remoteHash = is_array($remoteManifest) ? (string) ($remoteManifest['input_hash'] ?? '') : '';
        $localCapPath = ($vaultDir ?: ops_var('vault-capsule')) . '/capsule.hbv1';
        $localMfPath  = ($vaultDir ?: ops_var('vault-capsule')) . '/capsule-manifest.json';

        $localMfPrev = @json_decode((string) @file_get_contents($localMfPath), true);
        if (is_array($localMfPrev) && ($localMfPrev['input_hash'] ?? '') === $inputHash && @is_file($localCapPath)) {
            $sealed = (string) file_get_contents($localCapPath);
        } else {
            $tarGz = hbv1_pack_tar_gz($entries);
            $sealed = hbv1_seal_bytes($tarGz, $pass);
            uc_write_atomic_0600($localCapPath, $sealed);
        }
        $capSha = hash('sha256', $sealed);
        $manifestObj = [
            'schema'         => 'holding-unified-capsule/v1',
            'crypto_format'  => 'HBV1',
            'updated_utc'    => gmdate('c', $now),
            'source_bridge'  => $bridgeDom,
            'files_count'    => count($meta),
            'input_hash'     => $inputHash,
            'capsule_sha256' => $capSha,
            'capsule_bytes'  => strlen($sealed),
            'files'          => array_values($meta),
        ];
        $manifestJson = json_encode($manifestObj, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        uc_write_atomic_0600($localMfPath, $manifestJson);

        // 4) Push to private repo `bridge` if remote hash differs (or capsule not yet present)
        $pushed = false;
        if ($remoteHash !== $inputHash) {
            [, , $cSha] = uc_gh_get_file(UC_CAPSULE_PATH, $tok);
            $p1 = uc_gh_put_file(UC_CAPSULE_PATH, $sealed, $cSha, "vault-capsule: sync HBV1 ($bridgeDom, " . count($meta) . ' files)', $tok);
            if ($p1 !== 200 && $p1 !== 201) throw new RuntimeException("bridge capsule PUT HTTP $p1");
            $p2 = uc_gh_put_file(UC_MANIFEST_PATH, $manifestJson, $mSha, "vault-capsule: update manifest ($bridgeDom, hash=" . substr($inputHash, 0, 10) . ')', $tok);
            if ($p2 !== 200 && $p2 !== 201) throw new RuntimeException("bridge manifest PUT HTTP $p2");
            $pushed = true;
            ops_log("unified-capsule pushed to bridge: files=" . count($meta) . " bytes=" . strlen($sealed));
        }

        $res['ok'] = true;
        $res['files_count'] = count($meta);
        $res['input_hash'] = $inputHash;
        $res['capsule_sha256'] = $capSha;
        $res['capsule_bytes'] = strlen($sealed);
        $res['pulled'] = $pulled;
        $res['pushed'] = $pushed;
        $res['bridge_repo_synced'] = true;
    } catch (Throwable $e) {
        $res['error'] = substr($e->getMessage(), 0, 200);
        ops_log('unified-capsule error: ' . $res['error']);
    } finally {
        @file_put_contents($statePath . '.tmp', json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($statePath . '.tmp', 0600);
        @rename($statePath . '.tmp', $statePath);
        flock($lk, LOCK_UN);
        fclose($lk);
    }
}
