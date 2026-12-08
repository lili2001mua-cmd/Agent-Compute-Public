<?php
declare(strict_types=1);
/**
 * Independent Cluster Switchover & Failover Console Backend (switch.stylistcrm.ir -> sites.hohedoc.ir/switch-api.php).
 *
 * Completely independent of both NetAfraz (pwa.redlilium.ir) and ArvanCloud VPS (ap1.stylistcrm.ir):
 * even if either host is 100% down, the owner can open switch.stylistcrm.ir, authenticate with a strong
 * dedicated password (stored ONLY as password_hash() in holding-vault/switch-console-auth.php, with
 * 5-attempt/15-min IP brute-force lockout), inspect live dual-host health & DB parity, and trigger:
 *   1) Planned zero-downtime switchover (NetAfraz <-> ArvanCloud)
 *   2) Emergency failover to ArvanCloud when NetAfraz is unreachable
 *   3) Safe reverse-sync switchback from ArvanCloud -> NetAfraz with SHA-256 parity check
 *   4) Manual immediate replication & parity refresh
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/sites.php';
if (is_file(__DIR__ . '/da_provision.php')) {
    require_once __DIR__ . '/da_provision.php';
}
require_once __DIR__ . '/de_mirror_sync.php';
require_once __DIR__ . '/db_parity_audit.php';
require_once __DIR__ . '/stylist_admin_bridge.php';

const SWITCH_CONSOLE_TOKEN_TTL_SEC = 1800; // 30 minutes
const SWITCH_CONSOLE_RL_MAX        = 5;    // max failed password attempts
const SWITCH_CONSOLE_RL_WINDOW_SEC = 900;  // 15-minute lockout window
const SWITCH_CONSOLE_ALLOWED_ORIGINS = [
    'https://switch.stylistcrm.ir',
    'https://stylistcrm.ir',
    'https://www.stylistcrm.ir',
    'https://sites.hohedoc.ir',
];

function switch_console_cors_headers(?array $server = null): array {
    $srv = $server ?? $_SERVER;
    $origin = rtrim(trim((string) ($srv['HTTP_ORIGIN'] ?? '')), '/');
    if ($origin === '' || !in_array($origin, SWITCH_CONSOLE_ALLOWED_ORIGINS, true)) {
        return ['Vary' => 'Origin'];
    }
    return [
        'Access-Control-Allow-Origin'  => $origin,
        'Vary'                         => 'Origin',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
        'Access-Control-Max-Age'       => '600',
    ];
}

function switch_console_client_ip(?array $server = null): string {
    $srv = $server ?? $_SERVER;
    $cf  = trim((string) ($srv['HTTP_CF_CONNECTING_IP'] ?? ''));
    $ar  = trim((string) ($srv['HTTP_AR_REAL_IP'] ?? ''));
    foreach ([$ar, $cf] as $cand) {
        if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP) !== false) {
            return $cand;
        }
    }
    return trim((string) ($srv['REMOTE_ADDR'] ?? '0.0.0.0'));
}

function switch_console_load_auth(?string $overridePath = null): ?array {
    $candidates = [];
    if ($overridePath !== null && $overridePath !== '') {
        $candidates[] = $overridePath;
    } else {
        if (function_exists('da_vault_dir') && da_vault_dir()) {
            $candidates[] = da_vault_dir() . '/switch-console-auth.php';
        }
        if (function_exists('hv_vault_dir') && hv_vault_dir()) {
            $candidates[] = hv_vault_dir() . '/switch-console-auth.php';
        }
        $domainsDir = dirname(DH_ROOT);
        $candidates[] = dirname($domainsDir) . '/holding-vault/switch-console-auth.php';
        $candidates[] = $domainsDir . '/holding-vault/switch-console-auth.php';
        $candidates[] = DH_ROOT . '/holding-vault/switch-console-auth.php';
        foreach (glob($domainsDir . '/*/holding-vault/switch-console-auth.php') ?: [] as $cand) {
            $candidates[] = $cand;
        }
        $candidates[] = dh_var('switch-console-auth.php');
    }
    foreach ($candidates as $p) {
        if (is_file($p)) {
            $cfg = @include $p;
            if (is_array($cfg) && !empty($cfg['password_hash']) && !empty($cfg['session_secret'])) {
                return $cfg;
            }
        }
    }
    return null;
}

function switch_console_rl_check(string $ip, ?string $rlPath = null, ?int $nowTs = null): array {
    $now = $nowTs ?? time();
    $path = $rlPath ?? dh_var('switch-auth-rl.json');
    $data = [];
    if (is_file($path)) {
        $j = @json_decode((string) @file_get_contents($path), true);
        if (is_array($j)) $data = $j;
    }
    $k = hash('sha256', $ip);
    $rec = $data[$k] ?? ['fails' => 0, 'reset_at' => $now + SWITCH_CONSOLE_RL_WINDOW_SEC];
    if (($rec['reset_at'] ?? 0) <= $now) {
        return ['allowed' => true, 'fails' => 0, 'retry_after' => 0];
    }
    $fails = (int) ($rec['fails'] ?? 0);
    if ($fails >= SWITCH_CONSOLE_RL_MAX) {
        return ['allowed' => false, 'fails' => $fails, 'retry_after' => max(1, (int) $rec['reset_at'] - $now)];
    }
    return ['allowed' => true, 'fails' => $fails, 'retry_after' => 0];
}

function switch_console_rl_record(string $ip, bool $success, ?string $rlPath = null, ?int $nowTs = null): void {
    $now = $nowTs ?? time();
    $path = $rlPath ?? dh_var('switch-auth-rl.json');
    $data = [];
    if (is_file($path)) {
        $j = @json_decode((string) @file_get_contents($path), true);
        if (is_array($j)) $data = $j;
    }
    // Prune expired buckets
    foreach ($data as $ek => $ev) {
        if (!is_array($ev) || ($ev['reset_at'] ?? 0) <= $now) {
            unset($data[$ek]);
        }
    }
    $k = hash('sha256', $ip);
    if ($success) {
        unset($data[$k]);
    } else {
        $cur = $data[$k] ?? ['fails' => 0, 'reset_at' => $now + SWITCH_CONSOLE_RL_WINDOW_SEC];
        $cur['fails'] = (int) ($cur['fails'] ?? 0) + 1;
        if (($cur['reset_at'] ?? 0) <= $now) {
            $cur['reset_at'] = $now + SWITCH_CONSOLE_RL_WINDOW_SEC;
        }
        $data[$k] = $cur;
    }
    @mkdir(dirname($path), 0750, true);
    @file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($path, 0600);
}

function switch_console_issue_token(string $ip, string $secret, ?int $nowTs = null): array {
    $now = $nowTs ?? time();
    $exp = $now + SWITCH_CONSOLE_TOKEN_TTL_SEC;
    $payload = [
        'v'   => 1,
        'iph' => substr(hash('sha256', $ip), 0, 16),
        'iat' => $now,
        'exp' => $exp,
        'jti' => bin2hex(random_bytes(8)),
    ];
    $b64 = rtrim(strtr(base64_encode((string) json_encode($payload, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, $secret, true)), '+/', '-_'), '=');
    return ['token' => $b64 . '.' . $sig, 'expires_in' => SWITCH_CONSOLE_TOKEN_TTL_SEC, 'exp' => $exp];
}

function switch_console_verify_token(string $token, string $ip, string $secret, ?int $nowTs = null): array {
    $parts = explode('.', trim($token));
    if (count($parts) !== 2) return ['ok' => false, 'reason' => 'malformed'];
    $wantSig = rtrim(strtr(base64_encode(hash_hmac('sha256', $parts[0], $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($wantSig, $parts[1])) return ['ok' => false, 'reason' => 'bad_signature'];
    $pad = strlen($parts[0]) % 4;
    $raw = base64_decode(strtr($parts[0] . ($pad ? str_repeat('=', 4 - $pad) : ''), '-_', '+/'), true);
    $p   = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($p) || empty($p['exp']) || empty($p['iph'])) return ['ok' => false, 'reason' => 'bad_payload'];
    $now = $nowTs ?? time();
    if ((int) $p['exp'] < $now) return ['ok' => false, 'reason' => 'expired'];
    $curIph = substr(hash('sha256', $ip), 0, 16);
    if (!hash_equals((string) $p['iph'], $curIph)) return ['ok' => false, 'reason' => 'ip_mismatch'];
    return ['ok' => true, 'claims' => $p];
}

function switch_console_audit(string $action, array $detail): void {
    $path = dh_var('cluster-switch-audit.jsonl');
    $line = json_encode([
        'at_utc' => gmdate('c'),
        'action' => $action,
        'detail' => $detail,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
}

function switch_console_recent_audit(int $limit = 15): array {
    $path = dh_var('cluster-switch-audit.jsonl');
    if (!is_file($path)) return [];
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    $slice = array_slice($lines, -$limit);
    $out = [];
    foreach (array_reverse($slice) as $ln) {
        $j = json_decode($ln, true);
        if (is_array($j)) $out[] = $j;
    }
    return $out;
}

function switch_console_probe_host(array $site, string $env, string $baseUrl): array {
    $t0 = microtime(true);
    [$httpCode, , $httpErr] = dh_http('GET', rtrim($baseUrl, '/') . '/version.php', [], null, 8);
    $latencyMs = (int) round((microtime(true) - $t0) * 1000);
    [$bCode, $bJson, $bErr] = dh_post($site, $env, ['action' => 'ping', 'ref' => 'main', 'files' => []]);
    $bridgeOk = ($bCode === 200 && is_array($bJson) && !empty($bJson['ok']));
    return [
        'env'        => $env,
        'url'        => $baseUrl,
        'http_code'  => $httpCode,
        'http_ok'    => ($httpCode >= 200 && $httpCode < 400),
        'http_err'   => $httpErr,
        'latency_ms' => $latencyMs,
        'bridge_ok'  => $bridgeOk,
        'bridge_err' => $bridgeOk ? '' : (string) $bErr,
        'online'     => ($httpCode >= 200 && $httpCode < 400) && $bridgeOk,
    ];
}

function switch_console_call_cluster_op(array $site, string $env, array $extraPayload): array {
    $payload = array_merge([
        'action' => 'migrate',
        'file'   => 'migrations/cluster_ops_14050912.php',
        'ref'    => 'main',
    ], $extraPayload);
    [$code, $j, $err] = dh_post($site, $env, $payload);
    $ok = ($code === 200 && is_array($j) && !empty($j['ok']));
    $parsed = null;
    if ($ok && is_string($j['output'] ?? null)) {
        $parsed = json_decode(trim($j['output']), true);
    }
    return [
        'ok'     => $ok,
        'http'   => $code,
        'error'  => $ok ? '' : (string) ($j['error'] ?? $err ?? 'bridge_error'),
        'parsed' => is_array($parsed) ? $parsed : null,
        'raw'    => $j,
    ];
}

function switch_console_norm_fa(string $s): string {
    $s = trim($s);
    $s = str_replace(["\xD9\x8A", "\xD9\x83", "\xE2\x80\x8C"], ["\xDB\x8C", "\xDA\xA9", ''], $s);
    return $s;
}

function switch_console_fetch_authoritative_cluster(array $site): array {
    $best = null;
    $bestEpoch = -1;
    foreach (['pwa', 'pwa-ir2'] as $env) {
        try {
            $r = switch_console_call_cluster_op($site, $env, ['cluster_op' => 'status']);
            $cfg = is_array($r['parsed']['config'] ?? null) ? $r['parsed']['config'] : null;
            if ($cfg !== null) {
                $ep = (int) ($cfg['switch_epoch'] ?? 1);
                if ($ep > $bestEpoch) {
                    $best = $cfg;
                    $bestEpoch = $ep;
                }
            }
        } catch (Throwable $_) {}
    }
    if (is_array($best)) return $best;
    try {
        $fallback = de_mirror_fetch_cluster_row($site);
        if (is_array($fallback)) return $fallback;
    } catch (Throwable $_) {}
    return [];
}

function switch_console_status(): array {
    $site = stylist_admin_site();
    if (!is_array($site)) return ['ok' => false, 'error' => 'site_not_configured'];

    $cluster = switch_console_fetch_authoritative_cluster($site);
    $primaryUrl = rtrim((string) ($cluster['primary_pwa_url'] ?? 'https://pwa.redlilium.ir'), '/');
    $standbyUrl = rtrim((string) ($cluster['standby_pwa_url'] ?? 'https://ap1.stylistcrm.ir'), '/');
    $activeSlot = (($cluster['active_primary'] ?? 'primary') === 'standby') ? 'standby' : 'primary';

    $probe1 = switch_console_probe_host($site, 'pwa', $primaryUrl);
    $probe2 = switch_console_probe_host($site, 'pwa-ir2', $standbyUrl);

    $parity = db_parity_status_snapshot();
    $mirror = de_mirror_status_snapshot();

    // Live endpoints.json priority check
    [$epCode, $epRaw] = dh_http('GET', 'https://stylistcrm.ir/endpoints.json', [], null, 8);
    $epDoc = ($epCode === 200 && is_string($epRaw)) ? json_decode($epRaw, true) : null;
    $epHosts = is_array($epDoc['hosts'] ?? null) ? $epDoc['hosts'] : [];

    return [
        'ok'             => true,
        'checked_at_utc' => gmdate('c'),
        'active_primary' => $activeSlot,
        'switch_epoch'   => (int) ($cluster['switch_epoch'] ?? 1),
        'last_switch_at' => $cluster['last_switch_at'] ?? null,
        'last_switch_note' => $cluster['last_switch_note'] ?? '',
        'hosts'          => [
            'primary' => array_merge($probe1, [
                'slot'  => 'primary',
                'label' => (string) ($cluster['primary_label'] ?? 'نت‌افراز (سرور اول)'),
                'is_active_primary' => ($activeSlot === 'primary'),
            ]),
            'standby' => array_merge($probe2, [
                'slot'  => 'standby',
                'label' => (string) ($cluster['standby_label'] ?? 'ابرآروان (سرور دوم)'),
                'is_active_primary' => ($activeSlot === 'standby'),
            ]),
        ],
        'parity'         => $parity,
        'mirror'         => $mirror,
        'endpoints_json' => [
            'http'       => $epCode,
            'updated_at' => $epDoc['updated_at'] ?? null,
            'hosts'      => $epHosts,
        ],
        'audit_log'      => switch_console_recent_audit(15),
    ];
}

/**
 * Planned zero-downtime switchover (primary <-> standby) or safe switchback (standby -> primary).
 */
function switch_console_execute_switch(string $mode, string $targetSlot, string $note = ''): array {
    $site = stylist_admin_site();
    if (!is_array($site)) return ['ok' => false, 'error' => 'site_not_configured'];

    $steps = [];
    $cluster = switch_console_fetch_authoritative_cluster($site);
    $curSlot = (($cluster['active_primary'] ?? 'primary') === 'standby') ? 'standby' : 'primary';
    $curEpoch = max(1, (int) ($cluster['switch_epoch'] ?? 1));
    $nextEpoch = $curEpoch + 1;

    $sourceEnv = ($curSlot === 'standby') ? 'pwa-ir2' : 'pwa';
    $targetEnv = ($targetSlot === 'standby') ? 'pwa-ir2' : 'pwa';
    $peerEnv   = ($targetSlot === 'standby') ? 'pwa' : 'pwa-ir2';
    $primaryUrl = rtrim((string) ($cluster['primary_pwa_url'] ?? 'https://pwa.redlilium.ir'), '/');
    $standbyUrl = rtrim((string) ($cluster['standby_pwa_url'] ?? 'https://ap1.stylistcrm.ir'), '/');

    // 1) Verify target host is online before touching anything
    $targetProbe = switch_console_probe_host($site, $targetEnv, $targetSlot === 'standby' ? $standbyUrl : $primaryUrl);
    $steps[] = ['step' => 'probe_target', 'ok' => $targetProbe['online'], 'env' => $targetEnv, 'latency_ms' => $targetProbe['latency_ms']];
    if (!$targetProbe['online']) {
        return ['ok' => false, 'error' => 'target_host_unreachable', 'steps' => $steps];
    }

    // 2) For planned switchover or switchback (non-emergency): fence peer + drain change_log to seq_gap=0
    if ($mode !== 'emergency' && $peerEnv !== $targetEnv) {
        $fence = switch_console_call_cluster_op($site, $peerEnv, [
            'cluster_op' => 'fence_writes',
            'new_epoch'  => $nextEpoch,
            'new_holder' => ($targetSlot === 'standby') ? 'host2' : 'host1',
            'note'       => $note ?: ('switch-console:' . $mode),
        ]);
        $steps[] = ['step' => 'fence_source', 'ok' => $fence['ok'], 'env' => $peerEnv, 'error' => $fence['error']];
        if (!$fence['ok']) {
            return ['ok' => false, 'error' => 'fence_source_failed: ' . $fence['error'], 'steps' => $steps];
        }

        // Drain pending change_log batches until seq_gap == 0 (up to 4 passes)
        $drained = false;
        $lastGap = -1;
        for ($pass = 1; $pass <= 4; $pass++) {
            de_mirror_sync_tick();
            $snap = de_mirror_status_snapshot();
            $lastGap = (int) ($snap['last']['seq_gap'] ?? 0);
            if ($lastGap === 0) {
                $drained = true;
                break;
            }
        }
        $steps[] = ['step' => 'drain_changelog', 'ok' => $drained, 'seq_gap' => $lastGap];
    }

    // 3) Promote target host (bumps AUTO_INCREMENT +100,000, sets active_primary, issues epoch+1)
    $prom = switch_console_call_cluster_op($site, $targetEnv, [
        'cluster_op'  => 'promote_primary',
        'target_slot' => $targetSlot,
        'new_epoch'   => $nextEpoch,
        'note'        => $note ?: ('switch-console:' . $mode),
    ]);
    $steps[] = ['step' => 'promote_target', 'ok' => $prom['ok'], 'env' => $targetEnv, 'epoch' => $nextEpoch, 'error' => $prom['error']];
    if (!$prom['ok']) {
        return ['ok' => false, 'error' => 'promote_target_failed: ' . $prom['error'], 'steps' => $steps];
    }

    // 4) Mirror updated system_cluster_config back to the peer host (exact cluster_config schema)
    $updatedCfg = array_merge($cluster, [
        'active_primary'   => $targetSlot,
        'switch_epoch'     => $nextEpoch,
        'last_switch_note' => $note ?: ('switch-console:' . $mode),
    ]);
    $syncCfg = switch_console_call_cluster_op($site, $peerEnv, [
        'cluster_op'         => 'sync_cluster_config',
        'cluster_config'     => $updatedCfg,
        'suppress_changelog' => true,
    ]);
    $steps[] = ['step' => 'sync_peer_config', 'ok' => $syncCfg['ok'], 'env' => $peerEnv, 'error' => $syncCfg['error'], 'note' => $syncCfg['ok'] ? 'synced' : 'peer_offline_will_catch_up'];

    // 5) Resign & publish https://stylistcrm.ir/endpoints.json immediately
    $epSync = stylist_admin_sync_portal_endpoints(true);
    $steps[] = ['step' => 'resign_endpoints_json', 'ok' => !empty($epSync['synced']), 'detail' => $epSync];

    // 6) Run parity audit when both hosts are reachable
    if ($mode !== 'emergency') {
        $par = db_parity_audit_run(true);
        $steps[] = ['step' => 'verify_parity', 'ok' => !empty($par['all_match']), 'tables' => $par['tables_checked'] ?? null];
    }

    switch_console_audit($mode, [
        'from'   => $curSlot,
        'to'     => $targetSlot,
        'epoch'  => $nextEpoch,
        'note'   => $note,
        'steps'  => $steps,
    ]);

    return [
        'ok'             => true,
        'mode'           => $mode,
        'previous_slot'  => $curSlot,
        'active_primary' => $targetSlot,
        'switch_epoch'   => $nextEpoch,
        'steps'          => $steps,
    ];
}

function switch_console_handle_request(array $req, ?array $server = null): array {
    $ip   = switch_console_client_ip($server);
    $auth = switch_console_load_auth();
    if (!is_array($auth)) {
        return [503, ['ok' => false, 'error' => 'console_not_initialized']];
    }

    $action = trim((string) ($req['action'] ?? ''));

    // 1) Login action (rate-limited)
    if ($action === 'login') {
        $rl = switch_console_rl_check($ip);
        if (!$rl['allowed']) {
            return [429, ['ok' => false, 'error' => 'rate_limited', 'retry_after' => $rl['retry_after']]];
        }
        $pw = (string) ($req['password'] ?? '');
        if ($pw === '' || !password_verify($pw, (string) $auth['password_hash'])) {
            switch_console_rl_record($ip, false);
            return [401, ['ok' => false, 'error' => 'invalid_password']];
        }
        switch_console_rl_record($ip, true);
        $tok = switch_console_issue_token($ip, (string) $auth['session_secret']);
        switch_console_audit('login_ok', ['ip_hash' => substr(hash('sha256', $ip), 0, 12)]);
        return [200, ['ok' => true] + $tok];
    }

    // 2) All other actions require valid Bearer token
    $srv = $server ?? $_SERVER;
    $hdr = trim((string) ($srv['HTTP_AUTHORIZATION'] ?? ($srv['REDIRECT_HTTP_AUTHORIZATION'] ?? '')));
    $bearer = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', $hdr, $m)) {
        $bearer = $m[1];
    }
    $ver = switch_console_verify_token($bearer, $ip, (string) $auth['session_secret']);
    if (empty($ver['ok'])) {
        return [401, ['ok' => false, 'error' => $ver['reason'] ?? 'unauthorized']];
    }

    if ($action === 'status') {
        return [200, switch_console_status()];
    }

    if ($action === 'sync_now') {
        de_mirror_sync_tick();
        $par = db_parity_audit_run(true);
        switch_console_audit('sync_now', ['all_match' => !empty($par['all_match'])]);
        return [200, ['ok' => true, 'parity' => $par, 'status' => switch_console_status()]];
    }

    if ($action === 'switch_planned') {
        $confirm = switch_console_norm_fa((string) ($req['confirm'] ?? ''));
        $target  = (($req['target'] ?? '') === 'standby') ? 'standby' : 'primary';
        if ($confirm !== 'تغییر') {
            return [400, ['ok' => false, 'error' => 'confirm_required', 'expected' => 'تغییر']];
        }
        $res = switch_console_execute_switch('planned', $target, trim((string) ($req['note'] ?? '')));
        return [!empty($res['ok']) ? 200 : 409, $res];
    }

    if ($action === 'failover_emergency') {
        $confirm = switch_console_norm_fa((string) ($req['confirm'] ?? ''));
        if ($confirm !== 'اضطراری') {
            return [400, ['ok' => false, 'error' => 'confirm_required', 'expected' => 'اضطراری']];
        }
        $res = switch_console_execute_switch('emergency', 'standby', trim((string) ($req['note'] ?? 'قطعی اضطراری سرور اول')));
        return [!empty($res['ok']) ? 200 : 409, $res];
    }

    if ($action === 'switchback_to_primary') {
        $confirm = switch_console_norm_fa((string) ($req['confirm'] ?? ''));
        if ($confirm !== 'برگشت') {
            return [400, ['ok' => false, 'error' => 'confirm_required', 'expected' => 'برگشت']];
        }
        $res = switch_console_execute_switch('switchback', 'primary', trim((string) ($req['note'] ?? 'برگشت ایمن به نت‌افراز')));
        return [!empty($res['ok']) ? 200 : 409, $res];
    }

    return [400, ['ok' => false, 'error' => 'unknown_action']];
}

/**
 * Idempotently install thin switch.php + switch-api.php forwarders and a host-scoped .htaccess rule
 * in sibling hohedoc.ir/public_html so parking switch.stylistcrm.ir on hohedoc.ir serves the console
 * at https://switch.stylistcrm.ir/ without affecting hohedoc.ir itself.
 */
function switch_console_ensure_parked_bridge(): void {
    $root = realpath(DH_ROOT) ?: DH_ROOT;
    $pub = dirname($root) . '/hohedoc.ir/public_html';
    $srcHtml = $root . '/public_html/switch.html';
    if (!is_dir($pub) || !is_writable($pub) || !is_file($srcHtml)) {
        return;
    }
    $html = (string) @file_get_contents($srcHtml);
    if ($html === '') {
        return;
    }
    $switchPhp = "<?php\n"
        . "header('Content-Type: text/html; charset=utf-8');\n"
        . "header('Cache-Control: no-store, no-cache, must-revalidate');\n"
        . "header('X-Frame-Options: DENY');\n"
        . "header('X-Content-Type-Options: nosniff');\n"
        . "?>\n" . $html;
    $dest = $pub . '/switch.php';
    if (!is_file($dest) || @file_get_contents($dest) !== $switchPhp) {
        @file_put_contents($dest, $switchPhp, LOCK_EX);
    }
    // Remove unused cross-domain forwarder if previously written
    $oldApi = $pub . '/switch-api.php';
    if (is_file($oldApi)) {
        @unlink($oldApi);
    }
    $htPath = $pub . '/.htaccess';
    $marker = '# SWITCH_STYLISTCRM_BRIDGE_V1';
    $cur = is_file($htPath) ? (string) @file_get_contents($htPath) : '';
    if (strpos($cur, $marker) === false) {
        $block = $marker . "\n"
            . "<IfModule mod_rewrite.c>\n"
            . "RewriteEngine On\n"
            . "RewriteCond %{HTTP_HOST} ^switch\\.stylistcrm\\.ir$ [NC]\n"
            . "RewriteRule ^$ /switch.php [L]\n"
            . "</IfModule>\n"
            . "# /SWITCH_STYLISTCRM_BRIDGE_V1\n\n";
        @file_put_contents($htPath, $block . $cur, LOCK_EX);
    }
}
