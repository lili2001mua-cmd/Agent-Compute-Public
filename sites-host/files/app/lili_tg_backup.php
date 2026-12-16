<?php
// Zero-AI, dual-bridge Active-Standby ZIP-to-Telegram backup engine for the 3 LILI Drive backup pillars:
//   1) Stylist DB    (live pwa dump / LILI Mirror-Stylist-DB) -> Backup Database redlilium  (-1004449841183) : EVERY NIGHT (03:00-05:00 Tehran)
//   2) GitHub Repos  (LILI / Mirror-GitHub)                   -> Backup GitHub 2001         (-1003909239297) : EVERY 2 NIGHTS (03:00-05:00 Tehran)
//   3) Drive Sorkh   (LILI / Mirror-Drive-Sorkh)              -> Backup Drive Lilium Sorkh  (-1005873369170) : WEEKLY Fridays (03:00-05:00 Tehran)
//
// Runs in a dedicated background PHP process (--bg-lili-tg-backup) under its own flock (lili-tg-backup.lock).
// Streams directly from LILI Drive into <=44 MB ZIP parts (Telegram Bot API 50 MB limit), sends each part
// immediately with 2s rate-limit pacing, and deletes temp files on the fly (<60 MB peak disk).
require_once __DIR__ . '/phone-backup.php';
require_once __DIR__ . '/mysites.php';

const LTB_CHAT_DB       = '-1004449841183'; // Backup Database redlilium
const LTB_CHAT_GITHUB   = '-1003909239297'; // Backup GitHub 2001
const LTB_CHAT_SORKH    = '-1005873369170'; // Backup Drive Lilium Sorkh
const LTB_FOLDER_GITHUB = '1I_i4rbOHKHJDVuiwU8vrUJSbGiu9ndt0'; // LILI / Mirror-GitHub
const LTB_FOLDER_SORKH  = '1-RP7SF0B8GlXo_x4UjTYgPDIwTlg_MJi'; // LILI / Mirror-Drive-Sorkh
const LTB_PART_BYTES    = 44 * 1024 * 1024; // 44 MB safe ceiling under Telegram Bot API 50 MB cap
const LTB_PRIMARY_HOST  = 'sites.hohedoc.ir';
const LTB_WIN_START_HM  = 300;  // 03:00 Asia/Tehran
const LTB_WIN_END_HM    = 500;  // 05:00 Asia/Tehran
const LTB_STANDBY_HM    = 415;  // 04:15 Asia/Tehran Standby takeover if Primary missed
const LTB_KEEP_VERSIONS = 2;    // Keep ONLY the last 2 complete backup versions per channel; prune older automatically

function ltb_self_host(): string {
    $root = (string) (realpath(DH_ROOT) ?: DH_ROOT);
    $base = basename($root);
    return in_array($base, ['sites.hohedoc.ir', 'sites.hohe1.ir'], true) ? $base : LTB_PRIMARY_HOST;
}

function ltb_tehran_info(int $t): array {
    $d = new DateTime('@' . $t);
    $d->setTimezone(new DateTimeZone('Asia/Tehran'));
    $jal = pb_tehran($t); // YYYY-MM-DD HH:MM
    return [
        'day'     => substr($jal, 0, 10),
        'day_num' => intdiv($t + 12600, 86400), // monotonic Tehran day index
        'week'    => $d->format('o-\\WW'),
        'dow'     => (int) $d->format('N'),     // 5 = Friday
        'hm'      => (int) $d->format('Hi'),    // e.g. 305 = 03:05
        'jalali'  => $jal,
        'slug'    => str_replace([' ', ':'], ['_', ''], $jal),
    ];
}

function ltb_state_path(): string { return dh_var('lili-tg-backup-state.json'); }
function ltb_trigger_path(): string { return dh_var('lili-tg-backup-trigger.json'); }
function ltb_history_path(): string { return dh_var('lili-tg-backup-history.json'); }

function ltb_load_state(): array {
    $s = @json_decode((string) @file_get_contents(ltb_state_path()), true);
    return is_array($s) ? $s : ['db' => [], 'github' => [], 'sorkh' => []];
}

function ltb_save_state(array $st): void {
    $p = ltb_state_path();
    @file_put_contents($p . '.tmp', json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($p . '.tmp', 0600);
    @rename($p . '.tmp', $p);
    dh_state_set('lili_tg_backup', $st);
}

function ltb_load_history(): array {
    $h = @json_decode((string) @file_get_contents(ltb_history_path()), true);
    if (!is_array($h)) $h = [];
    foreach (['db', 'github', 'sorkh'] as $k) {
        if (!isset($h[$k]) || !is_array($h[$k])) $h[$k] = [];
    }
    return $h;
}

function ltb_save_history(array $h): void {
    $p = ltb_history_path();
    @file_put_contents($p . '.tmp', json_encode($h, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($p . '.tmp', 0600);
    @rename($p . '.tmp', $p);
}

/** Delete one Telegram message by chat_id + message_id (handles 429 and ignores already-deleted). */
function ltb_delete_msg(string $chatId, int $msgId): array {
    if ($msgId <= 0) return [true, 'skip'];
    $token = pb_bot_token();
    if ($token === '') return [false, 'bot token missing'];
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init(PB_TG_API . '/bot' . $token . '/deleteMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POSTFIELDS     => ['chat_id' => $chatId, 'message_id' => $msgId],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if ($code === 200 && !empty($j['ok'])) return [true, 'deleted'];
        $desc = (string) ($j['description'] ?? '');
        if ($code === 400 && (stripos($desc, 'not found') !== false || stripos($desc, 'already deleted') !== false)) {
            return [true, 'already_gone'];
        }
        if ($code === 429) {
            sleep(max(2, min(30, (int) ($j['parameters']['retry_after'] ?? 5))));
            continue;
        }
        if ($code >= 500) { sleep(2 * $try); continue; }
        return [false, "delete $msgId HTTP $code $desc"];
    }
    return [false, "delete $msgId retries exhausted"];
}

/**
 * Safety-first 2-version retention:
 * ONLY called after a new backup finishes with state === 'ok'.
 * Records the new version's message_ids and deletes every message of versions beyond LTB_KEEP_VERSIONS (2).
 */
function ltb_record_and_prune(string $channelKey, string $chatId, string $versionId, array $msgIds): array {
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $msgIds), fn($x) => $x > 0)));
    if (empty($cleanIds)) {
        return ['kept_versions' => count(ltb_load_history()[$channelKey] ?? []), 'pruned_versions' => 0, 'pruned_messages' => 0, 'prune_errors' => []];
    }
    $hist = ltb_load_history();
    $hist[$channelKey][] = [
        'version_id' => $versionId,
        'at'         => time(),
        'chat_id'    => $chatId,
        'msg_ids'    => $cleanIds,
    ];
    $prunedVersions = 0;
    $prunedMessages = 0;
    $pruneErrors = [];
    while (count($hist[$channelKey]) > LTB_KEEP_VERSIONS) {
        $old = array_shift($hist[$channelKey]);
        $oldChat = (string) ($old['chat_id'] ?? $chatId);
        foreach (($old['msg_ids'] ?? []) as $mid) {
            [$ok, $why] = ltb_delete_msg($oldChat, (int) $mid);
            if ($ok) {
                if ($why === 'deleted') $prunedMessages++;
            } else {
                $pruneErrors[] = substr($why, 0, 120);
            }
            usleep(120000); // ~8 deletes/sec — safe under Telegram Bot API limits
        }
        $prunedVersions++;
    }
    ltb_save_history($hist);
    return [
        'kept_versions'   => count($hist[$channelKey]),
        'pruned_versions' => $prunedVersions,
        'pruned_messages' => $prunedMessages,
        'prune_errors'    => array_slice($pruneErrors, 0, 5),
    ];
}

/** Send one document to a Telegram channel via Bot API (with 3 retries on 429/5xx). */
function ltb_send_doc(string $chatId, string $path, string $filename, string $caption, string $mime = 'application/zip'): array {
    $token = pb_bot_token();
    if ($token === '') return [false, 'bot token missing'];
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init(PB_TG_API . '/bot' . $token . '/sendDocument');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_POSTFIELDS     => [
                'chat_id'  => $chatId,
                'caption'  => mb_substr($caption, 0, 1020),
                'document' => new CURLFile($path, $mime, $filename),
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if ($code === 200 && !empty($j['ok'])) {
            return [true, (int) ($j['result']['message_id'] ?? 0)];
        }
        if ($code === 429) {
            $wait = max(3, min(60, (int) ($j['parameters']['retry_after'] ?? 10)));
            sleep($wait);
            continue;
        }
        if ($code >= 500 || $err !== '') {
            sleep(5 * $try);
            continue;
        }
        return [false, $err ?: ('telegram ' . $code . ' ' . substr((string) ($j['description'] ?? ''), 0, 160))];
    }
    return [false, 'telegram sendDocument retries exhausted'];
}

/** Send a plain text summary message to a Telegram channel. */
function ltb_send_msg(string $chatId, string $text): array {
    $token = pb_bot_token();
    if ($token === '') return [false, 'bot token missing'];
    $ch = curl_init(PB_TG_API . '/bot' . $token . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_POSTFIELDS     => ['chat_id' => $chatId, 'text' => mb_substr($text, 0, 4000)],
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if ($code === 200 && !empty($j['ok'])) return [true, (int) ($j['result']['message_id'] ?? 0)];
    return [false, 'telegram msg ' . $code . ' ' . substr((string) ($j['description'] ?? ''), 0, 120)];
}

/** Stream-download one LILI Drive file directly to a local file path. */
function ltb_drive_download(string $fileId, string $dest): int {
    $tok = mys_drive_token();
    $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media';
    $fp = fopen($dest, 'wb');
    if (!$fp) throw new RuntimeException('cannot open temp download file');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 600,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $tok],
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if ($code !== 200) {
        @unlink($dest);
        throw new RuntimeException("drive download $fileId HTTP $code $err");
    }
    return (int) @filesize($dest);
}

/** List direct children of a LILI Drive folder (paginated). */
function ltb_drive_list(string $folderId): array {
    $all = [];
    $pageToken = '';
    do {
        $q = "'" . $folderId . "' in parents and trashed=false";
        $params = [
            'q'        => $q,
            'pageSize' => 1000,
            'fields'   => 'nextPageToken,files(id,name,mimeType,size,md5Checksum,modifiedTime)',
        ];
        if ($pageToken !== '') $params['pageToken'] = $pageToken;
        $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query($params);
        [$c, $raw] = mys_drive('GET', $url, null, [], 60);
        if ($c !== 200) throw new RuntimeException("drive list $folderId HTTP $c");
        $j = json_decode((string) $raw, true);
        foreach (($j['files'] ?? []) as $f) $all[] = $f;
        $pageToken = (string) ($j['nextPageToken'] ?? '');
    } while ($pageToken !== '');
    return $all;
}

/** Send a file to Telegram, splitting into <=44 MB .001/.002 parts if larger than LTB_PART_BYTES. */
function ltb_send_possibly_split(string $chatId, string $filePath, string $baseName, string $captionPrefix): array {
    $totalBytes = (int) @filesize($filePath);
    if ($totalBytes <= 0) return [false, ['error' => 'empty file']];
    if ($totalBytes <= LTB_PART_BYTES) {
        [$ok, $mid] = ltb_send_doc($chatId, $filePath, $baseName, $captionPrefix . "\nحجم: " . pb_size($totalBytes));
        return [$ok, ['parts' => 1, 'bytes' => $totalBytes, 'msg_ids' => $ok ? [$mid] : [], 'error' => $ok ? null : $mid]];
    }
    $partsCount = (int) ceil($totalBytes / LTB_PART_BYTES);
    $fh = fopen($filePath, 'rb');
    if (!$fh) return [false, ['error' => 'cannot read file for split']];
    $msgIds = [];
    try {
        for ($p = 1; $p <= $partsCount; $p++) {
            $partFile = $filePath . sprintf('.%03d', $p);
            $out = fopen($partFile, 'wb');
            $rem = LTB_PART_BYTES;
            while ($rem > 0 && !feof($fh)) {
                $buf = fread($fh, min(1048576, $rem));
                if ($buf === false || $buf === '') break;
                fwrite($out, $buf);
                $rem -= strlen($buf);
            }
            fclose($out);
            $partBytes = (int) @filesize($partFile);
            $partName = sprintf('%s.%03d', $baseName, $p);
            $cap = $captionPrefix . "\nپارت $p از $partsCount · " . pb_size($partBytes);
            [$ok, $mid] = ltb_send_doc($chatId, $partFile, $partName, $cap, 'application/octet-stream');
            @unlink($partFile);
            if (!$ok) {
                fclose($fh);
                return [false, ['parts' => $p - 1, 'bytes' => $totalBytes, 'msg_ids' => $msgIds, 'error' => $mid]];
            }
            $msgIds[] = $mid;
            if ($p < $partsCount) sleep(2);
        }
    } finally {
        if (is_resource($fh)) fclose($fh);
    }
    return [true, ['parts' => $partsCount, 'bytes' => $totalBytes, 'msg_ids' => $msgIds, 'error' => null]];
}

// ---------------------------------------------------------------- 1) NIGHTLY DB BACKUP (ZIP -> Backup Database redlilium)
function ltb_run_db(array $ti, string $reason): array {
    $tmpDir = dh_var('ltb-tmp-db');
    @mkdir($tmpDir, 0700, true);
    $r = dh_dbdump(dh_sites()['stylistcrm'], 'pwa', 'ltb-db-' . $ti['slug']);
    if (empty($r['ok'])) {
        return ['state' => 'failed', 'at' => time(), 'jalali' => $ti['jalali'], 'error' => 'dbdump: ' . ($r['error'] ?? '?')];
    }
    parse_str((string) parse_url((string) $r['download'], PHP_URL_QUERY), $q);
    $tok = preg_replace('/[^a-f0-9]/', '', (string) ($q['t'] ?? ''));
    $gz = dh_var('dumps') . '/' . $tok . '.gz';
    $zipPath = $tmpDir . '/stylist-db-' . $ti['slug'] . '.zip';
    @unlink($zipPath);

    try {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('cannot create db zip');
        }
        $zip->addFile($gz, 'stylist-db-' . $ti['slug'] . '.sql.gz');
        $zip->setCompressionIndex(0, ZipArchive::CM_STORE); // already gzipped
        $zip->close();

        $bytes = (int) @filesize($zipPath);
        $sha = hash_file('sha256', $zipPath);
        $name = 'stylist-db-' . $ti['slug'] . '.zip';
        $cap = "📦 بکاپِ شبانهٔ دیتابیسِ استایلیست (کامل · ZIP)\n"
             . "🕒 " . $ti['jalali'] . " تهران · " . (int) ($r['tables'] ?? 0) . " جدول\n"
             . "🔒 SHA-256: " . substr($sha, 0, 16) . "…\n"
             . "⚙️ " . $reason . " · " . ltb_self_host();
        [$ok, $meta] = ltb_send_possibly_split(LTB_CHAT_DB, $zipPath, $name, $cap);
        $retention = $ok ? ltb_record_and_prune('db', LTB_CHAT_DB, $ti['slug'], $meta['msg_ids'] ?? []) : null;
        return [
            'state'      => $ok ? 'ok' : 'failed',
            'at'         => time(),
            'day'        => $ti['day'],
            'day_num'    => $ti['day_num'],
            'jalali'     => $ti['jalali'],
            'host'       => ltb_self_host(),
            'bytes'      => $bytes,
            'tables'     => (int) ($r['tables'] ?? 0),
            'parts'      => $meta['parts'] ?? 0,
            'sha256'     => $sha,
            'msg_ids'    => $meta['msg_ids'] ?? [],
            'retention'  => $retention,
            'error'      => $meta['error'] ?? null,
        ];
    } finally {
        @unlink($zipPath);
        @unlink($gz);
        @unlink(dh_var('dumps') . '/' . $tok . '.json');
    }
}

// ---------------------------------------------------------------- 2) EVERY-2-NIGHTS GITHUB BACKUP (ZIP -> Backup GitHub 2001)
function ltb_run_github(array $ti, string $reason): array {
    $tmpDir = dh_var('ltb-tmp-gh');
    @mkdir($tmpDir, 0700, true);
    $files = ltb_drive_list(LTB_FOLDER_GITHUB);
    usort($files, fn($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

    $sentRepos = 0;
    $totalBytes = 0;
    $totalParts = 0;
    $summaryLines = [];
    $allMsgIds = [];
    $errors = [];

    foreach ($files as $f) {
        if (($f['mimeType'] ?? '') === 'application/vnd.google-apps.folder') continue;
        $fname = (string) $f['name'];
        $fid = (string) $f['id'];
        $dlPath = $tmpDir . '/' . preg_replace('/[^A-Za-z0-9._-]/', '_', $fname);
        $zipPath = $dlPath . '.zip';
        @unlink($dlPath); @unlink($zipPath);
        try {
            $sz = ltb_drive_download($fid, $dlPath);
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("cannot create zip for $fname");
            }
            $zip->addFile($dlPath, $fname);
            // .bundle/.tar.gz are already compressed; store avoids wasting CPU/RAM
            $zip->setCompressionIndex(0, ZipArchive::CM_STORE);
            $zip->close();
            @unlink($dlPath);

            $zBytes = (int) @filesize($zipPath);
            $sha = hash_file('sha256', $zipPath);
            $zName = $fname . '-' . $ti['day'] . '.zip';
            $cap = "🗂️ بکاپِ گیت‌هاب: $fname\n"
                 . "🕒 " . $ti['jalali'] . " تهران · SHA-256: " . substr($sha, 0, 12) . "…";
            [$ok, $meta] = ltb_send_possibly_split(LTB_CHAT_GITHUB, $zipPath, $zName, $cap);
            @unlink($zipPath);
            foreach (($meta['msg_ids'] ?? []) as $mid) $allMsgIds[] = (int) $mid;
            if ($ok) {
                $sentRepos++;
                $totalBytes += $zBytes;
                $totalParts += (int) ($meta['parts'] ?? 1);
                $summaryLines[] = "• $fname — " . pb_size($zBytes) . (($meta['parts'] ?? 1) > 1 ? (" (" . $meta['parts'] . " پارت)") : "");
            } else {
                $errors[] = "$fname: " . ($meta['error'] ?? 'send failed');
            }
            sleep(2);
        } catch (Throwable $e) {
            @unlink($dlPath); @unlink($zipPath);
            $errors[] = "$fname: " . substr($e->getMessage(), 0, 120);
        }
    }

    $okAll = empty($errors) && $sentRepos > 0;
    $sumText = ($okAll ? "✅" : "⚠️") . " پایانِ بکاپِ گیت‌هاب از درایوِ لیلی (Mirror-GitHub)\n"
             . "🕒 " . $ti['jalali'] . " تهران · $sentRepos مخزن · $totalParts فایل/پارت · " . pb_size($totalBytes) . "\n"
             . "⚙️ $reason · " . ltb_self_host() . "\n\n"
             . implode("\n", $summaryLines);
    if ($errors) $sumText .= "\n\n⛔ خطاها:\n• " . implode("\n• ", array_slice($errors, 0, 5));
    [$sumOk, $sumMid] = ltb_send_msg(LTB_CHAT_GITHUB, $sumText);
    if ($sumOk && is_int($sumMid) && $sumMid > 0) $allMsgIds[] = $sumMid;

    $retention = $okAll ? ltb_record_and_prune('github', LTB_CHAT_GITHUB, $ti['slug'], $allMsgIds) : null;

    return [
        'state'       => $okAll ? 'ok' : 'failed',
        'at'          => time(),
        'day'         => $ti['day'],
        'day_num'     => $ti['day_num'],
        'jalali'      => $ti['jalali'],
        'host'        => ltb_self_host(),
        'repos'       => $sentRepos,
        'parts'       => $totalParts,
        'bytes'       => $totalBytes,
        'msg_count'   => count($allMsgIds),
        'retention'   => $retention,
        'errors'      => array_slice($errors, 0, 10),
    ];
}

// ---------------------------------------------------------------- 3) WEEKLY DRIVE SORKH BACKUP (Streaming <=44 MB ZIP volumes -> Backup Drive Lilium Sorkh)
function ltb_walk_sorkh_files(): array {
    $queue = [[LTB_FOLDER_SORKH, '']];
    $files = [];
    while ($queue) {
        [$fid, $prefix] = array_shift($queue);
        $items = ltb_drive_list($fid);
        usort($items, fn($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
        foreach ($items as $it) {
            $name = str_replace(['/', '\\', "\0"], '_', (string) $it['name']);
            $rel = ($prefix === '') ? $name : ($prefix . '/' . $name);
            if (($it['mimeType'] ?? '') === 'application/vnd.google-apps.folder') {
                $queue[] = [(string) $it['id'], $rel];
            } elseif (!str_starts_with((string) ($it['mimeType'] ?? ''), 'application/vnd.google-apps.')) {
                $files[] = [
                    'id'   => (string) $it['id'],
                    'rel'  => $rel,
                    'size' => (int) ($it['size'] ?? 0),
                ];
            }
        }
    }
    return $files;
}

function ltb_run_sorkh(array $ti, string $reason): array {
    $tmpDir = dh_var('ltb-tmp-sorkh');
    @mkdir($tmpDir, 0700, true);
    $ckptFile = dh_var('lili-tg-sorkh.ckpt.json');
    $ckpt = @json_decode((string) @file_get_contents($ckptFile), true);
    if (!is_array($ckpt) || ($ckpt['week'] ?? '') !== $ti['week']) {
        $files = ltb_walk_sorkh_files();
        $ckpt = [
            'week'        => $ti['week'],
            'jalali'      => $ti['jalali'],
            'total_files' => count($files),
            'index'       => 0,
            'part'        => 0,
            'sent_bytes'  => 0,
            'sent_files'  => 0,
            'msg_ids'     => [],
            'errors'      => [],
            'files'       => $files,
        ];
        @file_put_contents($ckptFile, json_encode($ckpt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    $files = $ckpt['files'];
    $totalFiles = count($files);
    $idx = (int) $ckpt['index'];
    $part = (int) $ckpt['part'];
    $sentBytes = (int) $ckpt['sent_bytes'];
    $sentFiles = (int) $ckpt['sent_files'];
    $allMsgIds = is_array($ckpt['msg_ids'] ?? null) ? array_map('intval', $ckpt['msg_ids']) : [];
    $errors = is_array($ckpt['errors']) ? $ckpt['errors'] : [];

    $zip = null;
    $zipPath = '';
    $zipApprox = 0;
    $zipFiles = 0;
    $staged = [];

    $flushZip = function () use (&$zip, &$zipPath, &$zipApprox, &$zipFiles, &$staged, &$part, &$sentBytes, &$sentFiles, &$allMsgIds, &$errors, $ti, $totalFiles): bool {
        if ($zip === null || $zipFiles === 0) return true;
        $zip->close();
        $zip = null;
        foreach ($staged as $sf) @unlink($sf);
        $staged = [];

        $part++;
        $zBytes = (int) @filesize($zipPath);
        $sha = hash_file('sha256', $zipPath);
        $zName = sprintf('sorkh-drive-%s-part%03d.zip', $ti['day'], $part);
        $cap = "☁️ بکاپِ درایوِ لیلیوم سرخ — پارت $part\n"
             . "🕒 " . $ti['jalali'] . " تهران · $zipFiles فایل در این پارت · پیشرفت: " . ($sentFiles + $zipFiles) . "/$totalFiles\n"
             . "🔒 SHA-256: " . substr($sha, 0, 12) . "…";
        [$ok, $meta] = ltb_send_possibly_split(LTB_CHAT_SORKH, $zipPath, $zName, $cap);
        @unlink($zipPath);
        foreach (($meta['msg_ids'] ?? []) as $mid) $allMsgIds[] = (int) $mid;
        if (!$ok) {
            $errors[] = "part $part: " . ($meta['error'] ?? 'send failed');
            return false;
        }
        $sentBytes += $zBytes;
        $sentFiles += $zipFiles;
        $zipApprox = 0;
        $zipFiles = 0;
        sleep(2);
        return true;
    };

    $saveCkpt = function () use ($ckptFile, &$ckpt, &$idx, &$part, &$sentBytes, &$sentFiles, &$allMsgIds, &$errors): void {
        $ckpt['index'] = $idx;
        $ckpt['part'] = $part;
        $ckpt['sent_bytes'] = $sentBytes;
        $ckpt['sent_files'] = $sentFiles;
        $ckpt['msg_ids'] = $allMsgIds;
        $ckpt['errors'] = array_slice($errors, 0, 20);
        @file_put_contents($ckptFile . '.tmp', json_encode($ckpt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($ckptFile . '.tmp', $ckptFile);
    };

    $maxBudgetSec = 3300; // 55 min per slice; resumes automatically on next tick if larger
    $t0 = time();

    while ($idx < $totalFiles) {
        if ((time() - $t0) > $maxBudgetSec) {
            if (!$flushZip()) break;
            $saveCkpt();
            return [
                'state'       => 'in_progress',
                'at'          => time(),
                'week'        => $ti['week'],
                'jalali'      => $ti['jalali'],
                'host'        => ltb_self_host(),
                'sent_files'  => $sentFiles,
                'total_files' => $totalFiles,
                'parts'       => $part,
                'bytes'       => $sentBytes,
                'errors'      => array_slice($errors, 0, 10),
            ];
        }

        $f = $files[$idx];
        $fSize = (int) $f['size'];
        $dl = $tmpDir . '/f_' . $idx . '.bin';
        @unlink($dl);
        try {
            $actual = ltb_drive_download($f['id'], $dl);
        } catch (Throwable $e) {
            @unlink($dl);
            $errors[] = $f['rel'] . ': ' . substr($e->getMessage(), 0, 100);
            $idx++;
            continue;
        }

        // Single file larger than 44 MB: flush current zip, pack & split this file alone
        if ($actual > LTB_PART_BYTES) {
            if (!$flushZip()) { @unlink($dl); break; }
            $singleZip = $tmpDir . '/single_' . $idx . '.zip';
            @unlink($singleZip);
            $szip = new ZipArchive();
            if ($szip->open($singleZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                $szip->addFile($dl, $f['rel']);
                $szip->setCompressionIndex(0, ZipArchive::CM_STORE);
                $szip->close();
            }
            @unlink($dl);
            $part++;
            $zBytes = (int) @filesize($singleZip);
            $zName = sprintf('sorkh-drive-%s-part%03d.zip', $ti['day'], $part);
            $cap = "☁️ بکاپِ درایوِ لیلیوم سرخ — فایلِ بزرگ (پارت $part)\n📄 " . $f['rel'];
            [$ok, $meta] = ltb_send_possibly_split(LTB_CHAT_SORKH, $singleZip, $zName, $cap);
            @unlink($singleZip);
            foreach (($meta['msg_ids'] ?? []) as $mid) $allMsgIds[] = (int) $mid;
            if ($ok) {
                $sentBytes += $zBytes;
                $sentFiles++;
            } else {
                $errors[] = $f['rel'] . ': ' . ($meta['error'] ?? 'send failed');
            }
            $idx++;
            $saveCkpt();
            sleep(2);
            continue;
        }

        if ($zip !== null && ($zipApprox + $actual) > LTB_PART_BYTES) {
            if (!$flushZip()) { @unlink($dl); break; }
            $saveCkpt();
        }
        if ($zip === null) {
            $zipPath = $tmpDir . '/vol_' . ($part + 1) . '.zip';
            @unlink($zipPath);
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                @unlink($dl);
                $errors[] = 'cannot open volume zip';
                break;
            }
            $zipApprox = 0;
            $zipFiles = 0;
        }
        $zip->addFile($dl, $f['rel']);
        // Already-compressed media/archives stored directly to save CPU; text/docs deflated
        if (preg_match('/\.(zip|gz|mp4|mkv|mov|jpg|jpeg|png|webp|gif|pdf|mp3|ogg|apk|aab|bundle)$/i', $f['rel'])) {
            $zip->setCompressionName($f['rel'], ZipArchive::CM_STORE);
        }
        $staged[] = $dl;
        $zipApprox += $actual;
        $zipFiles++;
        $idx++;
    }

    $flushZip();
    @unlink($ckptFile);

    $okAll = empty($errors) && $sentFiles > 0;
    $sumText = ($okAll ? "✅" : "⚠️") . " پایانِ بکاپِ هفتگیِ درایوِ لیلیوم سرخ (Mirror-Drive-Sorkh)\n"
             . "🕒 " . $ti['jalali'] . " تهران · $sentFiles از $totalFiles فایل · $part پارتِ زیپ · " . pb_size($sentBytes) . "\n"
             . "⚙️ $reason · " . ltb_self_host();
    if ($errors) $sumText .= "\n\n⛔ خطاها:\n• " . implode("\n• ", array_slice($errors, 0, 5));
    [$sumOk, $sumMid] = ltb_send_msg(LTB_CHAT_SORKH, $sumText);
    if ($sumOk && is_int($sumMid) && $sumMid > 0) $allMsgIds[] = $sumMid;

    $retention = $okAll ? ltb_record_and_prune('sorkh', LTB_CHAT_SORKH, $ti['week'], $allMsgIds) : null;

    return [
        'state'       => $okAll ? 'ok' : 'failed',
        'at'          => time(),
        'week'        => $ti['week'],
        'day'         => $ti['day'],
        'day_num'     => $ti['day_num'],
        'jalali'      => $ti['jalali'],
        'host'        => ltb_self_host(),
        'sent_files'  => $sentFiles,
        'total_files' => $totalFiles,
        'parts'       => $part,
        'bytes'       => $sentBytes,
        'msg_count'   => count($allMsgIds),
        'retention'   => $retention,
        'errors'      => array_slice($errors, 0, 10),
    ];
}

// ---------------------------------------------------------------- SCHEDULER & ENTRYPOINT
function dh_lili_tg_backup(): void {
    $lock = fopen(dh_var('lili-tg-backup.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;

    try {
        $now = time();
        $ti = ltb_tehran_info($now);
        $selfHost = ltb_self_host();
        $isPrimary = ($selfHost === LTB_PRIMARY_HOST);
        $st = ltb_load_state();

        // Check one-shot manual trigger (for immediate first backup)
        $trigFile = ltb_trigger_path();
        $forced = [];
        $reason = 'کرونِ شبانه (۰۳:۰۰–۰۵:۰۰ تهران · بی هوشِ مصنوعی)';
        if (is_file($trigFile)) {
            $tr = @json_decode((string) @file_get_contents($trigFile), true);
            @unlink($trigFile);
            if (is_array($tr) && !empty($tr['targets'])) {
                $forced = (array) $tr['targets'];
                $reason = (string) ($tr['reason'] ?? 'اجرای فوریِ نخستین بکاپ (بی هوشِ مصنوعی)');
            }
        }

        // Resume in-progress sorkh checkpoint automatically
        $hasSorkhCkpt = is_file(dh_var('lili-tg-sorkh.ckpt.json'));
        $inWindow = ($ti['hm'] >= LTB_WIN_START_HM && $ti['hm'] < LTB_WIN_END_HM);
        $standbyAllowed = ($ti['hm'] >= LTB_STANDBY_HM && $ti['hm'] < LTB_WIN_END_HM);

        if (empty($forced) && !$hasSorkhCkpt) {
            if (!$inWindow) return;
            if (!$isPrimary && !$standbyAllowed) return;
        }

        // 1) DB: EVERY NIGHT (03:00-05:00 Tehran)
        $dbDue = in_array('db', $forced, true) || in_array('all', $forced, true)
            || ($inWindow && (($st['db']['day'] ?? '') !== $ti['day'] || ($st['db']['state'] ?? '') !== 'ok')
                && ($now - (int) ($st['db']['tried_at'] ?? 0)) >= 1800);
        if ($dbDue) {
            $st['db']['tried_at'] = $now;
            $st['db']['state'] = 'running';
            ltb_save_state($st);
            $st['db'] = ltb_run_db($ti, $reason) + ['tried_at' => $now];
            ltb_save_state($st);
        }

        // 2) GitHub: EVERY 2 NIGHTS (03:00-05:00 Tehran)
        $lastGhDayNum = (int) ($st['github']['day_num'] ?? 0);
        $ghDue = in_array('github', $forced, true) || in_array('all', $forced, true)
            || ($inWindow && (($ti['day_num'] - $lastGhDayNum) >= 2 || ($st['github']['state'] ?? '') !== 'ok')
                && ($now - (int) ($st['github']['tried_at'] ?? 0)) >= 1800);
        if ($ghDue) {
            $st['github']['tried_at'] = $now;
            $st['github']['state'] = 'running';
            ltb_save_state($st);
            $st['github'] = ltb_run_github($ti, $reason) + ['tried_at' => $now];
            ltb_save_state($st);
        }

        // 3) Drive Sorkh: WEEKLY Fridays (03:00-05:00 Tehran) or resuming active checkpoint
        $sorkhDue = in_array('sorkh', $forced, true) || in_array('all', $forced, true)
            || $hasSorkhCkpt
            || ($inWindow && $ti['dow'] === 5 && (($st['sorkh']['week'] ?? '') !== $ti['week'] || ($st['sorkh']['state'] ?? '') !== 'ok')
                && ($now - (int) ($st['sorkh']['tried_at'] ?? 0)) >= 1800);
        if ($sorkhDue) {
            $st['sorkh']['tried_at'] = $now;
            $st['sorkh']['state'] = 'running';
            ltb_save_state($st);
            $st['sorkh'] = ltb_run_sorkh($ti, $hasSorkhCkpt ? 'ادامهٔ خودکارِ بکاپِ درایوِ لیلیوم سرخ' : $reason) + ['tried_at' => $now];
            ltb_save_state($st);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
