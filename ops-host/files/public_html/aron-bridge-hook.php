<?php
declare(strict_types=1);
// aron-bridge-hook.php — Instant GitHub push webhook & signed trigger for ChatGPT Glass Room ops-bridge.
// Eliminates polling delay (processes sync_and_draft / sync_and_approve within ~3-6s of push).
// Backup path: bus_tick() also fast-polls every 10s with ETag If-None-Match so total latency stays <30s even without webhook.
//
// Auth (fail-closed):
//   1) GitHub Webhook HMAC-SHA256 header `X-Hub-Signature-256: sha256=<hex>` using `ARON_BRIDGE_WEBHOOK_SECRET`
//      from OPS_ROOT/secrets*.php, OR
//   2) Holding door-key HMAC-SHA256 header `X-Holding-Bridge-Sig: sha256=<hex>` over raw body using bus_keys()['mac'].
require_once __DIR__ . '/../app/lib.php';
require_once __DIR__ . '/../app/bus.php';
require_once __DIR__ . '/../app/aron_bridge_watch.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$raw = (string) file_get_contents('php://input');
if (strlen($raw) > 524288) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'payload_too_large']);
    exit;
}

function aron_hook_verify(string $raw, ?string $ghSig, ?string $doorSig, string $whSecret, ?array $busKeys): bool {
    if ($whSecret !== '' && is_string($ghSig) && str_starts_with($ghSig, 'sha256=')) {
        $want = 'sha256=' . hash_hmac('sha256', $raw, $whSecret);
        if (hash_equals($want, $ghSig)) return true;
    }
    if (is_array($busKeys) && !empty($busKeys['mac']) && is_string($doorSig) && str_starts_with($doorSig, 'sha256=')) {
        $want = 'sha256=' . hash_hmac('sha256', $raw, $busKeys['mac']);
        if (hash_equals($want, $doorSig)) return true;
    }
    return false;
}

$ghSig = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null;
$doorSig = $_SERVER['HTTP_X_HOLDING_BRIDGE_SIG'] ?? null;
$whSecret = ops_secret('ARON_BRIDGE_WEBHOOK_SECRET');
$keys = bus_keys();

if (!aron_hook_verify($raw, $ghSig, $doorSig, $whSecret, $keys)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid_signature']);
    exit;
}

$event = strtolower((string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? 'trigger'));
if ($event === 'ping') {
    echo json_encode(['ok' => true, 'event' => 'ping', 'ts' => gmdate('c')]);
    exit;
}

$payload = json_decode($raw, true);
if ($event === 'push' && is_array($payload)) {
    $ref = (string) ($payload['ref'] ?? '');
    if ($ref !== '' && $ref !== 'refs/heads/main') {
        echo json_encode(['ok' => true, 'skipped' => 'non_main_ref', 'ref' => $ref]);
        exit;
    }
    // Skip pushes that did not touch ops-bridge/requests/
    if (!empty($payload['commits']) && is_array($payload['commits'])) {
        $touched = false;
        foreach ($payload['commits'] as $c) {
            foreach (['added', 'modified'] as $k) {
                foreach (($c[$k] ?? []) as $p) {
                    if (str_starts_with((string) $p, 'aron-workspace/ops-bridge/requests/')) {
                        $touched = true;
                        break 3;
                    }
                }
            }
        }
        if (!$touched) {
            echo json_encode(['ok' => true, 'skipped' => 'no_request_changes']);
            exit;
        }
    }
}

ignore_user_abort(true);
$t0 = microtime(true);
$res = ops_aron_bridge_watch_tick(true);
$ms = (int) round((microtime(true) - $t0) * 1000);
echo json_encode([
    'ok' => true,
    'event' => $event,
    'elapsed_ms' => $ms,
    'status' => $res['status'] ?? 'unknown',
    'pending_count' => $res['pending_count'] ?? 0,
    'last_processed' => $res['last_processed'] ?? [],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
