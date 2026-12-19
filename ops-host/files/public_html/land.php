<?php
// Public read door + rate-limited poke for the landing queue (ر۷):
//   GET  land.php?s=<session>        → that session's latest answer (JSON); no s → summary of the last round.
//   POST land.php?poke=1&s=<session> → triggers land_tick() immediately (flock + 3s cooldown) and returns fresh state.
require __DIR__ . '/../app/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$s = (string) ($_GET['s'] ?? '');
if ($s !== '' && !preg_match('#^[A-Za-z0-9._/-]{1,120}$#', $s)) {
    http_response_code(400); echo '{"error":"bad session"}'; exit;
}
$poked = false;
$pokeErr = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (($_GET['poke'] ?? '') === '1')) {
    $lockFp = @fopen(ops_var('land-poke.lock'), 'c+');
    if ($lockFp && flock($lockFp, LOCK_EX | LOCK_NB)) {
        $last = (int) trim((string) stream_get_contents($lockFp));
        if (time() - $last >= 3) {
            ftruncate($lockFp, 0);
            rewind($lockFp);
            fwrite($lockFp, (string) time());
            fflush($lockFp);
            try {
                require_once __DIR__ . '/../app/stranded.php';
                require_once __DIR__ . '/../app/lander.php';
                land_tick();
                $poked = true;
            } catch (Throwable $e) {
                $pokeErr = $e->getMessage();
            }
        }
        flock($lockFp, LOCK_UN);
    }
    if ($lockFp) fclose($lockFp);
}
$all = @json_decode((string) @file_get_contents(ops_var('land-results.json')), true) ?: [];
if ($s !== '') {
    if (!isset($all[$s])) { http_response_code(404); echo json_encode(['session' => $s, 'state' => 'unknown', 'poked' => $poked]); exit; }
    echo json_encode(['session' => $s, 'poked' => $poked] + $all[$s], JSON_UNESCAPED_SLASHES);
    exit;
}
echo json_encode(['lander' => @json_decode((string) @file_get_contents(ops_var('lander.json')), true), 'sessions' => count($all), 'poked' => $poked], JSON_UNESCAPED_SLASHES);
