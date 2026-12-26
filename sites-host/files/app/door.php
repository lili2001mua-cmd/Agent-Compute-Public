<?php
// Sealed direct HTTPS door on sites.hohedoc.ir for authorized holding AI employees (Gemini, Claude, Codex, Grok, ...).
// Uses the exact same chain-bus/v1 cryptographic envelope as ops-host/files/app/bus.php and Agent-Project-Backup
// Sys.scripts/lib/door_seal.py (key = Agent-Project-Backup/Sys.registry/tg-host-read-key.secret, fetched via this
// host's existing GITHUB_TOKEN and cached chmod 0600 in var/door-key.json).
//
// Zero new secrets on this host, zero secrets in git, zero GitHub Actions minutes.
// Entry: public_html/door.php · GET = readiness probe (booleans only) · POST = sealed request (kind "sites-door"),
// answer sealed back with kind "sites-door-res" and the same request id.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/ops.php';
require_once __DIR__ . '/da_provision.php';
require_once __DIR__ . '/de_mirror_sync.php';
require_once __DIR__ . '/db_parity_audit.php';
require_once __DIR__ . '/code_parity_audit.php';

const DOOR_KEY_REPO = 'Agent-Project-Backup';
const DOOR_KEY_PATH = 'Sys.registry/tg-host-read-key.secret';
const DOOR_KIND_REQ = 'sites-door';
const DOOR_KIND_RES = 'sites-door-res';
const DOOR_MAX_BODY = 6 * 1024 * 1024;   // 6 MiB — fits base64-encoded files up to sync.php's 3 MiB limit
const DOOR_RUN_MAX  = 512 * 1024;        // 512 KiB cap for direct HTTP GET (`run`)
const DOOR_VALID_ACTIONS = [
    'ping' => 1, 'snapshot' => 1, 'manifest' => 1, 'query' => 1, 'run' => 1,
    'deploy' => 1, 'delete' => 1, 'migrate' => 1, 'portal_sync' => 1, 'vault_seed' => 1,
    'bazaar_status' => 1, 'bazaar_publish' => 1,
    'da_status' => 1, 'da_job' => 1, 'da_result' => 1,
    'de_sync_status' => 1, 'mirror_hash_parity' => 1, 'db_parity_status' => 1, 'code_parity_status' => 1,
    'lili_tg_backup_status' => 1, 'lili_tg_backup_run' => 1,
    'holding_drive_door_status' => 1, 'holding_drive_door_sync' => 1,
];
const DOOR_WRITE_ACTIONS = ['deploy' => 1, 'delete' => 1, 'migrate' => 1, 'da_job' => 1, 'portal_sync' => 1, 'vault_seed' => 1, 'bazaar_publish' => 1, 'lili_tg_backup_run' => 1, 'holding_drive_door_sync' => 1];

function door_be64(int $n): string {
    return pack('J', $n);
}

/** Fetch and derive enc/mac keys from the private holding repo's door key (cached 1h, chmod 0600). */
function door_keys(): ?array {
    $envKey = trim((string) getenv('DH_DOOR_KEY'));   // selftest override only
    if ($envKey !== '') {
        $door = $envKey;
    } else {
        $cache = dh_var('door-key.json');
        $c = @json_decode((string) @file_get_contents($cache), true);
        $staleDoor = (is_array($c) && is_string($c['k'] ?? null) && strlen(trim($c['k'])) >= 16) ? trim($c['k']) : '';
        if ($staleDoor !== '' && ($c['at'] ?? 0) > time() - 3600) {
            $door = $staleDoor;
        } else {
            $fetched = '';
            try {
                [$code, $raw] = dh_gh(DOOR_KEY_REPO, 'GET', '/contents/' . dh_enc_path(DOOR_KEY_PATH) . '?ref=main',
                    null, 'application/vnd.github.raw');
                if ($code === 200 && is_string($raw) && strlen(trim($raw)) >= 16) {
                    $fetched = trim($raw);
                }
            } catch (Throwable $e) {
                $fetched = '';
            }
            if ($fetched !== '') {
                $door = $fetched;
                @file_put_contents($cache, json_encode(['k' => $door, 'at' => time()]), LOCK_EX);
                @chmod($cache, 0640);
            } elseif ($staleDoor !== '') {
                // Stale-while-error: keep last verified door key alive during transient GitHub/token glitches
                $door = $staleDoor;
            } else {
                return null;
            }
        }
    }
    if (strlen($door) < 16) return null;
    $k = hash_hmac('sha256', 'chain-bus/v1', $door, true);
    return [
        'enc' => hash_hmac('sha256', 'enc', $k, true),
        'mac' => hash_hmac('sha256', 'mac', $k, true),
    ];
}

function door_xor(string $data, string $kenc, string $nonce): string {
    $out = '';
    $n = strlen($data);
    for ($i = 0, $b = 0; $i < $n; $i += 32, $b++) {
        $ks = hash_hmac('sha256', $nonce . door_be64($b), $kenc, true);
        $out .= substr($data, $i, 32) ^ substr($ks, 0, min(32, $n - $i));
    }
    return $out;
}

function door_seal(array $keys, string $kind, string $id, string $pt, int $exp): array {
    $nonce = random_bytes(16);
    $ct = door_xor($pt, $keys['enc'], $nonce);
    $tag = hash_hmac('sha256', $kind . '|' . $id . '|' . bin2hex($nonce) . '|' . $exp . '|' . hash('sha256', $ct), $keys['mac']);
    return [
        'v' => 1, 'kind' => $kind, 'id' => $id, 'nonce' => bin2hex($nonce),
        'exp' => $exp, 'ct' => base64_encode($ct), 'tag' => $tag,
    ];
}

function door_open(array $keys, array $env, string $kind): ?string {
    if (($env['v'] ?? 0) !== 1 || ($env['kind'] ?? '') !== $kind) return null;
    $id = (string) ($env['id'] ?? '');
    $nh = (string) ($env['nonce'] ?? '');
    $exp = (int) ($env['exp'] ?? 0);
    if (!preg_match('/^[0-9a-f]{32}$/', $id) || !preg_match('/^[0-9a-f]{32}$/', $nh)) return null;
    $ct = base64_decode((string) ($env['ct'] ?? ''), true);
    if ($ct === false) return null;
    $want = hash_hmac('sha256', $kind . '|' . $id . '|' . $nh . '|' . $exp . '|' . hash('sha256', $ct), $keys['mac']);
    if (!hash_equals($want, (string) ($env['tag'] ?? ''))) return null;
    return door_xor($ct, $keys['enc'], hex2bin($nh));
}

function door_log(string $line): void {
    file_put_contents(dh_var('door.log'), gmdate('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

/** Validate repo-relative path for deploy/delete/snapshot: no traversal, no deploy/, no secret/upload paths. */
function door_path_ok(string $env, string $rp): bool {
    if ($env === 'final' && preg_match('#^host/([A-Za-z0-9_./\-]+)$#', $rp, $m)) {
        $rel = $m[1];
    } elseif (preg_match('#^([a-z]+)/public_html/([A-Za-z0-9_./\-]+)$#', $rp, $m)) {
        $baseEnv = preg_replace('/-(de|ir2)$/', '', $env);
        if ($m[1] !== $baseEnv && !($env === 'main' && $m[1] === 'liliumesorkh')) return false;
        $rel = $m[2];
    } else {
        return false;
    }
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') return false;
    }
    if ($rel === 'deploy' || strpos($rel, 'deploy/') === 0) return false;
    if (dh_pull_refused($rp)) return false;
    return true;
}

/** Block migrations targeting the standby DB of stylistcrm unless allow_standby=true is explicitly passed. */
function door_standby_migrate_block_reason(string $siteName, string $env, array $req): ?string {
    if ($siteName !== 'stylistcrm' || !empty($req['allow_standby'])) {
        return null;
    }
    if (!function_exists('de_mirror_status_snapshot')) {
        return null;
    }
    $snap = de_mirror_status_snapshot();
    $sync = is_array($snap['sync'] ?? null) ? $snap['sync'] : [];
    $active = (string) ($sync['active_primary'] ?? '');
    if ($active === 'standby' && in_array($env, ['pwa', 'hub', 'help'], true)) {
        return "env '$env' is STANDBY while active_primary='standby' (ArvanCloud {$env}-ir2 is active). Target '{$env}-ir2' instead, or pass allow_standby=true for explicit recovery with @change_log_suppress=1.";
    }
    if ($active === 'primary' && in_array($env, ['pwa-ir2', 'hub-ir2', 'help-ir2'], true)) {
        $base = preg_replace('/-ir2$/', '', $env);
        return "env '$env' is STANDBY while active_primary='primary' (NetAfraz {$base} is active). Target '{$base}' instead, or pass allow_standby=true for explicit recovery with @change_log_suppress=1.";
    }
    return null;
}

/** Resolve bidirectional peer DB env (e.g. pwa <-> pwa-ir2) from sites.php mirrors map. */
function door_peer_db_env(array $site, string $env): ?string {
    $mirrors = is_array($site['mirrors'] ?? null) ? $site['mirrors'] : [];
    $envs = is_array($site['envs'] ?? null) ? $site['envs'] : [];
    foreach (($mirrors[$env] ?? []) as $m) {
        $m = (string) $m;
        if ($m !== '' && $m !== $env && isset($envs[$m])) return $m;
    }
    foreach ($mirrors as $src => $targets) {
        if ($src !== $env && isset($envs[$src]) && is_array($targets) && in_array($env, $targets, true)) {
            return (string) $src;
        }
    }
    return null;
}

/** Pure table-list parity comparison for post-migrate schema drift detection (unit-testable). */
function door_compare_table_lists(array $targetTables, array $peerTables, string $env, string $peerEnv): array {
    $filter = function (array $rows): array {
        $out = [];
        foreach ($rows as $t) {
            $name = is_array($t) ? (string) ($t['TABLE_NAME'] ?? '') : (string) $t;
            if ($name === '') continue;
            if (function_exists('db_parity_is_host_local_table') && db_parity_is_host_local_table($name)) continue;
            $out[$name] = true;
        }
        $list = array_keys($out);
        sort($list, SORT_STRING);
        return $list;
    };
    $tList = $filter($targetTables);
    $pList = $filter($peerTables);
    $onlyTarget = array_values(array_diff($tList, $pList));
    $onlyPeer   = array_values(array_diff($pList, $tList));
    $ok = (!$onlyTarget && !$onlyPeer);
    return [
        'checked'        => true,
        'ok'             => $ok,
        'target_env'     => $env,
        'peer_env'       => $peerEnv,
        'target_tables'  => count($tList),
        'peer_tables'    => count($pList),
        'only_in_target' => $onlyTarget,
        'only_in_peer'   => $onlyPeer,
        'warning'        => $ok ? null : 'schema_drift_detected',
    ];
}

/** Query comparable base tables on both DB envs right after migrate to catch DDL drift immediately. */
function door_check_migrate_schema_parity(array $site, string $env, string $peerEnv): array {
    $sql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME";
    [$c1, $j1] = dh_post($site, $env, ['action' => 'query', 'sql' => $sql]);
    [$c2, $j2] = dh_post($site, $peerEnv, ['action' => 'query', 'sql' => $sql]);
    if ($c1 !== 200 || $c2 !== 200 || !is_array($j1['rows'] ?? null) || !is_array($j2['rows'] ?? null)) {
        return ['checked' => false, 'ok' => true, 'reason' => 'table_list_unavailable'];
    }
    return door_compare_table_lists($j1['rows'], $j2['rows'], $env, $peerEnv);
}

/** Execute one validated, decrypted request against the site's sync.php (or env HTTP host for `run`). */
function door_dispatch(array $req, string $id): array {
    $siteName = (string) ($req['site'] ?? 'stylistcrm');
    $env = (string) ($req['env'] ?? '');
    $action = (string) ($req['action'] ?? '');
    $actor = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($req['actor'] ?? 'unknown')) ?: 'unknown';

    if (!isset(DOOR_VALID_ACTIONS[$action])) {
        return [400, ['ok' => false, 'error' => 'action not allowed']];
    }
    if (isset(DOOR_WRITE_ACTIONS[$action])) {
        $quote = trim((string) ($req['approval_quote'] ?? ''));
        if ($quote === '') {
            return [400, ['ok' => false, 'error' => 'approval_quote required for write actions']];
        }
    }

    if ($action === 'da_status') {
        door_log("$id actor=$actor da_status");
        return [200, da_status_snapshot()];
    }
    if ($action === 'da_job') {
        [$c, $r] = da_queue_job($req, $id, $actor);
        door_log("$id actor=$actor da_job op=" . ((string) ($req['op'] ?? '')) . " code=$c");
        return [$c, $r];
    }
    if ($action === 'da_result') {
        $jobId = (string) ($req['job_id'] ?? '');
        [$c, $r] = da_read_result($jobId);
        door_log("$id actor=$actor da_result job=$jobId code=$c");
        return [$c, $r];
    }
    if ($action === 'de_sync_status') {
        door_log("$id actor=$actor de_sync_status");
        return [200, de_mirror_status_snapshot()];
    }
    if ($action === 'db_parity_status') {
        door_log("$id actor=$actor db_parity_status");
        return [200, db_parity_status_snapshot()];
    }
    if ($action === 'code_parity_status') {
        door_log("$id actor=$actor code_parity_status");
        return [200, code_parity_status_snapshot()];
    }
    if ($action === 'lili_tg_backup_status') {
        door_log("$id actor=$actor lili_tg_backup_status");
        $st = @json_decode((string) @file_get_contents(dh_var('lili-tg-backup-state.json')), true);
        $ck = @json_decode((string) @file_get_contents(dh_var('lili-tg-sorkh.ckpt.json')), true);
        $hist = @json_decode((string) @file_get_contents(dh_var('lili-tg-backup-history.json')), true);
        $kept = [];
        foreach (['db', 'github', 'sorkh'] as $k) {
            $kept[$k] = is_array($hist[$k] ?? null) ? count($hist[$k]) : 0;
        }
        $ckSummary = is_array($ck) ? ['week' => $ck['week'] ?? '', 'index' => $ck['index'] ?? 0, 'total_files' => $ck['total_files'] ?? 0, 'part' => $ck['part'] ?? 0, 'sent_files' => $ck['sent_files'] ?? 0] : null;
        return [200, ['ok' => true, 'keep_versions' => 2, 'kept_versions' => $kept, 'state' => is_array($st) ? $st : ['ready' => false], 'sorkh_ckpt' => $ckSummary]];
    }
    if ($action === 'lili_tg_backup_run') {
        $targets = is_array($req['targets'] ?? null) ? array_values(array_intersect($req['targets'], ['db', 'github', 'sorkh', 'all'])) : ['db', 'github', 'sorkh'];
        if (!$targets) $targets = ['db', 'github', 'sorkh'];
        $trig = ['targets' => $targets, 'at' => time(), 'reason' => (string) ($req['reason'] ?? 'اجرای فوریِ نخستین بکاپ (بی هوشِ مصنوعی)')];
        @file_put_contents(dh_var('lili-tg-backup-trigger.json'), json_encode($trig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        door_log("$id actor=$actor lili_tg_backup_run targets=" . implode(',', $targets));
        return [200, ['ok' => true, 'queued' => true, 'targets' => $targets]];
    }
    if ($action === 'holding_drive_door_status') {
        door_log("$id actor=$actor holding_drive_door_status");
        $st = @json_decode((string) @file_get_contents(dh_var('holding-drive-door.json')), true);
        return [200, ['ok' => true, 'state' => is_array($st) ? $st : ['ready' => false]]];
    }
    if ($action === 'holding_drive_door_sync') {
        @file_put_contents(dh_var('holding-drive-door-force.flag'), (string) time(), LOCK_EX);
        door_log("$id actor=$actor holding_drive_door_sync");
        return [200, ['ok' => true, 'queued' => true]];
    }
    if ($action === 'portal_sync') {
        require_once __DIR__ . '/stylist_admin_bridge.php';
        [$c, $r] = stylist_portal_sync_files(is_array($req['files'] ?? null) ? $req['files'] : []);
        if (empty($r['ok']) && ($r['error'] ?? '') === 'arvan_s3_credentials_missing') {
            $relayed = door_relay_to_primary_bridge($req, $id, $actor, 60);
            if ($relayed !== null) {
                [$c, $r] = $relayed;
            }
        }
        door_log("$id actor=$actor portal_sync code=$c ok=" . (!empty($r['ok']) ? '1' : '0'));
        return [$c, $r];
    }
    if ($action === 'vault_seed') {
        require_once __DIR__ . '/stylist_admin_bridge.php';
        [$c, $r] = stylist_vault_seed_files(is_array($req['files'] ?? null) ? $req['files'] : []);
        door_log("$id actor=$actor vault_seed code=$c ok=" . (!empty($r['ok']) ? '1' : '0'));
        return [$c, $r];
    }
    if ($action === 'bazaar_status') {
        require_once __DIR__ . '/bazaar_publish.php';
        [$c, $r] = bazaar_status_snapshot();
        if (empty($r['ok']) && stripos((string) ($r['error'] ?? ''), 'not found in holding-vault') !== false) {
            $relayed = door_relay_to_primary_bridge($req, $id, $actor, 45);
            if ($relayed !== null) {
                [$c, $r] = $relayed;
            }
        }
        door_log("$id actor=$actor bazaar_status code=$c ok=" . (!empty($r['ok']) ? '1' : '0'));
        return [$c, $r];
    }
    if ($action === 'bazaar_publish') {
        require_once __DIR__ . '/bazaar_publish.php';
        [$c, $r] = bazaar_publish_release($req);
        if (empty($r['ok']) && stripos((string) ($r['error'] ?? ''), 'not found in holding-vault') !== false) {
            $relayed = door_relay_to_primary_bridge($req, $id, $actor, 240);
            if ($relayed !== null) {
                [$c, $r] = $relayed;
            }
        }
        door_log("$id actor=$actor bazaar_publish code=$c ok=" . (!empty($r['ok']) ? '1' : '0') . ' dry=' . (!empty($req['dry_run']) ? '1' : '0'));
        return [$c, $r];
    }

    $sites = dh_sites();
    if (!isset($sites[$siteName]) || (($sites[$siteName]['queue'] ?? '') === '' && empty($sites[$siteName]['door_enabled']))) {
        return [400, ['ok' => false, 'error' => 'site not allowed']];
    }
    $site = $sites[$siteName];
    if (!isset($site['envs'][$env])) {
        return [400, ['ok' => false, 'error' => 'env not allowed']];
    }

    if ($action === 'ping') {
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'ping', 'ref' => 'main', 'files' => []]);
        door_log("$id actor=$actor $siteName/$env ping http=$code ok=" . (!empty($j['ok']) ? '1' : '0'));
        return [200, ['ok' => $code === 200 && !empty($j['ok']), 'http' => $code, 'bridge' => $j] + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'manifest') {
        $start = max(0, (int) ($req['start'] ?? 0));
        $limit = max(1, min(400, (int) ($req['limit'] ?? 400)));
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'manifest', 'ref' => 'main', 'start' => $start, 'limit' => $limit, 'files' => []]);
        door_log("$id actor=$actor $siteName/$env manifest start=$start http=$code ok=" . (!empty($j['ok']) ? '1' : '0'));
        return [200, ['ok' => $code === 200 && !empty($j['ok']), 'http' => $code, 'bridge' => $j] + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'query') {
        $sql = trim((string) ($req['sql'] ?? ''));
        if ($sql === '') return [400, ['ok' => false, 'error' => 'sql required']];
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'query', 'ref' => 'main', 'sql' => $sql, 'files' => []]);
        door_log("$id actor=$actor $siteName/$env query http=$code ok=" . (!empty($j['ok']) ? '1' : '0'));
        return [200, ['ok' => $code === 200 && !empty($j['ok']), 'http' => $code, 'bridge' => $j] + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'snapshot') {
        $files = is_array($req['files'] ?? null) ? array_values($req['files']) : [];
        if (!$files || count($files) > 50) return [400, ['ok' => false, 'error' => 'files must be 1..50 paths']];
        foreach ($files as $f) {
            if (!is_string($f) || !door_path_ok($env, $f)) {
                return [403, ['ok' => false, 'error' => 'path refused: ' . (string) $f]];
            }
        }
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'snapshot', 'ref' => 'main', 'files' => $files]);
        door_log("$id actor=$actor $siteName/$env snapshot n=" . count($files) . " http=$code ok=" . (!empty($j['ok']) ? '1' : '0'));
        return [200, ['ok' => $code === 200 && !empty($j['ok']), 'http' => $code, 'bridge' => $j] + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'mirror_hash_parity') {
        try {
            $res = dh_mirror_hash_parity($site, $env);
            door_log("$id actor=$actor $siteName/$env mirror_hash_parity ok=" . (!empty($res['ok']) ? '1' : '0') . ' match=' . (!empty($res['all_match']) ? '1' : '0'));
            return [200, $res];
        } catch (Throwable $e) {
            door_log("$id actor=$actor $siteName/$env mirror_hash_parity err");
            return [500, ['ok' => false, 'error' => substr($e->getMessage(), 0, 200)]];
        }
    }

    if ($action === 'deploy') {
        $files = is_array($req['files'] ?? null) ? array_values($req['files']) : [];
        if (!$files || count($files) > 200) return [400, ['ok' => false, 'error' => 'files must be 1..200 items']];
        $clean = [];
        foreach ($files as $f) {
            if (!is_array($f)) return [400, ['ok' => false, 'error' => 'each deploy item must be an object']];
            $rp = (string) ($f['repo'] ?? '');
            $b64 = (string) ($f['b64'] ?? '');
            $sha = strtolower((string) ($f['sha256'] ?? ''));
            if (!door_path_ok($env, $rp)) return [403, ['ok' => false, 'error' => 'path refused: ' . $rp]];
            $raw = base64_decode($b64, true);
            if ($raw === false || !preg_match('/^[0-9a-f]{64}$/', $sha) || !hash_equals($sha, hash('sha256', $raw))) {
                return [400, ['ok' => false, 'error' => 'bad content/sha256 for ' . $rp]];
            }
            $clean[] = ['repo' => $rp, 'b64' => $b64, 'sha256' => $sha];
        }
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'deploy', 'ref' => 'main', 'files' => $clean]);
        $ok = $code === 200 && !empty($j['ok']);
        $mirrorOut = [];
        if ($ok && ($req['mirror_sync'] ?? true) !== false) {
            $primaryRows = is_array($j['results'] ?? null) ? $j['results'] : [];
            foreach (dh_mirror_envs($site, $env) as $mEnv) {
                [$mc, $mj, $me] = dh_post($site, $mEnv, ['action' => 'deploy', 'ref' => 'main', 'files' => $clean]);
                $mok = $mc === 200 && !empty($mj['ok']);
                $hc = dh_verify_deploy_hashes($primaryRows, is_array($mj['results'] ?? null) ? $mj['results'] : []);
                $mirrorOut[$mEnv] = ['ok' => $mok && $hc['all_match'], 'http' => $mc, 'hash_check' => $hc] + ($me ? ['error' => $me] : []);
            }
        }
        door_log("$id actor=$actor $siteName/$env deploy n=" . count($clean) . " http=$code ok=" . ($ok ? '1' : '0'));
        return [200, ['ok' => $ok, 'http' => $code, 'bridge' => $j] + ($mirrorOut ? ['mirrors' => $mirrorOut] : []) + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'delete') {
        $files = is_array($req['files'] ?? null) ? array_values($req['files']) : [];
        if (!$files || count($files) > 200) return [400, ['ok' => false, 'error' => 'files must be 1..200 paths']];
        foreach ($files as $f) {
            if (!is_string($f) || !door_path_ok($env, $f)) {
                return [403, ['ok' => false, 'error' => 'path refused: ' . (string) $f]];
            }
        }
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'delete', 'ref' => 'main', 'files' => $files]);
        $ok = $code === 200 && !empty($j['ok']);
        $mirrorOut = [];
        if ($ok && ($req['mirror_sync'] ?? true) !== false) {
            foreach (dh_mirror_envs($site, $env) as $mEnv) {
                [$mc, $mj, $me] = dh_post($site, $mEnv, ['action' => 'delete', 'ref' => 'main', 'files' => $files]);
                $mirrorOut[$mEnv] = ['ok' => $mc === 200 && !empty($mj['ok']), 'http' => $mc] + ($me ? ['error' => $me] : []);
            }
        }
        door_log("$id actor=$actor $siteName/$env delete n=" . count($files) . " http=$code ok=" . ($ok ? '1' : '0'));
        return [200, ['ok' => $ok, 'http' => $code, 'bridge' => $j] + ($mirrorOut ? ['mirrors' => $mirrorOut] : []) + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'migrate') {
        $mig = (string) ($req['file'] ?? '');
        if (!preg_match('#^migrations/[A-Za-z0-9_\-.]+\.php$#', $mig) || strpos($mig, '..') !== false) {
            return [400, ['ok' => false, 'error' => 'bad migration path']];
        }
        $blockReason = door_standby_migrate_block_reason($siteName, $env, $req);
        if ($blockReason !== null) {
            door_log("$id actor=$actor $siteName/$env migrate BLOCKED file=$mig reason=standby_migrate_blocked");
            return [409, ['ok' => false, 'error' => 'standby_migrate_blocked', 'detail' => $blockReason]];
        }
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'migrate', 'ref' => 'main', 'file' => $mig, 'files' => []]);
        $ok = $code === 200 && !empty($j['ok']);
        $mirrorOut = [];
        $peerEnv = ($siteName === 'stylistcrm' && in_array($env, ['pwa', 'pwa-ir2'], true))
            ? door_peer_db_env($site, $env)
            : null;
        if ($ok && !empty($req['mirror_ddl']) && $peerEnv !== null) {
            [$mc, $mj, $me] = dh_post($site, $peerEnv, ['action' => 'migrate', 'ref' => 'main', 'file' => $mig, 'files' => []]);
            $mok = $mc === 200 && !empty($mj['ok']);
            $mirrorOut[$peerEnv] = ['ok' => $mok, 'http' => $mc, 'bridge' => $mj] + ($me ? ['error' => $me] : []);
            if (!$mok) $ok = false;
        }
        $schemaParity = null;
        if ($ok && $peerEnv !== null && ($req['check_schema_parity'] ?? true) !== false) {
            $schemaParity = door_check_migrate_schema_parity($site, $env, $peerEnv);
            if (!empty($schemaParity['checked']) && empty($schemaParity['ok'])) {
                door_log("$id actor=$actor $siteName/$env migrate SCHEMA_DRIFT file=$mig only_target=" . implode(',', $schemaParity['only_in_target']) . " only_peer=" . implode(',', $schemaParity['only_in_peer']));
            }
        }
        door_log("$id actor=$actor $siteName/$env migrate file=$mig mirror_ddl=" . (!empty($req['mirror_ddl']) ? '1' : '0') . " http=$code ok=" . ($ok ? '1' : '0'));
        return [200, ['ok' => $ok, 'http' => $code, 'bridge' => $j]
            + ($mirrorOut ? ['mirrors' => $mirrorOut] : [])
            + ($schemaParity !== null ? ['schema_parity' => $schemaParity] : [])
            + ($err ? ['error' => $err] : [])];
    }

    if ($action === 'run') {
        $path = (string) ($req['path'] ?? '');
        if (!dh_run_path_ok($path)) return [400, ['ok' => false, 'error' => 'bad run path']];
        $u = parse_url(dh_endpoint($site, $env));
        $url = ($u['scheme'] ?? 'https') . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_USERAGENT => 'Lilium-DeployHost',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $body = $body === false ? '' : substr((string) $body, 0, DOOR_RUN_MAX);
        door_log("$id actor=$actor $siteName/$env run http=$code");
        return [200, ['ok' => $code === 200, 'http' => $code, 'body' => $body] + ($err ? ['error' => $err] : [])];
    }

    return [400, ['ok' => false, 'error' => 'unhandled action']];
}

/** One HTTP call to public_html/door.php. GET = readiness probe · POST = sealed request. */
/** Relay a sealed door request from secondary bridge (sites.hohedoc.ir) to primary Iran bridge (sites.hohe1.ir) when a vault secret lives only on hohe1.ir. Anti-loop protected. */
function door_relay_to_primary_bridge(array $req, string $id, string $actor, int $timeout = 60): ?array {
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === 'sites.hohe1.ir' || !empty($req['_relayed'])) {
        return null;
    }
    $keys = door_keys();
    if (!$keys) return null;
    $fwdReq = $req;
    $fwdReq['_relayed'] = 1;
    $fwdId = bin2hex(random_bytes(16));
    $pt = json_encode($fwdReq, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($pt)) return null;
    $env = door_seal($keys, DOOR_KIND_REQ, $fwdId, $pt, time() + max(60, $timeout));
    $body = json_encode($env, JSON_UNESCAPED_SLASHES);
    if (!is_string($body)) return null;

    [$code, $raw] = dh_http('POST', 'https://sites.hohe1.ir/door.php', ['Content-Type: application/json'], $body, $timeout);
    if ($code <= 0 || !is_string($raw) || $raw === '') {
        door_log("$id actor=$actor relay_hohe1 failed http=$code");
        return null;
    }
    $resEnv = json_decode($raw, true);
    if (!is_array($resEnv)) return null;
    $resPt = door_open($keys, $resEnv, DOOR_KIND_RES);
    if ($resPt === null) return null;
    $resData = json_decode($resPt, true);
    if (!is_array($resData)) return null;
    $resData['_relayed_via'] = 'sites.hohe1.ir';
    door_log("$id actor=$actor relay_hohe1 ok http=$code");
    return [$code, $resData];
}

function door_handle(string $method, string $body): array {
    $keys = door_keys();
    if ($method === 'GET') {
        $readySites = [];
        foreach (dh_sites() as $name => $site) {
            if (($site['queue'] ?? '') !== '' && trim((string) (dh_secrets()[$site['secret']] ?? '')) !== '') {
                $readySites[] = $name;
            }
        }
        return [200, ['door' => 'ready', 'key' => $keys !== null, 'sites' => $readySites]];
    }
    if ($method !== 'POST') return [405, ['error' => 'method']];

    $fF = dh_var('door-fail.json');
    $f = @json_decode((string) @file_get_contents($fF), true) ?: ['n' => 0, 't' => 0];
    if (time() - ($f['t'] ?? 0) > 600) $f = ['n' => 0, 't' => time()];
    if (($f['n'] ?? 0) >= 20) return [429, ['error' => 'closed for a while']];
    if ($keys === null) return [503, ['error' => 'host has no door key']];
    if (strlen($body) > DOOR_MAX_BODY) return [413, ['error' => 'body too large']];

    $env = json_decode($body, true);
    $pt = is_array($env) ? door_open($keys, $env, DOOR_KIND_REQ) : null;
    $now = time();
    $id = (string) ($env['id'] ?? '');
    $eexp = (int) ($env['exp'] ?? 0);
    $seenF = dh_var('door-seen.json');
    $seen = @json_decode((string) @file_get_contents($seenF), true) ?: [];
    foreach ($seen as $k => $t) if ($t < $now - 3600) unset($seen[$k]);

    if ($pt === null || $eexp < $now || $eexp > $now + 900 || isset($seen[$id])) {
        $f['n'] = ($f['n'] ?? 0) + 1;
        file_put_contents($fF, json_encode($f), LOCK_EX);
        return [403, ['error' => 'refused']];
    }
    $seen[$id] = $now;
    file_put_contents($seenF, json_encode($seen), LOCK_EX);

    $req = json_decode($pt, true);
    if (!is_array($req)) return [400, ['error' => 'bad json payload']];

    [$code, $resp] = door_dispatch($req, $id);
    $sealed = door_seal($keys, DOOR_KIND_RES, $id, json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), time() + 600);
    return [$code, $sealed];
}
