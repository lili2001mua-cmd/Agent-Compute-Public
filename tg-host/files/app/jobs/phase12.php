<?php
// Phase 12 — Step-4 Trainer Telegram channel purge (internal tick + admin key).
// Enqueued by sibling routine-host (via control.hohedoc.ir/var/purge-req/<key>.json -> tg_button_intake_tick)
// immediately after Step 4 closes a bundle on main.
// Safety fences:
//   - Only internal tick or admin role (never read or chain).
//   - Only touches allowlisted Trainer channels of kind archive/panel/created (never source or arbitrary chats).
//   - Combines 3 verified ID sources inside allowlisted targets:
//       1) status.json archive.{chat_id, message_ids, analysis_message_id} on main
//       2) Full-history messages.search(q: $key) matching exact \bb<id>\b + album grouped_id companions
//       3) tg_fwd_rows() (var/forwarded.jsonl) for $key

require_once __DIR__ . '/phase6.php';

/** Normalize a Telegram channel id from status.json (e.g. 3977407606 -> -1003977407606). */
function tg_step4_norm_channel_id($raw): ?int {
    if ($raw === null || $raw === '') return null;
    $s = trim((string) $raw);
    if (!preg_match('/^-?[0-9]{5,20}$/', $s)) return null;
    $n = (int) $s;
    if ($n > 0) return (int) ('-100' . $n);
    return $n;
}

/** Read archive message IDs for $key from Memory-Workflow/intake-pool/state/telegram/<key>/status.json on main. */
function tg_step4_status_archive_ids(string $key): array {
    if (!function_exists('tg_gh') || !defined('TG_REPO')) return [];
    [$c, $doc] = tg_gh('GET', '/repos/' . TG_REPO . '/contents/Memory-Workflow/intake-pool/state/telegram/' . rawurlencode($key) . '/status.json?ref=main');
    if ($c !== 200 || !is_array($doc) || empty($doc['content'])) return [];
    $st = json_decode((string) base64_decode((string) $doc['content']), true);
    if (!is_array($st) || !is_array($st['archive'] ?? null)) return [];
    $arch = $st['archive'];
    $peer = tg_step4_norm_channel_id($arch['chat_id'] ?? null);
    $ids = [];
    // Support button-delivered schema: archive.link ("https://t.me/c/<cid>/<mid>") + archive.forwarded_ids
    $link = (string) ($arch['link'] ?? '');
    if ($link !== '' && preg_match('#/c/([0-9]{5,20})/([0-9]{1,12})#', $link, $m)) {
        if ($peer === null) $peer = tg_step4_norm_channel_id($m[1]);
        $lmid = (int) $m[2];
        if ($lmid > 0) $ids[$lmid] = true;
    }
    if ($peer === null) return [];
    foreach ((array) ($arch['message_ids'] ?? []) as $mid) {
        $mi = (int) $mid;
        if ($mi > 0) $ids[$mi] = true;
    }
    foreach ((array) ($arch['forwarded_ids'] ?? []) as $mid) {
        $mi = (int) $mid;
        if ($mi > 0) $ids[$mi] = true;
    }
    $amid = (int) ($arch['analysis_message_id'] ?? 0);
    if ($amid > 0) $ids[$amid] = true;
    return $ids ? [$peer => array_keys($ids)] : [];
}

function job_step4_purge_channel(array $a, callable $hb, string $role = 'read'): array {
    if (!in_array($role, ['internal', 'admin'], true)) {
        throw new RuntimeException('step4_purge_channel: internal or admin role required');
    }
    $key = trim((string) ($a['key'] ?? ''));
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) {
        throw new RuntimeException('step4_purge_channel: invalid bundle key');
    }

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
        return ['key' => $key, 'total_deleted' => 0, 'by_chat' => [], 'deleted_ids' => []];
    }

    // 1) Collect known archive message IDs from status.json on main (before opening MadelineProto)
    $statusByPeer = tg_step4_status_archive_ids($key);

    // 2) Collect known forwarded archive message IDs from forwarded.jsonl
    $fwdByPeer = [];
    foreach (tg_fwd_rows() as $r) {
        if (($r['key'] ?? '') === $key && !empty($r['dst']) && !empty($r['dst_id'])) {
            $fwdByPeer[(int) $r['dst']][] = (int) $r['dst_id'];
        }
    }

    $hb(['phase' => 'connect', 'key' => $key]);
    $pattern = '/\b' . preg_quote($key, '/') . '\b/i';

    return tg_mp_with(tg_session_dir(), function ($api) use ($key, $targets, $statusByPeer, $fwdByPeer, $pattern, $hb) {
        $totalDeleted = 0;
        $byChat = [];
        $deletedIdsByChat = [];
        $warmed = false;

        $callHealed = function (callable $fn) use ($api, &$warmed) {
            try {
                return $fn();
            } catch (Throwable $e) {
                if (!$warmed && function_exists('tg_is_peer_not_in_db') && tg_is_peer_not_in_db($e) && function_exists('tg_peer_warm')) {
                    $warmed = true;
                    tg_peer_warm($api);
                    return $fn();
                }
                throw $e;
            }
        };

        foreach ($targets as $peer => $title) {
            $hb(['phase' => 'search', 'key' => $key, 'chat' => $title]);
            $matchedIds = [];
            $matchedGroups = [];
            $isChan = tg_is_channel($peer);

            // A) Full-history server-side search for $key in this allowlisted Trainer channel
            try {
                $res = $callHealed(fn() => $api->messages->search(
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
                ));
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

            // B) Known IDs from status.json archive block + forwarded.jsonl (verified to still exist in this channel)
            $knownIds = array_values(array_unique(array_merge(
                array_map('intval', $statusByPeer[$peer] ?? []),
                array_map('intval', $fwdByPeer[$peer] ?? [])
            )));
            if ($knownIds) {
                try {
                    $fetched = $callHealed(fn() => tg_get_msgs($api, $peer, $knownIds));
                    foreach ($fetched as $i => $m) {
                        if ($m && ($isChan || !empty($m['out']))) {
                            $mid = $knownIds[$i];
                            $matchedIds[$mid] = true;
                            if (!empty($m['grouped_id'])) {
                                $matchedGroups[(string) $m['grouped_id']] = $mid;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    tg_log('step4_purge', "key={$key} get_known_err peer={$peer} " . substr($e->getMessage(), 0, 120));
                }
            }

            // C) Fetch neighbor IDs around any matched album message to include grouped_id media companions
            if ($matchedGroups) {
                $probeIds = [];
                foreach ($matchedGroups as $anchorId) {
                    for ($d = -10; $d <= 10; $d++) {
                        if ($anchorId + $d > 0) $probeIds[$anchorId + $d] = true;
                    }
                }
                $probeList = array_keys($probeIds);
                foreach (array_chunk($probeList, 100) as $ch) {
                    try {
                        foreach ($callHealed(fn() => tg_get_msgs($api, $peer, $ch)) as $m) {
                            if (!is_array($m) || empty($m['id'])) continue;
                            $gid = (string) ($m['grouped_id'] ?? '');
                            if ($gid !== '' && isset($matchedGroups[$gid])) {
                                $matchedIds[(int) $m['id']] = true;
                            }
                        }
                    } catch (Throwable $e) {
                        tg_log('step4_purge', "key={$key} album_err peer={$peer} " . substr($e->getMessage(), 0, 120));
                    }
                }
            }

            $ids = array_keys($matchedIds);
            sort($ids);
            if (!$ids) continue;

            $deletedCount = 0;
            foreach (array_chunk($ids, 50) as $chunk) {
                tg_rate('edit_hour');
                $callHealed(function () use ($api, $isChan, $peer, $chunk) {
                    if ($isChan) {
                        $api->channels->deleteMessages(channel: tg_ip($peer), id: $chunk);
                    } else {
                        $api->messages->deleteMessages(revoke: true, id: $chunk);
                    }
                });
                $deletedCount += count($chunk);
            }
            $totalDeleted += $deletedCount;
            $byChat[$title] = $deletedCount;
            $deletedIdsByChat[$title] = $ids;
        }

        tg_log('step4_purge', "key={$key} deleted={$totalDeleted}");
        return [
            'key' => $key,
            'total_deleted' => $totalDeleted,
            'by_chat' => $byChat,
            'deleted_ids' => $deletedIdsByChat,
        ];
    }, 300);
}
