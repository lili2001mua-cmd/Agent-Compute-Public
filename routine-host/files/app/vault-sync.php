<?php
// Holding vault → this subdomain (GitHub App auto-mint + PAT fallback). Same file in every *-host package.
// Lives in <home>/holding-vault/ or <home>/domains/holding-vault/, outside every domain.
//
// Mode 1 (Zero-PAT GitHub App — preferred):
//   If `gh-app.json` ({"app_id":"...","installation_id":"...","owner":"..."}) and `gh-app.pem` exist in
//   holding-vault/, this sync signs an RS256 JWT, requests a fresh 1-hour installation token (`ghs_...`)
//   whenever < 15 minutes remain, and atomically writes it into `gh-write-host.php` and `gh-read-host.php`
//   (chmod 600) so ALL subdomains (including control-host) stay in sync with zero Personal Access Tokens.
//
// Mode 2 (Fallback PAT):
//   If `gh-app.json` is not present, reads static `gh-read-host.php` / `gh-write-host.php` unchanged.
//
// Never prints or logs any token or private key.
if (!function_exists('hv_b64url')) {
    function hv_b64url(string $s): string {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}

if (!function_exists('hv_app_jwt')) {
    function hv_app_jwt(string $appId, string $pem, ?int $now = null): ?string {
        if (!function_exists('openssl_sign')) return null;
        $now = $now ?? time();
        $hdr = hv_b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $pay = hv_b64url(json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => (string) $appId]));
        $sig = '';
        $key = @openssl_pkey_get_private($pem);
        if (!$key) return null;
        $ok = @openssl_sign("$hdr.$pay", $sig, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) return null;
        return "$hdr.$pay." . hv_b64url($sig);
    }
}

if (!function_exists('hv_app_mint_http')) {
    /** @return array{http:int, token:?string, expires_at:?int, err:?string} */
    function hv_app_mint_http(string $jwt, string $installationId): array {
        $url = 'https://api.github.com/app/installations/' . rawurlencode($installationId) . '/access_tokens';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $jwt,
                'User-Agent: holding-vault-sync/2.0',
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'Content-Type: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $body === false ? curl_error($ch) : null;
        curl_close($ch);
        $j = is_string($body) ? @json_decode($body, true) : null;
        $tok = (is_array($j) && is_string($j['token'] ?? null)) ? trim($j['token']) : null;
        $exp = (is_array($j) && is_string($j['expires_at'] ?? null)) ? (strtotime($j['expires_at']) ?: null) : null;
        return ['http' => $code, 'token' => $tok, 'expires_at' => $exp, 'err' => $err];
    }
}

if (!function_exists('hv_app_refresh_if_needed')) {
    /** Refresh 1-hour GitHub App installation token into holding-vault/gh-{read,write}-host.php when < 15m left. */
    function hv_app_refresh_if_needed(string $dir, ?callable $mintFn = null, ?int $now = null): string {
        $cfgPath = $dir . '/gh-app.json';
        $pemPath = $dir . '/gh-app.pem';
        if (!is_file($cfgPath) || !is_file($pemPath)) return 'pat';

        $now = $now ?? time();
        $cfg = @json_decode((string) @file_get_contents($cfgPath), true);
        if (!is_array($cfg)) return 'app-cfg-bad';
        $appId = trim((string) ($cfg['app_id'] ?? ''));
        $instId = trim((string) ($cfg['installation_id'] ?? ''));
        if ($appId === '' || $instId === '') return 'app-cfg-incomplete';

        $cachePath = $dir . '/.gh-app-cache.json';
        $cache = @json_decode((string) @file_get_contents($cachePath), true);
        $expAt = is_array($cache) ? (int) ($cache['expires_at'] ?? 0) : 0;
        $sameInst = is_array($cache) && (string) ($cache['installation_id'] ?? '') === $instId;
        if ($sameInst && $expAt > ($now + 900) && is_file($dir . '/gh-write-host.php') && is_file($dir . '/gh-read-host.php')) {
            return 'app-cached';
        }

        // Cross-subdomain lock so 5 crons do not mint simultaneously
        $lk = @fopen($dir . '/.gh-app.lock', 'c');
        if ($lk) @flock($lk, LOCK_EX);
        try {
            $cache = @json_decode((string) @file_get_contents($cachePath), true);
            $expAt = is_array($cache) ? (int) ($cache['expires_at'] ?? 0) : 0;
            $sameInst = is_array($cache) && (string) ($cache['installation_id'] ?? '') === $instId;
            if ($sameInst && $expAt > ($now + 900) && is_file($dir . '/gh-write-host.php') && is_file($dir . '/gh-read-host.php')) {
                return 'app-cached';
            }

            $pem = (string) @file_get_contents($pemPath);
            $jwt = hv_app_jwt($appId, $pem, $now);
            if ($jwt === null) return 'app-jwt-fail';

            $mintFn = $mintFn ?? 'hv_app_mint_http';
            $res = $mintFn($jwt, $instId);
            $tok = (string) ($res['token'] ?? '');
            if (($res['http'] ?? 0) !== 201 || !preg_match('/^(ghs_|github_pat_|ghp_)[A-Za-z0-9_]{20,}$/', $tok)) {
                return 'app-mint-http-' . (int) ($res['http'] ?? 0);
            }

            $body = "<?php\n// auto-minted by app/vault-sync.php from GitHub App installation — do not edit manually\nreturn " . var_export($tok, true) . ";\n";
            foreach (['gh-write-host.php', 'gh-read-host.php'] as $fn) {
                $target = $dir . '/' . $fn;
                file_put_contents($target . '.tmp', $body, LOCK_EX);
                @chmod($target . '.tmp', 0600);
                rename($target . '.tmp', $target);
            }
            $meta = [
                'mode' => 'github-app',
                'app_id' => $appId,
                'installation_id' => $instId,
                'owner' => (string) ($cfg['owner'] ?? ''),
                'expires_at' => (int) ($res['expires_at'] ?? ($now + 3600)),
                'updated_at' => $now,
            ];
            file_put_contents($cachePath . '.tmp', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
            @chmod($cachePath . '.tmp', 0600);
            rename($cachePath . '.tmp', $cachePath);
            return 'app-refreshed';
        } finally {
            if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
        }
    }
}

if (!function_exists('hv_sync')) {
    /** @param array<string,string> $map  secret key => vault file name (gh-write-host.php / gh-read-host.php) */
    function hv_sync(string $root, array $map): string {
        if (PHP_SAPI !== 'cli') return 'web';
        $root = realpath($root) ?: $root;
        $dir = null;
        foreach ([dirname($root, 2), dirname($root)] as $base) {
            if (@is_dir($base . '/holding-vault')) { $dir = $base . '/holding-vault'; break; }
        }
        $state = 'ok';
        $mode = 'pat';
        $out = [];
        if ($dir === null) {
            $state = 'vault missing';
        } else {
            $appStatus = hv_app_refresh_if_needed($dir);
            if (strpos($appStatus, 'app-') === 0) $mode = $appStatus;
            foreach ($map as $key => $file) {
                $t = @include $dir . '/' . $file;
                $t = is_string($t) ? trim($t) : '';
                if (!preg_match('/^(github_pat_|ghp_|ghs_)[A-Za-z0-9_]{20,}$/', $t)) { $state = "unreadable $file"; continue; }
                $out[$key] = $t;
            }
        }
        $dst = $root . '/secrets-extra-vault.php';
        if ($out) {
            $body = "<?php\n// written by app/vault-sync.php from the holding vault — do not edit, edit the vault\nreturn " . var_export($out, true) . ";\n";
            if (!is_file($dst) || file_get_contents($dst) !== $body) {
                file_put_contents($dst . '.tmp', $body, LOCK_EX);
                @chmod($dst . '.tmp', 0600);
                rename($dst . '.tmp', $dst);
            }
        }
        @mkdir($root . '/var', 0700, true);
        @file_put_contents($root . '/var/vault.json', json_encode(['state' => $state, 'mode' => $mode, 'keys' => array_keys($out), 'at' => time()]));
        return $state;
    }
}
