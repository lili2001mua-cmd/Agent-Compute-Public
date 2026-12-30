<?php
// Phase 12 — internal-only job: purge a closed bundle's own messages from allowlisted Trainer Telegram channels.
// Enqueued by sibling routine-host (session-command-fire.php) immediately after Step 4 closes a bundle on main.
// Safety fences:
//   - Internal only (roles => [] in registry.php; never callable from the public HTTP door).
//   - Only touches allowlisted Trainer channels of kind archive/panel/created (never source or arbitrary chats).
//   - Only deletes messages sent by our own account (out=true) that either match tg_fwd_rows() for $key
//     or explicitly contain the exact bundle key (\bb<digits>\b) plus their grouped_id media album companions.

require_once __DIR__ . '/phase6.php';

function job_step4_purge_channel(array $a, callable $hb): array {
    $key = trim((string) ($a['key'] ?? ''));
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
        throw new RuntimeException('step4_purge_channel: invalid bundle key');
    }
    $hb(['phase' => 'connect', 'key' => $key]);
    $api = tg_api();
    $chats = tg_chain_chats()['chats'] ?? [];
    $targets = [];
    foreach ($chats as $id => $meta) {
        $kind = (string) ($meta['kind'] ?? '');
        if (in_array($kind, ['archive', 'panel', 'created'], true)) {
            $targets[(int) $id] = (string) ($meta['title'] ?? $id);
        }
    }
    if (!$targets) {
        tg_log('step4_purge', "key={$key} no_target_channels");
        return ['key' => $key, 'total_deleted' => 0, 'by_chat' => []];
    }

    // 1) Collect known forwarded archive message IDs from forwarded.jsonl
    $fwdByPeer = [];
    foreach (tg_fwd_rows() as $r) {
        if (($r['key'] ?? '') === $key && !empty($r['dst']) && !empty($r['dst_id'])) {
            $fwdByPeer[(int) $r['dst']][] = (int) $r['dst_id'];
        }
    }

    $pattern = '/\b' . preg_quote($key, '/') . '\b/i';
    $totalDeleted = 0;
    $byChat = [];

    foreach ($targets as $peer => $title) {
        $hb(['phase' => 'scan', 'key' => $key, 'chat' => $title]);
        $matchedIds = [];
        $matchedGroups = [];
        $allMsgs = [];

        // Scan up to 300 recent messages (3 pages of 100) in this Trainer channel
        $offsetId = 0;
        for ($page = 0; $page < 3; $page++) {
            $res = $api->messages->getHistory(
                peer: tg_ip($peer),
                offset_id: $offsetId,
                offset_date: 0,
                add_offset: 0,
                limit: 100,
                max_id: 0,
                min_id: 0,
                hash: 0
            );
            $msgs = is_array($res['messages'] ?? null) ? $res['messages'] : [];
            if (!$msgs) break;
            foreach ($msgs as $m) {
                if (!is_array($m) || empty($m['id'])) continue;
                $mid = (int) $m['id'];
                $offsetId = $offsetId === 0 ? $mid : min($offsetId, $mid);
                if (empty($m['out'])) continue; // fence: own messages only
                $allMsgs[$mid] = $m;
                $txt = (string) ($m['message'] ?? '');
                if ($txt !== '' && preg_match($pattern, $txt)) {
                    $matchedIds[$mid] = true;
                    if (!empty($m['grouped_id'])) {
                        $matchedGroups[(string) $m['grouped_id']] = true;
                    }
                }
            }
            if (count($msgs) < 100) break;
        }

        // Include media album companions sharing grouped_id with any matched caption message
        if ($matchedGroups) {
            foreach ($allMsgs as $mid => $m) {
                $gid = (string) ($m['grouped_id'] ?? '');
                if ($gid !== '' && isset($matchedGroups[$gid])) {
                    $matchedIds[$mid] = true;
                }
            }
        }

        // Also include verified own forwarded archive messages from forwarded.jsonl
        if (!empty($fwdByPeer[$peer])) {
            $fids = array_values(array_unique(array_map('intval', $fwdByPeer[$peer])));
            foreach (tg_get_msgs($api, $peer, $fids) as $i => $m) {
                if ($m && !empty($m['out'])) {
                    $matchedIds[$fids[$i]] = true;
                }
            }
        }

        $ids = array_keys($matchedIds);
        sort($ids);
        if (!$ids) continue;

        // Delete in batches of 50 respecting channel rate limit
        $deletedCount = 0;
        foreach (array_chunk($ids, 50) as $chunk) {
            tg_rate('edit_hour');
            if (tg_is_channel($peer)) {
                $api->channels->deleteMessages(channel: tg_ip($peer), id: $chunk);
            } else {
                $api->messages->deleteMessages(revoke: true, id: $chunk);
            }
            $deletedCount += count($chunk);
        }
        $totalDeleted += $deletedCount;
        $byChat[$title] = $deletedCount;
    }

    tg_log('step4_purge', "key={$key} deleted={$totalDeleted}");
    return ['key' => $key, 'total_deleted' => $totalDeleted, 'by_chat' => $byChat];
}
