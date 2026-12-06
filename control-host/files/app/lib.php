<?php
// Shared helpers for control.hohedoc.ir — the control server of the My-Control-Project app.
// Design: Agent-Project-Backup/Memory-Workflow/idea-orchestrations/holding-control-connection/HANDBOOK.md (v4).
// Secrets (never in git):
//   GitHub token  = W-HOST, read from the holding vault /home/<user>/holding-vault/gh-write-host.php
//                   (outside every domain; handbook github-four-tokens). The web side cannot open that
//                   folder (open_basedir), so the cron copies it into var/gh-token.php (chmod 600).
//   ../secrets.php = const DEVICE_KEYS = ['phone1' => '<base64 32-byte key shown by the app>'];
//                   (an old const GH_TOKEN there still works, but the vault wins when both exist)
// No Claude, Google or Telegram credential is used here. Nothing is ever sent to Claude.
if (is_file(__DIR__ . '/vault-sync.php')) require_once __DIR__ . '/vault-sync.php';
if (!function_exists('hv_vault_dir')) {
    function hv_vault_dir(string $root = ''): ?string {
        $baseRoot = $root !== '' ? (realpath($root) ?: $root) : dirname(__DIR__);
        foreach ([dirname($baseRoot, 2), dirname($baseRoot), $baseRoot] as $base) {
            if (@is_dir($base . '/holding-vault')) return $base . '/holding-vault';
        }
        return null;
    }
}
if (!function_exists('hv_owner')) {
    function hv_owner(string $root = ''): string { return 'lili2001mua-cmd'; }
}
if (!function_exists('hv_repo')) {
    function hv_repo(string $repoName, string $root = ''): string { return hv_owner($root) . '/' . ltrim($repoName, '/'); }
}
if (!function_exists('hv_align_web_owner')) {
    function hv_align_web_owner(string $path, int $mode = 0640): void {
        @chmod($path, $mode);
        if (function_exists('posix_geteuid') && @posix_geteuid() === 0) {
            @chown($path, 'www-data');
            @chgrp($path, 'www-data');
        }
    }
}

const CTL_ROOT = __DIR__ . '/..';
if (!defined('CTL_REPO')) define('CTL_REPO', hv_repo('Agent-Project-Backup', CTL_ROOT));   // dynamic owner from holding-vault/gh-app.json
const CTL_BRANCH = 'main';
const CTL_SKEW = 300;          // seconds a signed request may be old or early
const CTL_CHALLENGE_TTL = 600; // second confirmation must come within 10 minutes (HANDBOOK: command life 10 min)

/** Active GitHub owner (reads holding-vault/gh-app.json -> owner.conf -> var/gh-owner.txt). */
function ctl_gh_owner(): string {
    return hv_owner(CTL_ROOT);
}

/** Active GitHub full repo name (<owner>/<name>). */
function ctl_gh_repo(string $name = 'Agent-Project-Backup'): string {
    return hv_repo($name, CTL_ROOT);
}

/** Path of the holding vault file: two levels above the domain folder (/home/<user>/holding-vault/). */
function ctl_vault_file(): string {
    $vdir = hv_vault_dir(CTL_ROOT);
    if ($vdir !== null) return $vdir . '/gh-write-host.php';
    $root = realpath(CTL_ROOT) ?: CTL_ROOT;
    return dirname($root, 2) . '/holding-vault/gh-write-host.php';
}

/** Cron only: refresh GitHub App token if configured, sync active owner, and copy W-HOST into var/gh-token.php. */
function ctl_vault_sync(): string {
    if (PHP_SAPI !== 'cli') return 'web';
    $varDir = CTL_ROOT . '/var';
    if (!is_dir($varDir)) @mkdir($varDir, 0750, true);
    hv_align_web_owner($varDir, 0750);
    $vdir = hv_vault_dir(CTL_ROOT);
    if ($vdir !== null) {
        hv_app_refresh_if_needed($vdir);
    }
    $owner = hv_owner(CTL_ROOT);
    $ownerDst = ctl_var('gh-owner.txt');
    if (!is_file($ownerDst) || trim((string) @file_get_contents($ownerDst)) !== $owner) {
        file_put_contents($ownerDst . '.tmp', $owner . "\n", LOCK_EX);
        hv_align_web_owner($ownerDst . '.tmp', 0640);
        rename($ownerDst . '.tmp', $ownerDst);
    } else {
        hv_align_web_owner($ownerDst, 0640);
    }
    $f = ctl_vault_file();
    if (!is_readable($f)) return 'vault missing';
    $t = include $f;
    if (!is_string($t) || !preg_match('/^(github_pat_|ghp_|ghs_|v1\.)[A-Za-z0-9_.\-]{20,}$/', trim($t))) return 'vault unreadable';
    $t = trim($t);
    $dst = ctl_var('gh-token.php');
    $body = "<?php return '" . $t . "';\n";
    if (!is_file($dst) || file_get_contents($dst) !== $body) {
        file_put_contents($dst . '.tmp', $body, LOCK_EX);
        hv_align_web_owner($dst . '.tmp', 0640);
        rename($dst . '.tmp', $dst);
        ctl_log('gh token refreshed from vault');
    } else {
        hv_align_web_owner($dst, 0640);
    }
    // Keep web-shared runtime state readable/writable by www-data even when created by root cron
    foreach (['app-door-key.json', 'deployed.json', 'last-tick.json', 'vault.json', 'nonces.json', 'nonces.lock', 'control.log'] as $wf) {
        $p = $varDir . '/' . $wf;
        if (is_file($p)) hv_align_web_owner($p, 0640);
    }
    return 'ok';
}

/** The GitHub token: the vault copy first, then an old const GH_TOKEN in secrets.php. */
function ctl_gh_token(): ?string {
    static $t = null;
    if ($t !== null) return $t ?: null;
    $f = ctl_var('gh-token.php');
    $v = is_file($f) ? include $f : null;
    $t = is_string($v) && $v !== '' ? $v : (defined('GH_TOKEN') ? (string) GH_TOKEN : '');
    return $t ?: null;
}

function ctl_secrets_loaded(): bool {
    $f = CTL_ROOT . '/secrets.php';
    if (is_file($f)) require_once $f;
    return defined('DEVICE_KEYS') && ctl_gh_token() !== null;
}

/**
 * Body of the UNSIGNED api.php?op=ping (app v64): booleans + vault state and age only. The old ping also returned the
 * home folder listing, the vault file names and open_basedir, against its own README («nothing else») — gone.
 */
function ctl_ping_payload(bool $secrets, bool $deviceKeys, bool $ghToken, array $vault, int $now): array {
    return ['ok' => true, 'secrets' => $secrets, 'device_keys' => $deviceKeys, 'gh_token' => $ghToken,
            'vault' => ['state' => (string) ($vault['state'] ?? 'unknown'), 'at' => isset($vault['at']) ? (int) $vault['at'] : null],
            'time' => $now];
}

/**
 * Body of the public public_html/status.php (app v64, same idea as ops-host/status.php): what is deployed and how old
 * the last cron tick and vault sync are. Ages and booleans only — no path, no file name, no key, no token.
 */
function ctl_status_payload(?array $deployed, ?array $lastTick, ?array $vault, bool $secrets, int $now): array {
    $tick = isset($lastTick['at']) ? (int) $lastTick['at'] : 0;
    $vat = isset($vault['at']) ? (int) $vault['at'] : 0;
    return ['ok' => true,
            'deployed' => $deployed ? ['version' => (string) ($deployed['version'] ?? '?'), 'at' => (string) ($deployed['at'] ?? '')] : null,
            'last_tick_age_s' => $tick ? max(0, $now - $tick) : null,
            'vault_state' => $vault ? (string) ($vault['state'] ?? 'unknown') : null,
            'vault_age_s' => $vat ? max(0, $now - $vat) : null,
            'secrets' => $secrets,
            'time' => $now];
}

function ctl_var(string $name): string {
    $dir = CTL_ROOT . '/var';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
        hv_align_web_owner($dir, 0750);
    }
    return $dir . '/' . $name;
}

function ctl_json_read(string $name, $default) {
    $f = ctl_var($name);
    $x = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($x) ? $x : $default;
}

function ctl_json_write(string $name, $data): void {
    $f = ctl_var($name);
    file_put_contents($f . '.tmp', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    hv_align_web_owner($f . '.tmp', 0640);
    rename($f . '.tmp', $f);
}

function ctl_log(string $s): void {
    $f = ctl_var('control.log');
    file_put_contents($f, gmdate('c') . ' ' . $s . "\n", FILE_APPEND | LOCK_EX);
    if (PHP_SAPI === 'cli') hv_align_web_owner($f, 0640);
}

/** GitHub REST call. Returns [code, decoded-json-or-null, raw]. */
function gh(string $method, string $path, $body = null): array {
    $ch = curl_init('https://api.github.com' . $path);
    $h = ['Authorization: Bearer ' . ctl_gh_token(), 'Accept: application/vnd.github+json',
          'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: control-hohedoc'];
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) { $h[] = 'Content-Type: application/json'; $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($raw) ? json_decode($raw, true) : null, is_string($raw) ? $raw : ''];
}

/** Text of a file on main, or null. */
function gh_file(string $path): ?string {
    [$c, $j] = gh('GET', '/repos/' . CTL_REPO . '/contents/' . rawurlencode_path($path) . '?ref=' . CTL_BRANCH);
    return ($c === 200 && isset($j['content'])) ? base64_decode($j['content']) : null;
}

function rawurlencode_path(string $p): string {
    return implode('/', array_map('rawurlencode', explode('/', $p)));
}

const CTL_APP_KEY_PATH = 'Sys.registry/tg-host-read-key.secret';
const CTL_APP_KEY_LABEL = 'my-control-app/v1';

/**
 * Universal app key derived from the holding's private repo door key (same pattern as ops-host bus_keys()).
 * Any phone or tablet running the official release APK signs requests with this derived key and connects
 * immediately without manual per-device registration in secrets.php, while still enforcing HMAC-SHA256 + replay guard.
 */
function ctl_app_key_raw(?string $overrideDoorKey = null): ?string {
    $door = $overrideDoorKey !== null ? trim($overrideDoorKey) : '';
    if ($door === '') {
        $cache = ctl_var('app-door-key.json');
        $c = @json_decode((string) @file_get_contents($cache), true);
        if (is_array($c) && ($c['at'] ?? 0) > time() - 3600 && is_string($c['k'] ?? null)) {
            $door = trim($c['k']);
            if (PHP_SAPI === 'cli') hv_align_web_owner($cache, 0640);
        } else {
            $raw = gh_file(CTL_APP_KEY_PATH);
            if ($raw !== null && strlen(trim($raw)) >= 16) {
                $door = trim($raw);
                @file_put_contents($cache . '.tmp', json_encode(['k' => $door, 'at' => time()]), LOCK_EX);
                hv_align_web_owner($cache . '.tmp', 0640);
                @rename($cache . '.tmp', $cache);
            } elseif (is_array($c) && is_string($c['k'] ?? null)) {
                $door = trim($c['k']);
            }
        }
    }
    if (strlen($door) < 16) return null;
    return hash_hmac('sha256', CTL_APP_KEY_LABEL, $door, true);
}

/** Verify a signed request. Signature = hex HMAC-SHA256(key, "op\nts\nnonce\nsha256(body)"). */
function ctl_auth(string $op, string $body, ?string $overrideDoorKey = null): ?string {
    $dev = (string) ($_SERVER['HTTP_X_HC_DEVICE'] ?? '');
    $ts = (int) ($_SERVER['HTTP_X_HC_TS'] ?? 0);
    $nonce = (string) ($_SERVER['HTTP_X_HC_NONCE'] ?? '');
    $sig = (string) ($_SERVER['HTTP_X_HC_SIG'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $dev) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce)) {
        return 'bad device or nonce';
    }
    if (abs(time() - $ts) > CTL_SKEW) return 'clock skew';
    $payload = $op . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    $sigLower = strtolower($sig);

    $matched = false;
    $keys = defined('DEVICE_KEYS') && is_array(DEVICE_KEYS) ? DEVICE_KEYS : [];
    if (isset($keys[$dev])) {
        $key = base64_decode((string) $keys[$dev], true);
        if ($key !== false && strlen($key) >= 32 && hash_equals(hash_hmac('sha256', $payload, $key), $sigLower)) {
            $matched = true;
        }
    }
    if (!$matched) {
        $appKey = ctl_app_key_raw($overrideDoorKey);
        if ($appKey !== null && hash_equals(hash_hmac('sha256', $payload, $appKey), $sigLower)) {
            $matched = true;
        }
    }
    if (!$matched) {
        return isset($keys[$dev]) ? 'bad signature' : 'bad device or nonce';
    }
    // replay guard: each nonce once within the skew window
    $lock = fopen(ctl_var('nonces.lock'), 'c'); flock($lock, LOCK_EX);
    $seen = ctl_json_read('nonces.json', []);
    foreach ($seen as $n => $t) if ($t < time() - 2 * CTL_SKEW) unset($seen[$n]);
    if (isset($seen[$dev . ':' . $nonce])) { flock($lock, LOCK_UN); return 'replay'; }
    $seen[$dev . ':' . $nonce] = time();
    ctl_json_write('nonces.json', $seen);
    flock($lock, LOCK_UN);
    return null;
}
