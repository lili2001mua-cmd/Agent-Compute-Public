<?php
// Claude door of studio.hohedoc.ir: a fixed allow-list of named jobs, no arbitrary code. JSON only, no page.
// Call: POST https://studio.hohedoc.ir/run.php  header "X-Studio-Key: <ADMIN_KEY>"  fields job=<name> & args.
// ⛔ The key is accepted ONLY as a header — a query string ends up in access logs and proxy logs.
require __DIR__ . '/../app/jobs.php';
require_once __DIR__ . '/../app/drive_migrate.php';
if (is_file(__DIR__ . '/../app/drive_sorkh_mirror.php')) require_once __DIR__ . '/../app/drive_sorkh_mirror.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (!studio_key_ok()) { http_response_code(404); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$job = preg_replace('/[^a-z_]/', '', (string) ($_POST['job'] ?? ''));
$inline = ['hf_check', 'hf_submit', 'hf_status', 'hf_login_link', 'hf_login_status', 'hf_register', 'hf_login_start', 'hf_finish', 'hf_device_start', 'hf_device_poll', 'hf_tools', 'hf_call', 'asset_upload', 'result', 'drive_login_link', 'drive_accounts', 'drive_list', 'drive_migrate_start', 'drive_migrate_status', 'drive_mirror_policy', 'drive_vault_save', 'drive_census', 'drive_set_default', 'drive_seed', 'drive_account_delete', 'drive_peer_receive', 'drive_peer_push', 'drive_relay', 'mysites_pubkey', 'drive_sorkh_mirror_start', 'drive_sorkh_mirror_status', 'drive_sorkh_mirror_step', 'drive_sorkh_mirror_policy', 'drive_sorkh_mirror_verify'];
// A GitHub Actions run (OIDC, no secret) may call only these jobs.
$oidc_jobs = ['drive_relay'];
if (($GLOBALS['studio_auth'] ?? '') === 'oidc' && !in_array($job, $oidc_jobs, true)) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'job not allowed for workflow runs']); exit; }
$args = $_POST;
unset($args['job']);
try {
    if (in_array($job, QUEUED, true)) $res = job_enqueue($job, $args);
    elseif (in_array($job, $inline, true)) $res = ('job_' . $job)($args);
    else { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'unknown job']); exit; }
    echo json_encode(['ok' => true, 'job' => $job, 'result' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    studio_log('door', "$job failed: " . $e->getMessage());
    echo json_encode(['ok' => false, 'job' => $job, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
