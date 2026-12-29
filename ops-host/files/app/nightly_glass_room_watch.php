<?php
declare(strict_types=1);
// nightly_glass_room_watch.php — Zero-Actions Germany-host bidirectional sync bridge between
// `Agent-Project-Backup` (nightly-pool) and `ChatGPT-Agent-Backup/nightly-trainer-workspace/` (Codex Glass Room).
//
// Security & architectural invariants (glass-room-architect):
//   - Zero secrets copied into ChatGPT-Agent-Backup (strips drive_id / web_view_link / tokens from inbox meta).
//   - Strict allowlist on return path: only b<digits> keys, only the 4 validated JSON outputs + ready/done markers.
//   - Dual-bridge safe via ops_routing_standby_check() + non-blocking flock + idempotent state file.
//   - Zero GitHub Actions minutes consumed (uses GitHub Git Data API directly from Germany ops-host).

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/stranded.php';   // ops_gh(), ops_github_token()
require_once __DIR__ . '/routing.php';    // ops_routing_standby_check()

const NIGHTLY_GLASS_POLL_MIN_S = 60;
const NIGHTLY_GLASS_REQUIRED_FILES = ['onscreen-text.json', 'topic-and-flow.json', 'fusion.json', 'classification.json'];
const NIGHTLY_GLASS_TOPIC_FIELDS = ['key', 'paragraph_problem', 'paragraph_proposal', 'problem', 'solution', 'today_without_it', 'ladder', 'output_kind', 'tool', 'confidence', 'unknowns'];
const NIGHTLY_GLASS_ALLOWED_ROOTS = ['infra', 'visual', 'text', 'engineering', 'market', 'expertise'];

function nightly_glass_valid_key(string $k): bool {
    return (bool) preg_match('/^b[0-9]{1,8}$/', $k);
}

function nightly_glass_valid_date(string $d): bool {
    return (bool) preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $d);
}

function nightly_glass_valid_done_name(string $name): bool {
    return (bool) preg_match('/^nightly-pool-[0-9]{8}-(?:0307|0807|1307|manual)\.done\.json$/', $name);
}

/** Build a secret-free metadata view of status.json for ChatGPT-Agent-Backup/nightly-trainer-workspace/inbox/. */
function nightly_glass_sanitize_status(array $status, string $key): array {
    return [
        'key' => $key,
        'source' => (string) ($status['source'] ?? 'telegram'),
        'media_kind' => (string) ($status['media_kind'] ?? 'unknown'),
        'media_count' => (int) ($status['media_count'] ?? 0),
        'title' => (string) ($status['title'] ?? ''),
        'caption' => (string) ($status['caption'] ?? ''),
        'pulled_utc' => (string) ($status['pulled_utc'] ?? ''),
        'enriched_utc' => (string) ($status['enriched_utc'] ?? ''),
    ];
}

/** Validate the 4 bundle output files produced by Codex before writing them to Agent-Project-Backup. */
function nightly_glass_validate_outputs(string $key, array $files): array {
    $errs = [];
    if (!nightly_glass_valid_key($key)) {
        return ["invalid key: {$key}"];
    }
    foreach (NIGHTLY_GLASS_REQUIRED_FILES as $fname) {
        if (!isset($files[$fname]) || !is_string($files[$fname]) || trim($files[$fname]) === '') {
            $errs[] = "missing {$fname}";
        }
    }
    if ($errs) return $errs;

    $onscreen = json_decode($files['onscreen-text.json'], true);
    if (!is_array($onscreen)) $errs[] = 'onscreen-text.json must be JSON array';

    $tf = json_decode($files['topic-and-flow.json'], true);
    if (!is_array($tf)) {
        $errs[] = 'topic-and-flow.json must be JSON object';
    } else {
        foreach (NIGHTLY_GLASS_TOPIC_FIELDS as $f) {
            if (!array_key_exists($f, $tf)) $errs[] = "topic-and-flow.json missing {$f}";
        }
    }

    $fu = json_decode($files['fusion.json'], true);
    if (!is_array($fu) || !isset($fu['timeline']) || !is_array($fu['timeline']) || count($fu['timeline']) > 15) {
        $errs[] = 'fusion.json must have timeline array (<=15)';
    }

    $cl = json_decode($files['classification.json'], true);
    if (!is_array($cl)) {
        $errs[] = 'classification.json must be JSON object';
    } else {
        $root = (string) ($cl['root'] ?? '');
        $sub = (string) ($cl['sub'] ?? '');
        $plain = trim((string) ($cl['plain'] ?? ''));
        if (!in_array($root, NIGHTLY_GLASS_ALLOWED_ROOTS, true)) $errs[] = "invalid classification root: {$root}";
        if ($sub === '') $errs[] = 'empty classification sub';
        if ($plain === '') $errs[] = 'empty classification plain';
    }
    return $errs;
}

/** Read raw file from a GitHub repo at a given ref (default main). */
function nightly_glass_gh_raw(string $owner, string $repo, string $path, string $ref = 'main', ?callable $ghFn = null): ?string {
    $call = $ghFn ?? 'ops_gh';
    $encRef = rawurlencode($ref);
    [$c, $raw] = $call('GET', "/repos/{$owner}/{$repo}/contents/{$path}?ref={$encRef}", null, 'application/vnd.github.raw');
    return ($c === 200 && is_string($raw)) ? $raw : null;
}

/** Atomic multi-file commit to any GitHub repo main branch via Git Data API (with retry). */
function nightly_glass_gh_commit(string $owner, string $repo, array $changes, string $message, ?callable $ghFn = null): array {
    $call = $ghFn ?? 'ops_gh';
    $base = "/repos/{$owner}/{$repo}/git/";
    for ($try = 0; $try < 4; $try++) {
        [$c, $ref] = $call('GET', $base . 'ref/heads/main');
        if ($c !== 200 || !is_array($ref)) return [false, "ref http={$c}"];
        $head = (string) ($ref['object']['sha'] ?? '');
        [$c, $cm] = $call('GET', $base . 'commits/' . $head);
        if ($c !== 200 || !is_array($cm)) return [false, "commit http={$c}"];
        $items = [];
        foreach ($changes as $path => $content) {
            [$cb, $b] = $call('POST', $base . 'blobs', ['content' => base64_encode($content), 'encoding' => 'base64']);
            if ($cb !== 201 || empty($b['sha'])) return [false, "blob {$path} http={$cb}"];
            $items[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $b['sha']];
        }
        [$ct, $t] = $call('POST', $base . 'trees', ['base_tree' => $cm['tree']['sha'], 'tree' => $items]);
        if ($ct !== 201 || empty($t['sha'])) return [false, "tree http={$ct}"];
        [$cc, $nc] = $call('POST', $base . 'commits', ['message' => $message, 'tree' => $t['sha'], 'parents' => [$head]]);
        if ($cc !== 201 || empty($nc['sha'])) return [false, "create-commit http={$cc}"];
        [$cu, ] = $call('PATCH', $base . 'refs/heads/main', ['sha' => $nc['sha'], 'force' => false]);
        if ($cu === 200) return [true, (string) $nc['sha']];
        usleep(300000);
    }
    return [false, 'ref_update_conflict'];
}

function nightly_glass_owner(): string {
    if (defined('OPS_GITHUB_OWNER') && OPS_GITHUB_OWNER !== '') return OPS_GITHUB_OWNER;
    if (defined('OPS_PRIVATE_REPO') && str_contains(OPS_PRIVATE_REPO, '/')) {
        return explode('/', OPS_PRIVATE_REPO, 2)[0];
    }
    return 'lili2001mua-cmd';
}

/** Forward sync: push open nightly-pool keys from Agent-Project-Backup -> ChatGPT-Agent-Backup/inbox/<date>/. */
function nightly_glass_sync_inbox(string $owner, array &$state, ?callable $ghFn = null): array {
    $call = $ghFn ?? 'ops_gh';
    $mainRepo = 'Agent-Project-Backup';
    $glassRepo = 'ChatGPT-Agent-Backup';

    [$c, $list] = $call('GET', "/repos/{$owner}/{$mainRepo}/contents/Memory-Workflow/nightly-pool/runs?ref=main");
    if ($c !== 200 || !is_array($list)) {
        return ['synced' => 0, 'date' => null, 'note' => "runs_list_http_{$c}"];
    }
    $dates = [];
    foreach ($list as $row) {
        $n = (string) ($row['name'] ?? '');
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})\.json$/', $n, $m)) {
            $dates[] = $m[1];
        }
    }
    if (!$dates) return ['synced' => 0, 'date' => null, 'note' => 'no_runs'];
    sort($dates);
    $latest = end($dates);

    $rawRun = nightly_glass_gh_raw($owner, $mainRepo, "Memory-Workflow/nightly-pool/runs/{$latest}.json", 'main', $call);
    $run = is_string($rawRun) ? json_decode($rawRun, true) : null;
    if (!is_array($run)) return ['synced' => 0, 'date' => $latest, 'note' => 'bad_run_json'];
    if (!empty($run['delivered_utc'])) {
        return ['synced' => 0, 'date' => $latest, 'note' => 'night_already_delivered'];
    }

    $keys = array_values(array_filter($run['keys'] ?? [], fn($k) => is_string($k) && nightly_glass_valid_key($k)));
    $done = array_flip(array_filter($run['done'] ?? [], 'is_string'));
    $failed = is_array($run['failed'] ?? null) ? $run['failed'] : [];
    $sentMap = is_array($state['sent_inbox'][$latest] ?? null) ? $state['sent_inbox'][$latest] : [];

    $changes = [];
    $newKeys = [];
    foreach ($keys as $k) {
        if (isset($done[$k]) || isset($failed[$k]) || isset($sentMap[$k])) continue;
        $stRaw = nightly_glass_gh_raw($owner, $mainRepo, "Memory-Workflow/intake-pool/state/telegram/{$k}/status.json", 'main', $call);
        if (!is_string($stRaw)) continue; // not pulled yet
        $st = json_decode($stRaw, true);
        if (!is_array($st)) continue;

        $prefix = "nightly-trainer-workspace/inbox/{$latest}/{$k}";
        $changes["{$prefix}/meta.json"] = json_encode(nightly_glass_sanitize_status($st, $k), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        $trRaw = nightly_glass_gh_raw($owner, $mainRepo, "Memory-Workflow/intake-pool/state/telegram/{$k}/transcript.json", 'main', $call);
        if (is_string($trRaw)) {
            $changes["{$prefix}/transcript.json"] = $trRaw;
        }
        $osRaw = nightly_glass_gh_raw($owner, $mainRepo, "Memory-Workflow/intake-pool/state/telegram/{$k}/onscreen-text.json", 'main', $call);
        if (is_string($osRaw)) {
            $changes["{$prefix}/onscreen-text-candidate.json"] = $osRaw;
        }
        $newKeys[] = $k;
    }

    if (!$newKeys) {
        return ['synced' => 0, 'date' => $latest, 'note' => 'no_new_pending_keys'];
    }

    $allSent = array_values(array_unique(array_merge(array_keys($sentMap), $newKeys)));
    $manifest = [
        'date' => $latest,
        'jalali' => (string) ($run['jalali'] ?? ''),
        'keys' => $allSent,
        'synced_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'bridge' => 'ops-host:nightly_glass_room_watch',
    ];
    $changes["nightly-trainer-workspace/inbox/{$latest}/manifest.json"] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    $msg = "پلِ اتاقکِ شیشه‌ای: ارسالِ " . count($newKeys) . " بستهٔ شبِ {$latest} به inbox\n\nEmployee-Type: codex\nWriter: tools-skill-tester · codex-cli\nVia: api";
    [$ok, $shaOrErr] = nightly_glass_gh_commit($owner, $glassRepo, $changes, $msg, $call);
    if (!$ok) {
        return ['synced' => 0, 'date' => $latest, 'note' => "commit_err:{$shaOrErr}"];
    }
    foreach ($newKeys as $k) {
        $state['sent_inbox'][$latest][$k] = gmdate('Y-m-d\TH:i:s\Z');
    }
    return ['synced' => count($newKeys), 'date' => $latest, 'commit' => $shaOrErr, 'note' => 'ok'];
}

/** Return sync: pull validated outbox outputs from ChatGPT-Agent-Backup (codex/nightly-pool-* branches) -> Agent-Project-Backup. */
function nightly_glass_sync_outbox(string $owner, array &$state, ?callable $ghFn = null): array {
    $call = $ghFn ?? 'ops_gh';
    $mainRepo = 'Agent-Project-Backup';
    $glassRepo = 'ChatGPT-Agent-Backup';

    [$c, $refs] = $call('GET', "/repos/{$owner}/{$glassRepo}/git/matching-refs/heads/codex/nightly-pool-");
    if ($c !== 200 || !is_array($refs)) {
        return ['returned' => 0, 'note' => "refs_http_{$c}"];
    }

    $seenShas = is_array($state['returned_branch_shas'] ?? null) ? $state['returned_branch_shas'] : [];
    $returnedCount = 0;
    $notes = [];

    foreach ($refs as $r) {
        $refName = (string) ($r['ref'] ?? '');
        $sha = (string) ($r['object']['sha'] ?? '');
        if (!preg_match('#^refs/heads/(codex/nightly-pool-([0-9]{4}-[0-9]{2}-[0-9]{2}))$#', $refName, $m)) continue;
        $branch = $m[1];
        $date = $m[2];
        if (($seenShas[$branch] ?? '') === $sha) continue;

        $changesMain = [];
        $readyRaw = nightly_glass_gh_raw($owner, $glassRepo, "nightly-trainer-workspace/outbox/{$date}/ready.json", $branch, $call);
        if (is_string($readyRaw)) {
            $ready = json_decode($readyRaw, true);
            $items = is_array($ready['keys'] ?? null) ? $ready['keys'] : (is_array($ready) ? $ready : []);
            foreach ($items as $row) {
                if (!is_array($row)) continue;
                $k = (string) ($row['key'] ?? '');
                if (!nightly_glass_valid_key($k)) continue;
                $okFlag = !empty($row['ok']);
                if ($okFlag) {
                    $bundleFiles = [];
                    foreach (NIGHTLY_GLASS_REQUIRED_FILES as $fname) {
                        $fraw = nightly_glass_gh_raw($owner, $glassRepo, "nightly-trainer-workspace/outbox/{$date}/{$k}/{$fname}", $branch, $call);
                        if (is_string($fraw)) $bundleFiles[$fname] = $fraw;
                    }
                    $verrs = nightly_glass_validate_outputs($k, $bundleFiles);
                    if ($verrs) {
                        $notes[] = "{$k}:invalid(" . implode(';', $verrs) . ")";
                        continue;
                    }
                    foreach ($bundleFiles as $fname => $fraw) {
                        $changesMain["Memory-Workflow/intake-pool/state/telegram/{$k}/{$fname}"] = $fraw;
                    }
                    $changesMain["Memory-Workflow/nightly-pool/ready/{$date}/{$k}.json"] = json_encode(['key' => $k, 'ok' => true, 'via' => 'codex-glass-room'], JSON_UNESCAPED_UNICODE) . "\n";
                } else {
                    $changesMain["Memory-Workflow/nightly-pool/ready/{$date}/{$k}.json"] = json_encode([
                        'key' => $k,
                        'ok' => false,
                        'reason' => (string) ($row['reason'] ?? 'ناتمام در اتاقک شیشه‌ای'),
                        'via' => 'codex-glass-room',
                    ], JSON_UNESCAPED_UNICODE) . "\n";
                }
            }
        }

        // Also mirror valid done markers from outbox/runs/
        [$cr, $runFiles] = $call('GET', "/repos/{$owner}/{$glassRepo}/contents/nightly-trainer-workspace/outbox/runs?ref=" . rawurlencode($branch));
        if ($cr === 200 && is_array($runFiles)) {
            foreach ($runFiles as $rf) {
                $rname = (string) ($rf['name'] ?? '');
                if (!nightly_glass_valid_done_name($rname)) continue;
                $doneRaw = nightly_glass_gh_raw($owner, $glassRepo, "nightly-trainer-workspace/outbox/runs/{$rname}", $branch, $call);
                if (is_string($doneRaw) && is_array(json_decode($doneRaw, true))) {
                    $changesMain["Memory-Workflow/nightly-pool/runs/{$rname}"] = $doneRaw;
                }
            }
        }

        if ($changesMain) {
            $msg = "پلِ اتاقکِ شیشه‌ای: بازگشتِ خروجیِ کدکس برای شبِ {$date}\n\nEmployee-Type: codex\nWriter: tools-skill-tester · codex-cli\nVia: api";
            [$ok, $shaOrErr] = nightly_glass_gh_commit($owner, $mainRepo, $changesMain, $msg, $call);
            if ($ok) {
                $seenShas[$branch] = $sha;
                $returnedCount++;
                $notes[] = "{$date}:returned({$shaOrErr})";
            } else {
                $notes[] = "{$date}:commit_err({$shaOrErr})";
            }
        } else {
            $seenShas[$branch] = $sha;
            $notes[] = "{$date}:no_changes";
        }
    }

    $state['returned_branch_shas'] = $seenShas;
    return ['returned' => $returnedCount, 'note' => $notes ? implode(', ', $notes) : 'no_new_branches'];
}

/** Main tick entry point called from ops-host tick.php. */
function ops_nightly_glass_room_watch_tick(bool $force = false): array {
    $now = time();
    $stateFile = ops_var('nightly-glass-room-watch.json');
    $state = @json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($state)) $state = [];

    if (!$force && ($now - (int) ($state['checked_at'] ?? 0)) < NIGHTLY_GLASS_POLL_MIN_S) {
        return ['ok' => true, 'skipped' => 'poll_cooldown'];
    }

    if (function_exists('ops_routing_standby_check')) {
        $sb = ops_routing_standby_check();
        if (!empty($sb['standby'])) {
            $state['checked_at'] = $now;
            $state['status'] = 'standby';
            @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            return ['ok' => true, 'skipped' => 'standby'];
        }
    }

    $lockFp = @fopen(ops_var('nightly-glass-room-watch.lock'), 'c+');
    if ($lockFp && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        @fclose($lockFp);
        return ['ok' => true, 'skipped' => 'locked'];
    }

    try {
        $owner = nightly_glass_owner();
        $inRes = nightly_glass_sync_inbox($owner, $state);
        $outRes = nightly_glass_sync_outbox($owner, $state);

        $state['checked_at'] = $now;
        $state['checked_utc'] = gmdate('Y-m-d\TH:i:s\Z', $now);
        $state['status'] = 'active';
        $state['last_inbox'] = $inRes;
        $state['last_outbox'] = $outRes;
        @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        return ['ok' => true, 'inbox' => $inRes, 'outbox' => $outRes];
    } finally {
        if ($lockFp) {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }
}
