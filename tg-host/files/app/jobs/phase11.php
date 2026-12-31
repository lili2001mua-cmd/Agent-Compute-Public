<?php
// Phase 11 — Host-bridge one-button intake & delivery (zero private GitHub Actions).
// Replaces private .github/workflows/button-chain.yml for the app's «بستهٔ تازه» button (t-intake):
//   1) control.hohedoc.ir/api.php drops var/intake-req/<id>.json instead of dispatching private Actions.
//   2) tg_button_intake_tick() enqueues internal job `button_intake` (MadelineProto + Drive upload).
//   3) job_button_intake() pulls the latest unpulled bundle from `instant saver`, uploads media to Drive
//      (reusing phase10 helpers), creates temporary Drive share links for video/audio, writes allowlisted
//      host-pull.json, and hands off via control.hohedoc.ir/var/intake-pulled/<key>.json.
//   4) control-host/app/button.php commits status.json/REVIEW.md, dispatches FREE Agent-Compute-Public/enrich.yml
//      (if video/audio), lands the artifact, triggers routine-host Step 3 (trainer.one_button_to_step3),
//      and drops var/deliver-req/<key>.json for `button_deliver` here to forward to Routine Trainer 1 & 2.
//   5) After enrich finishes, control-host drops var/revoke-drive-req/<key>.json for `button_revoke_drive`.

const TG_BTN_HISTORY_LIMIT = 120;

/** Sibling control.hohedoc.ir/var directory on the same Germany host. */
function tg_control_var(): string {
    if (isset($GLOBALS['tg_control_var_override']) && is_string($GLOBALS['tg_control_var_override'])) {
        return rtrim($GLOBALS['tg_control_var_override'], '/');
    }
    $root = defined('TG_BASE') ? (string) TG_BASE : dirname(__DIR__, 2);
    return dirname((string) (realpath($root) ?: $root)) . '/control.hohedoc.ir/var';
}

/** Resolve the allowlisted archive channel (kind === 'archive') in var/chain-chats.json. */
function tg_button_archive_chat(): ?int {
    foreach (tg_chain_chats()['chats'] as $id => $m) {
        if (($m['kind'] ?? '') === 'archive') return (int) $id;
    }
    return null;
}

/** Update control.hohedoc.ir/var/button-state.json atomically under button.lock. */
function tg_button_state_update(callable $fn): void {
    $cvar = tg_control_var();
    if (!is_dir($cvar)) return;
    $lk = @fopen($cvar . '/button.lock', 'c');
    if ($lk) @flock($lk, LOCK_EX);
    try {
        $f = $cvar . '/button-state.json';
        $cur = @json_decode((string) @file_get_contents($f), true);
        if (!is_array($cur)) $cur = [];
        $next = $fn($cur);
        if (is_array($next)) {
            $tmp = $f . '.tmp';
            @file_put_contents($tmp, json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            @chmod($tmp, 0640);
            if (function_exists('hv_align_web_owner')) hv_align_web_owner($tmp, 0640);
            @rename($tmp, $f);
        }
    } finally {
        if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
    }
}

/** Advance button-state.json stage (only when still active and matching request id/key). */
function tg_button_mark(string $stage, array $extra = []): void {
    $order = ['queued' => 0, 'step1' => 1, 'step2' => 2, 'step3' => 3, 'delivering' => 4, 'delivered' => 5, 'failed' => 6];
    tg_button_state_update(function (array $s) use ($stage, $extra, $order) {
        $curStage = (string) ($s['stage'] ?? '');
        if (in_array($curStage, ['delivered', 'failed', ''], true)) return null;
        $curIdx = $order[$curStage] ?? 0;
        $newIdx = $order[$stage] ?? -1;
        if ($newIdx < 0) return null;
        if ($stage !== 'failed' && $newIdx < $curIdx) return null;
        if ($curStage !== $stage) {
            if ($stage === 'failed') {
                $s['stage_before_fail'] = $curStage;
                if (empty($s['failed_stage'])) $s['failed_stage'] = (string) ($extra['at_stage'] ?? $curStage);
            }
            $s['stage'] = $stage;
            $s['stage_at'] = time();
        }
        foreach (['key', 'link', 'error'] as $k) {
            if (isset($extra[$k]) && $extra[$k] !== '') $s[$k] = $extra[$k];
        }
        $s['history'][] = ['stage' => $stage, 'at' => time()] + (isset($extra['note']) ? ['note' => $extra['note']] : []);
        $s['history'] = array_slice($s['history'], -20);
        if ($stage === 'delivered' || $stage === 'failed') $s['done_at'] = $s['done_at'] ?? time();
        return $s;
    });
}

/** Pure: from newest-first Telegram messages, pick the newest bundle with media not yet in main status.json. */
function tg_button_pick_latest_bundle(array $newestFirst, callable $existsOnMain, string $wantKey = ''): ?array {
    $grouped = tg_group_bundles(array_reverse($newestFirst));
    // Walk newest → oldest so the user's most recent post in Instant Saver is pulled first.
    for ($i = count($grouped) - 1; $i >= 0; $i--) {
        $b = $grouped[$i];
        $ids = array_map(fn($m) => (int) $m['id'], $b['media']);
        if (!$ids) continue;
        $types = array_map('tg_kind_group', $b['media']);
        if (!array_intersect($types, ['video', 'photo', 'document'])) continue;
        $key = 'b' . min($ids);
        if ($wantKey !== '' && $key !== $wantKey) continue;
        if ($wantKey === '' && $existsOnMain($key)) continue;
        $texts = [];
        if (!empty($b['text_before'])) $texts[] = trim(tg_m_text($b['text_before']));
        foreach ($b['media'] as $m) {
            $t = trim(tg_m_text($m));
            if ($t !== '') $texts[] = $t;
        }
        if (!empty($b['text_after'])) $texts[] = trim(tg_m_text($b['text_after']));
        $caption = trim(implode("\n\n", array_values(array_unique(array_filter($texts, fn($x) => $x !== '')))));
        return [
            'key' => $key,
            'media_ids' => $ids,
            'types' => $types,
            'source_url' => tg_host_source_url($b),
            'caption' => $caption,
        ];
    }
    return null;
}

/** Create a temporary public reader permission on a Drive file for free public enrich.yml runner. */
function tg_drive_share_public(string $fileId): array {
    $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '/permissions?supportsAllDrives=true&fields=id';
    [$c, $b] = tg_drive_http('POST', $url, json_encode(['role' => 'reader', 'type' => 'anyone']), ['Content-Type: application/json; charset=UTF-8']);
    if ($c < 200 || $c >= 300 || !is_array($b) || empty($b['id'])) {
        throw new RuntimeException('DRIVE_SHARE_FAIL ' . $c);
    }
    return [
        'drive_id' => $fileId,
        'permission_id' => (string) $b['id'],
        'url' => 'https://drive.google.com/uc?export=download&id=' . $fileId,
    ];
}

/** Revoke a temporary public reader permission on Drive (404 = already revoked). */
function tg_drive_revoke_permission(string $fileId, string $permId): bool {
    $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '/permissions/' . rawurlencode($permId) . '?supportsAllDrives=true';
    [$c] = tg_drive_http('DELETE', $url);
    return ($c >= 200 && $c < 300) || $c === 404;
}

/** Write a handoff file atomically into control.hohedoc.ir/var/<subdir>/<name>.json. */
function tg_button_write_handoff(string $subdir, string $name, array $payload): void {
    $dir = tg_control_var() . '/' . $subdir;
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (function_exists('hv_align_web_owner')) hv_align_web_owner($dir, 0750);
    $dst = $dir . '/' . $name . '.json';
    $tmp = $dst . '.tmp';
    file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
    @chmod($tmp, 0640);
    if (function_exists('hv_align_web_owner')) hv_align_web_owner($tmp, 0640);
    rename($tmp, $dst);
}

/** Tick hook (CLI, no library): watch control.hohedoc.ir/var/{intake-req,deliver-req,revoke-drive-req} and enqueue internal jobs. */
function tg_button_intake_tick(): void {
    if (PHP_SAPI !== 'cli') return;
    $cvar = tg_control_var();
    if (!is_dir($cvar)) return;
    $now = time();
    if (count(glob(tg_var('queue') . '/*.json') ?: []) >= TG_QUEUE_CAP) return;

    // 1) Revoke temporary Drive links first (fast, no MadelineProto)
    foreach (glob($cvar . '/revoke-drive-req/*.json') ?: [] as $rf) {
        $q = @json_decode((string) @file_get_contents($rf), true);
        @unlink($rf);
        if (!is_array($q) || empty($q['permissions']) || !is_array($q['permissions'])) continue;
        $id = tg_id();
        tg_status($id, ['id' => $id, 'job' => 'button_revoke_drive', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
        tg_write_json(tg_dir(tg_var('queue')) . '/' . $now . '-button_revoke_drive-' . $id . '.json',
            ['id' => $id, 'job' => 'button_revoke_drive', 'args' => ['key' => (string) ($q['key'] ?? ''), 'permissions' => $q['permissions']], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
        tg_log('chain', 'enqueued button_revoke_drive ' . (string) ($q['key'] ?? ''));
    }

    // 2) Button intake requests (t-intake)
    $reqs = glob($cvar . '/intake-req/*.json') ?: [];
    sort($reqs);
    if ($reqs) {
        $f = $reqs[0];
        $q = @json_decode((string) @file_get_contents($f), true) ?: [];
        @unlink($f);
        $wantKey = preg_match('/^b[0-9]{1,8}$/', (string) ($q['key'] ?? '')) ? (string) $q['key'] : '';
        $id = tg_id();
        tg_status($id, ['id' => $id, 'job' => 'button_intake', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
        tg_write_json(tg_dir(tg_var('queue')) . '/' . $now . '-button_intake-' . $id . '.json',
            ['id' => $id, 'job' => 'button_intake', 'args' => ['key' => $wantKey, 'req_id' => (string) ($q['id'] ?? '')], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
        tg_log('chain', 'enqueued button_intake key=' . ($wantKey ?: 'latest'));
        return;
    }

    // 3) Button deliver requests (forward to Routine Trainer 1 & 2)
    $dreqs = glob($cvar . '/deliver-req/*.json') ?: [];
    sort($dreqs);
    if ($dreqs) {
        $f = $dreqs[0];
        $q = @json_decode((string) @file_get_contents($f), true) ?: [];
        @unlink($f);
        $key = (string) ($q['key'] ?? '');
        if (preg_match('/^b[0-9]{1,8}$/', $key)) {
            $id = tg_id();
            tg_status($id, ['id' => $id, 'job' => 'button_deliver', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
            tg_write_json(tg_dir(tg_var('queue')) . '/' . $now . '-button_deliver-' . $id . '.json',
                ['id' => $id, 'job' => 'button_deliver', 'args' => ['key' => $key], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
            tg_log('chain', 'enqueued button_deliver ' . $key);
        }
    }

    // 4) Step-4 Trainer channel purge requests (dropped by sibling routine-host on Step-4 close)
    foreach (glob($cvar . '/purge-req/*.json') ?: [] as $pf) {
        if (count(glob(tg_var('queue') . '/*.json') ?: []) >= TG_QUEUE_CAP) break;
        $q = @json_decode((string) @file_get_contents($pf), true);
        @unlink($pf);
        $key = is_array($q) ? (string) ($q['key'] ?? '') : '';
        if (!preg_match('/^b[0-9]{1,8}$/', $key)) continue;
        $id = tg_id();
        tg_status($id, ['id' => $id, 'job' => 'step4_purge_channel', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
        tg_write_json(tg_dir(tg_var('queue')) . '/' . $now . '-step4_purge_channel-' . $id . '.json',
            ['id' => $id, 'job' => 'step4_purge_channel', 'args' => ['key' => $key], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
        tg_log('chain', 'enqueued step4_purge_channel ' . $key);
    }

    // 5) Repo-native Step-4 Telegram purge queue (Memory-Workflow/close-package/pending-tg-purge.json on main)
    // Allows ChatGPT / Codex / Claude / Grok / any AI employee without TG_HOST_ADMIN_KEY to trigger Step-4 purge safely.
    tg_pending_purge_repo_tick();
}

/**
 * Watch Memory-Workflow/close-package/pending-tg-purge.json on Agent-Project-Backup@main (throttled every 90s).
 * Safety gate: only enqueues step4_purge_channel (role=internal) if status.json on main has status === "بسته‌شده".
 * Injectable $ghFn / $putFn / $enqueueFn / $bypassThrottle allow pure unit testing.
 */
function tg_pending_purge_repo_tick(
    ?callable $ghFn = null,
    ?callable $putFn = null,
    ?callable $enqueueFn = null,
    bool $bypassThrottle = false
): array {
    $summary = ['checked' => false, 'enqueued' => [], 'skipped_unclosed' => []];
    if (!$bypassThrottle) {
        if (PHP_SAPI !== 'cli') return $summary;
        $stamp = tg_var('pending-tg-purge-last.txt');
        $last = (int) @file_get_contents($stamp);
        if (time() - $last < 90) return $summary;
        @file_put_contents($stamp, (string) time(), LOCK_EX);
    }
    $gh = $ghFn ?? 'tg_gh';
    $put = $putFn ?? 'tg_repo_put';
    $queuePath = 'Memory-Workflow/close-package/pending-tg-purge.json';
    [$c, $doc] = $gh('GET', '/repos/' . TG_REPO . '/contents/' . $queuePath . '?ref=main');
    if ($c !== 200 || !is_array($doc) || empty($doc['content'])) return $summary;
    $data = json_decode((string) base64_decode((string) $doc['content']), true);
    if (!is_array($data)) return $summary;
    $pending = is_array($data['pending'] ?? null) ? $data['pending'] : [];
    $processed = is_array($data['processed'] ?? null) ? $data['processed'] : [];
    $summary['checked'] = true;
    if (!$pending) return $summary;

    $now = time();
    $keep = [];
    $changed = false;
    foreach ($pending as $item) {
        if (!is_array($item)) { $changed = true; continue; }
        $key = trim((string) ($item['key'] ?? ''));
        if (!preg_match('/^b[0-9]{1,8}$/', $key)) { $changed = true; continue; }

        // Safety gate: verify bundle is closed on main before purging Telegram messages
        [$sc, $sdoc] = $gh('GET', '/repos/' . TG_REPO . '/contents/Memory-Workflow/intake-pool/state/telegram/' . rawurlencode($key) . '/status.json?ref=main');
        $st = ($sc === 200 && is_array($sdoc) && !empty($sdoc['content']))
            ? json_decode((string) base64_decode((string) $sdoc['content']), true)
            : null;
        if (!is_array($st) || trim((string) ($st['status'] ?? '')) !== 'بسته‌شده') {
            $keep[] = $item;
            $summary['skipped_unclosed'][] = $key;
            continue;
        }

        if ($enqueueFn !== null) {
            $jid = (string) $enqueueFn($key);
        } else {
            if (count(glob(tg_var('queue') . '/*.json') ?: []) >= TG_QUEUE_CAP) {
                $keep[] = $item;
                continue;
            }
            $jid = tg_id();
            tg_status($jid, ['id' => $jid, 'job' => 'step4_purge_channel', 'state' => 'queued', 'created_at' => $now, 'role' => 'internal']);
            tg_write_json(tg_dir(tg_var('queue')) . '/' . $now . '-step4_purge_channel-' . $jid . '.json',
                ['id' => $jid, 'job' => 'step4_purge_channel', 'args' => ['key' => $key], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
            tg_log('chain', 'enqueued step4_purge_channel (repo-queue) ' . $key);
        }
        $processed[] = [
            'key' => $key,
            'added_utc' => (string) ($item['added_utc'] ?? ''),
            'requested_by' => (string) ($item['requested_by'] ?? ''),
            'enqueued_utc' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'job_id' => $jid,
            'status' => 'enqueued',
        ];
        $summary['enqueued'][] = $key;
        $changed = true;
    }

    if ($changed) {
        if (count($processed) > 50) $processed = array_slice($processed, -50);
        $newDoc = json_encode(['pending' => array_values($keep), 'processed' => array_values($processed)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $put($queuePath, $newDoc, 'tg-host: enqueue pending-tg-purge (' . implode(',', $summary['enqueued'] ?: ['cleanup']) . ') [skip ci]', 'main');
    }
    return $summary;
}

/** Internal job: pull latest unpulled bundle (or specific key) from Telegram → Drive and hand off to control-host. */
function job_button_intake(array $a, callable $hb, string $role = 'read'): array {
    if ($role !== 'internal') throw new RuntimeException('internal job');
    $wantKey = (string) ($a['key'] ?? '');
    tg_button_mark('step1', ['key' => $wantKey, 'note' => 'هاستِ تلگرام: کشیدنِ بستهٔ تازه']);
    try {
        $peer = tg_host_plan_source();
        if (!$peer) throw new RuntimeException('NO_SOURCE_CHAT');

        $existsOnMain = function (string $k): bool {
            [$c] = tg_gh('GET', '/repos/' . TG_REPO . '/contents/Memory-Workflow/intake-pool/state/telegram/' . rawurlencode($k) . '/status.json?ref=main');
            return $c === 200;
        };

        $bundle = null;
        $man = ['files' => []];
        $dir = '';
        tg_mp_with(tg_session_dir(), function ($api) use ($peer, $wantKey, $existsOnMain, &$bundle, &$man, &$dir, $hb) {
            $r = tg_chain_op_healed($api, 'history', ['peer' => $peer, 'limit' => TG_BTN_HISTORY_LIMIT, 'floor_date' => 0, 'offset_id' => 0], null);
            $ms = $r['messages'] ?? [];
            $bundle = tg_button_pick_latest_bundle($ms, $existsOnMain, $wantKey);
            if ($bundle === null) return ['none' => true];
            $key = $bundle['key'];
            tg_button_mark('step1', ['key' => $key, 'note' => "دانلودِ رسانهٔ {$key} از تلگرام"]);
            $dir = tg_dir(tg_var('pull/btn-' . $key));
            $ids = array_map('intval', $bundle['media_ids']);
            foreach (tg_get_msgs($api, $peer, $ids) as $i => $m) {
                $id = (string) $ids[$i];
                if (!$m) throw new RuntimeException('MESSAGE_GONE ' . $id);
                $doc = tg_m_document($m);
                $photo = $doc ? null : tg_m_photo($m);
                if (!$doc && !$photo) continue;
                $size = $doc ? (int) ($doc['size'] ?? 0) : 0;
                if ($size > TG_PULL_FILE_CAP) throw new RuntimeException('FILE_TOO_BIG ' . $id);
                if ($size && tg_usage_bytes() + $size > TG_DISK_CAP_BYTES) throw new RuntimeException('DISK_CAP');
                if ($i) usleep(random_int(1500000, 3000000));
                $part = $dir . '/' . $id . '.part';
                if (is_file($part)) @unlink($part);
                $api->downloadToFile($doc ? ['_' => 'messageMediaDocument', 'document' => $doc] : ['_' => 'messageMediaPhoto', 'photo' => $photo], $part);
                $bytes = is_file($part) ? (int) filesize($part) : 0;
                if ($bytes <= 0 || ($size && $bytes !== $size)) { if (is_file($part)) @unlink($part); throw new RuntimeException('DOWNLOAD_SHORT ' . $id); }
                rename($part, $dir . '/' . $id . '.bin');
                $man['files'][$id] = [
                    'message_id' => (int) $id,
                    'type' => tg_kind_group($m),
                    'rel_path' => tg_pull_name($m),
                    'size' => $bytes,
                    'md5' => md5_file($dir . '/' . $id . '.bin'),
                    'local' => true,
                ];
                $hb(['phase' => 'download', 'key' => $key, 'msg' => (int) $id]);
            }
            return ['ok' => true];
        }, 600);

        if ($bundle === null) {
            tg_button_mark('failed', ['error' => 'بستهٔ تازه‌ای در کانالِ تلگرام نبود', 'at_stage' => 'step1']);
            return ['done' => true, 'none' => true];
        }

        $key = $bundle['key'];
        $folderId = tg_drive_pool_folder($key);
        $man['folder_id'] = $folderId;
        $deadline = time() + 420;
        $shareLinks = [];
        foreach ($man['files'] as $id => &$f) {
            $bin = $dir . '/' . $id . '.bin';
            $hit = tg_drive_list("name='" . tg_dq($f['rel_path']) . "' and '" . tg_dq($folderId) . "' in parents and trashed=false", 'id,md5Checksum,webViewLink');
            if ($hit && ($hit[0]['md5Checksum'] ?? '') === $f['md5']) {
                $f += ['drive_id' => (string) $hit[0]['id'], 'web_view_link' => (string) ($hit[0]['webViewLink'] ?? ''), 'skipped_existing' => true];
            } else {
                $up = tg_drive_upload($bin, $f['rel_path'], $folderId, $hit ? (string) $hit[0]['id'] : null, $dir . '/' . $id . '.upload.json', $deadline);
                if ($up === null) throw new RuntimeException('DRIVE_UPLOAD_TIMEOUT ' . $id);
                if (($up['md5Checksum'] ?? '') !== $f['md5']) throw new RuntimeException('MD5_MISMATCH_AFTER_UPLOAD ' . $id);
                $f += ['drive_id' => (string) $up['id'], 'web_view_link' => (string) ($up['webViewLink'] ?? ''), 'skipped_existing' => false];
            }
            unset($f['local']);
            if (is_file($bin)) @unlink($bin);
            if (in_array($f['type'], ['video', 'audio', 'voice'], true) && !empty($f['drive_id'])) {
                $sh = tg_drive_share_public((string) $f['drive_id']);
                $sh['rel_path'] = $f['rel_path'];
                $shareLinks[] = $sh;
            }
            $hb(['phase' => 'upload', 'key' => $key, 'msg' => (int) $id]);
        }
        unset($f);
        if ($dir !== '' && is_dir($dir)) tg_rm_r($dir);

        $date = tg_host_target_date(time());
        $rec = tg_host_pull_record($date, $key, $bundle, (int) $peer, $man);
        $rec['caption'] = $bundle['caption'];
        tg_repo_put(
            'Memory-Workflow/intake-pool/state/telegram/' . $key . '/host-pull.json',
            json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            'tg-host: button pull ' . $key . ' (' . count($rec['drive_files']['uploaded']) . ' files)'
        );

        tg_button_write_handoff('intake-pulled', $key, [
            'key' => $key,
            'source' => 'telegram',
            'chat_id' => (int) $peer,
            'source_url' => $bundle['source_url'],
            'source_message_ids' => $bundle['media_ids'],
            'caption' => $bundle['caption'],
            'media_kind' => $rec['media_kind'],
            'media_count' => count($rec['drive_files']['uploaded']),
            'drive_folder_id' => $folderId,
            'drive_files' => $rec['drive_files'],
            'share_links' => $shareLinks,
            'pulled_utc' => $rec['pulled_utc'],
        ]);
        tg_log('chain', "button_intake done {$key} files=" . count($rec['drive_files']['uploaded']) . ' shares=' . count($shareLinks));
        return ['done' => true, 'key' => $key, 'files' => count($rec['drive_files']['uploaded']), 'shares' => count($shareLinks)];
    } catch (Throwable $e) {
        $msg = mb_substr($e->getMessage(), 0, 160);
        tg_button_mark('failed', ['key' => $wantKey, 'error' => 'گامِ ۱ روی هاستِ تلگرام نشد: ' . $msg, 'at_stage' => 'step1']);
        throw $e;
    }
}

/** Internal job: forward completed bundle from source chat to archive channel (Routine Trainer 1 & 2). */
function job_button_deliver(array $a, callable $hb, string $role = 'read'): array {
    if ($role !== 'internal') throw new RuntimeException('internal job');
    $key = (string) ($a['key'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) throw new RuntimeException('bad key');
    $from = tg_host_plan_source();
    $to = tg_button_archive_chat();
    if (!$from || !$to) throw new RuntimeException('NO_SOURCE_OR_ARCHIVE_CHAT');

    [$c, $doc] = tg_gh('GET', '/repos/' . TG_REPO . '/contents/Memory-Workflow/intake-pool/state/telegram/' . rawurlencode($key) . '/status.json?ref=main');
    if ($c !== 200) throw new RuntimeException('STATUS_READ_FAIL ' . $c);
    $st = json_decode((string) base64_decode((string) ($doc['content'] ?? '')), true);
    if (!is_array($st)) throw new RuntimeException('BAD_STATUS_JSON');
    $ids = array_values(array_filter(array_map('intval', (array) ($st['source_message_ids'] ?? [])), fn($x) => $x > 0));
    if (!$ids) {
        // Fallback: derive message id from key (b<id>)
        $ids = [(int) substr($key, 1)];
    }

    $fwdIds = [];
    $sourcePurged = false;
    $hasDrive = !empty($st['drive_files']['uploaded']) && is_array($st['drive_files']['uploaded']);
    tg_mp_with(tg_session_dir(), function ($api) use ($from, $to, $ids, $hasDrive, $key, &$fwdIds, &$sourcePurged) {
        $u = $api->messages->forwardMessages(from_peer: tg_ip($from), to_peer: tg_ip($to), id: $ids, drop_author: true);
        foreach ((array) ($u['updates'] ?? []) as $upd) {
            if (in_array($upd['_'] ?? '', ['updateNewChannelMessage', 'updateNewMessage'], true) && !empty($upd['message']['id'])) {
                $fwdIds[] = (int) $upd['message']['id'];
            } elseif (($upd['_'] ?? '') === 'updateMessageID' && !empty($upd['id'])) {
                $fwdIds[] = (int) $upd['id'];
            }
        }
        // Safe source purge: delete from Instant Saver ONLY after verified forward to archive channel + Drive upload
        if ($fwdIds && $hasDrive && $ids) {
            try {
                $isChannel = $from <= -1000000000000;
                if ($isChannel) {
                    $api->channels->deleteMessages(channel: $from, id: $ids);
                } else {
                    $api->messages->deleteMessages(revoke: true, id: $ids);
                }
                $sourcePurged = true;
                tg_log('chain', "button_deliver purged source {$key} ids=" . implode(',', $ids));
            } catch (Throwable $e) {
                tg_log('chain', "button_deliver purge warn {$key}: " . substr($e->getMessage(), 0, 160));
            }
        }
        return ['forwarded' => $fwdIds, 'source_purged' => $sourcePurged];
    }, 300);

    sort($fwdIds);
    $firstId = $fwdIds[0] ?? 0;
    if ($firstId <= 0) throw new RuntimeException('FORWARD_NO_MSG_ID');
    $cid = preg_replace('/^-100/', '', (string) $to);
    $link = 'https://t.me/c/' . $cid . '/' . $firstId;

    tg_button_write_handoff('deliver-done', $key, [
        'key' => $key,
        'link' => $link,
        'forwarded_ids' => $fwdIds,
        'source_purged' => $sourcePurged,
        'source_purged_ids' => $sourcePurged ? $ids : [],
        'at' => time(),
    ]);
    tg_log('chain', "button_deliver done {$key} link={$link} source_purged=" . ($sourcePurged ? '1' : '0'));
    return ['done' => true, 'key' => $key, 'link' => $link, 'source_purged' => $sourcePurged];
}

/** Internal job: revoke temporary Drive reader permissions after enrich.yml finishes. */
function job_button_revoke_drive(array $a, callable $hb, string $role = 'read'): array {
    if ($role !== 'internal') throw new RuntimeException('internal job');
    $perms = (array) ($a['permissions'] ?? []);
    $revoked = 0;
    foreach ($perms as $p) {
        if (!is_array($p) || empty($p['drive_id']) || empty($p['permission_id'])) continue;
        if (tg_drive_revoke_permission((string) $p['drive_id'], (string) $p['permission_id'])) $revoked++;
    }
    return ['done' => true, 'revoked' => $revoked];
}
