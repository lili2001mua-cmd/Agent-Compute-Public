<?php
// «سشن بساز و اجرا کن» of the My-Control-Project app (user decision 1405-08-12).
// control.hohedoc.ir only drops a request file in its own var/fire-req/ (signed by the phone, biometric first).
// This cron (same hosting user, so it can read the sibling folder) fires the account's dispatcher with
// job=step3-bundle run=step3-<key>-<yyyymmddhhmm>; the dispatcher checks the registry row and runs
// Memory-Routine-Runbook/step3-bundle.md, which names the session «گامِ ۳ · key · topic» first.
// One bundle per tick; the same safety as the clock: armed + supported country + healthy key; 429 never rotates.
require_once __DIR__ . '/dispatch.php';

function f_control_var(): string { return dirname((string) realpath(R_ROOT)) . '/control.hohedoc.ir/var'; }

function f_state(array $s): void {
    $f = f_control_var() . '/fire-state.json';
    $all = @json_decode((string) @file_get_contents($f), true) ?: [];
    $all[$s['key']] = $s;
    @file_put_contents($f . '.tmp', json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($f . '.tmp', 0600);
    @rename($f . '.tmp', $f);
}

// Step-3 runbook follows the registered active executor (Memory-Workflow/intake-pool/step3-executor.json
// on the holding's main), not a hardcoded AI name. Unreadable key, unknown executor, or a runbook path
// outside Memory-Routine-Runbook/ => today's assignment stays: pool-step3-grok.md.
const F_STEP3_DEFAULT_RUNBOOK = 'Memory-Routine-Runbook/pool-step3-grok.md';

function f_step3_runbook_from(?array $cfg): string {
    if (!is_array($cfg)) return F_STEP3_DEFAULT_RUNBOOK;
    $active = (string) ($cfg['active'] ?? '');
    $row = $cfg['executors'][$active] ?? null;
    if ($active === '' || !is_array($row)) return F_STEP3_DEFAULT_RUNBOOK;
    if (isset($row['status']) && $row['status'] !== 'active') return F_STEP3_DEFAULT_RUNBOOK;
    $rb = (string) ($row['runbook'] ?? '');
    if (!preg_match('#^Memory-Routine-Runbook/[A-Za-z0-9._-]+\.md$#', $rb)) return F_STEP3_DEFAULT_RUNBOOK;
    return $rb;
}

function f_step3_runbook(): string {
    if (!function_exists('r_gh_get')) return F_STEP3_DEFAULT_RUNBOOK;
    $r = r_gh_get('Memory-Workflow/intake-pool/step3-executor.json', 'application/vnd.github.raw+json');
    if (($r['code'] ?? 0) !== 200) {
        r_log('step3-fire executor key unreadable (http ' . (int) ($r['code'] ?? 0) . '); runbook stays ' . F_STEP3_DEFAULT_RUNBOOK);
        return F_STEP3_DEFAULT_RUNBOOK;
    }
    $cfg = json_decode((string) $r['body'], true);
    return f_step3_runbook_from(is_array($cfg) ? $cfg : null);
}

function r_step3_fire(): void {
    $reqs = glob(f_control_var() . '/fire-req/*.json') ?: [];
    if (!$reqs) return;
    sort($reqs);
    $file = $reqs[0];
    $q = json_decode((string) @file_get_contents($file), true) ?: [];
    @unlink($file);                                         // one try per press; the app shows the result
    $key = (string) ($q['key'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) return;
    $d = new DateTime('now', new DateTimeZone('Asia/Tehran'));
    $runId = 'step3-' . $key . '-' . $d->format('YmdHi');
    $base = ['key' => $key, 'run' => $runId, 'at' => time()];
    if (!r_armed() || !r_country_ok()) { f_state($base + ['state' => 'failed', 'error' => !r_armed() ? 'firing is not armed' : 'host country not confirmed']); return; }
    $jobs = r_jobs()['jobs'] ?? [];
    $job = null; foreach ($jobs as $j) if (($j['id'] ?? '') === 'step3-bundle') $job = $j;
    if (!$job) { f_state($base + ['state' => 'failed', 'error' => 'step3-bundle missing from jobs.json']); return; }
    $runbook = f_step3_runbook();
    $procKey = (string) ($q['process'] ?? '');
    if (!in_array($procKey, ['trainer.step3_mapping', 'trainer.one_button_to_step3'], true)) {
        $procKey = 'trainer.step3_mapping';
    }
    if (is_file(__DIR__ . '/ai-dispatch.php')) {
        require_once __DIR__ . '/ai-dispatch.php';
        $aiRes = rt_ai_fire_process($procKey, 'step3-bundle', $runId, [
            'key' => $key,
            'runbook' => $runbook,
            'instruction' => "مخزن Agent-Project-Backup را از main تازه کن و رانبوک {$runbook} را برای کلید {$key} اجرا کن.",
        ]);
        if ($aiRes !== null) {
            if (($aiRes['state'] ?? '') === 'fired') {
                $st = $base + ['state' => 'fired', 'session' => (string) ($aiRes['session'] ?? ''), 'via' => (string) ($aiRes['via'] ?? '')];
                if (array_key_exists('webhook_sent', $aiRes)) $st['webhook_sent'] = (bool) $aiRes['webhook_sent'];
                if (array_key_exists('webhook_code', $aiRes)) $st['webhook_code'] = (int) $aiRes['webhook_code'];
                f_state($st);
                r_log("step3-fire {$runId} via " . ($st['via'] ?: 'ai-dispatch') . (isset($st['webhook_sent']) ? ' webhook=' . ($st['webhook_sent'] ? 'ok' : 'none') : ''));
            } else {
                f_state($base + ['state' => 'failed', 'error' => (string) ($aiRes['why'] ?? 'dispatch failed')]);
                r_log("step3-fire {$runId} failed: " . (string) ($aiRes['why'] ?? 'dispatch failed'));
            }
            return;
        }
    }
    $keys = r_keys()['keys'];
    $health = r_read_json('keys-health.json');
    $scope = $job['account_class'];
    foreach ($job['accounts'] as $alias) {
        $k = $keys[$alias][$scope] ?? null;
        $hk = "$alias-$scope";
        if (!$k) continue;
        $hs = $health[$hk] ?? ['state' => 'ok'];
        if ($hs['state'] === 'dead' || ($hs['state'] === 'cooldown' && ($hs['until'] ?? 0) > time())) continue;
        $r = r_fire($k, 'step3-bundle', $runId);
        r_log("step3-fire {$runId} via {$hk} http={$r['code']}");
        $health[$hk] = ['state' => 'ok', 'last_code' => $r['code'], 'at' => time()];
        if ($r['code'] === 429) $health[$hk] = ['state' => 'cooldown', 'until' => time() + max($r['retry'], 3600), 'last_code' => 429, 'at' => time()];
        r_write_json('keys-health.json', $health);
        if ($r['code'] >= 200 && $r['code'] < 300) { f_state($base + ['state' => 'fired', 'session' => $r['session']]); return; }
        f_state($base + ['state' => 'failed', 'error' => $r['code'] === 429 ? 'usage cap of the account' : 'Claude answered HTTP ' . $r['code']]);
        return;                                             // one account, one try: never work around a cap or a refusal
    }
    f_state($base + ['state' => 'failed', 'error' => 'no healthy dispatcher key on the host']);
}
