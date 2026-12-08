#!/usr/bin/env bash
# Pull live config/sms.php and config/ftp.php directly Iran-to-Iran from NetAfraz Primary
# into ArvanCloud Iran Standby (95.38.187.29) using the local HMAC bridge secret.
set -euo pipefail

BASE_DIR="${STYLIST_BASE_DIR:-/var/www/stylist}"
PHP_TMP="/tmp/ir2_pull_cfg.$$.php"
trap 'rm -f "$PHP_TMP"' EXIT

cat > "$PHP_TMP" <<'PHP'
<?php
define('LILIUM_SYNC', 1);
$base = $argv[1];
$jobs = [
    ['env' => 'pwa', 'url' => 'https://pwa.redlilium.ir/deploy/sync.php', 'root' => "$base/pwa.stylistcrm.ir/public_html"],
    ['env' => 'hub', 'url' => 'https://hub.redlilium.ir/deploy/sync.php', 'root' => "$base/hub.stylistcrm.ir/public_html"],
];
foreach ($jobs as $j) {
    $cfg = require $j['root'] . '/deploy/config.php';
    $secret = (string)($cfg['secret'] ?? '');
    $files = [$j['env'] . '/public_html/config/sms.php', $j['env'] . '/public_html/config/ftp.php'];
    $body = json_encode(['action' => 'snapshot', 'ts' => time(), 'nonce' => bin2hex(random_bytes(8)), 'files' => $files]);
    $sig = hash_hmac('sha256', $body, $secret);
    $ch = curl_init($j['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Signature: sha256=' . $sig],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $res = json_decode((string)$raw, true);
    if ($code !== 200 || empty($res['ok'])) {
        fwrite(STDERR, "PULL_FAIL {$j['env']} http={$code}\n");
        exit(1);
    }
    foreach ($res['results'] ?? [] as $r) {
        if (empty($r['ok']) || empty($r['b64'])) continue;
        $rel = preg_replace('#^' . preg_quote($j['env'], '#') . '/public_html/#', '', (string)$r['file']);
        $dest = $j['root'] . '/' . $rel;
        file_put_contents($dest, base64_decode($r['b64'], true));
        chown($dest, 'www-data');
        chgrp($dest, 'www-data');
        chmod($dest, 0640);
        echo "OK {$j['env']}/{$rel} bytes=" . filesize($dest) . "\n";
    }
}
echo "SECRET_CONFIGS_SYNCED_OK\n";
PHP

php "$PHP_TMP" "$BASE_DIR"
