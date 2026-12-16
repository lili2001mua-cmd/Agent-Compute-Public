<?php
// Phase 6: the four-step chain's Telegram side (Agent-Project-Backup Memory-Workflow/chain-host-migration, v4).
// ⛔ Named steps only — no generic RPC (commission row ک3). Every peer argument must be in var/chain-chats.json, which
//    only the host writes: seeded by the admin job `chain_admin` and grown only by a successful `create_channel` (ک4).
// ⛔ Writes are idempotent across kills: each op with an `idem` is journalled in var/ops/ right after it succeeds and a
//    resumed job returns the journalled result instead of acting again (ک6); forwards also dedupe on
//    var/forwarded.jsonl by (key, source message id) (ک6, ک12). Deleting from the source needs a verified forward (ک5).
// ⛔ Rate caps are enforced here, not by the client (ک6); FLOOD_WAIT / PEER_FLOOD stops the batch and is reported.
// ⛔ A chain_ops job must present the current chain lease token (ک10); the lease lives in run.php (no MadelineProto).

const TG_CHAIN_MAX_CHATS = 10;
const TG_CHAIN_FILE_CAP = 50 * 1048576;
const TG_CHAIN_NIGHT_CAP = 400 * 1048576;
const TG_CHAIN_STAGE_CAP = 300 * 1048576;
const TG_CHAIN_UPLOAD_CAP = 20 * 1048576;
const TG_CHAIN_FWD_VERIFY_S = 7 * 86400;
const TG_CHAIN_OPS_BUDGET_S = 420;
// bucket => [limit, window seconds]
const TG_CHAIN_RATES = [
    'forward_day' => [300, 86400], 'create_day' => [1, 86400], 'create_week' => [3, 604800],
    'edit_hour' => [30, 3600], 'send_hour' => [60, 3600], 'delete_night' => [300, 86400], 'stage_hour' => [400, 3600],
    'bot_hour' => [120, 3600], 'drive_mint_day' => [12, 86400],
];
const TG_CHAIN_KINDS_WRITE = ['archive', 'control', 'panel', 'created'];

// ---- allowlist ----------------------------------------------------------------------------------
function tg_chain_chats(): array { return tg_read_json(tg_var('chain-chats.json')) ?? ['chats' => []]; }
function tg_chain_save(array $c): void { tg_write_json(tg_var('chain-chats.json'), $c); }
/** The numeric id of an allowlisted chat, or an exception. Accepts marked ids (int/str) only — never names (ک1). */
function tg_chain_peer($peer, array $kinds = []): int {
    if (!is_int($peer) && !(is_string($peer) && preg_match('/^-?\d{1,20}$/', $peer))) throw new RuntimeException('PEER_NOT_ALLOWED: peers are numeric ids');
    $id = (int) $peer;
    $meta = tg_chain_chats()['chats'][(string) $id] ?? null;
    if (!$meta) throw new RuntimeException('PEER_NOT_ALLOWED: ' . $id . ' is not a chain chat');
    if ($kinds && !in_array($meta['kind'], $kinds, true)) throw new RuntimeException('PEER_NOT_ALLOWED: ' . $id . ' is ' . $meta['kind']);
    return $id;
}
/** Allowlisted chat whose label/title contains $query (case-insensitive), or whose id equals it. */
function tg_chain_find(string $query): ?array {
    $q = mb_strtolower(trim($query));
    foreach (tg_chain_chats()['chats'] as $id => $m) {
        if ($q === (string) $id || $q === ltrim((string) $id, '-')) return ['id' => (int) $id] + $m;
    }
    foreach (tg_chain_chats()['chats'] as $id => $m) {
        foreach ([$m['title'] ?? '', $m['label'] ?? ''] as $name) { if ($name !== '' && str_contains(mb_strtolower($name), $q)) return ['id' => (int) $id] + $m; }
    }
    return null;
}

// ---- rates, journals, logs -----------------------------------------------------------------------
function tg_rate(string $bucket, int $n = 1): void {
    [$limit, $win] = TG_CHAIN_RATES[$bucket];
    $f = tg_var('chain-rate.json'); $r = tg_read_json($f) ?? [];
    $now = time(); $hits = array_values(array_filter($r[$bucket] ?? [], fn($t) => $t > $now - $win));
    if (count($hits) + $n > $limit) throw new RuntimeException("RATE_LIMIT: $bucket ($limit per {$win}s)");
    for ($i = 0; $i < $n; $i++) $hits[] = $now;
    $r[$bucket] = $hits; tg_write_json($f, $r);
}
function tg_night_bytes(int $add = 0): int {
    $f = tg_var('chain-bytes.json'); $r = tg_read_json($f) ?? [];
    $day = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->modify('-12 hours')->format('Y-m-d'); // a night = noon..noon Tehran
    $cur = (int) ($r[$day] ?? 0) + $add;
    if ($add) tg_write_json($f, [$day => $cur]);
    return $cur;
}
function tg_journal_get(?string $idem): ?array { return $idem ? tg_read_json(tg_var('ops/' . hash('sha256', $idem) . '.json')) : null; }
function tg_journal_put(?string $idem, array $res): void { if ($idem) tg_write_json(tg_var('ops/' . hash('sha256', $idem) . '.json'), $res + ['_journal_at' => time()]); }
function tg_fwd_rows(): array {
    $rows = [];
    $f = tg_var('forwarded.jsonl');
    if (is_file($f)) foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) { $r = json_decode($l, true); if (is_array($r)) $rows[$r['key'] . '|' . $r['src_id']] = array_merge($rows[$r['key'] . '|' . $r['src_id']] ?? [], $r); }
    return $rows;
}
function tg_fwd_append(array $row): void { file_put_contents(tg_var('forwarded.jsonl'), json_encode($row + ['at' => time()]) . "\n", FILE_APPEND | LOCK_EX); }

/** MadelineProto values → plain JSON (Bytes → base64 marker; other objects dropped). */
function tg_tl_clean($v) {
    if (is_array($v)) { $o = []; foreach ($v as $k => $x) { $o[$k] = tg_tl_clean($x); } return $o; }
    if (is_object($v)) {
        if ($v instanceof \danog\MadelineProto\TL\Types\Bytes) return ['_' => 'bytes', 'b64' => base64_encode((string) $v)];
        if ($v instanceof \JsonSerializable) return tg_tl_clean($v->jsonSerialize());
        return null;
    }
    return $v;
}
/** New message ids in send/forward updates, ascending (MadelineProto ignores caller random_id — ک7). */
function tg_update_ids(array $u): array {
    $ids = [];
    foreach ($u['updates'] ?? [] as $x) {
        if (in_array($x['_'] ?? '', ['updateNewMessage', 'updateNewChannelMessage', 'updateNewScheduledMessage'], true)) $ids[] = (int) $x['message']['id'];
    }
    if (!$ids && isset($u['id']) && ($u['_'] ?? '') === 'updateShortSentMessage') $ids[] = (int) $u['id'];
    sort($ids);
    return $ids;
}
/** Byte size of the photo's highest-resolution variant (the LAST entry of `sizes` that carries bytes: photoSize.size, or
 *  the last of photoSizeProgressive.sizes); 0 when unknown. Not the largest byte count: a lower-resolution variant can
 *  weigh more than the progressive full-size one (b8284, 1405-08-20 — 8290 has y=120471 > w=117380). */
function tg_photo_max_bytes(array $photo): int {
    $last = 0;
    foreach ($photo['sizes'] ?? [] as $z) {
        if (!empty($z['sizes']) && is_array($z['sizes'])) { $v = array_values($z['sizes']); $last = (int) $v[count($v) - 1]; }
        elseif (isset($z['size'])) $last = (int) $z['size'];
    }
    return $last;
}
function tg_is_channel(int $id): bool { return $id <= -1000000000000; }
function tg_get_msgs($api, int $peer, array $ids): array {
    $r = tg_is_channel($peer) ? $api->channels->getMessages(channel: tg_ip($peer), id: $ids) : $api->messages->getMessages(id: $ids);
    $by = [];
    foreach ($r['messages'] ?? [] as $m) {
        if (($m['_'] ?? '') === 'messageEmpty') continue;
        if (isset($m['peer_id']) && tg_peer_id($m['peer_id']) !== $peer) continue; // private-chat ids are account-wide: Telethon filters by chat too
        $by[(int) $m['id']] = $m;
    }
    return array_map(fn($i) => isset($by[$i]) ? tg_tl_clean($by[$i]) : null, $ids);
}
function tg_rpc_name(Throwable $e): string {
    if ($e instanceof \danog\MadelineProto\RPCErrorException) return (string) $e->rpc;
    return get_class($e);
}

// ---- the holding's only Drive account (since 1405-08-13): the studio host's default account (BACKUP).
// Its client and refresh token live only in studio.hohedoc.ir/var (0600, same server account); no host keeps
// its own Google key any more. Returns [access_token, expires_at, root_id] or throws.
function hohe_backup_drive(string $siteRoot, bool $force = false): array {
    $parent = dirname(realpath($siteRoot) ?: $siteRoot);
    $selfDom = basename(realpath($siteRoot) ?: $siteRoot);
    $cands = [];
    if (preg_match('/^[^.]+\.(.+)$/', $selfDom, $m)) $cands[] = $parent . '/studio.' . $m[1] . '/var';
    $cands[] = $parent . '/studio.hohe1.ir/var';
    $cands[] = $parent . '/studio.hohedoc.ir/var';
    $sv = $cands[0];
    foreach (array_unique($cands) as $cand) {
        if (@is_file("$cand/drive-default.json")) { $sv = $cand; break; }
    }
    $d = @json_decode((string) @file_get_contents("$sv/drive-default.json"), true);
    if (!is_array($d) || empty($d['account']) || empty($d['root'])) throw new RuntimeException('studio host has no default Drive account');
    $cache = "$sv/drive-token-shared.json";
    $c = @json_decode((string) @file_get_contents($cache), true);
    if (!$force && is_array($c) && ($c['exp'] ?? 0) > time() + 120) return [$c['tok'], $c['exp'], $d['root']];
    $cl = @json_decode((string) @file_get_contents("$sv/drive-web-client.json"), true);
    $ac = @json_decode((string) @file_get_contents("$sv/drive-accounts/" . preg_replace('/[^A-Z0-9_]/', '', $d['account']) . '.json'), true);
    if (empty($cl['id']) || empty($cl['secret']) || empty($ac['refresh_token'])) throw new RuntimeException('BACKUP credentials missing on studio host');
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => http_build_query([
        'client_id' => $cl['id'], 'client_secret' => $cl['secret'], 'refresh_token' => $ac['refresh_token'], 'grant_type' => 'refresh_token'])]);
    $r = json_decode((string) curl_exec($ch), true); curl_close($ch);
    if (empty($r['access_token'])) throw new RuntimeException('google refused the BACKUP refresh');
    $exp = time() + (int) ($r['expires_in'] ?? 3000);
    file_put_contents("$cache.tmp", json_encode(['tok' => $r['access_token'], 'exp' => $exp])); @chmod("$cache.tmp", 0600); rename("$cache.tmp", $cache);
    return [$r['access_token'], $exp, $d['root']];
}

// ---- Drive fetch (ک9): https only, allowlisted hosts on every hop, byte cap, URL never logged ------------
function tg_fetch_drive(string $url, string $dest): int {
    for ($hop = 0; $hop < 5; $hop++) {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || !($host === 'drive.google.com' || $host === 'drive.usercontent.google.com' || str_ends_with($host, '.googleusercontent.com'))) throw new RuntimeException('URL_NOT_ALLOWED');
        $fh = fopen($dest, 'wb'); $bytes = 0; $type = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 300, CURLOPT_USERAGENT => 'tg-host',
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$type) { if (stripos($h, 'content-type:') === 0) $type = strtolower(trim(substr($h, 13))); return strlen($h); },
            CURLOPT_WRITEFUNCTION => function ($c, $d) use ($fh, &$bytes) { $bytes += strlen($d); if ($bytes > TG_CHAIN_FILE_CAP) return 0; return fwrite($fh, $d); }]);
        curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch); fclose($fh);
        if ($code >= 300 && $code < 400 && $loc) { $url = $loc; continue; }
        if ($bytes > TG_CHAIN_FILE_CAP) { @unlink($dest); throw new RuntimeException('FILE_TOO_BIG'); }
        if ($code !== 200 || str_starts_with($type, 'text/html')) { @unlink($dest); throw new RuntimeException('DRIVE_FETCH_FAILED ' . $code); } // the virus-scan page is html
        return $bytes;
    }
    throw new RuntimeException('TOO_MANY_REDIRECTS');
}
function tg_upload_path(string $token): string {
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) throw new RuntimeException('BAD_UPLOAD');
    $p = tg_var('up/' . $token . '.bin');
    if (!is_file($p)) throw new RuntimeException('NO_UPLOAD');
    return $p;
}
/** inputMedia for one item: {upload|url, kind: photo|document, mime, name, attributes, force_document}. */
function tg_input_media($api, array $it, array &$cleanup): array {
    if (!empty($it['upload'])) $path = tg_upload_path($it['upload']);
    elseif (!empty($it['url'])) { $path = tg_var('up/' . bin2hex(random_bytes(16)) . '.dl'); tg_fetch_drive($it['url'], $path); }
    else throw new RuntimeException('MEDIA_SOURCE_MISSING');
    $cleanup[] = $path;
    $file = $api->upload($path, (string) ($it['name'] ?? basename($path)));
    if (($it['kind'] ?? 'document') === 'photo') return ['_' => 'inputMediaUploadedPhoto', 'file' => $file];
    $attrs = is_array($it['attributes'] ?? null) ? $it['attributes'] : [];
    if (!empty($it['name'])) $attrs[] = ['_' => 'documentAttributeFilename', 'file_name' => (string) $it['name']];
    return ['_' => 'inputMediaUploadedDocument', 'file' => $file, 'mime_type' => (string) ($it['mime'] ?? 'application/octet-stream'),
            'attributes' => $attrs, 'force_file' => !empty($it['force_document'])];
}
function tg_text_args(array $a): array {
    $t = (string) ($a['text'] ?? '');
    if (mb_strlen($t) > 4096) throw new RuntimeException('MESSAGE_TOO_LONG');
    return ['message' => $t, 'entities' => is_array($a['entities'] ?? null) ? $a['entities'] : [], 'no_webpage' => !empty($a['no_webpage'])];
}

// ---- peer-database self-heal ------------------------------------------------------------------------
/**
 * The session can lose its peer database (every chain chat then answers PeerNotInDbException, 1405-08-12):
 * setCacheAllPeersOnStartup(false) means nothing refills it by itself. The heal walks the account's dialogs
 * with raw messages.getDialogs and keeps each allowlisted chat's own input peer (id + access_hash) from the
 * answer, so later calls carry the access hash themselves and no longer depend on the peer database.
 * The failed op is retried once. One walk per process; its counts are kept for `peer_health`.
 */
$GLOBALS['tg_ip_map'] = [];
$GLOBALS['tg_peer_diag'] = null;
function tg_is_peer_not_in_db(Throwable $e): bool { return str_contains(get_class($e), 'PeerNotInDb') || str_contains($e->getMessage(), 'not present in the internal peer database'); }
/** The input peer for a chain chat id: the access-hash form once the heal found it, else the id itself. */
function tg_ip(int $id) { return $GLOBALS['tg_ip_map'][$id] ?? $id; }
function tg_peer_warm($api): array {
    if ($GLOBALS['tg_peer_diag'] !== null) return $GLOBALS['tg_peer_diag'];
    $want = array_map('intval', array_keys(tg_chain_chats()['chats']));
    $d = ['pages' => 0, 'dialogs' => 0, 'found' => [], 'missing' => [], 'errors' => []];
    $off = ['date' => 0, 'id' => 0, 'peer' => ['_' => 'inputPeerEmpty']];
    try {
        for ($page = 0; $page < 20; $page++) {
            $r = $api->messages->getDialogs(offset_date: $off['date'], offset_id: $off['id'], offset_peer: $off['peer'], limit: 100, hash: 0);
            $d['pages']++;
            $dialogs = $r['dialogs'] ?? []; $d['dialogs'] += count($dialogs);
            $inputs = [];
            foreach ($r['users'] ?? [] as $u) if (isset($u['id'], $u['access_hash'])) $inputs[(int) $u['id']] = ['_' => 'inputPeerUser', 'user_id' => (int) $u['id'], 'access_hash' => $u['access_hash']];
            foreach ($r['chats'] ?? [] as $c) {
                if (!isset($c['id'])) continue;
                if (str_starts_with((string) ($c['_'] ?? ''), 'channel')) { if (isset($c['access_hash'])) $inputs[-1000000000000 - (int) $c['id']] = ['_' => 'inputPeerChannel', 'channel_id' => (int) $c['id'], 'access_hash' => $c['access_hash']]; }
                else $inputs[-(int) $c['id']] = ['_' => 'inputPeerChat', 'chat_id' => (int) $c['id']];
            }
            foreach ($want as $id) if (isset($inputs[$id])) $GLOBALS['tg_ip_map'][$id] = $inputs[$id];
            if (!array_diff($want, array_keys($GLOBALS['tg_ip_map']))) break;
            if (count($dialogs) < 100 || ($r['_'] ?? '') === 'messages.dialogs') break;
            $msgs = [];
            foreach ($r['messages'] ?? [] as $m) if (isset($m['peer_id'], $m['id'])) $msgs[tg_peer_id($m['peer_id']) . ':' . $m['id']] = $m;
            $last = end($dialogs); $lid = tg_peer_id($last['peer']);
            $lm = $msgs[$lid . ':' . ($last['top_message'] ?? 0)] ?? null;
            if (!$lm) break;
            $off = ['date' => (int) $lm['date'], 'id' => (int) $lm['id'], 'peer' => $inputs[$lid] ?? $lid];
        }
    } catch (Throwable $e) { $d['errors'][] = tg_rpc_name($e) . ': ' . mb_substr($e->getMessage(), 0, 120); }
    $d['found'] = array_values(array_intersect($want, array_keys($GLOBALS['tg_ip_map'])));
    $d['missing'] = array_values(array_diff($want, $d['found']));
    tg_log('chain', 'peer warm: pages=' . $d['pages'] . ' dialogs=' . $d['dialogs'] . ' found=' . count($d['found']) . ' missing=' . count($d['missing']) . ($d['errors'] ? ' error=' . $d['errors'][0] : ''));
    return $GLOBALS['tg_peer_diag'] = $d;
}
function tg_chain_op_healed($api, string $op, array $a, ?string $idem): array {
    try { return tg_chain_op($api, $op, $a, $idem); }
    catch (Throwable $e) {
        if (!tg_is_peer_not_in_db($e)) throw $e;
        $fresh = $GLOBALS['tg_peer_diag'] === null;
        $d = tg_peer_warm($api);
        if ($fresh) {
            try { return tg_chain_op($api, $op, $a, $idem); }
            catch (Throwable $e2) { if (!tg_is_peer_not_in_db($e2)) throw $e2; }
        }
        throw new RuntimeException('PEER_NOT_IN_DB after heal: dialogs=' . $d['dialogs'] . ' found=' . count($d['found']) . ' missing=' . implode(',', $d['missing']) . ($d['errors'] ? ' error=' . $d['errors'][0] : ''));
    }
}

/** Delete one staged file the session already fetched — only when its sha256 still matches, so a wrong path or a
 *  half-read file never deletes anything. The source message in Telegram is not touched. */
function tg_unstage(string $up, string $sha): array {
    $sha = strtolower($sha);
    if (!preg_match('#^/m/[0-9a-f]{32}/[0-9]+\.bin$#', $up) || !preg_match('/^[0-9a-f]{64}$/', $sha)) return ['url_path' => $up, 'unstaged' => false, 'reason' => 'BAD_ARGS'];
    $path = TG_BASE . '/public_html' . $up;
    if (!is_file($path)) return ['url_path' => $up, 'unstaged' => false, 'reason' => 'GONE'];
    if (hash_file('sha256', $path) !== $sha) return ['url_path' => $up, 'unstaged' => false, 'reason' => 'SHA_MISMATCH'];
    @unlink($path);
    $dir = dirname($path);
    if (!array_diff(scandir($dir) ?: [], ['.', '..', '.expires'])) tg_rm_r($dir);
    return ['url_path' => $up, 'unstaged' => true];
}

// ---- the ops ---------------------------------------------------------------------------------------
function tg_chain_op($api, string $op, array $a, ?string $idem): array {
    switch ($op) {
        case 'peer_health':
            // read-only: walk dialogs once and report counts and which allowlisted chats now carry an access hash
            return ['peer_health' => tg_peer_warm($api)];
        case 'dialogs':
            $out = [];
            foreach (tg_chain_chats()['chats'] as $id => $m) $out[] = ['id' => (int) $id] + $m;
            return ['chats' => $out];
        case 'resolve':
            $hit = tg_chain_find((string) ($a['query'] ?? ''));
            return ['chat' => $hit];
        case 'entity':
            $id = tg_chain_peer($a['peer']);
            $info = $api->getInfo(tg_ip($id));
            return ['entity' => tg_tl_clean($info['Chat'] ?? $info['User'] ?? null), 'type' => $info['type'] ?? null];
        case 'history':
            $peer = tg_chain_peer($a['peer']);
            $limit = min(3000, max(1, (int) ($a['limit'] ?? 100)));
            $floorId = (int) ($a['floor_id'] ?? 0); $floorDate = (int) ($a['floor_date'] ?? 0);
            $out = []; $off = (int) ($a['offset_id'] ?? 0);
            while (count($out) < $limit) {
                $n = min(100, $limit - count($out));
                $r = $api->messages->getHistory(peer: tg_ip($peer), offset_id: $off, limit: $n);
                $ms = $r['messages'] ?? [];
                $stop = false;
                foreach ($ms as $m) {
                    $off = (int) $m['id'];
                    if (($m['_'] ?? '') === 'messageEmpty') continue;
                    if (($floorId && $m['id'] < $floorId) || ($floorDate && ($m['date'] ?? 0) < $floorDate)) { $stop = true; break; }
                    $out[] = tg_tl_clean($m);
                }
                if ($stop || count($ms) < $n) break;
            }
            return ['messages' => $out];
        case 'get_messages':
            $peer = tg_chain_peer($a['peer']);
            $ids = array_slice(array_map('intval', (array) ($a['ids'] ?? [])), 0, 200);
            return ['messages' => tg_get_msgs($api, $peer, $ids)];
        case 'stage':
            $peer = tg_chain_peer($a['peer'], ['source', 'archive']);
            $ids = array_slice(array_map('intval', (array) ($a['ids'] ?? [])), 0, 50);
            tg_rate('stage_hour', count($ids));
            $dropped = [];
            foreach ((array) ($a['drop'] ?? []) as $f) $dropped[] = tg_unstage((string) ($f['url_path'] ?? ''), (string) ($f['sha256'] ?? ''));
            $dir = tg_media_dir(); $files = [];
            foreach (tg_get_msgs($api, $peer, $ids) as $i => $m) {
                if ($i) usleep(random_int(2000000, 5000000)); // 2-5 s between downloads (ک19)
                if (!$m) { $files[] = ['id' => $ids[$i], 'error' => 'MESSAGE_GONE']; continue; }
                $doc = tg_m_document($m); $size = (int) ($doc['size'] ?? 0);
                if ($size > TG_CHAIN_FILE_CAP) { $files[] = ['id' => $ids[$i], 'error' => 'FILE_TOO_BIG', 'size' => $size]; continue; }
                if (tg_night_bytes() + $size > TG_CHAIN_NIGHT_CAP) { $files[] = ['id' => $ids[$i], 'error' => 'NIGHT_CAP']; continue; }
                if (tg_dir_bytes(TG_BASE . '/public_html/m') + $size > TG_CHAIN_STAGE_CAP) { $files[] = ['id' => $ids[$i], 'error' => 'STAGE_CAP']; continue; }
                $f = tg_download($api, $m, $dir);
                tg_night_bytes((int) $f['bytes']);
                $files[] = ['id' => $ids[$i]] + $f;
            }
            return ['files' => $files, 'dropped' => $dropped];
        case 'unstage':
            // the session fetched a staged file and checked its sha256 — drop the host copy now, not after the 72 h TTL
            // (the chain's own plan: «حذفِ فوریِ مدیای مرحله‌ای پس از برداشتِ سشن»). Normally it rides on the next
            // `stage` call as `drop`; this op is the flush for the last file of a run.
            $out = [];
            foreach ((array) ($a['files'] ?? []) as $f) $out[] = tg_unstage((string) ($f['url_path'] ?? ''), (string) ($f['sha256'] ?? ''));
            return ['unstaged' => $out, 'staged_bytes' => tg_dir_bytes(TG_BASE . '/public_html/m')];
        case 'stage_sweep':
            // backlog: staged folders older than max_age_s (≥ 1 h) — every chain fetch finishes within minutes
            $age = max(3600, (int) ($a['max_age_s'] ?? 3600)); $n = 0;
            foreach (glob(TG_BASE . '/public_html/m/*', GLOB_ONLYDIR) ?: [] as $d) {
                if (preg_match('#/[0-9a-f]{32}$#', $d) && filemtime($d) < time() - $age) { tg_rm_r($d); $n++; }
            }
            return ['swept' => $n, 'staged_bytes' => tg_dir_bytes(TG_BASE . '/public_html/m')];
        case 'forward':
            $from = tg_chain_peer($a['from'], ['source']); $to = tg_chain_peer($a['to'], ['archive']);
            $key = (string) ($a['key'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{2,40}$/', $key)) throw new RuntimeException('BAD_KEY');
            $ids = array_map('intval', (array) ($a['ids'] ?? []));
            if (!$ids || count($ids) > 100) throw new RuntimeException('forward: 1..100 ids');
            $log = tg_fwd_rows();
            $prev = array_values(array_filter($ids, fn($i) => !empty($log["$key|$i"]['dst_id'])));
            if ($prev) { // a copy deleted from the archive since (nightly reset) is forwarded again, not reported as done
                $got = tg_get_msgs($api, $to, array_map(fn($i) => (int) $log["$key|$i"]['dst_id'], $prev));
                foreach ($prev as $k => $i) { if (!$got[$k]) unset($log["$key|$i"]['dst_id']); }
            }
            $todo = array_values(array_filter($ids, fn($i) => empty($log["$key|$i"]['dst_id'])));
            if ($todo) {
                tg_rate('forward_day', count($todo));
                $u = $api->messages->forwardMessages(from_peer: tg_ip($from), to_peer: tg_ip($to), id: $todo, drop_author: true, drop_media_captions: !empty($a['drop_media_captions']));
                $new = tg_update_ids($u);
                foreach ($todo as $k => $src) { tg_fwd_append(['key' => $key, 'src' => $from, 'src_id' => $src, 'dst' => $to, 'dst_id' => $new[$k] ?? null, 'verified' => false]); }
                $fresh = tg_fwd_rows();
                foreach ($todo as $i) $log["$key|$i"] = $fresh["$key|$i"] ?? [];
            }
            return ['ids' => array_map(fn($i) => $log["$key|$i"]['dst_id'] ?? null, $ids)];
        case 'verify':
            $key = (string) ($a['key'] ?? '');
            $rows = array_filter(tg_fwd_rows(), fn($r) => $r['key'] === $key && !empty($r['dst_id']));
            if (!$rows) return ['verified' => 0, 'missing' => 0];
            $byDst = [];
            foreach ($rows as $r) $byDst[(int) $r['dst']][] = $r;
            $ok = 0; $miss = [];
            foreach ($byDst as $dst => $rs) {
                $got = tg_get_msgs($api, $dst, array_map(fn($r) => (int) $r['dst_id'], $rs));
                foreach ($rs as $i => $r) {
                    if ($got[$i] && tg_m_media($got[$i])) { $ok++; if (empty($r['verified'])) tg_fwd_append(['key' => $key, 'src_id' => $r['src_id'], 'verified' => true, 'verified_at' => time()]); }
                    else $miss[] = (int) $r['src_id'];
                }
            }
            return ['verified' => $ok, 'missing' => count($miss), 'missing_src_ids' => $miss];
        case 'send_text':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            tg_rate('send_hour');
            $t = tg_text_args($a);
            $u = $api->messages->sendMessage(peer: tg_ip($peer), message: $t['message'], entities: $t['entities'], no_webpage: $t['no_webpage'],
                reply_to: !empty($a['reply_to']) ? ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => (int) $a['reply_to']] : null);
            $ids = tg_update_ids($u);
            return ['ids' => $ids, 'messages' => $ids ? tg_get_msgs($api, $peer, $ids) : []];
        case 'edit_text':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            tg_rate('edit_hour');
            $t = tg_text_args($a);
            $api->messages->editMessage(peer: tg_ip($peer), id: (int) $a['id'], message: $t['message'], entities: $t['entities'], no_webpage: $t['no_webpage']);
            return ['messages' => tg_get_msgs($api, $peer, [(int) $a['id']])];
        case 'pin':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            tg_rate('edit_hour');
            $api->messages->updatePinnedMessage(peer: tg_ip($peer), id: (int) $a['id'], silent: !empty($a['silent']), unpin: !empty($a['unpin']));
            return ['ok' => true];
        case 'send_media':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            $items = array_slice((array) ($a['items'] ?? []), 0, 10);
            if (!$items) throw new RuntimeException('send_media: no items');
            tg_rate('send_hour');
            $cleanup = [];
            try {
                $t = tg_text_args(['text' => $a['caption'] ?? '', 'entities' => $a['entities'] ?? []]);
                $reply = !empty($a['reply_to']) ? ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => (int) $a['reply_to']] : null;
                if (count($items) === 1) {
                    $u = $api->messages->sendMedia(peer: tg_ip($peer), media: tg_input_media($api, $items[0], $cleanup), message: $t['message'], entities: $t['entities'], reply_to: $reply);
                } else {
                    $multi = [];
                    foreach ($items as $k => $it) {
                        $uploaded = $api->messages->uploadMedia(peer: tg_ip($peer), media: tg_input_media($api, $it, $cleanup));
                        $multi[] = ['_' => 'inputSingleMedia', 'media' => $uploaded, 'message' => $k === 0 ? $t['message'] : '', 'entities' => $k === 0 ? $t['entities'] : []];
                    }
                    $u = $api->messages->sendMultiMedia(peer: tg_ip($peer), multi_media: $multi, reply_to: $reply);
                }
            } finally { foreach ($cleanup as $p) @unlink($p); }
            $ids = tg_update_ids($u);
            return ['ids' => $ids, 'messages' => $ids ? tg_get_msgs($api, $peer, $ids) : []];
        case 'purge_own':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            $ids = array_slice(array_map('intval', (array) ($a['ids'] ?? [])), 0, 100);
            tg_rate('edit_hour');
            $own = [];
            foreach (tg_get_msgs($api, $peer, $ids) as $i => $m) { if ($m && !empty($m['out'])) $own[] = $ids[$i]; }
            if ($own) { tg_is_channel($peer) ? $api->channels->deleteMessages(channel: tg_ip($peer), id: $own) : $api->messages->deleteMessages(revoke: true, id: $own); }
            return ['deleted' => $own, 'refused' => array_values(array_diff($ids, $own))];
        case 'delete_source':
            // ک5 fence, checked at deletion time: each id is a media message this host forwarded in the last 7 days whose copy
            // is still in the archive with its media, or a media-less companion (the bot's link message) within 20 ids of one.
            $peer = tg_chain_peer($a['peer'], ['source']);
            $key = (string) ($a['key'] ?? '');
            $ids = array_values(array_unique(array_map('intval', (array) ($a['ids'] ?? []))));
            if (!$ids || count($ids) > 60) throw new RuntimeException('delete_source: 1..60 ids');
            sort($ids);
            $rows = [];
            foreach (tg_fwd_rows() as $r) {
                if ((int) ($r['src'] ?? 0) === $peer && !empty($r['dst_id']) && ($r['at'] ?? 0) >= time() - TG_CHAIN_FWD_VERIFY_S && ($key === '' || $r['key'] === $key) && in_array((int) $r['src_id'], $ids, true)) $rows[(int) $r['src_id']] = $r;
            }
            $ok = [];
            $byDst = [];
            foreach ($rows as $src => $r) $byDst[(int) $r['dst']][$src] = (int) $r['dst_id'];
            foreach ($byDst as $dst => $pairs) {
                $got = tg_get_msgs($api, $dst, array_values($pairs));
                $k = 0; foreach ($pairs as $src => $_) { if ($got[$k] && (tg_m_document($got[$k]) || tg_m_photo($got[$k]))) $ok[] = $src; $k++; }
            }
            if (!$ok) throw new RuntimeException('DELETE_FENCE: no id has a forwarded copy still in the archive');
            $cur = tg_get_msgs($api, $peer, $ids); $todo = []; $bad = [];
            foreach ($ids as $n => $i) {
                if (!$cur[$n]) continue; // already gone
                if (in_array($i, $ok, true)) { $todo[] = $i; continue; }
                $near = array_filter($ok, fn($v) => abs($v - $i) <= 20);
                if ($near && !tg_m_document($cur[$n]) && !tg_m_photo($cur[$n])) { $todo[] = $i; continue; }
                $bad[] = $i;
            }
            if ($bad) throw new RuntimeException('DELETE_FENCE: ' . count($bad) . ' id(s) without an archived copy: ' . implode(',', array_slice($bad, 0, 10)));
            $digest = hash('sha256', $key . '|' . implode(',', $ids));
            $cdir = tg_dir(tg_var('confirm'));
            if (empty($a['confirm'])) {
                $token = bin2hex(random_bytes(16));
                tg_write_json($cdir . '/' . $token . '.json', ['digest' => $digest, 'expires' => time() + 900]);
                return ['preview' => true, 'ids' => $ids, 'to_delete' => $todo, 'confirm_token' => $token];
            }
            $tf = $cdir . '/' . preg_replace('/[^0-9a-f]/', '', (string) $a['confirm']) . '.json';
            $t = tg_read_json($tf); if (is_file($tf)) unlink($tf);
            if (!$t || $t['digest'] !== $digest || $t['expires'] < time()) throw new RuntimeException('DELETE_FENCE: confirm token invalid');
            if ($todo) { tg_rate('delete_night', count($todo)); $api->messages->deleteMessages(revoke: true, id: $todo); }
            $left = array_values(array_filter(array_map(fn($m, $i) => $m ? $i : null, tg_get_msgs($api, $peer, $ids), $ids)));
            tg_log('chain', 'delete_source requested=' . count($ids) . ' deleted=' . count($todo) . ' still=' . count($left));
            return ['deleted' => true, 'pts_count' => count($todo), 'still_present' => $left];
        case 'delete_source_matched':
            // ک5-b (1405-08-20 · flaw drive-relay-is-a-single-road-and-its-failures-kill-the-night, row «legacy fence»):
            // bundles forwarded by the OLD path (GitHub/Telethon) have no row in forwarded.jsonl, so delete_source refuses them
            // forever. This op proves the copy itself instead of trusting a journal: every pair names a source message and the
            // archive message the caller says is its copy; the host reads BOTH and deletes the source only when the copy holds
            // the very same file (same Telegram document/photo id — a forward keeps it), or, for a document re-uploaded from
            // Drive, the same byte size and mime type. Media-less companions (the bot's link message) within 20 ids of a
            // proven source may go with it. Two-step confirm token and the night delete cap, exactly as delete_source.
            $peer = tg_chain_peer($a['peer'], ['source']);
            $arch = tg_chain_peer($a['archive'], ['archive']);
            $key = (string) ($a['key'] ?? '');
            $pairs = [];
            $want = [];   // optional byte size the archive record holds for the file it posted (photos re-uploaded from Drive)
            foreach ((array) ($a['pairs'] ?? []) as $p) { $s_ = (int) ($p['src'] ?? 0); $d_ = (int) ($p['dst'] ?? 0); if ($s_ > 0 && $d_ > 0) { $pairs[$s_] = $d_; if (!empty($p['size'])) $want[$s_] = (int) $p['size']; } }
            $extra = array_values(array_unique(array_map('intval', (array) ($a['companions'] ?? []))));
            if (!$pairs || count($pairs) + count($extra) > 60) throw new RuntimeException('delete_source_matched: 1..60 ids');
            $srcIds = array_keys($pairs);
            $src = tg_get_msgs($api, $peer, $srcIds);
            $dst = tg_get_msgs($api, $arch, array_values($pairs));
            $ok = []; $bad = []; $gone = [];
            foreach ($srcIds as $n => $sid) {
                $sm = $src[$n]; $dm = $dst[$n];
                if (!$sm) { $gone[] = $sid; continue; }
                if (!$dm) { $bad[] = $sid; continue; }
                $sd = tg_m_document($sm); $dd = tg_m_document($dm); $sp = tg_m_photo($sm); $dp = tg_m_photo($dm);
                $same = ($sd && $dd && ((string) $sd['id'] === (string) $dd['id']
                            || ((int) ($sd['size'] ?? -1) === (int) ($dd['size'] ?? -2) && (string) ($sd['mime_type'] ?? '') === (string) ($dd['mime_type'] ?? '-'))))
                     || ($sp && $dp && ((string) $sp['id'] === (string) $dp['id']
                            // re-uploaded photo: Telegram re-encodes, so ids differ; the source's largest stored size must be
                            // exactly the bytes the archive record says it posted (the Drive file was downloaded from it)
                            || (isset($want[$sid]) && tg_photo_max_bytes($sp) === $want[$sid])));
                if ($same) $ok[] = $sid; else $bad[] = $sid;
            }
            if ($bad) throw new RuntimeException('DELETE_FENCE: ' . count($bad) . ' source id(s) without a matching archived copy: ' . implode(',', array_slice($bad, 0, 10)));
            $todo = $ok;
            if ($extra) {
                foreach (tg_get_msgs($api, $peer, $extra) as $n => $m) {
                    if (!$m) continue;
                    if (tg_m_document($m) || tg_m_photo($m)) throw new RuntimeException('DELETE_FENCE: companion ' . $extra[$n] . ' carries media');
                    if (!array_filter($ok, fn($v) => abs($v - $extra[$n]) <= 20)) throw new RuntimeException('DELETE_FENCE: companion ' . $extra[$n] . ' is not next to a proven source');
                    $todo[] = $extra[$n];
                }
            }
            sort($todo);
            $digest = hash('sha256', 'matched|' . $key . '|' . implode(',', $todo));
            $cdir = tg_dir(tg_var('confirm'));
            if (empty($a['confirm'])) {
                $token = bin2hex(random_bytes(16));
                tg_write_json($cdir . '/' . $token . '.json', ['digest' => $digest, 'expires' => time() + 900]);
                return ['preview' => true, 'to_delete' => $todo, 'already_gone' => $gone, 'confirm_token' => $token];
            }
            $tf = $cdir . '/' . preg_replace('/[^0-9a-f]/', '', (string) $a['confirm']) . '.json';
            $t = tg_read_json($tf); if (is_file($tf)) unlink($tf);
            if (!$t || $t['digest'] !== $digest || $t['expires'] < time()) throw new RuntimeException('DELETE_FENCE: confirm token invalid');
            if ($todo) { tg_rate('delete_night', count($todo)); $api->messages->deleteMessages(revoke: true, id: $todo); }
            $left = $todo ? array_values(array_filter(array_map(fn($m, $i) => $m ? $i : null, tg_get_msgs($api, $peer, $todo), $todo))) : [];
            tg_log('chain', 'delete_source_matched key=' . $key . ' deleted=' . count($todo) . ' still=' . count($left) . ' gone=' . count($gone));
            return ['deleted' => true, 'pts_count' => count($todo), 'still_present' => $left, 'already_gone' => $gone];
        case 'create_channel':
            $c = tg_chain_chats();
            if (count($c['chats']) >= TG_CHAIN_MAX_CHATS) throw new RuntimeException('CHAIN_CHAT_CAP');
            tg_rate('create_day'); tg_rate('create_week');
            $title = mb_substr((string) ($a['title'] ?? ''), 0, 128); if ($title === '') throw new RuntimeException('create_channel: title');
            $u = $api->channels->createChannel(broadcast: true, title: $title, about: mb_substr((string) ($a['about'] ?? ''), 0, 255));
            $ch = $u['chats'][0] ?? null; if (!$ch) throw new RuntimeException('create_channel: no chat in updates');
            $rawId = (int) $ch['id'];
            $id = ($rawId < -1000000000000) ? $rawId : (-1000000000000 - abs($rawId));
            $c = tg_chain_chats(); $c['chats'][(string) $id] = ['kind' => 'created', 'title' => $title, 'label' => $title, 'added' => time()]; tg_chain_save($c);
            return ['id' => $id, 'chats' => [tg_tl_clean($ch)]];
        case 'edit_title':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            $chan = ($peer > 0) ? (-1000000000000 - $peer) : $peer;
            tg_rate('edit_hour');
            $title = mb_substr((string) ($a['title'] ?? ''), 0, 128);
            try { $api->channels->editTitle(channel: tg_ip($chan), title: $title); }
            catch (\danog\MadelineProto\RPCErrorException $e) { if ($e->rpc !== 'CHAT_NOT_MODIFIED') throw $e; }
            $c = tg_chain_chats(); $c['chats'][(string) $peer]['title'] = $title; tg_chain_save($c);
            return ['ok' => true, 'title' => $title];
        case 'edit_about':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            $chan = ($peer > 0) ? (-1000000000000 - $peer) : $peer;
            tg_rate('edit_hour');
            $about = mb_substr((string) ($a['about'] ?? ''), 0, 255);
            try { $api->messages->editChatAbout(peer: tg_ip($chan), about: $about); }
            catch (\danog\MadelineProto\RPCErrorException $e) { if ($e->rpc !== 'CHAT_ABOUT_NOT_MODIFIED') throw $e; }
            return ['ok' => true, 'about' => $about];
        case 'edit_photo':
            $peer = tg_chain_peer($a['peer'], TG_CHAIN_KINDS_WRITE);
            $chan = ($peer > 0) ? (-1000000000000 - $peer) : $peer;
            tg_rate('edit_hour');
            $path = tg_upload_path((string) ($a['upload'] ?? ''));
            $api->channels->editPhoto(channel: tg_ip($chan), photo: ['_' => 'inputChatUploadedPhoto', 'file' => $api->upload($path, 'photo.jpg')]);
            @unlink($path);
            return ['ok' => true];
        case 'add_backup_bot':
            $peer = tg_chain_peer($a['peer'], ['created']);
            $chan = ($peer > 0) ? (-1000000000000 - $peer) : $peer;
            $api->channels->editAdmin(
                channel: tg_ip($chan),
                user_id: '@Trainer_gate_bot',
                rank: 'backup',
                admin_rights: ['_' => 'chatAdminRights', 'post_messages' => true, 'edit_messages' => true, 'delete_messages' => true, 'pin_messages' => true]
            );
            return ['ok' => true, 'bot' => 'Trainer_gate_bot', 'channel' => $chan];
    }
    throw new RuntimeException('UNKNOWN_OP: ' . $op);
}

/** The chain job: a batch of named ops in one MadelineProto session; `$N.path` in a string arg refers to op N's result. */
function job_chain_ops(array $a, callable $hb, string $role = 'read'): array {
    tg_chain_lease_check((string) ($a['run'] ?? ''), (int) ($a['lease'] ?? 0), 'tg');
    $ops = json_decode($a['ops'], true);
    if (!is_array($ops) || !$ops || count($ops) > 60) throw new RuntimeException('chain_ops: 1..60 ops');
    return tg_mp_with(tg_session_dir(), function ($api) use ($ops, $hb) {
        $results = [];
        foreach ($ops as $n => $o) {
            $op = (string) ($o['op'] ?? ''); $args = is_array($o['args'] ?? null) ? $o['args'] : []; $idem = isset($o['idem']) ? (string) $o['idem'] : null;
            array_walk_recursive($args, function (&$v) use ($results) {
                if (is_string($v) && preg_match('/^\$(\d+)\.([A-Za-z0-9_.]+)$/', $v, $m)) { $x = $results[(int) $m[1]] ?? null; foreach (explode('.', $m[2]) as $k) { $x = is_array($x) ? ($x[$k] ?? null) : null; } $v = $x; }
            });
            $hb(['phase' => 'op', 'n' => $n, 'op' => $op]);
            if ($prev = tg_journal_get($idem)) { $results[] = $prev + ['journalled' => true]; continue; }
            try {
                $res = tg_chain_op_healed($api, $op, $args, $idem);
            } catch (Throwable $e) {
                $name = tg_rpc_name($e);
                $results[] = ['error' => $name, 'message' => mb_substr(preg_replace('/[A-Za-z0-9_\-]{25,}/', '…', $e->getMessage()), 0, 200)];
                if (str_contains($name, 'FLOOD') || str_contains($e->getMessage(), 'FLOOD')) { tg_log('chain', 'flood stop at op ' . $n); break; } // ک6: stop the batch, report
                if (!empty($o['stop_on_error'])) break;
                continue;
            }
            tg_journal_put($idem, $res);
            $results[] = $res;
        }
        return ['results' => $results];
    }, TG_CHAIN_OPS_BUDGET_S);
}

/** Admin-only ops: seed/remove the allowlist (no person chats), bot admin rights, delete a host-created channel, arm the watchdog. */
function job_chain_admin(array $a, callable $hb, string $role = 'read'): array {
    $ops = json_decode($a['ops'], true);
    if (!is_array($ops)) throw new RuntimeException('chain_admin: ops');
    return tg_mp_with(tg_session_dir(), function ($api) use ($ops) {
        $out = [];
        foreach ($ops as $o) {
            $args = $o['args'] ?? [];
            try {
                switch ($o['op'] ?? '') {
                    case 'list_dialogs':
                        $rows = [];
                        foreach ($api->getDialogIds() as $id) { $i = $api->getInfo($id); $u = $i['User'] ?? null; $ch = $i['Chat'] ?? null;
                            $rows[] = ['id' => $id, 'type' => $i['type'] ?? null, 'title' => $ch['title'] ?? trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')), 'bot' => (bool) ($u['bot'] ?? false)]; }
                        $out[] = ['dialogs' => $rows]; break;
                    case 'allow':
                        $id = (int) $args['peer']; $kind = (string) $args['kind'];
                        if (!in_array($kind, ['source', 'archive', 'control', 'panel', 'created'], true)) throw new RuntimeException('bad kind');
                        $i = $api->getInfo($id);
                        if (($i['type'] ?? '') === 'user' && empty($i['User']['bot'])) throw new RuntimeException('PERSON_REFUSED: only channels, groups and bots');
                        $c = tg_chain_chats();
                        if (!isset($c['chats'][(string) $id]) && count($c['chats']) >= TG_CHAIN_MAX_CHATS) throw new RuntimeException('CHAIN_CHAT_CAP');
                        $title = $i['Chat']['title'] ?? trim(($i['User']['first_name'] ?? '') . ' ' . ($i['User']['last_name'] ?? ''));
                        $c['chats'][(string) $id] = ['kind' => $kind, 'title' => $title, 'label' => (string) ($args['label'] ?? $title), 'added' => time()];
                        tg_chain_save($c); $out[] = ['allowed' => $id, 'title' => $title, 'kind' => $kind]; break;
                    case 'unallow':
                        $c = tg_chain_chats(); unset($c['chats'][(string) (int) $args['peer']]); tg_chain_save($c); $out[] = ['removed' => (int) $args['peer']]; break;
                    case 'edit_admin':
                        $peer = tg_chain_peer($args['peer'], TG_CHAIN_KINDS_WRITE);
                        $bot = (string) $args['bot']; if (!preg_match('/^@?[A-Za-z0-9_]{5,32}bot$/i', $bot)) throw new RuntimeException('not a bot username');
                        $api->channels->editAdmin(channel: tg_ip($peer), user_id: $bot, rank: 'menu', admin_rights: ['_' => 'chatAdminRights', 'post_messages' => true, 'edit_messages' => true, 'delete_messages' => true, 'pin_messages' => true]);
                        $out[] = ['ok' => true]; break;
                    case 'delete_channel':
                        $peer = tg_chain_peer($args['peer'], ['created']);
                        $api->channels->deleteChannel(channel: tg_ip($peer));
                        $c = tg_chain_chats(); unset($c['chats'][(string) $peer]); tg_chain_save($c); $out[] = ['deleted' => $peer]; break;
                    case 'intake_token':
                        $out[] = tg_chain_intake_token(); break;
                    case 'arm':
                        if (!empty($args['on'])) {
                            file_put_contents(tg_var('chain-armed'), (string) time());
                            $self = $api->getSelf(); // the button answers only this account's own taps (ک23)
                            tg_write_json(tg_var('chain-owner.json'), ['id' => (int) ($self['id'] ?? 0), 'at' => time()]);
                        } else @unlink(tg_var('chain-armed'));
                        $out[] = ['armed' => !empty($args['on'])]; break;
                    default: throw new RuntimeException('unknown admin op');
                }
            } catch (Throwable $e) { $out[] = ['error' => tg_rpc_name($e), 'message' => mb_substr($e->getMessage(), 0, 200)]; }
        }
        return ['results' => $out];
    });
}

// ---- lease + heartbeat (driven from run.php, no MadelineProto) ---------------------------------------
// ⛔ Scoped lease (1405-08-20 · Agent-Project-Backup Memory-Workflow/idea-orchestrations/chain-lease-scopes/PLAN.md v1,
//    three-expert consensus). One lease per resource: `tg` (the host Telegram session, checked by chain_ops) and `drive`
//    (checked by drive_token). A run asks for a subset; only runs that need the same resource wait. No `scopes` ⇒ both
//    (old clients behave exactly as before). Legacy files (no "v") read as both scopes held by their run.
const TG_LEASE_SCOPES = ['drive', 'tg'];
const TG_LEASE_TICKET_TTL = 60;
const TG_LEASE_TICKET_MAX = 16;
/** H1: absent ⇒ both; else a JSON list of 1–2 known scopes, dedup+sorted; anything else ⇒ null (caller answers 400). */
function tg_lease_scopes_in($v): ?array {
    if ($v === null) return TG_LEASE_SCOPES;
    if (!is_array($v) || !array_is_list($v) || count($v) < 1 || count($v) > 2) return null;
    foreach ($v as $x) if (!is_string($x) || !in_array($x, TG_LEASE_SCOPES, true)) return null;
    $v = array_values(array_unique($v)); sort($v); return $v;
}
/** H2: the v2 record, migrating a legacy file in memory (written back only on a change). */
function tg_lease_load(): array {
    $l = tg_read_json(tg_var('chain-lease.json')) ?? [];
    if (!isset($l['v'])) {
        $out = ['v' => 2, 'seq' => (int) ($l['token'] ?? 0), 'scopes' => [], 'waiting' => []];
        if (($l['run'] ?? '') !== '') foreach (TG_LEASE_SCOPES as $sc)
            $out['scopes'][$sc] = ['run' => (string) $l['run'], 'token' => (int) ($l['token'] ?? 0), 'exp' => (int) ($l['exp'] ?? 0), 'since' => (int) ($l['since'] ?? 0)];
        return $out;
    }
    $l['seq'] = (int) ($l['seq'] ?? 0);
    $l['scopes'] = is_array($l['scopes'] ?? null) ? $l['scopes'] : [];
    $l['waiting'] = is_array($l['waiting'] ?? null) ? array_values($l['waiting']) : [];
    return $l;
}
/** H2: top-level run/token/exp/since mirror the tg holder, else drive, else exp 0 — old code after a rollback fails closed. */
function tg_lease_save(array $l): void {
    $m = null;
    foreach (['tg', 'drive'] as $sc) if (!$m && is_array($l['scopes'][$sc] ?? null)) $m = $l['scopes'][$sc];
    $l['v'] = 2;
    $l['run'] = (string) ($m['run'] ?? ''); $l['token'] = (int) ($m['token'] ?? 0);
    $l['exp'] = (int) ($m['exp'] ?? 0); $l['since'] = (int) ($m['since'] ?? 0);
    tg_write_json(tg_var('chain-lease.json'), $l);
}
function tg_lease_live($e, int $now): bool { return is_array($e) && (int) ($e['exp'] ?? 0) >= $now && ($e['run'] ?? '') !== ''; }
/** H5: the caller must hold `$scope` with this run+token. Read without the flock (tg_write_json renames atomically). */
function tg_chain_lease_check(string $run, int $token, string $scope = 'tg'): void {
    $e = tg_lease_load()['scopes'][$scope] ?? null;
    if (!tg_lease_live($e, time()) || ($e['run'] ?? '') !== $run || (int) ($e['token'] ?? -1) !== $token)
        throw new RuntimeException('LEASE: not the current chain lease holder');
}
/** H7: record or refresh this run's waiting ticket (opt-in `queue: true`), at most TG_LEASE_TICKET_MAX. */
function tg_lease_ticket(array &$l, string $run, array $want, int $now): void {
    foreach ($l['waiting'] as &$t) if (($t['run'] ?? '') === $run) { $t['scopes'] = $want; $t['seen'] = $now; return; }
    unset($t);
    if (count($l['waiting']) < TG_LEASE_TICKET_MAX) $l['waiting'][] = ['run' => $run, 'scopes' => $want, 'since' => $now, 'seen' => $now];
}
/** acquire|renew|release|status under one flock; returns [http code, body]. Every 409 keeps {error, run, exp}. */
function tg_chain_lease(array $in): array {
    $fh = fopen(tg_var('chain-lease.lock'), 'c'); flock($fh, LOCK_EX);
    try {
        $l = tg_lease_load(); $now = time();
        $op = (string) ($in['op'] ?? 'status'); $run = (string) ($in['run'] ?? ''); $ttl = max(60, min(7200, (int) ($in['ttl'] ?? 900)));
        $before = json_encode($l);
        // tickets expire unless a poll refreshed them (H7)
        $l['waiting'] = array_values(array_filter($l['waiting'], fn($t) => is_array($t) && (int) ($t['seen'] ?? 0) >= $now - TG_LEASE_TICKET_TTL
            && tg_lease_scopes_in($t['scopes'] ?? []) !== null));
        $save = function () use (&$l, $before) { if (json_encode($l) !== $before) tg_lease_save($l); };
        if ($op === 'status') {
            $save();
            $k = include __DIR__ . '/../keys.php';
            $sc = []; $first = null;
            foreach (TG_LEASE_SCOPES as $s) {
                $e = $l['scopes'][$s] ?? null; $live = tg_lease_live($e, $now);
                $sc[$s] = ['held' => $live, 'run' => $live ? $e['run'] : null, 'exp' => $live ? (int) $e['exp'] : null];
                if ($live && (!$first || $s === 'tg')) $first = $e;
            }
            return [200, ['ok' => true, 'held' => (bool) $first, 'run' => $first['run'] ?? null, 'exp' => isset($first['exp']) ? (int) $first['exp'] : null,
                'scopes' => $sc, 'waiting' => count($l['waiting']),
                'read_key_holds_chain' => ($k['read'] ?? '') !== '' && ($k['read'] ?? '') === ($k['chain'] ?? '')]];
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{6,80}$/', $run)) return [400, ['error' => 'bad run id']];
        if ($op === 'acquire') {
            $want = tg_lease_scopes_in(array_key_exists('scopes', $in) ? $in['scopes'] : null);
            if ($want === null) return [400, ['error' => 'bad scopes']];
            $queue = !empty($in['queue']);
            $mine = [];
            foreach (TG_LEASE_SCOPES as $s) { $e = $l['scopes'][$s] ?? null; if (tg_lease_live($e, $now) && $e['run'] === $run) $mine[$s] = $e; }
            if ($mine) {
                // H3: a run never escalates while holding; a subset is answered with its current token (children keep theirs)
                if (array_diff($want, array_keys($mine))) {
                    if ($queue) tg_lease_ticket($l, $run, $want, $now);
                    $save(); return [409, ['error' => 'no escalation', 'run' => $run, 'exp' => (int) reset($mine)['exp']]];
                }
                $e = reset($mine); $save();
                return [200, ['ok' => true, 'token' => (int) $e['token'], 'exp' => (int) $e['exp'], 'scopes' => array_keys($mine)]];
            }
            foreach ($want as $s) {
                $e = $l['scopes'][$s] ?? null;
                if (tg_lease_live($e, $now)) {
                    if ($queue) tg_lease_ticket($l, $run, $want, $now);
                    $save(); return [409, ['error' => 'held', 'run' => $e['run'], 'exp' => (int) $e['exp'], 'scope' => $s]];
                }
            }
            // H7: an older live ticket of another run that overlaps blocks this acquire (a run's own ticket never blocks it)
            //    order = position in the list (append-only), so two tickets filed in the same second keep their arrival order
            $myPos = PHP_INT_MAX;
            foreach ($l['waiting'] as $i => $t) if ($t['run'] === $run) $myPos = $i;
            foreach ($l['waiting'] as $i => $t) {
                if ($t['run'] === $run || !array_intersect($want, $t['scopes'])) continue;
                if ($i < $myPos) {
                    if ($queue) tg_lease_ticket($l, $run, $want, $now);
                    $save(); return [409, ['error' => 'queued', 'run' => $t['run'], 'exp' => null]];
                }
            }
            $l['seq'] = (int) $l['seq'] + 1; $tok = $l['seq'];
            foreach ($want as $s) $l['scopes'][$s] = ['run' => $run, 'token' => $tok, 'exp' => $now + $ttl, 'since' => $now];
            $l['waiting'] = array_values(array_filter($l['waiting'], fn($t) => $t['run'] !== $run));
            tg_lease_save($l);
            return [200, ['ok' => true, 'token' => $tok, 'exp' => $now + $ttl, 'scopes' => $want]];
        }
        // H4: renew/release act on every scope this run+token holds, all-or-nothing
        $tok = (int) ($in['token'] ?? -1); $owned = [];
        foreach (TG_LEASE_SCOPES as $s) { $e = $l['scopes'][$s] ?? null; if (is_array($e) && ($e['run'] ?? '') === $run && (int) ($e['token'] ?? -2) === $tok) $owned[] = $s; }
        $deny = function () use (&$l, $now, $save) {
            $f = null; foreach (['tg', 'drive'] as $s) if (!$f && tg_lease_live($l['scopes'][$s] ?? null, $now)) $f = $l['scopes'][$s];
            $save(); return [409, ['error' => 'not holder', 'run' => $f['run'] ?? null, 'exp' => isset($f['exp']) ? (int) $f['exp'] : null]];
        };
        if (!$owned) return $deny();
        if ($op === 'renew') {
            foreach ($owned as $s) if (!tg_lease_live($l['scopes'][$s], $now)) return $deny();
            foreach ($owned as $s) $l['scopes'][$s]['exp'] = $now + $ttl;
            tg_lease_save($l); return [200, ['ok' => true, 'token' => $tok, 'exp' => $now + $ttl, 'scopes' => $owned]];
        }
        if ($op === 'release') {
            foreach ($owned as $s) $l['scopes'][$s]['exp'] = 0;
            tg_lease_save($l); return [200, ['ok' => true, 'scopes' => $owned]];
        }
        $save(); return [400, ['error' => 'bad op']];
    } finally { flock($fh, LOCK_UN); fclose($fh); }
}
/** Session heartbeat: start | bundle | stage | delivered | end, for a night (Tehran date of the 03:00 run).
 *  stage carries 'ready=<n> pending2=<m> total=<t>': bundles ready but not delivered / still owed by step 2 — both the chain's debt. */
function tg_chain_beat(array $in): array {
    $ev = (string) ($in['event'] ?? ''); $night = (string) ($in['night'] ?? '');
    if (!in_array($ev, ['start', 'bundle', 'stage', 'delivered', 'end', 'off'], true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $night)) return [400, ['error' => 'bad beat']];
    $f = tg_var('chain-night.json'); $r = tg_read_json($f) ?? [];
    $r[$night][$ev] = time(); $r[$night]['last'] = time();
    if ($ev === 'stage') {
        if (!preg_match('/^ready=(\d{1,3}) pending2=(\d{1,3}) total=(\d{1,3})$/', (string) ($in['note'] ?? ''), $m)) return [400, ['error' => 'bad stage']];
        $r[$night]['stage_ready'] = (int) $m[1]; $r[$night]['stage_pending2'] = (int) $m[2]; $r[$night]['stage_total'] = (int) $m[3];
    } elseif (isset($in['note'])) $r[$night]['note'] = mb_substr((string) $in['note'], 0, 200);
    $r = array_slice($r, -14, null, true);
    tg_write_json($f, $r);
    return [200, ['ok' => true]];
}
/** Dead-man switch (ک16), from tick.php before any library: no "delivered" by 05:00 / 16:00 Tehran ⇒ Bot API alert. */
function tg_chain_watchdog(): void {
    if (!is_file(tg_var('chain-armed'))) return;
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $hm = (int) $now->format('H') * 60 + (int) $now->format('i');
    $slot = ($hm >= 300 && $hm < 330) ? 'morning' : (($hm >= 960 && $hm < 990) ? 'afternoon' : null);
    if (!$slot) return;
    $night = $now->format('Y-m-d');
    $r = tg_read_json(tg_var('chain-night.json')) ?? [];
    if (!empty($r[$night]['delivered']) || !empty($r[$night]['off']) || !empty($r[$night]['alert_' . $slot])) return;
    $s = tg_chain_secrets() + tg_secrets(); $tok = (string) ($s['TELEGRAM_BOT_TOKEN'] ?? ''); $chat = (string) ($s['TELEGRAM_POOL_CHAT_ID'] ?? '');
    $fa = fn($n) => strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    $rd = $r[$night]['stage_ready'] ?? null; $p2 = $r[$night]['stage_pending2'] ?? null;
    $icon = '⚠️';
    if (empty($r[$night]['start'])) $state = 'هیچ اجرایی شروع نشد';
    elseif ($rd !== null && ($rd + $p2) > 0) {
        // both counts are the chain's own debt (the owner's step 3 comes after delivery and never blocks it)
        $parts = [];
        if ($p2 > 0) $parts[] = 'هنوز در گامِ ۲: ' . $fa($p2) . ' بسته';
        if ($rd > 0) $parts[] = 'آماده ولی تحویل‌نشده: ' . $fa($rd) . ' بسته';
        $state = 'شروع شد ولی به «تحویل» نرسید — ' . implode(' · ', $parts);
    }
    else $state = 'شروع شد ولی به «تحویل» نرسید';
    $text = "$icon زنجیرهٔ چهارگام — شبِ $night : $state (نگهبانِ هاست، " . ($slot === 'morning' ? '۰۵:۰۰' : '۱۶:۰۰') . ' تهران).';
    $sent = false;
    if ($tok === '' || $chat === '') {
        // no bot secrets on the host: queue an internal job that posts from the host's own session to the first
        // allowlisted control/archive channel (no door role can submit chain_alert)
        $id = tg_id();
        tg_status($id, ['id' => $id, 'job' => 'chain_alert', 'state' => 'queued', 'created_at' => time(), 'role' => 'internal']);
        tg_write_json(tg_dir(tg_var('queue')) . '/' . time() . '-chain_alert-' . $id . '.json', ['id' => $id, 'job' => 'chain_alert', 'args' => ['text' => $text], 'role' => 'internal', 'attempt' => 0, 'not_before' => 0]);
        $sent = 'queued';
    } else {
        $ch = curl_init('https://api.telegram.org/bot' . $tok . '/sendMessage');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => ['chat_id' => $chat, 'text' => $text], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $sent = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200; curl_close($ch);
    }
    $r[$night]['alert_' . $slot] = time(); $r[$night]['alert_sent_' . $slot] = $sent;
    tg_write_json(tg_var('chain-night.json'), $r);
    tg_log('chain', "watchdog $slot night=$night sent=" . ($sent ? 1 : 0));
}

/** Internal (no door role): post a watchdog alert from the host session to the first allowlisted control/archive channel. */
function job_chain_alert(array $a, callable $hb, string $role = 'read'): array {
    if ($role !== 'internal') throw new RuntimeException('internal job');
    $target = null;
    foreach (['control', 'archive'] as $k) { foreach (tg_chain_chats()['chats'] as $id => $m) { if ($m['kind'] === $k) { $target = (int) $id; break 2; } } }
    if (!$target) throw new RuntimeException('no control/archive chat to alert');
    return tg_mp_with(tg_session_dir(), function ($api) use ($a, $target) {
        $api->messages->sendMessage(peer: $target, message: mb_substr((string) $a['text'], 0, 1000));
        return ['sent_to' => $target];
    });
}

// ---- secrets held by the host for the chain (ک25): one-time intake, Drive token vending, Bot API relay ---------
const TG_CHAIN_SECRET_KEYS = ['TELEGRAM_BOT_TOKEN', 'TELEGRAM_POOL_CHAT_ID', 'TG_ARCHIVE_CHAT_ID', 'ROUTINE_FIRE_URL', 'ROUTINE_FIRE_TOKEN', 'ROUTINE_FIRE_BETA'];
/** Handed-over values (var/chain-secrets.json) first; any key the owner put in secrets.php by hand fills the gaps (ک25, option 3). */
function tg_chain_secrets(): array {
    $s = tg_read_json(tg_var('chain-secrets.json')) ?? [];
    foreach (TG_CHAIN_SECRET_KEYS as $k) { if (empty($s[$k]) && !empty(tg_secrets()[$k])) $s[$k] = (string) tg_secrets()[$k]; }
    return $s;
}
/** Admin op: a single-use intake token (10 min) and a one-time RSA key; the private half stays in var/ and dies with the token. */
function tg_chain_intake_token(): array {
    $t = bin2hex(random_bytes(24));
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($k, $priv);
    $pub = openssl_pkey_get_details($k)['key'];
    $f = tg_var('chain-intake.json');
    tg_write_json($f, ['sha' => hash('sha256', $t), 'exp' => time() + 600, 'priv' => $priv]); @chmod($f, 0600);
    return ['intake_token' => $t, 'expires_in_s' => 600, 'public_key_b64' => base64_encode($pub)];
}
/** Door intake (no key; the single-use token is the credential). The values arrive sealed to the one-time key by the
 *  handover workflow (RSA-OAEP over an AES-256-CBC key+iv), so whoever relays the blob never sees them. Never echoed. */
function tg_chain_intake(string $token, array $in): array {
    $f = tg_var('chain-intake.json'); $t = tg_read_json($f);
    if (is_file($f)) unlink($f); // single use, whatever happens next — the private key goes with it
    if (!$t || $t['exp'] < time() || !hash_equals($t['sha'], hash('sha256', $token))) return [403, ['error' => 'intake token invalid or used']];
    $sealed = base64_decode((string) ($in['sealed'] ?? ''), true); $data = base64_decode((string) ($in['data'] ?? ''), true);
    if (!$sealed || !$data || !openssl_private_decrypt($sealed, $kiv, (string) $t['priv'], OPENSSL_PKCS1_OAEP_PADDING) || strlen($kiv) !== 96 || !ctype_xdigit($kiv))
        return [400, ['error' => 'sealed key unreadable']];
    $plain = openssl_decrypt($data, 'aes-256-cbc', hex2bin(substr($kiv, 0, 64)), OPENSSL_RAW_DATA, hex2bin(substr($kiv, 64, 32)));
    $vals = is_string($plain) ? json_decode($plain, true) : null;
    if (!is_array($vals)) return [400, ['error' => 'sealed data unreadable']];
    $cur = tg_read_json(tg_var('chain-secrets.json')) ?? []; $got = [];
    foreach (TG_CHAIN_SECRET_KEYS as $k) { if (isset($vals[$k]) && is_string($vals[$k]) && $vals[$k] !== '') { $cur[$k] = $vals[$k]; $got[] = $k; } }
    $p = tg_var('chain-secrets.json'); tg_write_json($p, $cur); @chmod($p, 0600);
    tg_log('chain', 'intake keys=' . implode(',', $got));
    return [200, ['ok' => true, 'stored' => $got]];
}
function tg_tehran_minutes(): int { $n = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')); return (int) $n->format('H') * 60 + (int) $n->format('i'); }
/** Bot API call with the host-held token; chat ids must be the pool/archive ids or a chain chat (ک25-c). */
function tg_bot_call(string $method, array $params, array $files = []): array {
    $s = tg_chain_secrets(); $tok = (string) ($s['TELEGRAM_BOT_TOKEN'] ?? '');
    if ($tok === '') return ['ok' => false, 'description' => 'no bot token on host'];
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/' . $method);
    $post = $params;
    foreach ($files as $field => $path) $post[$field] = new CURLFile($path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $body = curl_exec($ch); curl_close($ch);
    $r = is_string($body) ? json_decode($body, true) : null;
    return is_array($r) ? $r : ['ok' => false, 'description' => 'bot api unreachable'];
}
function tg_bot_chat_allowed($chat): bool {
    $s = tg_chain_secrets(); $c = (string) $chat;
    if ($c !== '' && ($c === (string) ($s['TELEGRAM_POOL_CHAT_ID'] ?? '') || $c === (string) ($s['TG_ARCHIVE_CHAT_ID'] ?? ''))) return true;
    return isset(tg_chain_chats()['chats'][$c]);
}
/** Door action `bot` (chain/admin): allowlisted methods and chats, rate-capped; files arrive as upload tokens. */
function tg_chain_bot(array $in): array {
    $method = (string) ($in['method'] ?? '');
    if (!in_array($method, ['sendMessage', 'sendPhoto', 'sendDocument', 'editMessageText', 'deleteMessage', 'pinChatMessage', 'unpinChatMessage', 'getMe'], true)) return [403, ['error' => 'method not allowed']];
    $params = is_array($in['params'] ?? null) ? $in['params'] : [];
    if ($method !== 'getMe' && !tg_bot_chat_allowed($params['chat_id'] ?? '')) return [403, ['error' => 'chat not allowed']];
    foreach ($params as $k => $v) { if (is_array($v)) $params[$k] = json_encode($v, JSON_UNESCAPED_UNICODE); } // reply_markup etc.
    try { tg_rate('bot_hour'); } catch (Throwable $e) { return [429, ['error' => $e->getMessage()]]; }
    $files = [];
    foreach ((array) ($in['files'] ?? []) as $field => $tok) {
        if (!in_array($field, ['photo', 'document'], true)) return [400, ['error' => 'bad file field']];
        try { $files[$field] = tg_upload_path((string) $tok); } catch (Throwable $e) { return [400, ['error' => $e->getMessage()]]; }
    }
    $r = tg_bot_call($method, $params, $files);
    foreach ($files as $p) @unlink($p);
    return [200, $r];
}
/** Door action `drive_token` (ک25-b): the current chain-lease holder, inside routine windows (admin anytime), ≤12 a day; every mint is announced. */
function tg_chain_drive_token(array $in, array $roles): array {
    $admin = in_array('admin', $roles, true);
    if (!$admin) {
        try { tg_chain_lease_check((string) ($in['run'] ?? ''), (int) ($in['lease'] ?? 0), 'drive'); } catch (Throwable $e) { return [409, ['error' => 'lease required']]; }
        $m = tg_tehran_minutes();
        $win = ($m >= 165 && $m < 390) || ($m >= 465 && $m < 600) || ($m >= 765 && $m < 900); // 02:45-06:30, 07:45-10:00, 12:45-15:00
        if (!$win) return [403, ['error' => 'outside chain windows']];
    }
    try { tg_rate('drive_mint_day'); } catch (Throwable $e) { return [429, ['error' => 'daily drive token cap reached — minting locked until tomorrow']]; }
    try { [$tok, $exp] = hohe_backup_drive(TG_BASE, true); } catch (Throwable $e) { return [503, ['error' => 'no drive credentials on host']]; }
    $r = ['access_token' => $tok, 'expires_in' => $exp - time()];
    $n = count((tg_read_json(tg_var('chain-rate.json')) ?? [])['drive_mint_day'] ?? []);
    tg_log('chain', 'drive token minted #' . $n . ($admin ? ' (admin)' : ''));
    $pool = (string) (tg_chain_secrets()['TELEGRAM_POOL_CHAT_ID'] ?? '');
    if ($pool !== '') tg_bot_call('sendMessage', ['chat_id' => $pool, 'text' => "🔑 توکنِ یک‌ساعتهٔ درایو برای زنجیره صادر شد (شمارهٔ $n امروز از ۱۲)" . ($admin ? ' — با کلیدِ مدیر' : '') . '.']);
    return [200, ['ok' => true, 'access_token' => $r['access_token'], 'expires_in' => (int) ($r['expires_in'] ?? 3600), 'mint' => $n]];
}

// ---- the pull button (ک23): the owner's own tap in Telegram fires the step routine — no phone key, no Actions --------
/** Poll the bot once a minute; `/pull` (DM) or the pinned inline button (callback «pull») from the owner fires the routine. */
function tg_chain_button_poll(): void {
    $s = tg_chain_secrets();
    if (empty($s['TELEGRAM_BOT_TOKEN'])) return;   // deploy approval is in-session only (phase9); this poll handles the pull button
    $canFire = !empty($s['ROUTINE_FIRE_URL']) && !empty($s['ROUTINE_FIRE_TOKEN']);
    $owner = (int) ((tg_read_json(tg_var('chain-owner.json')) ?? [])['id'] ?? 0);
    if (!$owner) return;
    $f = tg_var('chain-button.json');
    $st = (tg_read_json($f) ?? []) + ['offset' => 0, 'last_fire' => 0, 'last_poll' => 0];
    if (time() - (int) $st['last_poll'] < 50) return;
    $st['last_poll'] = time();
    $r = tg_bot_call('getUpdates', ['offset' => (int) $st['offset'], 'timeout' => 0, 'allowed_updates' => json_encode(['message', 'callback_query'])]);
    if (empty($r['ok']) && (int) ($r['error_code'] ?? 0) === 409 && str_contains(strtolower((string) ($r['description'] ?? '')), 'webhook')) {
        tg_bot_call('deleteWebhook', ['drop_pending_updates' => false]);
        $r = tg_bot_call('getUpdates', ['offset' => (int) $st['offset'], 'timeout' => 0, 'allowed_updates' => json_encode(['message', 'callback_query'])]);
    }
    // diagnostics (status.php): did the poll hear Telegram at all? (a webhook on the bot makes getUpdates fail with 409)
    $bp = tg_read_json(tg_var('bot-poll.json')) ?? [];
    $ncb = count(array_filter($r['result'] ?? [], fn($u) => isset($u['callback_query'])));
    tg_write_json(tg_var('bot-poll.json'), ['at' => time(), 'ok' => !empty($r['ok']), 'code' => (int) ($r['error_code'] ?? 0),
        'why' => mb_substr((string) ($r['description'] ?? ''), 0, 60), 'last_cb_at' => $ncb ? time() : (int) ($bp['last_cb_at'] ?? 0)]);
    foreach ($r['result'] ?? [] as $u) {
        $st['offset'] = (int) $u['update_id'] + 1;
        $cb = $u['callback_query'] ?? null;
        $from = (int) ($u['message']['from']['id'] ?? $cb['from']['id'] ?? 0);
        $chat = $u['message']['chat']['id'] ?? $cb['message']['chat']['id'] ?? null;
        $text = mb_strtolower(trim((string) ($u['message']['text'] ?? $cb['data'] ?? '')));
        if ($from !== $owner || !in_array($text, ['/pull', 'pull', 'بکش'], true) || !$canFire) continue; // anyone else: silence
        if (!is_file(tg_var('chain-armed'))) $say = '⏸ زنجیره خاموش است — دکمه کاری نکرد.';
        elseif (time() - (int) $st['last_fire'] < 1800) $say = '⏳ کمتر از ۳۰ دقیقه از شلیکِ قبلی گذشته؛ همان اجرا در راه است.';
        else {
            $ch = curl_init((string) $s['ROUTINE_FIRE_URL']);
            $hdr = ['Authorization: Bearer ' . $s['ROUTINE_FIRE_TOKEN'], 'Content-Type: application/json', 'anthropic-version: 2023-06-01'];
            $beta = (string) ($s['ROUTINE_FIRE_BETA'] ?? 'experimental-cc-routine'); if ($beta !== '') $hdr[] = 'anthropic-beta: ' . $beta;
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_POSTFIELDS => json_encode(['text' => "mode=pull\nquery=Instant Saver\nدکمهٔ کشیدن — رانبوک: Memory-Routine-Runbook/pool-step3.md (بخشِ «حالتِ کشیدن»)"], JSON_UNESCAPED_UNICODE)]);
            curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($code >= 200 && $code < 300) { $st['last_fire'] = time(); $say = '▶️ شروع شد — کشیدنِ تازه‌ترین بستهٔ «Instant Saver».'; }
            else $say = '⚠️ شلیکِ روتین نشد (HTTP ' . $code . ').';
            tg_log('chain', 'button fire http=' . $code);
        }
        if ($cb) tg_bot_call('answerCallbackQuery', ['callback_query_id' => (string) $cb['id'], 'text' => mb_substr($say, 0, 190)]);
        elseif ($chat !== null) tg_bot_call('sendMessage', ['chat_id' => (string) $chat, 'text' => $say]); // a DM gets a reply; a channel tap only the toast
    }
    tg_write_json($f, $st);
}
