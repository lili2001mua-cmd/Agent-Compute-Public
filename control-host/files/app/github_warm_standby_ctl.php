<?php
// github_warm_standby_ctl.php — Secure control-host API & CLI cron bridge for holding-vault/gh-standby.json.
// Allows the primary phone (My-Control-Project) to register/update the warm-standby GitHub token without
// touching DirectAdmin, and automatically triggers 3-way encrypted sync across both Germany hosts
// (hohe1.ir <-> bridge/capsule.hbv1 <-> hohedoc.ir) via ops-host/unified_capsule.php.
//
// Security contract:
//   - Primary-anchor device only (anchor_require_primary) + HMAC-signed control API.
//   - Pending token is encrypted at rest with AES-256-GCM (ai-vault.php) until CLI cron writes
//     <vault>/gh-standby.json (chmod 0600) and deletes the queue file.
//   - Token is NEVER written to plaintext var/ files, logs, or API responses (only last-4 hint).
//   - Enforces Lock 1: standby owner must NEVER equal the active primary GitHub owner.
//   - Live-verifies token against GET https://api.github.com/user before activating in vault.
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/primary_anchor.php';
require_once __DIR__ . '/ai-vault.php';

const GWS_CTL_META_FILE    = 'gh-standby-meta.json';
const GWS_CTL_TRIGGER_FILE = 'gh-standby-trigger.json';
const GWS_CTL_VAULT_ALIAS  = 'gh-standby-save-req';

function gws_ctl_bridge_domain(): string {
    $base = basename((string) (realpath(CTL_ROOT) ?: CTL_ROOT));
    if (preg_match('/^control\.(.+)$/', $base, $m)) {
        return $m[1];
    }
    return 'hohe1.ir';
}

function gws_ctl_token_valid(string $tok): bool {
    $t = trim($tok);
    return (bool) preg_match('/^(github_pat_|ghp_)[A-Za-z0-9_]{20,}$/', $t);
}

/** Verify token live against GitHub /user (never logs token). */
function gws_ctl_verify_token_http(string $token): array {
    $ch = curl_init('https://api.github.com/user');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . trim($token),
            'User-Agent: holding-warm-standby-ctl/1.0',
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = $raw === false ? curl_error($ch) : null;
    curl_close($ch);
    if ($code !== 200 || !is_string($raw)) {
        return ['ok' => false, 'http' => $code, 'login' => '', 'error' => $err ?: ('GitHub HTTP ' . $code)];
    }
    $j = @json_decode($raw, true);
    $login = is_array($j) ? trim((string) ($j['login'] ?? '')) : '';
    if ($login === '') {
        return ['ok' => false, 'http' => $code, 'login' => '', 'error' => 'GitHub response missing login'];
    }
    return ['ok' => true, 'http' => 200, 'login' => $login, 'error' => null];
}

/** Read latest runtime status published by sibling sites.<bridge>/var/state.json. */
function gws_ctl_read_sites_runtime(?string $domainsDirOverride = null): ?array {
    $root = (string) (realpath(CTL_ROOT) ?: CTL_ROOT);
    $parent = $domainsDirOverride ?? dirname($root);
    $bridge = gws_ctl_bridge_domain();
    $cands = array_values(array_unique([
        $parent . '/sites.' . $bridge . '/var/state.json',
        $parent . '/sites.hohe1.ir/var/state.json',
        $parent . '/sites.hohedoc.ir/var/state.json',
    ]));
    foreach ($cands as $p) {
        if (!@is_file($p)) continue;
        $j = @json_decode((string) @file_get_contents($p), true);
        if (is_array($j) && is_array($j['github_warm_standby'] ?? null)) {
            $rt = $j['github_warm_standby'];
            return [
                'ok'                => !empty($rt['ok']),
                'utc'               => (string) ($rt['utc'] ?? ''),
                'host'              => (string) ($rt['host'] ?? ''),
                'owner'             => (string) ($rt['owner'] ?? ''),
                'repos_synced'      => (int) ($rt['repos_synced'] ?? 0),
                'repos_skipped'     => (int) ($rt['repos_skipped'] ?? 0),
                'repos_quarantined' => (int) ($rt['repos_quarantined'] ?? 0),
                'repos_failed'      => (int) ($rt['repos_failed'] ?? 0),
                'skipped_reason'    => (string) ($rt['skipped_reason'] ?? ''),
                'error'             => (string) ($rt['error'] ?? ''),
            ];
        }
    }
    return null;
}

/** Sync non-secret metadata from <vault>/gh-standby.json into var/gh-standby-meta.json (CLI only). */
function gws_ctl_sync_meta(?string $vaultDirOverride = null, array $extra = []): array {
    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    $prev = ctl_json_read(GWS_CTL_META_FILE, []);
    if (!is_array($prev)) $prev = [];

    $meta = [
        'configured'            => false,
        'enabled'               => false,
        'owner'                 => '',
        'auth_mode'             => 'token',
        'token_hint'            => '',
        'interval_sec'          => 43200,
        'min_delay_sec'         => 21600,
        'force_disable_actions' => true,
        'updated_at'            => time(),
        'pending_save'          => @is_file((string) ai_vault_file(ai_vault_dir(), GWS_CTL_VAULT_ALIAS)),
        'last_save_state'       => (string) ($prev['last_save_state'] ?? 'idle'),
        'last_save_error'       => (string) ($prev['last_save_error'] ?? ''),
        'last_save_at'          => (int) ($prev['last_save_at'] ?? 0),
    ];

    if ($vdir !== null && @is_file($vdir . '/gh-standby.json')) {
        $cfg = @json_decode((string) @file_get_contents($vdir . '/gh-standby.json'), true);
        if (is_array($cfg)) {
            $tok = (string) ($cfg['token'] ?? '');
            $meta['configured'] = true;
            $meta['enabled'] = !empty($cfg['enabled']);
            $meta['owner'] = trim((string) ($cfg['owner'] ?? ''));
            $meta['auth_mode'] = trim((string) ($cfg['auth_mode'] ?? 'token')) ?: 'token';
            $meta['token_hint'] = $tok !== '' ? ai_vault_hint($tok) : '';
            $meta['interval_sec'] = (int) ($cfg['interval_sec'] ?? 43200);
            $meta['min_delay_sec'] = (int) ($cfg['min_delay_sec'] ?? 21600);
            $meta['force_disable_actions'] = array_key_exists('force_disable_actions', $cfg) ? (bool) $cfg['force_disable_actions'] : true;
        }
    }

    foreach ($extra as $k => $v) {
        $meta[$k] = $v;
    }
    ctl_json_write(GWS_CTL_META_FILE, $meta);
    return $meta;
}

/** GET api.php?op=github-warm-standby-status — safe status (zero secrets). */
function gws_ctl_status(string $callerDevice, ?string $domainsDirOverride = null): array {
    $meta = ctl_json_read(GWS_CTL_META_FILE, null);
    if (!is_array($meta)) {
        $meta = [
            'configured'            => false,
            'enabled'               => false,
            'owner'                 => '',
            'auth_mode'             => 'token',
            'token_hint'            => '',
            'interval_sec'          => 43200,
            'min_delay_sec'         => 21600,
            'force_disable_actions' => true,
            'updated_at'            => null,
            'pending_save'          => @is_file((string) ai_vault_file(ai_vault_dir(), GWS_CTL_VAULT_ALIAS)),
            'last_save_state'       => 'idle',
            'last_save_error'       => '',
            'last_save_at'          => 0,
        ];
    }
    $bridge = gws_ctl_bridge_domain();
    return [200, [
        'ok'            => true,
        'host'          => 'control.' . $bridge,
        'bridge'        => $bridge,
        'sync_note'     => 'ذخیره روی پلِ فعال (' . $bridge . ') انجام می‌شود و کپسولِ رمزنگاری‌شدهٔ هلدینگ خودکار آن را به هر دو هاستِ آلمان (hohe1.ir و hohedoc.ir) همگام می‌کند.',
        'primary_owner' => ctl_gh_owner(),
        'is_primary'    => anchor_require_primary($callerDevice) === null,
        'config'        => $meta,
        'runtime'       => gws_ctl_read_sites_runtime($domainsDirOverride),
        'trigger_queued' => @is_file(ctl_var(GWS_CTL_TRIGGER_FILE)),
    ]];
}

/** POST api.php?op=github-warm-standby-save — encrypt & queue (or apply) gh-standby.json. */
function gws_ctl_save(
    string $callerDevice,
    array $in,
    ?callable $verifyFn = null,
    ?string $vaultDirOverride = null,
    ?callable $spawnFn = null
): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $owner = trim((string) ($in['owner'] ?? ''));
    if (!hv_owner_valid($owner)) {
        return [400, ['ok' => false, 'error' => 'نامِ کاربریِ اکانتِ پشتیبان معتبر نیست']];
    }
    $primaryOwner = ctl_gh_owner();
    if (strcasecmp($owner, $primaryOwner) === 0) {
        return [400, ['ok' => false, 'error' => 'قفلِ امنیتی ۱: اکانتِ پشتیبانِ گرم نمی‌تواند با اکانتِ اصلی (' . $primaryOwner . ') یکی باشد']];
    }

    $token = trim((string) ($in['token'] ?? ''));
    $existingMeta = ctl_json_read(GWS_CTL_META_FILE, []);
    $hasExisting = is_array($existingMeta) && !empty($existingMeta['configured']);
    if ($token === '' && !$hasExisting) {
        return [400, ['ok' => false, 'error' => 'توکنِ گیت‌هابِ اکانتِ پشتیبان خالی است']];
    }
    if ($token !== '' && !gws_ctl_token_valid($token)) {
        return [400, ['ok' => false, 'error' => 'قالبِ توکن معتبر نیست (باید با github_pat_ یا ghp_ شروع شود)']];
    }

    $enabled = array_key_exists('enabled', $in) ? (bool) $in['enabled'] : true;
    $intervalSec = max(1800, min(86400 * 7, (int) ($in['interval_sec'] ?? 43200)));
    $minDelaySec = max(0, min(86400 * 7, (int) ($in['min_delay_sec'] ?? 21600)));
    $runNow = !empty($in['run_now']);

    // Verify token live right away so typos/wrong accounts are rejected immediately.
    if ($token !== '') {
        $vfn = $verifyFn ?? 'gws_ctl_verify_token_http';
        $v = $vfn($token);
        if (empty($v['ok'])) {
            return [400, ['ok' => false, 'error' => 'اعتبارسنجیِ توکن در گیت‌هاب رد شد: ' . (string) ($v['error'] ?? 'نامعتبر')]];
        }
        $actualLogin = trim((string) ($v['login'] ?? ''));
        if ($actualLogin !== '' && strcasecmp($actualLogin, $owner) !== 0) {
            return [400, [
                'ok'    => false,
                'error' => "این توکن متعلق به اکانتِ {$actualLogin} است، نه {$owner}",
            ]];
        }
    }

    $mk = ai_vault_master_key();
    if ($mk === null) {
        return [503, ['ok' => false, 'error' => 'کلیدِ رمزنگاریِ گاوصندوقِ کنترل آماده نیست']];
    }

    $reqPayload = [
        'owner'                 => $owner,
        'token'                 => $token, // empty means keep existing vault token
        'enabled'               => $enabled,
        'interval_sec'          => $intervalSec,
        'min_delay_sec'         => $minDelaySec,
        'force_disable_actions' => true, // Lock 3: always enforce Actions disabled on warm standby
        'run_now'               => $runNow,
        'device'                => $callerDevice,
        'at'                    => time(),
    ];

    if (!ai_vault_put(ai_vault_dir(), $mk, GWS_CTL_VAULT_ALIAS, $reqPayload)) {
        return [500, ['ok' => false, 'error' => 'ذخیرهٔ رمزنگاری‌شدهٔ درخواست ناموفق بود']];
    }

    // If we can access holding-vault directly (CLI or test override), apply immediately.
    $vdir = $vaultDirOverride ?? (PHP_SAPI === 'cli' ? hv_vault_dir(CTL_ROOT) : null);
    if ($vdir !== null && @is_dir($vdir) && @is_writable($vdir)) {
        $applied = gws_ctl_apply_pending($vdir, $verifyFn, $spawnFn);
        if (!empty($applied['ok'])) {
            ctl_log("gws-ctl save applied owner=$owner dev=$callerDevice");
            return [200, [
                'ok'         => true,
                'state'      => 'applied',
                'host'       => 'control.' . gws_ctl_bridge_domain(),
                'owner'      => $owner,
                'enabled'    => $enabled,
                'token_hint' => $token !== '' ? ai_vault_hint($token) : (string) ($existingMeta['token_hint'] ?? ''),
                'note'       => 'توکن در گاوصندوقِ هاستِ آلمان ذخیره شد و به‌زودی بین هر دو هاستِ آلمان همگام می‌شود.',
            ]];
        }
    }

    // Otherwise CLI cron (tick.php) applies it within <= 5 minutes without web open_basedir issues.
    $hint = $token !== '' ? ai_vault_hint($token) : (string) ($existingMeta['token_hint'] ?? '');
    $meta = is_array($existingMeta) ? $existingMeta : [];
    $meta['pending_save'] = true;
    $meta['owner'] = $owner;
    $meta['enabled'] = $enabled;
    if ($hint !== '') $meta['token_hint'] = $hint;
    $meta['last_save_state'] = 'queued';
    $meta['last_save_error'] = '';
    $meta['last_save_at'] = time();
    ctl_json_write(GWS_CTL_META_FILE, $meta);

    ctl_log("gws-ctl save queued owner=$owner dev=$callerDevice");
    return [200, [
        'ok'         => true,
        'state'      => 'queued',
        'host'       => 'control.' . gws_ctl_bridge_domain(),
        'owner'      => $owner,
        'enabled'    => $enabled,
        'token_hint' => $hint,
        'note'       => 'توکن رمزنگاری و در صفِ گاوصندوق ثبت شد؛ تا ۵ دقیقهٔ آینده روی هاستِ آلمان فعال و بین هر دو هاست همگام می‌شود.',
    ]];
}

/** POST api.php?op=github-warm-standby-trigger — request an immediate warm-standby sync run. */
function gws_ctl_trigger(string $callerDevice): array {
    $deny = anchor_require_primary($callerDevice);
    if ($deny !== null) return [403, ['ok' => false, 'error' => $deny]];

    $meta = ctl_json_read(GWS_CTL_META_FILE, []);
    if (!is_array($meta) || (empty($meta['configured']) && empty($meta['pending_save']))) {
        return [409, ['ok' => false, 'error' => 'اول توکنِ اکانتِ پشتیبان را ذخیره کن']];
    }

    ctl_json_write(GWS_CTL_TRIGGER_FILE, ['device' => $callerDevice, 'at' => time()]);
    ctl_log("gws-ctl trigger queued dev=$callerDevice");
    return [200, [
        'ok'   => true,
        'note' => 'درخواستِ اجرای فوریِ پشتیبانِ گرم ثبت شد؛ کرونِ هاست تا چند دقیقهٔ دیگر اجرا می‌کند.',
    ]];
}

/** Spawn sibling sites.<bridge>/app/tick.php --bg-github-warm-standby --force in background. */
function gws_ctl_spawn_sites_sync(?string $domainsDirOverride = null): bool {
    $root = (string) (realpath(CTL_ROOT) ?: CTL_ROOT);
    $parent = $domainsDirOverride ?? dirname($root);
    $bridge = gws_ctl_bridge_domain();
    $tick = $parent . '/sites.' . $bridge . '/app/tick.php';
    if (!@is_file($tick)) {
        foreach (['hohe1.ir', 'hohedoc.ir'] as $b) {
            $cand = $parent . '/sites.' . $b . '/app/tick.php';
            if (@is_file($cand)) { $tick = $cand; break; }
        }
    }
    if (!@is_file($tick)) return false;
    $php = PHP_BINARY ?: '/usr/local/bin/php';
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($tick) . ' --bg-github-warm-standby --force >/dev/null 2>&1 &';
    @exec($cmd);
    return true;
}

/** Apply encrypted pending save request into <vaultDir>/gh-standby.json (chmod 0600) and delete queue file. */
function gws_ctl_apply_pending(
    string $vaultDir,
    ?callable $verifyFn = null,
    ?callable $spawnFn = null
): array {
    $mk = ai_vault_master_key();
    if ($mk === null) return ['ok' => false, 'error' => 'missing_master_key'];
    $req = ai_vault_get(ai_vault_dir(), $mk, GWS_CTL_VAULT_ALIAS);
    if (!is_array($req)) return ['ok' => true, 'noop' => true];

    $owner = trim((string) ($req['owner'] ?? ''));
    $token = trim((string) ($req['token'] ?? ''));
    $path = rtrim($vaultDir, '/') . '/gh-standby.json';

    if ($token === '' && @is_file($path)) {
        $prev = @json_decode((string) @file_get_contents($path), true);
        if (is_array($prev)) $token = trim((string) ($prev['token'] ?? ''));
    }

    if (!hv_owner_valid($owner) || strcasecmp($owner, ctl_gh_owner()) === 0 || !gws_ctl_token_valid($token)) {
        ai_vault_delete(ai_vault_dir(), GWS_CTL_VAULT_ALIAS);
        gws_ctl_sync_meta($vaultDir, [
            'pending_save'    => false,
            'last_save_state' => 'error',
            'last_save_error' => 'invalid_pending_payload',
            'last_save_at'    => time(),
        ]);
        return ['ok' => false, 'error' => 'invalid_pending_payload'];
    }

    $cfg = [
        'enabled'               => !empty($req['enabled']),
        'owner'                 => $owner,
        'auth_mode'             => 'token',
        'token'                 => $token,
        'interval_sec'          => max(1800, (int) ($req['interval_sec'] ?? 43200)),
        'min_delay_sec'         => max(0, (int) ($req['min_delay_sec'] ?? 21600)),
        'public_repos'          => [],
        'force_disable_actions' => true,
        'updated_utc'           => gmdate('c'),
    ];

    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        gws_ctl_sync_meta($vaultDir, [
            'last_save_state' => 'error',
            'last_save_error' => 'vault_write_failed',
            'last_save_at'    => time(),
        ]);
        return ['ok' => false, 'error' => 'vault_write_failed'];
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'vault_rename_failed'];
    }
    @chmod($path, 0600);

    // Delete encrypted request immediately so the secret lives only in holding-vault.
    ai_vault_delete(ai_vault_dir(), GWS_CTL_VAULT_ALIAS);

    gws_ctl_sync_meta($vaultDir, [
        'pending_save'    => false,
        'last_save_state' => 'applied',
        'last_save_error' => '',
        'last_save_at'    => time(),
    ]);

    if (!empty($req['run_now'])) {
        $sfn = $spawnFn ?? 'gws_ctl_spawn_sites_sync';
        $sfn();
    }

    return ['ok' => true, 'applied' => true, 'owner' => $owner];
}

/** CLI cron hook called from control-host/app/tick.php. */
function gws_ctl_tick(
    ?callable $verifyFn = null,
    ?string $vaultDirOverride = null,
    ?callable $spawnFn = null
): void {
    if (PHP_SAPI !== 'cli' && $vaultDirOverride === null) return;
    $vdir = $vaultDirOverride ?? hv_vault_dir(CTL_ROOT);
    if ($vdir !== null && @is_dir($vdir)) {
        gws_ctl_apply_pending($vdir, $verifyFn, $spawnFn);
        gws_ctl_sync_meta($vdir);
    }
    $trigPath = ctl_var(GWS_CTL_TRIGGER_FILE);
    if (@is_file($trigPath)) {
        @unlink($trigPath);
        $sfn = $spawnFn ?? 'gws_ctl_spawn_sites_sync';
        $sfn();
    }
}
