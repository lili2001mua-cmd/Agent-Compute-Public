<?php
// Step-4 Phase-A trigger watcher on routine.hohedoc.ir (two-phase safe close).
// control.hohedoc.ir drops a signed request in var/step4-req/<key>.json; this cron dispatches
// trainer.step4 via ai-dispatch.php (Codex manager + optional Gemini helper) and writes status to
// var/step4-state.json. One bundle per tick; respects armed + country + 429 cooldown guards.
require_once __DIR__ . '/dispatch.php';
require_once __DIR__ . '/step3-fire.php';

function f_step4_state(array $s): void {
    $f = f_control_var() . '/step4-state.json';
    $all = @json_decode((string) @file_get_contents($f), true) ?: [];
    $all[$s['key']] = $s;
    @file_put_contents($f . '.tmp', json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($f . '.tmp', 0600);
    @rename($f . '.tmp', $f);
}

function r_step4_fire(): void {
    $reqs = glob(f_control_var() . '/step4-req/*.json') ?: [];
    if (!$reqs) return;
    sort($reqs);
    $file = $reqs[0];
    $q = json_decode((string) @file_get_contents($file), true) ?: [];
    @unlink($file);
    $key = (string) ($q['key'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) return;
    $d = new DateTime('now', new DateTimeZone('Asia/Tehran'));
    $runId = 'step4-' . $key . '-' . $d->format('YmdHi');
    $base = ['key' => $key, 'run' => $runId, 'at' => time()];
    if (!r_armed() || !r_country_ok()) {
        f_step4_state($base + ['state' => 'failed', 'error' => !r_armed() ? 'firing is not armed' : 'host country not confirmed']);
        return;
    }
    if (!is_file(__DIR__ . '/ai-dispatch.php')) {
        f_step4_state($base + ['state' => 'failed', 'error' => 'ai-dispatch.php missing']);
        return;
    }
    require_once __DIR__ . '/ai-dispatch.php';
    $aiRes = rt_ai_fire_process('trainer.step4', 'step4-audit', $runId, [
        'key' => $key,
        'instruction' => "فازِ الفِ گامِ ۴ (ممیزی و برداشتِ بازخوردِ بی‌خطر) را برای کلیدِ {$key} اجرا کن.",
    ]);
    if ($aiRes !== null && ($aiRes['state'] ?? '') === 'fired') {
        $st = $base + [
            'state' => 'fired',
            'session' => (string) ($aiRes['session'] ?? ''),
            'via' => (string) ($aiRes['via'] ?? ''),
            'branch' => (string) ($aiRes['branch'] ?? ''),
            'idea_keep_drive' => !empty($aiRes['idea_keep_drive']),
        ];
        f_step4_state($st);
        r_log("step4-fire {$runId} via " . ($st['via'] ?: 'ai-dispatch'));
        return;
    }
    $err = is_array($aiRes) ? (string) ($aiRes['why'] ?? 'step4 dispatch failed') : 'no active executor configured for trainer.step4';
    f_step4_state($base + ['state' => 'failed', 'error' => $err]);
    r_log("step4-fire {$runId} failed: {$err}");
}
