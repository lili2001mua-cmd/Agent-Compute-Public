<?php
// Automatic 90-day GitHub token rotation & health monitor on ops.hohedoc.ir (CLI only).
// Runs once per 24h (or immediately if a token was broken) inside tick.php:
//   - Checks R-HOST (gh-read-host.php) and W-HOST (gh-write-host.php) in <home>/holding-vault/.
//   - Calls GET https://api.github.com/rate_limit and reads HTTP status + header
//     `github-authentication-token-expiration` (falls back to filemtime + 90 days if absent).
//   - Sends Persian Telegram alerts via ops_telegram():
//       * Urgent alert on 401/403 (broken/expired), at most once per 24h.
//       * Rotation reminder when <= 10 days remain (every 3 days, daily in last 3 days),
//         with direct GitHub link and reminder to rotate phone tokens (R-OWNER/W-OWNER) on the same cycle.
//       * One recovery alert when a broken/expiring token is rotated and healthy again.
//   - Writes non-secret summary to ops_var('token-watch.json') for status.php. NEVER logs or writes a token.

const OPS_TOKEN_WATCH_FILES = [
    'R-HOST' => 'gh-read-host.php',
    'W-HOST' => 'gh-write-host.php',
];
const OPS_TOKEN_WATCH_WARN_DAYS = 10;
const OPS_TOKEN_WATCH_FALLBACK_DAYS = 90;
const OPS_TOKEN_WATCH_CHECK_EVERY_S = 86400; // 24 hours
const OPS_TOKEN_WATCH_GH_URL = 'https://github.com/settings/personal-access-tokens';

function ops_token_watch_vault_dir(): ?string {
    $root = realpath(OPS_ROOT) ?: OPS_ROOT;
    foreach ([dirname($root, 2), dirname($root)] as $base) {
        if (@is_dir($base . '/holding-vault')) return $base . '/holding-vault';
    }
    return null;
}

/** @return array{http:int, expires_utc:?string, err:?string} */
function ops_token_watch_probe_github(string $token): array {
    $expires = null;
    $ch = curl_init('https://api.github.com/rate_limit');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'User-Agent: holding-ops-token-watch/1.0',
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$expires) {
            if (stripos($line, 'github-authentication-token-expiration:') === 0) {
                $val = trim(substr($line, strlen('github-authentication-token-expiration:')));
                if ($val !== '') $expires = $val;
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = $body === false ? curl_error($ch) : null;
    curl_close($ch);
    return ['http' => $code, 'expires_utc' => $expires, 'err' => $err];
}

function ops_token_watch_parse_expiry(?string $headerVal, int $mtime, int $now): array {
    if ($headerVal !== null && $headerVal !== '') {
        $ts = strtotime($headerVal);
        if ($ts !== false && $ts > 0) {
            return [
                'expires_at' => $ts,
                'expires_utc' => gmdate('Y-m-d', $ts),
                'days_left' => (int) floor(($ts - $now) / 86400),
                'source' => 'github-header',
            ];
        }
    }
    if ($mtime > 0) {
        $ts = $mtime + (OPS_TOKEN_WATCH_FALLBACK_DAYS * 86400);
        return [
            'expires_at' => $ts,
            'expires_utc' => gmdate('Y-m-d', $ts),
            'days_left' => (int) floor(($ts - $now) / 86400),
            'source' => 'filemtime+90d',
        ];
    }
    return ['expires_at' => null, 'expires_utc' => null, 'days_left' => null, 'source' => 'unknown'];
}

function ops_token_watch_tick(?callable $probeFn = null, ?callable $notifyFn = null, ?int $now = null, ?string $vaultDirOverride = null): array {
    if (PHP_SAPI !== 'cli') return ['skipped' => 'web'];
    $now = $now ?? time();
    $probeFn = $probeFn ?? 'ops_token_watch_probe_github';
    $notifyFn = $notifyFn ?? 'ops_telegram';

    $stateFile = ops_var('token-watch.json');
    $prev = @json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($prev)) $prev = [];

    $lastRun = (int) ($prev['checked_at'] ?? 0);
    $anyBad = false;
    foreach (($prev['tokens'] ?? []) as $info) {
        if (($info['state'] ?? '') === 'broken') { $anyBad = true; break; }
    }
    $interval = $anyBad ? 21600 : OPS_TOKEN_WATCH_CHECK_EVERY_S; // 6h retry if broken, else 24h
    if ($lastRun > 0 && ($now - $lastRun) < $interval) {
        return ['skipped' => 'fresh', 'age_s' => $now - $lastRun];
    }

    $dir = $vaultDirOverride ?? ops_token_watch_vault_dir();
    $isAppMode = ($dir !== null && is_file($dir . '/gh-app.json') && is_file($dir . '/gh-app.pem'));
    $tokensOut = [];
    $alerts = $prev['alerts'] ?? [];
    if (!is_array($alerts)) $alerts = [];

    foreach (OPS_TOKEN_WATCH_FILES as $name => $file) {
        $prevTok = $prev['tokens'][$name] ?? [];
        $prevAlert = $alerts[$name] ?? [];
        $path = $dir !== null ? ($dir . '/' . $file) : null;

        if ($path === null || !is_file($path)) {
            $tokensOut[$name] = ['state' => 'missing', 'http' => 0, 'days_left' => null, 'expires_utc' => null, 'source' => 'none'];
            continue;
        }

        $tok = @include $path;
        $tok = is_string($tok) ? trim($tok) : '';
        $mtime = (int) (@filemtime($path) ?: 0);

        if (!preg_match('/^(github_pat_|ghp_|ghs_|v1\.)[A-Za-z0-9_.\-]{20,}$/', $tok)) {
            $tokensOut[$name] = ['state' => 'unreadable', 'http' => 0, 'days_left' => null, 'expires_utc' => null, 'source' => 'none'];
            continue;
        }

        $res = $probeFn($tok);
        $http = (int) ($res['http'] ?? 0);
        $exp = $isAppMode
            ? ['expires_at' => null, 'expires_utc' => null, 'days_left' => null, 'source' => 'github-app-auto']
            : ops_token_watch_parse_expiry($res['expires_utc'] ?? null, $mtime, $now);
        $daysLeft = $exp['days_left'];

        if ($http === 401 || $http === 403) {
            $state = 'broken';
            $lastSent = (int) ($prevAlert['broken_at'] ?? 0);
            if (($now - $lastSent) >= 86400) {
                $msg = "🚨 نگهبانِ توکنِ گیت‌هاب ({$name}): توکن نامعتبر یا منقضی شده (HTTP {$http}).\n"
                     . ($isAppMode
                        ? "حالتِ GitHub App فعال است؛ نصبِ اپ روی اکانتِ گیت‌هاب و holding-vault/gh-app.json را بررسی کن."
                        : "مسیرِ گاوصندوقِ هاستِ آلمان: holding-vault/{$file}\nساختِ توکنِ تازه: " . OPS_TOKEN_WATCH_GH_URL . "\nپس از گذاشتن در گاوصندوق، همهٔ زیردامنه‌ها خودکار همگام می‌شوند.");
                if ($notifyFn($msg)) {
                    $prevAlert['broken_at'] = $now;
                    $prevAlert['needs_recovery'] = true;
                }
            }
        } elseif ($http === 200) {
            if (!$isAppMode && $daysLeft !== null && $daysLeft <= OPS_TOKEN_WATCH_WARN_DAYS) {
                $state = 'expiring';
                $cooldown = ($daysLeft <= 3) ? 86400 : (3 * 86400);
                $lastSent = (int) ($prevAlert['warn_at'] ?? 0);
                if (($now - $lastSent) >= $cooldown) {
                    $msg = "⏰ یادآورِ چرخشِ توکنِ گیت‌هاب ({$name}): "
                         . ($daysLeft <= 0 ? "امروز منقضی می‌شود!" : "{$daysLeft} روز تا انقضا باقی مانده (تا {$exp['expires_utc']}).") . "\n"
                         . "صفحهٔ توکن‌ها در گیت‌هاب: " . OPS_TOKEN_WATCH_GH_URL . "\n"
                         . "فایلِ گاوصندوق: holding-vault/{$file} (بقیهٔ زیردامنه‌ها خودکار همگام می‌شوند).\n"
                         . "هم‌زمان توکن‌های گوشی (R-OWNER و W-OWNER) را هم در اپِ کنترل چک کن.";
                    if ($notifyFn($msg)) {
                        $prevAlert['warn_at'] = $now;
                        $prevAlert['needs_recovery'] = true;
                    }
                }
            } else {
                $state = 'ok';
                if (!empty($prevAlert['needs_recovery']) && ($daysLeft === null || $daysLeft > OPS_TOKEN_WATCH_WARN_DAYS + 5)) {
                    $msg = "✅ نگهبانِ توکنِ گیت‌هاب ({$name}): توکن تازه و سالم است"
                         . ($daysLeft !== null ? " ({$daysLeft} روز باقی‌مانده، تا {$exp['expires_utc']})." : ".");
                    if ($notifyFn($msg)) {
                        $prevAlert['needs_recovery'] = false;
                        $prevAlert['broken_at'] = 0;
                        $prevAlert['warn_at'] = 0;
                    }
                }
            }
        } else {
            // Network/5xx transient error: keep previous state, do not false-alarm
            $state = $prevTok['state'] ?? 'transient';
        }

        $tokensOut[$name] = [
            'state' => $state,
            'http' => $http,
            'days_left' => $daysLeft,
            'expires_utc' => $exp['expires_utc'],
            'source' => $exp['source'],
        ];
        $alerts[$name] = $prevAlert;
    }

    $out = [
        'checked_at' => $now,
        'checked_utc' => gmdate('c', $now),
        'warn_days' => OPS_TOKEN_WATCH_WARN_DAYS,
        'vault_found' => $dir !== null,
        'tokens' => $tokensOut,
        'alerts' => $alerts,
    ];
    @mkdir(dirname($stateFile), 0700, true);
    @file_put_contents($stateFile, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return $out;
}
