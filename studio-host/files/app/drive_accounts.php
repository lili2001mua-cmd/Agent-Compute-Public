<?php
// Extra Google Drive accounts for the holding (BACKUP, …) — connected from a phone browser, no GitHub secret.
// Owner of the procedure: mcp-manager (private repo: Agents-General/mcp-manager/references/google-drive-account.md).
//
// Flow (same shape as the Higgsfield login):
//   1) session: run.php job=drive_login_link account=BACKUP  → one-time link, 15 minutes, single use
//   2) owner opens drive-login.php?k=… on the phone. First time only: a small form takes the Google
//      "Web application" client id + secret and stores them in var/ (never in GitHub, never in chat).
//   3) Google consent with the NEW account → oauth/drive-callback.php stores that account's refresh token
//      in var/drive-accounts/<NAME>.json (0600, outside public_html).
//   4) session: job=drive_list account=BACKUP → proves the link with a read-only listing.
// Nothing here prints a token. Since 1405-08-13 the default account (BACKUP) is the holding's only Drive account.
require_once __DIR__ . '/lib.php';

const DA_SCOPE = 'https://www.googleapis.com/auth/drive';
const DA_LINK_TTL = 900;

function da_base(): string {
    $h = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (in_array($h, ['studio.hohedoc.ir', 'studio.hohe1.ir'], true)) return 'https://' . $h;
    $dir = basename(realpath(STUDIO_ROOT) ?: STUDIO_ROOT);
    if (in_array($dir, ['studio.hohedoc.ir', 'studio.hohe1.ir'], true)) return 'https://' . $dir;
    return 'https://studio.hohedoc.ir';
}
function da_redirect_uri(): string { return da_base() . '/oauth/drive-callback.php'; }

function da_name(string $n): string {
    $n = strtoupper(trim($n));
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,20}$/', $n) || $n === 'DEFAULT') throw new RuntimeException('account name: A-Z, 0-9, _ (2-21 chars)');
    return $n;
}

function da_write(string $path, array $data): void {
    $tmp = $path . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, $path);
}

function da_client(): ?array {
    $c = @json_decode((string) @file_get_contents(studio_var('drive-web-client.json')), true);
    return (is_array($c) && !empty($c['id']) && !empty($c['secret'])) ? $c : null;
}

function da_client_save(string $id, string $secret): void {
    $id = trim($id); $secret = trim($secret);
    if (!preg_match('/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/', $id)) throw new RuntimeException('Client ID شبیهِ شناسهٔ گوگل نیست');
    if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $secret)) throw new RuntimeException('Client secret شکلِ درستی ندارد');
    da_write(studio_var('drive-web-client.json'), ['id' => $id, 'secret' => $secret, 'saved' => gmdate('c')]);
}

// Pending one-time link: var/drive-login-<k>.json = {account, t}. Returns the account or null.
function da_pending(string $k, bool $consume = false): ?string {
    if (!preg_match('/^[a-f0-9]{32}$/', $k)) return null;
    $f = studio_var('drive-login-' . $k . '.json');
    $p = @json_decode((string) @file_get_contents($f), true);
    if (!is_array($p) || (time() - (int) ($p['t'] ?? 0)) > DA_LINK_TTL) { @unlink($f); return null; }
    if ($consume) @unlink($f);
    return (string) $p['account'];
}

function da_auth_url(string $k): string {
    $c = da_client();
    if (!$c) throw new RuntimeException('web client not saved');
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $c['id'], 'redirect_uri' => da_redirect_uri(), 'response_type' => 'code',
        'scope' => DA_SCOPE, 'access_type' => 'offline', 'prompt' => 'consent select_account', 'state' => $k]);
}

function da_finish(string $code, string $k): array {
    $acc = da_pending($k, true);
    if ($acc === null) throw new RuntimeException('لینک منقضی یا مصرف‌شده است — از سشن لینکِ تازه بخواه');
    $c = da_client();
    if (!$c || $code === '') throw new RuntimeException('کد یا کلاینت نیست');
    [$st, $r] = studio_http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['code' => $code, 'client_id' => $c['id'], 'client_secret' => $c['secret'],
            'redirect_uri' => da_redirect_uri(), 'grant_type' => 'authorization_code']));
    if ($st !== 200 || empty($r['refresh_token'])) throw new RuntimeException("گوگل توکنِ ماندگار نداد ($st)");
    $email = '';
    [$s2, $who] = studio_http('GET', DRIVE_API . '/about?fields=user(emailAddress)', ['Authorization: Bearer ' . $r['access_token']]);
    if ($s2 === 200 && is_array($who)) $email = (string) ($who['user']['emailAddress'] ?? '');
    $dir = studio_var('drive-accounts'); if (!is_dir($dir)) mkdir($dir, 0700, true);
    da_write($dir . '/' . $acc . '.json', ['refresh_token' => $r['refresh_token'], 'email' => $email, 'connected' => gmdate('c')]);
    studio_log('drive-accounts', "connected $acc");
    return ['account' => $acc, 'email' => $email];
}

function da_token(string $acc): string {
    $acc = da_name($acc);
    $a = @json_decode((string) @file_get_contents(studio_var('drive-accounts') . '/' . $acc . '.json'), true);
    $c = da_client();
    if (!is_array($a) || empty($a['refresh_token']) || !$c) throw new RuntimeException("account $acc is not connected");
    [$st, $r] = studio_http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['client_id' => $c['id'], 'client_secret' => $c['secret'],
            'refresh_token' => $a['refresh_token'], 'grant_type' => 'refresh_token']),
        studio_inline_budget_left(60));
    if ($st !== 200 || empty($r['access_token'])) throw new RuntimeException("token refresh failed for $acc ($st)");
    return $r['access_token'];
}

// ---------------------------------------------------------------- door jobs (inline)
function job_drive_login_link(array $a): array {
    $acc = da_name((string) ($a['account'] ?? ''));
    $k = bin2hex(random_bytes(16));
    da_write(studio_var('drive-login-' . $k . '.json'), ['account' => $acc, 't' => time()]);
    return ['open_in_browser' => da_base() . '/drive-login.php?k=' . $k, 'valid_minutes' => DA_LINK_TTL / 60,
        'account' => $acc, 'web_client_saved' => da_client() !== null, 'redirect_uri' => da_redirect_uri()];
}

function job_drive_accounts(array $a): array {
    $out = [];
    foreach (glob(studio_var('drive-accounts') . '/*.json') ?: [] as $f) {
        $d = @json_decode((string) file_get_contents($f), true);
        $out[] = ['account' => basename($f, '.json'), 'email' => $d['email'] ?? '', 'connected' => $d['connected'] ?? ''];
    }
    return ['web_client_saved' => da_client() !== null, 'redirect_uri' => da_redirect_uri(), 'accounts' => $out];
}

// Read-only proof: the account's email and up to 20 names in its My Drive root.
function job_drive_list(array $a): array {
    $tok = da_token((string) ($a['account'] ?? ''));
    $h = ['Authorization: Bearer ' . $tok];
    [$s1, $who] = studio_http('GET', DRIVE_API . '/about?fields=user(emailAddress),storageQuota(limit,usage)', $h);
    [$s2, $ls] = studio_http('GET', DRIVE_API . '/files?' . http_build_query(['q' => "'root' in parents and trashed=false",
        'pageSize' => 20, 'fields' => 'files(id,name,mimeType)']), $h);
    if ($s1 !== 200 || $s2 !== 200) throw new RuntimeException("drive read failed ($s1/$s2)");
    return ['email' => $who['user']['emailAddress'] ?? '', 'quota' => $who['storageQuota'] ?? [], 'root' => $ls['files'] ?? []];
}

// Remove an extra account's access entirely: revoke its refresh token at Google, then delete its stored file.
// Protected accounts (SORKH, BACKUP, and whatever drive-default.json points to) can never be deleted here.
function job_drive_account_delete(array $a): array {
    $acc = da_name((string) ($a['account'] ?? ''));
    $protected = ['SORKH', 'BACKUP'];
    $def = @json_decode((string) @file_get_contents(studio_var('drive-default.json')), true);
    if (is_array($def) && !empty($def['account'])) $protected[] = da_name((string) $def['account']);
    if (in_array($acc, $protected, true)) throw new RuntimeException("account $acc is protected and cannot be deleted");
    $f = studio_var('drive-accounts') . '/' . $acc . '.json';
    $data = @json_decode((string) @file_get_contents($f), true);
    if (!is_array($data) || empty($data['refresh_token'])) throw new RuntimeException("account $acc is not connected");
    [$revoke_http, $r] = studio_http('POST', 'https://oauth2.googleapis.com/revoke',
        ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => (string) $data['refresh_token']]));
    $deleted = @unlink($f);
    studio_log('drive-accounts', "deleted $acc (revoke http=$revoke_http, file=" . ($deleted ? 'removed' : 'missing') . ')');
    return ['account' => $acc, 'revoked' => ($revoke_http === 200), 'revoke_http' => $revoke_http, 'file_deleted' => $deleted];
}

// Seed Drive OAuth files on a fresh host (authenticated door only; never prints secrets).
function job_drive_seed(array $a): array {
    $client = @json_decode((string) ($a['client_json'] ?? ''), true);
    $accData = @json_decode((string) ($a['account_json'] ?? ''), true);
    $def = @json_decode((string) ($a['default_json'] ?? ''), true);
    if (!is_array($client) || empty($client['id']) || empty($client['secret'])) throw new RuntimeException('invalid client_json');
    if (!is_array($accData) || empty($accData['refresh_token'])) throw new RuntimeException('invalid account_json');
    if (!is_array($def) || empty($def['account']) || empty($def['root'])) throw new RuntimeException('invalid default_json');
    $acc = da_name((string) $def['account']);
    $root = trim((string) $def['root']);
    if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $root)) throw new RuntimeException('invalid root id');
    da_write(studio_var('drive-web-client.json'), [
        'id' => (string) $client['id'],
        'secret' => (string) $client['secret'],
        'saved' => (string) ($client['saved'] ?? gmdate('c')),
    ]);
    $dir = studio_var('drive-accounts');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    @chmod($dir, 0700);
    da_write($dir . '/' . $acc . '.json', [
        'refresh_token' => (string) $accData['refresh_token'],
        'email' => (string) ($accData['email'] ?? ''),
        'connected' => (string) ($accData['connected'] ?? gmdate('c')),
    ]);
    da_write(studio_var('drive-default.json'), [
        'account' => $acc,
        'root' => $root,
        'set' => (string) ($def['set'] ?? gmdate('c')),
    ]);
    studio_log('drive-accounts', "seeded $acc");
    return ['account' => $acc, 'root' => $root, 'token_ok' => strlen(drive_token(true)) > 20];
}

// Receive Drive OAuth bundle from the peer bridge (authenticated door only; never prints or logs secrets).
function job_drive_peer_receive(array $a): array {
    $b = @json_decode((string) ($a['bundle_json'] ?? ''), true);
    if (!is_array($b)) throw new RuntimeException('invalid bundle_json');
    if (isset($b['client']) && is_array($b['client'])) {
        $c = $b['client'];
        if (empty($c['id']) || empty($c['secret'])) throw new RuntimeException('invalid client in bundle');
        da_write(studio_var('drive-web-client.json'), [
            'id' => (string) $c['id'],
            'secret' => (string) $c['secret'],
            'saved' => (string) ($c['saved'] ?? gmdate('c')),
        ]);
    }
    $dir = studio_var('drive-accounts');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    @chmod($dir, 0700);
    $verified = [];
    foreach ((array) ($b['accounts'] ?? []) as $rawName => $accData) {
        if (!is_array($accData) || empty($accData['refresh_token'])) continue;
        $acc = da_name((string) $rawName);
        da_write($dir . '/' . $acc . '.json', [
            'refresh_token' => (string) $accData['refresh_token'],
            'email' => (string) ($accData['email'] ?? ''),
            'connected' => (string) ($accData['connected'] ?? gmdate('c')),
        ]);
        $ok = false;
        $err = '';
        try { $ok = strlen(da_token($acc)) > 20; } catch (Throwable $e) { $err = substr($e->getMessage(), 0, 120); }
        $verified[$acc] = ['email' => (string) ($accData['email'] ?? ''), 'token_ok' => $ok] + ($err !== '' ? ['error' => $err] : []);
    }
    if (empty($verified)) throw new RuntimeException('no valid accounts in bundle');
    if (isset($b['default']) && is_array($b['default'])) {
        $def = $b['default'];
        $acc = da_name((string) ($def['account'] ?? ''));
        $root = trim((string) ($def['root'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $root)) throw new RuntimeException('invalid default root');
        da_write(studio_var('drive-default.json'), [
            'account' => $acc,
            'root' => $root,
            'set' => (string) ($def['set'] ?? gmdate('c')),
        ]);
    }
    $writtenPolicy = null;
    if (isset($b['mirror_policy']) && is_array($b['mirror_policy'])) {
        $mp = $b['mirror_policy'];
        $writtenPolicy = [
            'enabled' => !empty($mp['enabled']),
            'source' => da_name((string) ($mp['source'] ?? 'SORKH')),
            'target' => da_name((string) ($mp['target'] ?? 'MOH')),
            'interval_sec' => max(3600, min(86400, (int) ($mp['interval_sec'] ?? 21600))),
            'updated' => gmdate('c'),
        ];
        da_write(studio_var('drive-mirror-policy.json'), $writtenPolicy);
    }
    $defNow = drive_default();
    studio_log('drive-accounts', 'peer-receive accounts=' . implode(',', array_keys($verified)) . ' default=' . ($defNow['account'] ?? 'none'));
    return [
        'host' => da_base(),
        'accounts' => $verified,
        'default' => $defNow,
        'mirror_policy' => $writtenPolicy,
    ];
}

// Push local Drive accounts + default + standby mirror policy to the peer bridge over HTTPS (no secrets returned/logged).
function job_drive_peer_push(array $a): array {
    $self = da_base();
    $defaultPeer = ($self === 'https://studio.hohe1.ir') ? 'https://studio.hohedoc.ir' : 'https://studio.hohe1.ir';
    $peer = rtrim(trim((string) ($a['peer'] ?? $defaultPeer)), '/');
    if (!in_array($peer, ['https://studio.hohe1.ir', 'https://studio.hohedoc.ir'], true) || $peer === $self) {
        throw new RuntimeException('peer must be the other studio bridge');
    }
    $namesRaw = trim((string) ($a['accounts'] ?? 'SORKH,MOH'));
    $names = array_values(array_filter(array_map('trim', explode(',', $namesRaw))));
    if (!$names) throw new RuntimeException('no accounts specified');
    $client = da_client();
    if (!$client) throw new RuntimeException('local web client not saved');
    $accounts = [];
    foreach ($names as $n) {
        $acc = da_name($n);
        $d = @json_decode((string) @file_get_contents(studio_var('drive-accounts') . '/' . $acc . '.json'), true);
        if (!is_array($d) || empty($d['refresh_token'])) throw new RuntimeException("local account $acc missing");
        $accounts[$acc] = $d;
    }
    $def = drive_default();
    if (!$def) throw new RuntimeException('local default Drive not set');
    $bundle = ['client' => $client, 'accounts' => $accounts, 'default' => $def];
    $mp = @json_decode((string) @file_get_contents(studio_var('drive-mirror-policy.json')), true);
    if (is_array($mp)) {
        // Default to standby (enabled=false) on peer so both bridges never double-copy into MOH simultaneously.
        $mp['enabled'] = in_array(strtolower((string) ($a['mirror_enabled'] ?? '0')), ['1', 'true', 'yes'], true);
        $bundle['mirror_policy'] = $mp;
    }
    $stCode = 0; $stBody = null;
    try { [$stCode, $stBody] = studio_http('GET', $peer . '/status.php', [], null, 15); } catch (Throwable $e) { $stBody = $e->getMessage(); }
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    $nonce = (string) ($_SERVER['HTTP_X_STUDIO_NONCE'] ?? '');
    $ref = (string) ($_SERVER['HTTP_X_STUDIO_REF'] ?? '');
    if ($nonce !== '' && $ref !== '') {
        $headers[] = 'X-Studio-Nonce: ' . $nonce;
        $headers[] = 'X-Studio-Ref: ' . $ref;
    } elseif (strlen(studio_secret('ADMIN_KEY')) >= 32) {
        $headers[] = 'X-Studio-Key: ' . studio_secret('ADMIN_KEY');
    }
    $payload = http_build_query([
        'job' => 'drive_peer_receive',
        'bundle_json' => json_encode($bundle, JSON_UNESCAPED_SLASHES),
    ]);
    [$code, $resp] = studio_http('POST', $peer . '/run.php', $headers, $payload, 45);
    studio_log('drive-accounts', "peer-push to=$peer http=$code accounts=" . implode(',', array_keys($accounts)));
    return [
        'source' => $self,
        'peer' => $peer,
        'peer_status_http' => $stCode,
        'peer_version' => is_array($stBody) ? ($stBody['deployed']['version'] ?? null) : null,
        'push_http' => $code,
        'peer_response' => is_array($resp) ? $resp : substr((string) $resp, 0, 300),
    ];
}

