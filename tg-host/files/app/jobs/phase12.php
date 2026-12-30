<?php
// Phase 12 — internal-only job: purge a closed bundle's posts from allowlisted Trainer Telegram channels.
// Enqueued by sibling routine-host (session-command-fire.php) immediately after Step 4 closes a bundle on main.
// Safety fences:
//   - Internal only (roles => [] in registry.php; never callable from the public HTTP door).
//   - Only touches allowlisted Trainer channels of kind archive/panel/created (never source or arbitrary chats).
//   - Uses messages.search(q: $key) across full channel history + tg_fwd_rows() for $key, matching exact \bb<id>\b
//     plus any album companions sharing grouped_id.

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
        $hb(['phase' => 'search', 'key' => $key, 'chat' => $title]);
        $matchedIds = [];
        $matchedGroups = [];
        $isChan = tg_is_channel($peer);

        // Full-history server-side search for $key in this allowlisted Trainer channel (handles bundles of any age)
        try {
            $res = $api->messages->search(
                peer: tg_ip($peer),
                q: $key,
                filter: ['_' => 'inputMessagesFilterEmpty'],
                min_date: 0,
                max_date: 0,
                offset_id: 0,
                add_offset: 0,
                limit: 100,
                max_id: 0,
                min_id: 0,
                hash: 0
            );
            $msgs = is_array($res['messages'] ?? null) ? $res['messages'] : [];
            foreach ($msgs as $m) {
                if (!is_array($m) || empty($m['id'])) continue;
                if (!$isChan && empty($m['out'])) continue;
                $txt = (string) ($m['message'] ?? '');
                if ($txt !== '' && preg_match($pattern, $txt)) {
                    $mid = (int) $m['id'];
                    $matchedIds[$mid] = true;
                    if (!empty($m['grouped_id'])) {
                        $matchedGroups[(string) $m['grouped_id']] = $mid;
                    }
                }
            }
        } catch (Throwable $e) {
            tg_log('step4_purge', "key={$key} search_err peer={$peer} " . substr($e->getMessage(), 0, 120));
        }

        // Fetch neighbor IDs around any matched album caption to include grouped_id media companions
        if ($matchedGroups) {
            $probeIds = [];
            foreach ($matchedGroups as $anchorId) {
                for ($d = -10; $d <= 10; $d++) {
                    if ($anchorId + $d > 0) $probeIds[$anchorId + $d] = true;
                }
            }
            $probeList = array_keys($probeIds);
            foreach (array_chunk($probeList, 100) as $ch) {
                foreach (tg_get_msgs($api, $peer, $ch) as $m) {
                    if (!is_array($m) || empty($m['id'])) continue;
                    $gid = (string) ($m['grouped_id'] ?? '');
                    if ($gid !== '' && isset($matchedGroups[$gid])) {
                        $matchedIds[(int) $m['id']] = true;
                    }
                }
            }
        }

        // Also include verified forwarded archive messages from forwarded.jsonl
        if (!empty($fwdByPeer[$peer])) {
            $fids = array_values(array_unique(array_map('intval', $fwdByPeer[$peer])));
            foreach (tg_get_msgs($api, $peer, $fids) as $i => $m) {
                if ($m && ($isChan || !empty($m['out']))) {
                    $matchedIds[$fids[$i]] = true;
                }
            }
        }

        $ids = array_keys($matchedIds);
        sort($ids);
        if (!$ids) continue;

        $deletedCount = 0;
        foreach (array_chunk($ids, 50) as $chunk) {
            tg_rate('edit_hour');
            if ($isChan) {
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
