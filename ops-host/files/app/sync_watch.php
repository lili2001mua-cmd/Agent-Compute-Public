<?php
// Daily bridge-parity watch on ops.hohedoc.ir (CLI only) — the host-side runner of the holding's sync-steward
// (Agent-Project-Backup: Agents-General/Assistant-Discovery/sync-steward). Replaces any GitHub Actions schedule.
// Runs once per 24h inside tick.php (6h retry while something diverged):
//   - GETs https://<sub>.hohedoc.ir/status.php and https://<sub>.hohe1.ir/status.php for every subdomain,
//   - compares `deployed.version` (or top-level `version` on tg) and the vault key NAMES (`vault.keys`) between the bridges,
//   - writes a non-secret summary to ops_var('sync-watch.json') (verdict per subdomain: synced | diverged | unknown),
//   - sends ONE Persian Telegram alert when the set of diverged subdomains changes.
// Never reads, stores or sends a secret VALUE: status.php publishes names only, and this file never calls a vault API.
// Three-state verdict: a subdomain that cannot be read or exposes no comparable field is `unknown`, never `synced`.

const OPS_SYNC_WATCH_SUBS = ['sites', 'routine', 'ops', 'trainer', 'studio', 'control', 'apps', 'tg'];
const OPS_SYNC_WATCH_BRIDGES = ['hohedoc.ir', 'hohe1.ir'];
const OPS_SYNC_WATCH_EVERY_S = 86400;
const OPS_SYNC_WATCH_RETRY_S = 21600;

/** @return ?array decoded status.php JSON, or null when unreachable/unreadable */
function ops_sync_watch_fetch(string $url): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['User-Agent: holding-ops-sync-watch/1.0', 'Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($body)) return null;
    $j = json_decode($body, true);
    return is_array($j) ? $j : null;
}

/** version string or null */
function ops_sync_watch_version(array $s): ?string {
    $v = $s['deployed']['version'] ?? $s['version'] ?? null;
    return is_scalar($v) ? (string) $v : null;
}

/** sorted list of key NAMES or null when the endpoint does not publish them */
function ops_sync_watch_keys(array $s): ?array {
    $k = $s['vault']['keys'] ?? null;
    if (!is_array($k)) return null;
    $k = array_values(array_filter($k, 'is_string'));
    sort($k);
    return $k;
}

/** Pure: fold two comparable values into synced | diverged | unknown. */
function ops_sync_watch_compare($a, $b): string {
    if ($a === null || $b === null) return 'unknown';
    return $a === $b ? 'synced' : 'diverged';
}

/** Pure: worst-wins fold (diverged > unknown > synced). */
function ops_sync_watch_fold(array $verdicts): string {
    if (in_array('diverged', $verdicts, true)) return 'diverged';
    if (in_array('unknown', $verdicts, true) || !$verdicts) return 'unknown';
    return 'synced';
}

/** Pure: evaluate github_warm_standby (Tier-1 or Tier-2) from the two sites status payloads into synced | diverged | unknown. */
function ops_sync_watch_warm_standby(?array $a, ?array $b, int $now, string $field = 'github_warm_standby', int $maxAgeSec = 172800): array {
    $best = null;
    $bestTs = -1;
    foreach ([$a, $b] as $st) {
        if (!is_array($st) || !is_array($st[$field] ?? null)) continue;
        $gws = $st[$field];
        $utc = (string) ($gws['utc'] ?? '');
        $ts = $utc !== '' ? (strtotime($utc) ?: 0) : 0;
        if ($ts >= $bestTs) {
            $bestTs = $ts;
            $best = $gws;
        }
    }
    if ($best === null) {
        return ['verdict' => 'unknown', 'reason' => 'no_report'];
    }
    if (($best['enabled'] ?? true) === false) {
        return ['verdict' => 'unknown', 'reason' => (string) ($best['reason'] ?? 'disabled')];
    }
    $owner = (string) ($best['owner'] ?? '');
    $failed = (int) ($best['repos_failed'] ?? 0);
    $quar = (int) ($best['repos_quarantined'] ?? 0);
    $synced = (int) ($best['repos_synced'] ?? 0);
    $utc = (string) ($best['utc'] ?? '');
    $base = [
        'owner'             => $owner,
        'repos_synced'      => $synced,
        'repos_failed'      => $failed,
        'repos_quarantined' => $quar,
        'utc'               => $utc,
    ];
    if (empty($best['ok']) || $failed > 0 || $quar > 0) {
        return ['verdict' => 'diverged', 'reason' => (string) ($best['error'] ?? 'sync_or_quarantine_issue')] + $base;
    }
    if ($bestTs > 0 && ($now - $bestTs) > $maxAgeSec) {
        return ['verdict' => 'diverged', 'reason' => 'stale_over_' . (int) ($maxAgeSec / 3600) . 'h'] + $base;
    }
    return ['verdict' => 'synced', 'reason' => 'ok'] + $base;
}

/** @return array{subs: array, github_warm_standby: array, github_warm_standby_tier2: array, diverged: string[], checked_at: int} */
function ops_sync_watch_run(?callable $fetchFn = null, ?int $now = null): array {
    $fetchFn = $fetchFn ?? 'ops_sync_watch_fetch';
    $now = $now ?? time();
    $subs = [];
    $sitesA = null;
    $sitesB = null;
    foreach (OPS_SYNC_WATCH_SUBS as $sub) {
        [$a, $b] = [
            $fetchFn("https://$sub." . OPS_SYNC_WATCH_BRIDGES[0] . '/status.php'),
            $fetchFn("https://$sub." . OPS_SYNC_WATCH_BRIDGES[1] . '/status.php'),
        ];
        if ($sub === 'sites') {
            $sitesA = $a;
            $sitesB = $b;
        }
        $code = ($a && $b) ? ops_sync_watch_compare(ops_sync_watch_version($a), ops_sync_watch_version($b)) : 'unknown';
        $keys = ($a && $b) ? ops_sync_watch_compare(ops_sync_watch_keys($a), ops_sync_watch_keys($b)) : 'unknown';
        $subs[$sub] = ['code' => $code, 'vault_keys' => $keys, 'verdict' => ops_sync_watch_fold([$code, $keys])];
    }
    $gws = ops_sync_watch_warm_standby($sitesA, $sitesB, $now, 'github_warm_standby', 172800);
    $gws2 = ops_sync_watch_warm_standby($sitesA, $sitesB, $now, 'github_warm_standby_tier2', 259200);
    $div = array_keys(array_filter($subs, fn($r) => $r['verdict'] === 'diverged'));
    if ($gws['verdict'] === 'diverged') {
        $div[] = 'github-warm-standby';
    }
    if ($gws2['verdict'] === 'diverged') {
        $div[] = 'github-warm-standby-tier2';
    }
    return ['subs' => $subs, 'github_warm_standby' => $gws, 'github_warm_standby_tier2' => $gws2, 'diverged' => $div, 'checked_at' => $now];
}

function ops_sync_watch_tick(?callable $fetchFn = null, ?callable $notifyFn = null, ?int $now = null): array {
    if (PHP_SAPI !== 'cli') return ['skipped' => 'web'];
    $now = $now ?? time();
    $notifyFn = $notifyFn ?? 'ops_telegram';
    $stateFile = ops_var('sync-watch.json');
    $prev = @json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($prev)) $prev = [];

    $last = (int) ($prev['checked_at'] ?? 0);
    $interval = !empty($prev['diverged']) ? OPS_SYNC_WATCH_RETRY_S : OPS_SYNC_WATCH_EVERY_S;
    if ($last > 0 && ($now - $last) < $interval) return ['skipped' => 'fresh', 'age_s' => $now - $last];

    $res = ops_sync_watch_run($fetchFn, $now);
    $prevDiv = is_array($prev['diverged'] ?? null) ? $prev['diverged'] : [];
    $changed = $res['diverged'] !== $prevDiv;
    $res['checked_utc'] = gmdate('c', $now);
    $res['alerted_at'] = (int) ($prev['alerted_at'] ?? 0);
    if ($changed) {
        if ($res['diverged']) {
            $notifyFn("⛔ همگامیِ دو پل: واگرایی در " . implode('، ', $res['diverged'])
                . " — برای رفع، مالکِ آن مجموعه (طبقِ distribution-map ِ sync-steward) را صدا بزن.");
        } elseif ($prevDiv) {
            $notifyFn("✅ همگامیِ دو پل: واگراییِ قبلی (" . implode('، ', $prevDiv) . ") برطرف شد.");
        }
        $res['alerted_at'] = $now;
    }
    @file_put_contents($stateFile, json_encode($res, JSON_UNESCAPED_SLASHES));
    return ['ran' => true, 'diverged' => $res['diverged'], 'alerted' => $changed];
}
