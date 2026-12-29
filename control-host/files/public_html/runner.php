<?php
// درِ رانرِ زنجیرهٔ دکمه (button-chain.yml ِ مخزنِ خصوصی) — فقط با امضای OIDC ِ خودِ گیت‌هاب، بی هیچ رازی.
//   POST runner.php?op=step3  {key}  → درخواستِ گامِ ۳ برای routine.hohedoc.ir (همان صفِ var/fire-req ِ op=step3-fire)
//   POST runner.php?op=enrich {key, media_url, source, whisper_model, media_urls} → دیسپچِ enrich.yml ِ مخزنِ عمومی (گامِ ۲)
//   POST runner.php?op=progress {stage, key, error, link} → وضعیتِ زندهٔ دکمهٔ «بستهٔ تازه» (app/button.php)
//   POST runner.php?op=gh-get {path}  → {data}: فقط خواندنِ اجراها/آرتیفکت‌های enrich.yml ِ مخزنِ عمومی (دادهٔ عمومی)
//   POST runner.php?op=artifact {artifact_id} → {url}: نشانیِ امضاشدهٔ کوتاه‌عمرِ زیپِ یک آرتیفکتِ مخزنِ عمومی (فرودِ گامِ ۲)
// ⛔ هیچ توکن یا رازی برگردانده نمی‌شود.
require __DIR__ . '/../app/lib.php';
require __DIR__ . '/../app/runner-auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function rout(int $code, array $x): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rout(405, ['ok' => false, 'error' => 'POST only']);
$op = (string) ($_GET['op'] ?? '');
$claims = ctl_runner_claims((string) ($_SERVER['HTTP_X_RUNNER_OIDC'] ?? ''));
if ($claims === null) { ctl_log("runner auth fail op=$op"); rout(401, ['ok' => false, 'error' => 'oidc rejected']); }
$run = ($claims['workflow'] ?? '?') . '#' . preg_replace('/[^0-9]/', '', (string) ($claims['run_id'] ?? ''));

if ($op === 'step3') {
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $key = (string) ($in['key'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key)) rout(400, ['ok' => false, 'error' => 'bad key']);
    $fs = @json_decode((string) @file_get_contents(ctl_var('fire-state.json')), true) ?: [];
    // ⛔ قفلِ هوشمند (۱۴۰۵-۰۸-۱۹ · خواستِ کاربر «شلیکِ ب را بعد از موفقیتِ الف بزن و یک ساعت صبر نکن»): شلیکِ دوباره فقط تا
    //    وقتی رد می‌شود که سشنِ قبلی هنوز فایلِ پایانش (done/failed ِ step3-<key>-<زمانِ تهران>) را روی main ننشانده؛ سقفِ ۱ ساعت
    //    همچنان پشتیبان است اگر سشن هیچ ردی نگذاشت.
    if (($fs[$key]['state'] ?? '') === 'fired' && time() - (int) ($fs[$key]['at'] ?? 0) < 3600) {
        $mark = (new DateTime('@' . (int) $fs[$key]['at']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('YmdHi');
        [$c, $ls] = gh('GET', '/repos/' . CTL_REPO . '/contents/Memory-Workflow/routine-host/runs?ref=' . CTL_BRANCH);
        $ended = false;
        foreach (($c === 200 && is_array($ls) ? $ls : []) as $f) {
            if (preg_match('/^step3-' . preg_quote($key, '/') . '-([0-9]{12})\.(done|failed)\.json$/', (string) ($f['name'] ?? ''), $m) && $m[1] >= $mark) $ended = true;
        }
        // ⛔ ۱۴۰۵-۰۹-۰۵ (بستهٔ b9025): مجری‌های صفی (Grok/Gemini) به‌جای routine-host/runs/*.done.json شاخهٔ
        //    <provider>/step3-<key>-<زمانِ تهران> را پوش می‌کنند؛ وجودِ آن شاخه پس از $mark یعنی سشنِ قبلی تمام شده است.
        if (!$ended) {
            foreach (['grok', 'gemini', 'chatgpt', 'codex', 'cursor'] as $prov) {
                [$rc, $refs] = gh('GET', '/repos/' . CTL_REPO . '/git/matching-refs/heads/' . $prov . '/step3-' . $key . '-');
                foreach (($rc === 200 && is_array($refs) ? $refs : []) as $r) {
                    if (preg_match('#^refs/heads/' . $prov . '/step3-' . preg_quote($key, '#') . '-([0-9]{12})$#', (string) ($r['ref'] ?? ''), $m) && $m[1] >= $mark) {
                        $ended = true;
                        break 2;
                    }
                }
            }
        }
        if (!$ended) rout(409, ['ok' => false, 'error' => 'the step-3 session for this bundle is still running (no end file yet)']);
    }
    $dir = ctl_var('fire-req');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    file_put_contents($dir . '/' . time() . '-' . $key . '.json', json_encode(['key' => $key, 'at' => time(), 'device' => 'runner:' . $run, 'process' => 'trainer.one_button_to_step3']), LOCK_EX);
    ctl_log("runner step3 request $key <- $run (trainer.one_button_to_step3)");
    rout(200, ['ok' => true, 'key' => $key, 'note' => 'routine.hohedoc.ir fires it within 5 minutes']);
}
if ($op === 'enrich') {
    // گامِ ۲: فقط همین یک ورک‌فلوی عمومی، با ورودی‌های سنجیده؛ لینک‌ها فقط لینکِ دانلودِ مستقیمِ درایو.
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $drive = '~^https://drive\.google\.com/uc\?export=download&id=[A-Za-z0-9_-]{10,120}$~';
    $key = (string) ($in['key'] ?? ''); $url = (string) ($in['media_url'] ?? '');
    $src = (string) ($in['source'] ?? 'telegram'); $model = (string) ($in['whisper_model'] ?? 'medium');
    $urls = (string) ($in['media_urls'] ?? '');
    if (!preg_match('/^b[0-9]{1,8}$/', $key) || !preg_match($drive, $url)) rout(400, ['ok' => false, 'error' => 'bad key or media_url']);
    if (!in_array($src, ['telegram', 'drive'], true) || !in_array($model, ['small', 'medium'], true)) rout(400, ['ok' => false, 'error' => 'bad source or model']);
    if (strlen($urls) > 20000) rout(400, ['ok' => false, 'error' => 'media_urls too long']);
    foreach (array_filter(explode("\n", $urls), 'strlen') as $line) {
        if (!preg_match('~^\S{1,160} (\S+)$~', $line, $m) || !preg_match($drive, $m[1])) rout(400, ['ok' => false, 'error' => 'bad media_urls line']);
    }
    $inputs = ['key' => $key, 'media_url' => $url, 'source' => $src, 'whisper_model' => $model];
    if ($urls !== '') $inputs['media_urls'] = $urls;
    [$code, , $raw] = gh('POST', '/repos/' . ctl_gh_repo('Agent-Compute-Public') . '/actions/workflows/enrich.yml/dispatches', ['ref' => 'main', 'inputs' => $inputs]);
    ctl_log("runner enrich $key -> http=$code <- $run");
    if ($code !== 204) rout(502, ['ok' => false, 'error' => 'dispatch failed: HTTP ' . $code . ' ' . mb_substr($raw, 0, 200)]);
    rout(200, ['ok' => true, 'key' => $key]);
}
if ($op === 'progress') {
    require_once __DIR__ . '/../app/button.php';
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $stage = (string) ($in['stage'] ?? ''); $key = (string) ($in['key'] ?? '');
    if (!in_array($stage, ['step1', 'step2', 'step3', 'delivering', 'delivered', 'failed'], true)) rout(400, ['ok' => false, 'error' => 'bad stage']);
    if ($key !== '' && !preg_match('/^b[0-9]{1,8}$/', $key)) rout(400, ['ok' => false, 'error' => 'bad key']);
    $link = (string) ($in['link'] ?? '');
    if ($link !== '' && !preg_match('~^https://t\.me/c/[0-9]+/[0-9]+$~', $link)) $link = '';
    $ignored = false;
    $s = btn_update(function (array $s) use ($stage, $key, $link, $in, $claims, &$ignored) {
        $rk = (string) ($s['key'] ?? '');
        // فقط رکوردِ زنده‌ای که همین بسته را دارد جلو می‌رود. رکوردِ بی‌کلید فقط step1/step2/failed ِ کارِ intake را می‌پذیرد،
        // تا delivered ِ بستهٔ دیگری (کارِ after ِ سشنی دیگر) آن را نبندد.
        if (!btn_active($s) || ($rk !== '' && $key !== '' && $rk !== $key) || ($rk === '' && !in_array($stage, ['step1', 'step2', 'failed'], true))) { $ignored = true; return null; }
        $run = preg_replace('/[^0-9]/', '', (string) ($claims['run_id'] ?? ''));
        return btn_set($s, $stage, ['key' => $key, 'link' => $link, 'error' => mb_substr((string) ($in['error'] ?? ''), 0, 200),
                                    'run' => in_array($stage, ['step1', 'step2', 'step3'], true) ? $run : '', 'note' => mb_substr((string) ($in['note'] ?? ''), 0, 120), 'at_stage' => (string) ($s['stage'] ?? '')]);
    });
    if ($ignored) rout(200, ['ok' => true, 'ignored' => true]);
    ctl_log("runner progress $stage $key <- $run");
    rout(200, ['ok' => true, 'button' => btn_public()]);
}
if ($op === 'gh-get') {
    // فقط سه مسیرِ خواندنیِ دادهٔ عمومیِ همان مخزن؛ هر چیزِ دیگر رد.
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $path = (string) ($in['path'] ?? '');
    $base = '/repos/' . ctl_gh_repo('Agent-Compute-Public') . '/actions/';
    $ok = preg_match('~^' . preg_quote($base, '~') . '(workflows/enrich\.yml/runs\?event=workflow_dispatch&per_page=[0-9]{1,3}&page=[0-9]{1,2}|runs/[0-9]{1,15}(/artifacts)?)$~', $path);
    if (!$ok) rout(400, ['ok' => false, 'error' => 'path not allowed']);
    [$code, $data] = gh('GET', $path);
    if ($code !== 200 || !is_array($data)) rout(502, ['ok' => false, 'error' => 'HTTP ' . $code]);
    rout(200, ['ok' => true, 'data' => $data]);
}
if ($op === 'artifact') {
    // فقط آرتیفکتِ مخزنِ عمومی و فقط نامِ enriched-<key> ؛ پاسخ نشانیِ ریدایرکتِ یک‌دقیقه‌ایِ گیت‌هاب است، نه توکن.
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $id = (int) ($in['artifact_id'] ?? 0);
    if ($id <= 0) rout(400, ['ok' => false, 'error' => 'bad artifact_id']);
    $pubRepo = ctl_gh_repo('Agent-Compute-Public');
    [$c0, $meta] = gh('GET', '/repos/' . $pubRepo . '/actions/artifacts/' . $id);
    if ($c0 !== 200 || !preg_match('/^enriched-b[0-9]{1,8}$/', (string) ($meta['name'] ?? ''))) rout(404, ['ok' => false, 'error' => 'artifact not allowed']);
    $ch = curl_init('https://api.github.com/repos/' . $pubRepo . '/actions/artifacts/' . $id . '/zip');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . ctl_gh_token(), 'Accept: application/vnd.github+json', 'User-Agent: control-hohedoc']]);
    $raw = (string) curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 302 || !preg_match('/^location:\s*(https:\/\/\S+)/mi', $raw, $m)) rout(502, ['ok' => false, 'error' => 'no redirect: HTTP ' . $code]);
    ctl_log("runner artifact $id ({$meta['name']}) <- $run");
    rout(200, ['ok' => true, 'url' => trim($m[1])]);
}
rout(404, ['ok' => false, 'error' => 'unknown op']);
