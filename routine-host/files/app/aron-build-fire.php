<?php
declare(strict_types=1);
// aron-build-fire.php — Automatic 10s dispatcher for Codex `build_apk` requests.
// ops.hohe1.ir (aron_bridge_watch.php) drops a trigger file in control.hohedoc.ir/var/aron-build-req/<ts>-<job_id>.json
// whenever Codex pushes a new `build_apk` request to ChatGPT-Agent-Backup/aron-workspace/ops-bridge/requests/.
// This cron (same VPS user www-data) coalesces simultaneous requests (e.g. athlete + coach) into a single
// cloud builder session (`job=aron-build-apk run=aron-build-<yyyymmddhhmm>`) so Codex gets signed APKs
// automatically without human or Gemini manual intervention and with zero GitHub Actions minutes.
require_once __DIR__ . '/dispatch.php';

if (!function_exists('f_control_var')) {
    function f_control_var(): string { return dirname((string) realpath(R_ROOT)) . '/control.hohedoc.ir/var'; }
}

function aron_build_fire_state(array $s): void {
    $f = f_control_var() . '/aron-build-fire-state.json';
    @file_put_contents($f . '.tmp', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($f . '.tmp', 0640);
    @rename($f . '.tmp', $f);
}

function r_aron_build_fire(): void {
    $qDir = f_control_var() . '/aron-build-req';
    $reqs = glob($qDir . '/*.json') ?: [];
    if (!$reqs) return;
    sort($reqs);

    $fs = @json_decode((string) @file_get_contents(f_control_var() . '/aron-build-fire-state.json'), true) ?: [];
    // Coalesce window (5 min): if a builder session was just fired, keep queue files until window passes
    // so simultaneous requests (athlete + coach) are drained by one session without duplicate spawns.
    if (($fs['state'] ?? '') === 'fired' && time() - (int) ($fs['at'] ?? 0) < 300) {
        return;
    }

    $jobIds = [];
    foreach ($reqs as $f) {
        $q = @json_decode((string) @file_get_contents($f), true) ?: [];
        $jid = (string) ($q['job_id'] ?? basename($f, '.json'));
        if ($jid !== '') $jobIds[] = $jid;
        @unlink($f);
    }

    $d = new DateTime('now', new DateTimeZone('Asia/Tehran'));
    $runId = 'aron-build-' . $d->format('YmdHi');
    $base = ['run' => $runId, 'job_ids' => $jobIds, 'at' => time()];

    if (!r_armed() || !r_country_ok()) {
        aron_build_fire_state($base + ['state' => 'failed', 'error' => !r_armed() ? 'firing is not armed' : 'host country not confirmed']);
        return;
    }
    $jobs = r_jobs()['jobs'] ?? [];
    $job = null;
    foreach ($jobs as $j) {
        if (($j['id'] ?? '') === 'aron-build-apk') { $job = $j; break; }
    }
    if (!$job) {
        aron_build_fire_state($base + ['state' => 'failed', 'error' => 'aron-build-apk missing from jobs.json']);
        return;
    }

    $runbook = (string) ($job['runbook'] ?? 'Memory-Routine-Runbook/aron-build-apk.md');
    if (is_file(__DIR__ . '/ai-dispatch.php')) {
        require_once __DIR__ . '/ai-dispatch.php';
        $aiRes = rt_ai_fire_process('routine.aron-build-apk', 'aron-build-apk', $runId, [
            'runbook' => $runbook,
            'job_ids' => implode(',', $jobIds),
            'instruction' => "مخزن Agent-Project-Backup را از main تازه کن و رانبوک {$runbook} را برای پردازش صف build_apk اجرا کن.",
        ]);
        if ($aiRes !== null) {
            if (($aiRes['state'] ?? '') === 'fired') {
                $st = $base + ['state' => 'fired', 'session' => (string) ($aiRes['session'] ?? ''), 'via' => (string) ($aiRes['via'] ?? '')];
                aron_build_fire_state($st);
                r_log("aron-build-fire {$runId} via " . ($st['via'] ?: 'ai-dispatch') . ' jobs=' . implode(',', $jobIds));
                r_notify("🚀 سشن خودکار ساخت APK آرون روشن شد ({$runId})\nدرخواست‌ها: " . implode('، ', $jobIds) . (!empty($st['session']) ? "\n{$st['session']}" : ''));
                return;
            }
            aron_build_fire_state($base + ['state' => 'failed', 'error' => (string) ($aiRes['why'] ?? 'dispatch failed')]);
            r_log("aron-build-fire {$runId} failed: " . (string) ($aiRes['why'] ?? 'dispatch failed'));
            return;
        }
    }

    $keys = r_keys()['keys'];
    $health = r_read_json('keys-health.json');
    $scope = (string) ($job['account_class'] ?? 'agent-project-backup');
    foreach (($job['accounts'] ?? ['acct-a']) as $alias) {
        $k = $keys[$alias][$scope] ?? null;
        $hk = "{$alias}-{$scope}";
        if (!$k) continue;
        $hs = $health[$hk] ?? ['state' => 'ok'];
        if ($hs['state'] === 'dead' || ($hs['state'] === 'cooldown' && ($hs['until'] ?? 0) > time())) continue;
        $r = r_fire($k, 'aron-build-apk', $runId);
        r_log("aron-build-fire {$runId} via {$hk} http={$r['code']} jobs=" . implode(',', $jobIds));
        $health[$hk] = ['state' => 'ok', 'last_code' => $r['code'], 'at' => time()];
        if ($r['code'] === 429) {
            $health[$hk] = ['state' => 'cooldown', 'until' => time() + max($r['retry'], 3600), 'last_code' => 429, 'at' => time()];
        }
        r_write_json('keys-health.json', $health);
        if ($r['code'] >= 200 && $r['code'] < 300) {
            aron_build_fire_state($base + ['state' => 'fired', 'session' => $r['session'], 'via' => $hk]);
            r_notify("🚀 سشن خودکار ساخت APK آرون روشن شد ({$runId})\nدرخواست‌ها: " . implode('، ', $jobIds) . ($r['session'] !== '' ? "\n{$r['session']}" : ''));
            return;
        }
        aron_build_fire_state($base + ['state' => 'failed', 'error' => $r['code'] === 429 ? 'usage cap of the account' : 'Claude answered HTTP ' . $r['code']]);
        return;
    }
    aron_build_fire_state($base + ['state' => 'failed', 'error' => 'no healthy dispatcher key on the host']);
}
