<?php
// Cafe Bazaar Pishkhan v1 API publisher for sites-host (runs on both hohe1.ir and hohedoc.ir bridges).
// Reads `cafebazaar-pishkhan.secret` ONLY from local holding-vault/ (chmod 0600); never logs or returns secrets.
// Only downloads APK/ZIP from allowlisted holding hosts (apps.hohe1.ir, apps.hohedoc.ir, pwa.redlilium.ir,
// pwa-de.hohedoc.ir, stylistcrm.ir) over HTTPS.

const BAZAAR_API_BASE_DEFAULT = 'https://api.pishkhan.cafebazaar.ir/v1';
const BAZAAR_ALLOWED_DL_HOSTS = [
    'apps.hohe1.ir'         => 1,
    'apps.hohedoc.ir'       => 1,
    'relay.liliumesorkh.ir' => 1,
    'pwa.redlilium.ir'      => 1,
    'pwa-de.hohedoc.ir'     => 1,
    'stylistcrm.ir'         => 1,
];

/** Locate and read holding-vault/cafebazaar-pishkhan.secret without ever leaking its value. */
function bazaar_load_secret(?string $overridePath = null): array {
    $envVal = trim((string) getenv('CAFEBAZAAR_PISHKHAN_API_SECRET'));
    if ($envVal !== '') {
        return ['ok' => true, 'secret' => $envVal, 'source' => 'env'];
    }
    $cands = [];
    if ($overridePath !== null && trim($overridePath) !== '') {
        $cands[] = trim($overridePath);
    }
    if (function_exists('da_vault_dir') && da_vault_dir()) {
        $cands[] = rtrim((string) da_vault_dir(), '/') . '/cafebazaar-pishkhan.secret';
    }
    if (function_exists('hv_vault_dir') && hv_vault_dir()) {
        $cands[] = rtrim((string) hv_vault_dir(), '/') . '/cafebazaar-pishkhan.secret';
    }
    if (defined('DH_ROOT')) {
        $cands[] = rtrim((string) DH_ROOT, '/') . '/holding-vault/cafebazaar-pishkhan.secret';
        $cands[] = dirname(DH_ROOT) . '/holding-vault/cafebazaar-pishkhan.secret';
        $cands[] = dirname(DH_ROOT, 2) . '/holding-vault/cafebazaar-pishkhan.secret';
        $domainsDir = dirname(DH_ROOT);
        foreach (glob($domainsDir . '/*/holding-vault/cafebazaar-pishkhan.secret') ?: [] as $p) {
            $cands[] = $p;
        }
    }
    $cands[] = '/home/hohedoc1/domains/pwa-de.hohedoc.ir/holding-vault/cafebazaar-pishkhan.secret';
    $cands[] = '/home/redliliu/domains/pwa.redlilium.ir/holding-vault/cafebazaar-pishkhan.secret';

    $seen = [];
    foreach ($cands as $path) {
        if (isset($seen[$path])) continue;
        $seen[$path] = 1;
        if (@is_file($path) && @is_readable($path)) {
            $val = trim((string) @file_get_contents($path));
            if ($val !== '') {
                return ['ok' => true, 'secret' => $val, 'source' => basename(dirname($path)) . '/cafebazaar-pishkhan.secret'];
            }
        }
    }
    return ['ok' => false, 'error' => 'cafebazaar-pishkhan.secret not found in holding-vault'];
}

/** Validate that the download URL is HTTPS and on an allowlisted holding host (anti-SSRF). */
function bazaar_download_url_allowed(string $url): bool {
    $u = @parse_url(trim($url));
    if (!is_array($u)) return false;
    if (strtolower((string) ($u['scheme'] ?? '')) !== 'https') return false;
    $host = strtolower((string) ($u['host'] ?? ''));
    return $host !== '' && isset(BAZAAR_ALLOWED_DL_HOSTS[$host]);
}

/** Low-level Cafe Bazaar Pishkhan REST API v1 request helper. */
function bazaar_api_call(
    string $secret,
    string $method,
    string $endpoint,
    ?array $jsonBody = null,
    ?array $multipartFields = null,
    int $timeout = 180,
    ?string $baseUrl = null
): array {
    $base = rtrim($baseUrl ?: (string) (getenv('CAFEBAZAAR_API_BASE') ?: BAZAAR_API_BASE_DEFAULT), '/');
    $url = $base . '/' . ltrim($endpoint, '/');
    $headers = [
        'CAFEBAZAAR-PISHKHAN-API-SECRET: ' . $secret,
        'Accept: application/json',
        'User-Agent: StylistCRM-SitesHost-Bazaar/1.0',
    ];

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ];
    if ($jsonBody !== null) {
        $payload = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json; charset=utf-8';
        $opts[CURLOPT_POSTFIELDS] = $payload;
    } elseif ($multipartFields !== null) {
        $opts[CURLOPT_POSTFIELDS] = $multipartFields;
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['http' => 0, 'data' => [], 'error' => $err ?: 'curl_failed'];
    }
    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        $decoded = ['raw' => substr((string) $raw, 0, 400)];
    }
    return ['http' => $code, 'data' => $decoded, 'error' => ''];
}

/** Download an APK (or ZIP containing a single APK) from an allowlisted URL into a temp directory. */
function bazaar_fetch_apk_file(string $url, string $tmpDir): array {
    if (!bazaar_download_url_allowed($url)) {
        return ['ok' => false, 'error' => 'apk_url host not in allowlist'];
    }
    $dlPath = $tmpDir . '/download.bin';
    $fp = @fopen($dlPath, 'wb');
    if (!$fp) {
        return ['ok' => false, 'error' => 'cannot create temp file'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_USERAGENT      => 'StylistCRM-SitesHost-Bazaar/1.0',
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if (!$ok || $code !== 200 || !is_file($dlPath) || filesize($dlPath) < 1024) {
        return ['ok' => false, 'error' => "download failed (http=$code" . ($err ? ", $err" : '') . ')'];
    }

    // Check if downloaded file is a ZIP archive wrapping an .apk (app-release.sh drive format)
    $magic = (string) @file_get_contents($dlPath, false, null, 0, 4);
    if ($magic === "PK\x03\x04" && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($dlPath) === true) {
            $hasManifest = ($zip->locateName('AndroidManifest.xml') !== false);
            if (!$hasManifest) {
                // Wrapper ZIP containing a .apk file
                $apkEntry = null;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (preg_match('/\.apk$/i', $name) && strpos($name, '..') === false) {
                        $apkEntry = $name;
                        break;
                    }
                }
                if ($apkEntry === null) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'zip contains no .apk file'];
                }
                $outApk = $tmpDir . '/' . basename($apkEntry);
                $stream = $zip->getStream($apkEntry);
                if (!$stream) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'cannot extract .apk from zip'];
                }
                $outFp = fopen($outApk, 'wb');
                stream_copy_to_stream($stream, $outFp);
                fclose($outFp);
                fclose($stream);
                $zip->close();
                @unlink($dlPath);
                return [
                    'ok'         => true,
                    'apk_path'   => $outApk,
                    'apk_name'   => basename($outApk),
                    'size_bytes' => (int) filesize($outApk),
                    'sha256'     => hash_file('sha256', $outApk),
                    'unwrapped'  => true,
                ];
            }
            $zip->close();
        }
    }

    $outApk = $tmpDir . '/Stylist.apk';
    @rename($dlPath, $outApk);
    return [
        'ok'         => true,
        'apk_path'   => $outApk,
        'apk_name'   => basename($outApk),
        'size_bytes' => (int) filesize($outApk),
        'sha256'     => hash_file('sha256', $outApk),
        'unwrapped'  => false,
    ];
}

/** Read-only status check against Cafe Bazaar Pishkhan API v1 (uncommitted + last committed). */
function bazaar_status_snapshot(?string $baseUrl = null): array {
    $sec = bazaar_load_secret();
    if (empty($sec['ok'])) {
        return [500, ['ok' => false, 'error' => $sec['error']]];
    }
    $u = bazaar_api_call($sec['secret'], 'GET', '/apps/releases/last-uncommitted/', null, null, 60, $baseUrl);
    $c = bazaar_api_call($sec['secret'], 'GET', '/apps/releases/last-committed/', null, null, 60, $baseUrl);
    $ok = ($u['http'] > 0 && $u['http'] < 500) || ($c['http'] > 0 && $c['http'] < 500);
    return [$ok ? 200 : 502, [
        'ok'             => $ok,
        'secret_source'  => $sec['source'],
        'uncommitted'    => ['http' => $u['http'], 'data' => $u['data'], 'error' => $u['error']],
        'last_committed' => ['http' => $c['http'], 'data' => $c['data'], 'error' => $c['error']],
    ]];
}

/**
 * Full Cafe Bazaar Pishkhan v1 publish flow executed on the host bridge:
 *   1. Download APK (or ZIP wrapping APK) from allowlisted holding URL & verify optional sha256.
 *   2. GET /apps/releases/last-uncommitted/
 *   3. POST /apps/releases/ (if no uncommitted release)
 *   4. POST /apps/releases/upload/ (multipart apk + architecture)
 *   5. POST /apps/releases/commit/ (auto_publish, staged_rollout_percentage, changelog_fa/en, developer_note)
 */
function bazaar_publish_release(array $req, ?string $baseUrl = null): array {
    $apkUrl = trim((string) ($req['apk_url'] ?? ''));
    if ($apkUrl === '') {
        return [400, ['ok' => false, 'error' => 'apk_url required']];
    }
    if (!bazaar_download_url_allowed($apkUrl)) {
        return [400, ['ok' => false, 'error' => 'apk_url host not allowed']];
    }
    $arch = trim((string) ($req['architecture'] ?? 'all'));
    if (!in_array($arch, ['all', 'arm64-v8a', 'armeabi-v7a'], true)) {
        return [400, ['ok' => false, 'error' => 'invalid architecture']];
    }
    $rollout = (int) ($req['rollout'] ?? 100);
    if ($rollout < 1 || $rollout > 100) {
        return [400, ['ok' => false, 'error' => 'rollout must be 1..100']];
    }
    $autoPublish = array_key_exists('auto_publish', $req) ? (bool) $req['auto_publish'] : true;
    $dryRun = !empty($req['dry_run']);
    $expectedSha = strtolower(trim((string) ($req['apk_sha256'] ?? '')));
    $changelogFa = trim((string) ($req['changelog_fa'] ?? ''));
    $changelogEn = trim((string) ($req['changelog_en'] ?? ''));
    $devNote = trim((string) ($req['developer_note'] ?? ''));

    $sec = bazaar_load_secret();
    if (empty($sec['ok'])) {
        return [500, ['ok' => false, 'error' => $sec['error']]];
    }

    $tmpDir = rtrim(sys_get_temp_dir(), '/') . '/bazaar-' . bin2hex(random_bytes(8));
    if (!@mkdir($tmpDir, 0700, true)) {
        return [500, ['ok' => false, 'error' => 'cannot create temp dir']];
    }

    try {
        $dl = bazaar_fetch_apk_file($apkUrl, $tmpDir);
        if (empty($dl['ok'])) {
            return [400, ['ok' => false, 'error' => $dl['error']]];
        }
        if ($expectedSha !== '' && strtolower((string) $dl['sha256']) !== $expectedSha) {
            return [400, [
                'ok'       => false,
                'error'    => 'apk_sha256 mismatch',
                'expected' => $expectedSha,
                'actual'   => $dl['sha256'],
            ]];
        }

        // 1. Check uncommitted release
        $chk = bazaar_api_call($sec['secret'], 'GET', '/apps/releases/last-uncommitted/', null, null, 60, $baseUrl);
        if ($chk['http'] === 0) {
            return [502, ['ok' => false, 'error' => 'bazaar api unreachable: ' . $chk['error']]];
        }
        $hasUncommitted = ($chk['http'] >= 200 && $chk['http'] < 300 && (($chk['data']['type'] ?? '') !== 'not-exists'));
        if ($chk['http'] >= 400 && $chk['http'] !== 404) {
            return [502, ['ok' => false, 'step' => 'check', 'http' => $chk['http'], 'data' => $chk['data']]];
        }

        if ($dryRun) {
            return [200, [
                'ok'                      => true,
                'dry_run'                 => true,
                'apk_name'                => $dl['apk_name'],
                'size_bytes'              => $dl['size_bytes'],
                'sha256'                  => $dl['sha256'],
                'unwrapped_from_zip'      => $dl['unwrapped'],
                'architecture'            => $arch,
                'has_uncommitted_release' => $hasUncommitted,
                'uncommitted_info'        => $chk['data'],
            ]];
        }

        // 2. Create release if none uncommitted
        $createdNew = false;
        if (!$hasUncommitted) {
            $cr = bazaar_api_call($sec['secret'], 'POST', '/apps/releases/', [], null, 60, $baseUrl);
            if ($cr['http'] < 200 || $cr['http'] >= 300) {
                return [502, ['ok' => false, 'step' => 'create', 'http' => $cr['http'], 'data' => $cr['data']]];
            }
            $createdNew = true;
        }

        // 3. Upload APK
        $cfile = new CURLFile($dl['apk_path'], 'application/vnd.android.package-archive', $dl['apk_name']);
        $up = bazaar_api_call(
            $sec['secret'],
            'POST',
            '/apps/releases/upload/',
            null,
            ['architecture' => $arch, 'apk' => $cfile],
            300,
            $baseUrl
        );
        if ($up['http'] < 200 || $up['http'] >= 300 || (isset($up['data']['type']) && $up['data']['type'] !== 'success')) {
            return [502, ['ok' => false, 'step' => 'upload', 'http' => $up['http'], 'data' => $up['data']]];
        }

        // 4. Commit release
        $commitPayload = [
            'auto_publish'              => $autoPublish,
            'staged_rollout_percentage' => $rollout,
        ];
        if ($changelogFa !== '') $commitPayload['changelog_fa'] = $changelogFa;
        if ($changelogEn !== '') $commitPayload['changelog_en'] = $changelogEn;
        if ($devNote !== '') $commitPayload['developer_note'] = $devNote;

        $cm = bazaar_api_call($sec['secret'], 'POST', '/apps/releases/commit/', $commitPayload, null, 120, $baseUrl);
        if ($cm['http'] < 200 || $cm['http'] >= 300 || (isset($cm['data']['type']) && $cm['data']['type'] !== 'success')) {
            return [502, ['ok' => false, 'step' => 'commit', 'http' => $cm['http'], 'data' => $cm['data']]];
        }

        return [200, [
            'ok'                  => true,
            'created_new_release' => $createdNew,
            'apk_name'            => $dl['apk_name'],
            'size_bytes'          => $dl['size_bytes'],
            'sha256'              => $dl['sha256'],
            'unwrapped_from_zip'  => $dl['unwrapped'],
            'architecture'        => $arch,
            'upload_http'         => $up['http'],
            'upload_response'     => $up['data'],
            'commit_http'         => $cm['http'],
            'commit_response'     => $cm['data'],
        ]];
    } finally {
        foreach (glob($tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
}
