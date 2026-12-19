<?php
declare(strict_types=1);
// aron_bridge_watch.php — Zero-Actions Germany-host watcher for ChatGPT Glass Room v2 (`ChatGPT-Agent-Backup/aron-workspace/`).
// Runs inside ops-host tick.php: polls `aron-workspace/ops-bridge/requests/` vs `results/` via GitHub API (read token from holding-vault),
// writes non-secret status to ops_var('aron-bridge-watch.json'), and alerts once per pending request via Telegram (if configured).

function ops_aron_bridge_watch_tick(): array {
    $statePath = function_exists('ops_var') ? ops_var('aron-bridge-watch.json') : sys_get_temp_dir() . '/aron-bridge-watch.json';
    $prev = @json_decode((string) @file_get_contents($statePath), true);
    if (!is_array($prev)) $prev = [];
    $now = time();
    // Throttle to once every 10 minutes per tick cycle
    if (isset($prev['checked_at']) && ($now - (int)$prev['checked_at']) < 600) {
        return $prev;
    }

    $token = function_exists('ops_secret') ? ops_secret('OPS_GITHUB_TOKEN') : '';
    $owner = function_exists('hv_owner') ? hv_owner() : '';
    if ($token === '' || $owner === '') {
        $out = ['checked_at' => $now, 'status' => 'skipped_no_token_or_owner', 'pending' => []];
        @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $out;
    }

    $ghGet = static function (string $path) use ($token, $owner): array {
        $url = "https://api.github.com/repos/{$owner}/ChatGPT-Agent-Backup/contents/{$path}";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$token}",
                "Accept: application/vnd.github+json",
                "User-Agent: holding-ops-aron-bridge/1.0",
            ],
        ]);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = @json_decode($body, true);
        return [$code, is_array($j) ? $j : []];
    };

    [$rc1, $reqs] = $ghGet('aron-workspace/ops-bridge/requests');
    [$rc2, $ress] = $ghGet('aron-workspace/ops-bridge/results');
    if ($rc1 !== 200) {
        $out = ['checked_at' => $now, 'status' => "github_http_{$rc1}", 'pending' => []];
        @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $out;
    }

    $doneSet = [];
    if ($rc2 === 200) {
        foreach ($ress as $item) {
            if (is_array($item) && isset($item['name'])) {
                $doneSet[(string)$item['name']] = true;
            }
        }
    }

    $pending = [];
    foreach ($reqs as $item) {
        if (!is_array($item) || !isset($item['name'])) continue;
        $name = (string)$item['name'];
        if (!str_ends_with($name, '.json') || str_ends_with($name, '.template.json')) continue;
        if (!isset($doneSet[$name])) {
            $pending[] = $name;
        }
    }

    $alerted = is_array($prev['alerted'] ?? null) ? $prev['alerted'] : [];
    $newPending = array_values(array_diff($pending, $alerted));
    if ($newPending && function_exists('ops_tg_send')) {
        $msg = "🔔 درخواستِ تازه در پلِ اتاقکِ شیشه‌ایِ آرون (ChatGPT-Agent-Backup/aron-workspace/ops-bridge/requests):\n• "
             . implode("\n• ", $newPending)
             . "\nاجرا: python3 Sys.scripts/aron_glass_room_sync.py process-ops";
        @ops_tg_send($msg);
        $alerted = array_values(array_unique(array_merge($alerted, $newPending)));
    }

    $out = [
        'checked_at' => $now,
        'status' => 'ok',
        'pending_count' => count($pending),
        'pending' => $pending,
        'alerted' => $alerted,
    ];
    @file_put_contents($statePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return $out;
}
