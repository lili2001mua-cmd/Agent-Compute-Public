<?php
declare(strict_types=1);
/**
 * Read-only Code Parity Auditor between Primary (NetAfraz: pwa, hub) and Standby (ArvanCloud: pwa-ir2, hub-ir2).
 *
 * - Runs automatically every 30 minutes from tick.php or on-demand via `code_parity_now` from Project Control App.
 * - Strictly read-only: NEVER modifies any file on any host; only fetches paginated SHA-256 manifests.
 * - Publishes `code-parity-state.json` into sibling `control.<domain>/var/` (hohedoc.ir + hohe1.ir) right beside
 *   `db-parity-state.json` so My-Control-Project and switch.stylistcrm.ir show live code parity & drift alerts.
 */

const CODE_PARITY_INTERVAL_SEC = 1800; // 30 minutes

function code_parity_state_path(): string {
    return dh_var('code-parity-state.json');
}

function code_parity_is_ignored_file(string $rel): bool {
    $exact = [
        'config/database.php'          => 1,
        'config/database.local.php'    => 1,
        'config/database.example.php'  => 1,
        'config/sms.php'               => 1,
        'config/sms.local.php'         => 1,
        'config/sms.example.php'       => 1,
        'config/node-role.local.php'   => 1,
        'config/sync-secret.php'       => 1,
        'config/secrets.php'           => 1,
        'config/backup.php'            => 1,
        '.htaccess.bak'                => 1,
        '.htaccess.dual-track.template'=> 1,
        '.env'                         => 1,
        '.env.example'                 => 1,
        'assets/fonts/peyda/style.css' => 1, // 0-byte legacy placeholder
        'assets/js/ticktime.js'        => 1, // >3MB legacy static asset
        'ajax/companyInfo.php'         => 1, // 0-byte legacy placeholder
        'ajax/userInfo.php'            => 1, // 0-byte legacy placeholder
    ];
    if (isset($exact[$rel])) return true;
    if (str_starts_with($rel, 'config/') && str_ends_with($rel, '.local.php')) return true;
    if (str_ends_with($rel, '.bak') || str_ends_with($rel, '.log') || str_ends_with($rel, '.tmp')) return true;
    if (str_starts_with($rel, 'deploy/') || str_starts_with($rel, 'storage/') || str_starts_with($rel, 'uploads/') || str_starts_with($rel, 'cache/')) {
        return true;
    }
    return false;
}

function code_parity_is_code_file(string $rel): bool {
    if (code_parity_is_ignored_file($rel)) return false;
    foreach (['.php', '.js', '.css', '.json', '.webmanifest', '.htaccess'] as $ext) {
        if (str_ends_with($rel, $ext)) return true;
    }
    return false;
}

/** Pure comparator for unit testing and live manifest diffing. */
function code_parity_compare_maps(array $primaryMap, array $standbyMap): array {
    $pFiltered = [];
    foreach ($primaryMap as $path => $sha) {
        if (code_parity_is_code_file((string) $path)) {
            $pFiltered[(string) $path] = (string) $sha;
        }
    }
    $sFiltered = [];
    foreach ($standbyMap as $path => $sha) {
        if (code_parity_is_code_file((string) $path)) {
            $sFiltered[(string) $path] = (string) $sha;
        }
    }

    $matched = 0;
    $differ = [];
    $onlyPrimary = [];
    $onlyStandby = [];

    foreach ($pFiltered as $path => $sha) {
        if (!array_key_exists($path, $sFiltered)) {
            $onlyPrimary[] = $path;
        } elseif ($sFiltered[$path] !== $sha) {
            $differ[] = $path;
        } else {
            $matched++;
        }
    }
    foreach ($sFiltered as $path => $_) {
        if (!array_key_exists($path, $pFiltered)) {
            $onlyStandby[] = $path;
        }
    }

    sort($differ);
    sort($onlyPrimary);
    sort($onlyStandby);

    $mismatches = count($differ) + count($onlyPrimary) + count($onlyStandby);
    return [
        'primary_count'   => count($pFiltered),
        'standby_count'   => count($sFiltered),
        'matched'         => $matched,
        'mismatches'      => $mismatches,
        'all_match'       => ($mismatches === 0 && count($pFiltered) > 0),
        'differ'          => array_slice($differ, 0, 25),
        'only_in_primary' => array_slice($onlyPrimary, 0, 25),
        'only_in_standby' => array_slice($onlyStandby, 0, 25),
    ];
}

function code_parity_fetch_manifest(array $site, string $env, string $sub): array {
    $map = [];
    $start = 0;
    $prefix = './' . $sub . '/public_html/';
    $pages = 0;
    while ($pages < 40) {
        $pages++;
        [$code, $j, $err] = dh_post($site, $env, ['action' => 'manifest', 'start' => $start, 'ref' => 'main', 'files' => []]);
        if ($code !== 200 || !is_array($j) || empty($j['ok'])) {
            return ['ok' => false, 'error' => (string) ($j['error'] ?? $err ?? ('http_' . $code)), 'map' => $map];
        }
        $lines = is_array($j['lines'] ?? null) ? $j['lines'] : [];
        foreach ($lines as $ln) {
            if (!is_string($ln)) continue;
            $pos = strpos($ln, '  ');
            if ($pos === false) continue;
            $sha = trim(substr($ln, 0, $pos));
            $path = trim(substr($ln, $pos + 2));
            if (str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));
            } elseif (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }
            if ($sha !== '' && $path !== '') {
                $map[$path] = $sha;
            }
        }
        if (!empty($j['done']) || !$lines) {
            break;
        }
        $next = isset($j['next']) ? (int) $j['next'] : 0;
        if ($next <= $start) {
            break;
        }
        $start = $next;
    }
    return ['ok' => true, 'error' => '', 'map' => $map];
}

function code_parity_publish_to_control(array $payload): bool {
    $dirs = function_exists('pb_control_vars')
        ? pb_control_vars()
        : (function_exists('pb_control_var') ? [pb_control_var()] : []);
    $anyOk = false;
    foreach ($dirs as $dir) {
        if ($dir === '' || !is_dir($dir)) continue;
        $f = $dir . '/code-parity-state.json';
        if (@file_put_contents($f . '.tmp', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($f . '.tmp', 0644);
            if (@rename($f . '.tmp', $f)) {
                $anyOk = true;
            }
        }
    }
    return $anyOk;
}

function code_parity_status_snapshot(): array {
    $st = @json_decode((string) @file_get_contents(code_parity_state_path()), true);
    if (!is_array($st)) {
        return ['ok' => true, 'ready' => false];
    }
    return ['ok' => true, 'ready' => true, 'audit' => $st];
}

function code_parity_audit_tick(): void {
    code_parity_audit_run(false);
}

function code_parity_audit_run(bool $force = true): array {
    $nowTs = time();
    $prev = @json_decode((string) @file_get_contents(code_parity_state_path()), true);
    $lastTs = is_array($prev) ? (strtotime((string) ($prev['at'] ?? '')) ?: 0) : 0;
    if (!$force && $lastTs > 0 && ($nowTs - $lastTs) < CODE_PARITY_INTERVAL_SEC) {
        return ['ok' => true, 'skipped' => true, 'audit' => $prev];
    }

    $site = function_exists('stylist_admin_site') ? stylist_admin_site() : null;
    if (!is_array($site)) {
        return ['ok' => false, 'error' => 'site_not_configured'];
    }

    $t0 = microtime(true);
    $pwaP = code_parity_fetch_manifest($site, 'pwa', 'pwa');
    $pwaS = code_parity_fetch_manifest($site, 'pwa-ir2', 'pwa');
    $hubP = code_parity_fetch_manifest($site, 'hub', 'hub');
    $hubS = code_parity_fetch_manifest($site, 'hub-ir2', 'hub');

    $errors = [];
    if (!$pwaP['ok']) $errors[] = 'pwa:' . $pwaP['error'];
    if (!$pwaS['ok']) $errors[] = 'pwa-ir2:' . $pwaS['error'];
    if (!$hubP['ok']) $errors[] = 'hub:' . $hubP['error'];
    if (!$hubS['ok']) $errors[] = 'hub-ir2:' . $hubS['error'];

    $pwaCmp = ($pwaP['ok'] && $pwaS['ok'])
        ? code_parity_compare_maps($pwaP['map'], $pwaS['map'])
        : ['primary_count' => 0, 'standby_count' => 0, 'matched' => 0, 'mismatches' => 0, 'all_match' => false, 'differ' => [], 'only_in_primary' => [], 'only_in_standby' => []];
    $hubCmp = ($hubP['ok'] && $hubS['ok'])
        ? code_parity_compare_maps($hubP['map'], $hubS['map'])
        : ['primary_count' => 0, 'standby_count' => 0, 'matched' => 0, 'mismatches' => 0, 'all_match' => false, 'differ' => [], 'only_in_primary' => [], 'only_in_standby' => []];

    $mismatchedFiles = [];
    foreach ($pwaCmp['differ'] as $f) $mismatchedFiles[] = 'pwa:' . $f;
    foreach ($pwaCmp['only_in_primary'] as $f) $mismatchedFiles[] = 'pwa(فقط اول):' . $f;
    foreach ($pwaCmp['only_in_standby'] as $f) $mismatchedFiles[] = 'pwa(فقط دوم):' . $f;
    foreach ($hubCmp['differ'] as $f) $mismatchedFiles[] = 'hub:' . $f;
    foreach ($hubCmp['only_in_primary'] as $f) $mismatchedFiles[] = 'hub(فقط اول):' . $f;
    foreach ($hubCmp['only_in_standby'] as $f) $mismatchedFiles[] = 'hub(فقط دوم):' . $f;

    $totalMismatches = (int) $pwaCmp['mismatches'] + (int) $hubCmp['mismatches'];
    $allMatch = empty($errors) && !empty($pwaCmp['all_match']) && !empty($hubCmp['all_match']);
    $durationMs = (int) round((microtime(true) - $t0) * 1000);

    $state = [
        'ready'             => true,
        'ok'                => empty($errors),
        'at'                => gmdate('c', $nowTs),
        'duration_ms'       => $durationMs,
        'all_match'         => $allMatch,
        'alert_active'      => !$allMatch,
        'total_mismatches'  => $totalMismatches,
        'pwa_matched'       => (int) $pwaCmp['matched'],
        'pwa_primary'       => (int) $pwaCmp['primary_count'],
        'pwa_standby'       => (int) $pwaCmp['standby_count'],
        'pwa_mismatches'    => (int) $pwaCmp['mismatches'],
        'hub_matched'       => (int) $hubCmp['matched'],
        'hub_primary'       => (int) $hubCmp['primary_count'],
        'hub_standby'       => (int) $hubCmp['standby_count'],
        'hub_mismatches'    => (int) $hubCmp['mismatches'],
        'mismatched_files'  => array_slice($mismatchedFiles, 0, 20),
        'errors'            => $errors,
    ];

    $state['control_app_published'] = code_parity_publish_to_control($state);
    @file_put_contents(code_parity_state_path(), json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod(code_parity_state_path(), 0600);

    if (function_exists('dh_log')) {
        dh_log('code_parity all_match=' . ($allMatch ? '1' : '0') . ' mismatches=' . $totalMismatches . ' pwa=' . $pwaCmp['matched'] . '/' . $pwaCmp['primary_count'] . ' hub=' . $hubCmp['matched'] . '/' . $hubCmp['primary_count']);
    }
    return ['ok' => true, 'audit' => $state];
}
