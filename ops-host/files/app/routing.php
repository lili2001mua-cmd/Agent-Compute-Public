<?php
// sync-routing-digest (GitHub half) on the host — user's decision 1405-08-07: zero Actions. Same output as
// Sys.scripts/sync-routing-digest.py in Agent-Project-Backup: the routing digest (DIGEST block of
// capability-map.md) and the two consumer hooks (HOOK / SHOOK heredocs of apply-routing-kit.sh) go to every repo
// in Sys.registry/routing-consumers.txt. Inputs are read from main every 30 minutes; consumers are touched only
// when the built content changed (or once a day as a drift check). Only a differing file gets a PUT.
require_once __DIR__ . '/stranded.php';   // ops_gh(), OPS_STRANDED_REPO

const OPS_ROUTING_DESTS = ['.claude/routing-digest.md', '.claude/hooks/route-check.sh', '.claude/hooks/routing-session-start.sh'];

/** GitHub API call with bounded retry on transient network/5xx errors (0, 500..599). */
function ops_routing_gh(string $method, string $path, ?array $body = null, string $accept = 'application/vnd.github+json', int $attempts = 3, ?callable $ghFn = null, int $sleepSec = 1): array {
    $res = [0, null];
    for ($i = 1; $i <= max(1, $attempts); $i++) {
        $res = $ghFn !== null ? $ghFn($method, $path, $body, $accept) : ops_gh($method, $path, $body, $accept);
        $c = (int) ($res[0] ?? 0);
        if (($c === 0 || ($c >= 500 && $c < 600)) && $i < $attempts) {
            if ($sleepSec > 0) sleep($sleepSec * $i);
            continue;
        }
        return $res;
    }
    return $res;
}

/** Dual-bridge standby guard for routing digest sync: Bridge 1 (hohe1.ir under /var/www/hohedoc/) is primary;
 *  Bridge 2 (hohedoc.ir) stays in silent standby while Bridge 1 is healthy (<15 min tick), preventing duplicate
 *  GitHub PUTs and duplicate Telegram alerts, and automatically taking over if Bridge 1 goes down. */
function ops_routing_standby_check(?string $root = null, ?callable $fetchFn = null): array {
    $realRoot = (string) realpath($root ?? OPS_ROOT);
    $isPrimary = str_starts_with($realRoot, '/var/www/hohedoc/');
    $sb = ['standby' => false, 'role' => $isPrimary ? 'primary' : 'secondary', 'checked_at' => time()];
    if ($isPrimary) return $sb;
    if ($fetchFn !== null) {
        [$code, $raw] = $fetchFn('https://ops.hohe1.ir/status.php');
    } else {
        $ch = curl_init('https://ops.hohe1.ir/status.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_USERAGENT => 'ops-routing-standby-check/1']);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    $pj = is_string($raw) ? json_decode($raw, true) : null;
    $pAge = is_array($pj) && isset($pj['last_tick_age_s']) ? (int) $pj['last_tick_age_s'] : 999999;
    if ($code === 200 && is_array($pj) && $pAge < 900) {
        $sb['standby'] = true;
        $sb['primary'] = 'ops.hohe1.ir';
        $sb['primary_tick_age_s'] = $pAge;
        return $sb;
    }
    $sb['takeover_reason'] = $code !== 200 ? "primary_http_{$code}" : "primary_stale_{$pAge}s";
    return $sb;
}

function ops_apb_raw(string $path): ?string {
    [$c, $s] = ops_routing_gh('GET', '/repos/' . OPS_STRANDED_REPO . '/contents/' . $path . '?ref=main', null, 'application/vnd.github.raw');
    return $c === 200 ? $s : null;
}

function ops_routing_build(): ?array {
    $map = ops_apb_raw('Sys.identity/routing/capability-map.md');
    $kit = ops_apb_raw('Sys.scripts/apply-routing-kit.sh');
    $cons = ops_apb_raw('Sys.registry/routing-consumers.txt');
    if ($map === null || $kit === null || $cons === null) return null;
    $out = []; $in = false;
    foreach (explode("\n", str_replace("\r\n", "\n", $map)) as $ln) {
        if (str_contains($ln, 'DIGEST:START')) { $in = true; continue; }
        if (str_contains($ln, 'DIGEST:END')) break;
        if ($in && !str_starts_with($ln, '## دایجستِ مسیریابی')) $out[] = $ln;
    }
    $header = ['<!-- managed:apply-routing-kit:v1 — از capability-map مرکزیِ Agent-Project-Backup کپی شده. با sync به‌روز کن. -->',
        '## دایجستِ مسیریابی (نوعِ کار → ایجنت/اسکیل) — نقشهٔ مرکزیِ حساب',
        '> بعضی ایجنت‌ها مرکزی‌اند؛ اگر محلی سینک نشده‌اند، کارِ مربوط را از مخزنِ مرکزی هدایت کن.', ''];
    $files = ['.claude/routing-digest.md' => implode("\n", array_merge($header, $out)) . "\n"];
    foreach (['.claude/hooks/route-check.sh' => 'HOOK', '.claude/hooks/routing-session-start.sh' => 'SHOOK'] as $dest => $mk) {
        if (!preg_match("/<<'$mk'\n(.*?)\n$mk\n/s", $kit, $m)) return null;   // never a silent skip
        $files[$dest] = $m[1] . "\n";
    }
    $owner = explode('/', OPS_STRANDED_REPO)[0];
    $repos = [];
    foreach (explode("\n", $cons) as $ln) {
        $ln = trim($ln);
        if ($ln === '' || $ln[0] === '#') continue;
        $repos[] = str_contains($ln, '/') ? $ln : "$owner/$ln";
    }
    return ['files' => $files, 'repos' => $repos];
}

function ops_routing_tick(): void {
    if (ops_github_token() === '') return;
    $f = ops_var('routing.json');
    $st = @json_decode((string) @file_get_contents($f), true) ?: [];
    if (time() - (int) ($st['checked'] ?? 0) < 1800) return;
    $sb = ops_routing_standby_check();
    if (!empty($sb['standby'])) {
        $st['checked'] = time();
        $st['standby'] = $sb;
        file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE));
        return;
    }
    $st['checked'] = time();
    $b = ops_routing_build();
    if ($b === null) {
        $st['error'] = 'inputs unreadable or HOOK/SHOOK block missing';
        $st['standby'] = $sb;
        if (empty($st['alerted'])) $st['alerted'] = ops_telegram('⚠️ هاستِ ops: ساختِ دایجستِ مسیریابی شکست خورد (ورودی خوانده نشد).');
        file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE)); return;
    }
    $hash = hash('sha256', json_encode($b));
    if ($hash === ($st['hash'] ?? '') && time() - (int) ($st['synced'] ?? 0) < 24 * 3600 && empty($st['failed'])) {
        $st['standby'] = $sb;
        file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE)); return;
    }
    $res = []; $failed = 0; $changed = 0;
    foreach ($b['repos'] as $repo) {
        foreach ($b['files'] as $dest => $body) {
            [$c, $cur] = ops_routing_gh('GET', "/repos/$repo/contents/$dest?ref=main");
            $sha = null;
            if ($c === 200) {
                if (base64_decode((string) ($cur['content'] ?? '')) === $body) { $res["$repo:$dest"] = 'unchanged'; continue; }
                $sha = $cur['sha'];
            } elseif ($c !== 404) { $res["$repo:$dest"] = "error GET $c"; $failed++; continue; }
            $p = ['message' => "sync: به‌روزرسانیِ خودکارِ routing-digest از نقشهٔ مرکزی (هاستِ ops)", 'content' => base64_encode($body), 'branch' => 'main'];
            if ($sha) $p['sha'] = $sha;
            [$c] = ops_routing_gh('PUT', "/repos/$repo/contents/$dest", $p);
            if ($c === 200 || $c === 201) { $res["$repo:$dest"] = 'updated'; $changed++; }
            else { $res["$repo:$dest"] = "error PUT $c"; $failed++; }
        }
    }
    $st = ['checked' => time(), 'synced' => time(), 'hash' => $hash, 'changed' => $changed, 'failed' => $failed, 'standby' => $sb, 'result' => $res];
    ops_log("routing changed=$changed failed=$failed");
    $statusUrl = ($sb['role'] === 'primary') ? 'https://ops.hohe1.ir/status.php' : 'https://ops.hohedoc.ir/status.php';
    if ($failed) ops_telegram("⚠️ هاستِ ops: هم‌گام‌سازیِ دایجستِ مسیریابی {$failed} خطا داد. {$statusUrl}");
    file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE));
}
