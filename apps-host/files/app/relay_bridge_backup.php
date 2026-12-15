<?php
// Zero-AI, dual-bridge active-standby backup of the Iran relay (relay.liliumesorkh.ir)
// into private GitHub repo `<owner>/bridge`:
//   - live-backups/relay.liliumesorkh.ir.zip   (all live code/config/index/small files <= 3 MB)
//   - relay-host/live-manifest.json            (full SHA-256 manifest of EVERY file on relay.liliumesorkh.ir)
//
// Because `<owner>/bridge` is mirrored every 6 hours into LILI / Mirror-GitHub (github_mirror.php),
// this automatically protects the Iran relay in BOTH `<owner>/bridge` AND `LILI / Mirror-GitHub`
// without bloating Google Drive or git with redundant copies.
//
// Active-Standby cadence:
//   - Primary (apps.hohedoc.ir): runs every 6 hours (21600s); pushes zip ONLY when manifest_sha256 changes.
//   - Standby (apps.hohe1.ir):   checks shared `relay-host/live-manifest.json` at most every 15 min;
//                                takes over automatically if Primary misses 6h + 2h (8h).

const RBB_BRIDGE_REPO    = 'bridge';
const RBB_MANIFEST_PATH  = 'relay-host/live-manifest.json';
const RBB_ZIP_PATH       = 'live-backups/relay.liliumesorkh.ir.zip';
const RBB_PRIMARY_HOST   = 'apps.hohedoc.ir';
const RBB_INTERVAL_SEC   = 21600; // 6 hours
const RBB_FAILOVER_GRACE = 7200;  // +2 hours (8h total) before Standby takeover
const RBB_PROBE_MIN_SEC  = 900;   // Standby probes shared manifest at most every 15 min

function rbb_self_host(): string {
    $dir = basename(APPS_ROOT);
    return in_array($dir, ['apps.hohedoc.ir', 'apps.hohe1.ir'], true) ? $dir : RBB_PRIMARY_HOST;
}

function rbb_gh_token(): string {
    $vdir = function_exists('hv_vault_dir') ? hv_vault_dir(APPS_ROOT) : null;
    if ($vdir !== null) {
        if (function_exists('hv_app_refresh_if_needed')) {
            try { hv_app_refresh_if_needed($vdir); } catch (Throwable $e) {}
        }
        $p = $vdir . '/gh-token.secret';
        if (is_file($p)) {
            $t = trim((string) @file_get_contents($p));
            if ($t !== '') return $t;
        }
    }
    $fallback = apps_secret('GH_TOKEN');
    if ($fallback !== '') return $fallback;
    throw new RuntimeException('missing holding-vault/gh-token.secret for bridge repo');
}

function rbb_gh_req(string $method, string $path, string $tok, ?array $json = null): array {
    $owner = function_exists('hv_owner') ? hv_owner(APPS_ROOT) : '';
    if ($owner === '') throw new RuntimeException('bridge owner unknown');
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode(RBB_BRIDGE_REPO) . '/contents/' . $path;
    $hdrs = [
        'Authorization: Bearer ' . $tok,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: holding-relay-bridge-backup/1.0',
    ];
    $body = null;
    if ($json !== null) {
        $hdrs[] = 'Content-Type: application/json';
        $body = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => $hdrs,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return [$code, is_array($j) ? $j : null];
}

function rbb_gh_get_file(string $path, string $tok): array {
    [$code, $j] = rbb_gh_req('GET', $path, $tok);
    if ($code === 404) return [404, null, null];
    if ($code !== 200 || !is_array($j)) return [$code, null, null];
    $raw = isset($j['content']) ? base64_decode(str_replace(["\r", "\n"], '', (string) $j['content']), true) : null;
    return [200, is_string($raw) ? $raw : null, (string) ($j['sha'] ?? '')];
}

function rbb_gh_put_file(string $path, string $bytes, ?string $sha, string $msg, string $tok): int {
    $payload = ['message' => $msg, 'content' => base64_encode($bytes), 'branch' => 'main'];
    if ($sha !== null && $sha !== '') $payload['sha'] = $sha;
    [$code] = rbb_gh_req('PUT', $path, $tok, $payload);
    return $code;
}

/** Fetch full paginated manifest from relay.liliumesorkh.ir/deploy/sync.php. */
function rbb_fetch_relay_manifest(): array {
    $allLines = [];
    $start = 0;
    $guard = 0;
    while ($guard++ < 50) {
        $r = relay_call(['action' => 'manifest', 'start' => $start, 'limit' => 400]);
        if (empty($r['ok'])) {
            throw new RuntimeException('relay manifest failed: ' . ($r['error'] ?? json_encode($r)));
        }
        foreach (($r['lines'] ?? []) as $ln) {
            $allLines[] = (string) $ln;
        }
        if (!empty($r['done']) || empty($r['count'])) break;
        $start = (int) ($r['next'] ?? ($start + count($r['lines'] ?? [])));
    }
    sort($allLines, SORT_STRING);
    $files = [];
    foreach ($allLines as $ln) {
        if (preg_match('/^([0-9a-f]{64}|READERR0+)\s+\.\/(.+)$/', $ln, $m)) {
            $files[] = ['sha256' => $m[1], 'repo' => $m[2]];
        }
    }
    return [$allLines, $files];
}

function relay_bridge_backup_run(bool $force = false): array {
    $statePath = apps_var('relay-bridge-backup.json');
    $prev = @json_decode((string) @file_get_contents($statePath), true);
    $prev = is_array($prev) ? $prev : [];
    $selfHost = rbb_self_host();
    $isPrimary = ($selfHost === RBB_PRIMARY_HOST);
    $now = time();

    if (!$force) {
        $lastProbe = (int) ($prev['last_probe_ts'] ?? 0);
        if (!$isPrimary && ($now - $lastProbe) < RBB_PROBE_MIN_SEC) {
            return ['ok' => true, 'skipped' => 'standby_probe_cooldown', 'host' => $selfHost];
        }
        $lastRun = (int) ($prev['synced_at_ts'] ?? 0);
        if ($isPrimary && ($now - $lastRun) < RBB_INTERVAL_SEC) {
            return ['ok' => true, 'skipped' => 'primary_fresh', 'host' => $selfHost];
        }
    }

    $lock = fopen(apps_var('relay-bridge-backup.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'skipped' => 'locked', 'host' => $selfHost];
    }

    try {
        $tok = rbb_gh_token();
        [$mCode, $mRaw, $mSha] = rbb_gh_get_file(RBB_MANIFEST_PATH, $tok);
        $remoteManifest = ($mCode === 200 && is_string($mRaw)) ? (json_decode($mRaw, true) ?: []) : [];
        $remoteTs = (int) ($remoteManifest['synced_at_ts'] ?? 0);

        if (!$force) {
            $threshold = $isPrimary ? RBB_INTERVAL_SEC : (RBB_INTERVAL_SEC + RBB_FAILOVER_GRACE);
            if ($remoteTs > 0 && ($now - $remoteTs) < $threshold) {
                $prev['last_probe_ts'] = $now;
                $prev['host'] = $selfHost;
                $prev['remote_synced_at_ts'] = $remoteTs;
                @file_put_contents($statePath, json_encode($prev, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                return ['ok' => true, 'skipped' => $isPrimary ? 'remote_fresh' : 'primary_healthy', 'host' => $selfHost, 'age_sec' => $now - $remoteTs];
            }
        }

        // 1) Fetch live file manifest from relay.liliumesorkh.ir
        [$allLines, $files] = rbb_fetch_relay_manifest();
        $manifestSha = hash('sha256', implode("\n", $allLines));

        // 2) Check existing zip metadata in bridge repo
        [$zCode, , $zSha] = rbb_gh_get_file(RBB_ZIP_PATH, $tok);
        $needZip = $force || ($zCode !== 200) || (($remoteManifest['manifest_sha256'] ?? '') !== $manifestSha);

        $zippedCount = (int) ($remoteManifest['zipped_count'] ?? 0);
        $zippedBytes = (int) ($remoteManifest['zipped_bytes'] ?? 0);
        $zipSha256   = (string) ($remoteManifest['zip_sha256'] ?? '');
        $skippedLarge = is_array($remoteManifest['skipped_large'] ?? null) ? $remoteManifest['skipped_large'] : [];
        $zipUpdated = false;

        if ($needZip) {
            $tmpZip = apps_var('relay-backup-' . getmypid() . '.zip');
            @unlink($tmpZip);
            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('cannot create temp zip');
            }
            $zip->addFromString('manifest.txt', implode("\n", $allLines) . "\n");

            $zippedCount = 0;
            $skippedLarge = [];
            $batches = array_chunk($files, 10);
            foreach ($batches as $batch) {
                $reqFiles = array_map(fn($f) => $f['repo'], $batch);
                $snap = relay_call(['action' => 'snapshot', 'files' => $reqFiles]);
                if (empty($snap['ok'])) {
                    throw new RuntimeException('relay snapshot failed: ' . ($snap['error'] ?? 'unknown'));
                }
                foreach (($snap['results'] ?? []) as $res) {
                    $rp = (string) ($res['file'] ?? '');
                    if (!empty($res['ok']) && isset($res['b64'])) {
                        $raw = base64_decode((string) $res['b64'], true);
                        if ($raw !== false) {
                            $zip->addFromString($rp, $raw);
                            $zippedCount++;
                        }
                    } else {
                        $err = (string) ($res['error'] ?? 'unknown');
                        if ($err === 'budget-exhausted') {
                            // Retry single file alone in case batch exceeded 8MB snapshot budget
                            $single = relay_call(['action' => 'snapshot', 'files' => [$rp]]);
                            $sr = $single['results'][0] ?? [];
                            if (!empty($sr['ok']) && isset($sr['b64'])) {
                                $raw = base64_decode((string) $sr['b64'], true);
                                if ($raw !== false) {
                                    $zip->addFromString($rp, $raw);
                                    $zippedCount++;
                                    continue;
                                }
                            }
                            $err = (string) ($sr['error'] ?? $err);
                        }
                        $shaMatch = '';
                        foreach ($batch as $bf) { if ($bf['repo'] === $rp) { $shaMatch = $bf['sha256']; break; } }
                        $skippedLarge[] = ['path' => $rp, 'sha256' => $shaMatch, 'reason' => $err];
                    }
                }
            }
            $zip->close();

            $zipBytesRaw = @file_get_contents($tmpZip);
            @unlink($tmpZip);
            if (!is_string($zipBytesRaw) || strlen($zipBytesRaw) === 0) {
                throw new RuntimeException('generated relay zip is empty');
            }
            $zippedBytes = strlen($zipBytesRaw);
            $zipSha256   = hash('sha256', $zipBytesRaw);

            $putZ = rbb_gh_put_file(
                RBB_ZIP_PATH,
                $zipBytesRaw,
                $zSha ?: null,
                "backup(iran-relay): update live-backups/relay.liliumesorkh.ir.zip ($zippedCount files, $selfHost)",
                $tok
            );
            if ($putZ !== 200 && $putZ !== 201) {
                throw new RuntimeException("bridge zip PUT HTTP $putZ");
            }
            $zipUpdated = true;
        }

        // 3) Write live-manifest.json to bridge repo
        $newManifest = [
            'ok'                  => true,
            'relay_url'           => apps_secret('RELAY_URL') ?: 'https://relay.liliumesorkh.ir/deploy/sync.php',
            'synced_at_utc'       => gmdate('c', $now),
            'synced_at_ts'        => $now,
            'bridge_host'         => $selfHost,
            'standby_takeover'    => !$isPrimary,
            'manifest_sha256'     => $manifestSha,
            'files_total'         => count($files),
            'zip_path'            => RBB_ZIP_PATH,
            'zipped_count'        => $zippedCount,
            'zipped_bytes'        => $zippedBytes,
            'zip_sha256'          => $zipSha256,
            'zip_updated'         => $zipUpdated,
            'skipped_large_count' => count($skippedLarge),
            'skipped_large'       => $skippedLarge,
        ];
        $putM = rbb_gh_put_file(
            RBB_MANIFEST_PATH,
            json_encode($newManifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n",
            $mSha ?: null,
            "backup(iran-relay): sync live-manifest.json (" . count($files) . " files, $selfHost)",
            $tok
        );
        if ($putM !== 200 && $putM !== 201) {
            throw new RuntimeException("bridge manifest PUT HTTP $putM");
        }

        $newManifest['last_probe_ts'] = $now;
        @file_put_contents($statePath, json_encode($newManifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        apps_log('relay-bridge-backup', "ok host=$selfHost total=" . count($files) . " zipped=$zippedCount zip_upd=" . ($zipUpdated ? '1' : '0') . " skip_large=" . count($skippedLarge));
        return $newManifest;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function relay_bridge_backup_tick(): void {
    if (PHP_SAPI !== 'cli') return;
    relay_bridge_backup_run(false);
}
