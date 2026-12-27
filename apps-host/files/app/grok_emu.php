<?php
// grok_emu.php — Universal Android Emulator Bridge for ALL AI employees in the holding.
// Proxies Grok Build Cloud Agents API (api.cursor.com) from apps.hohedoc.ir so EVERY AI employee
// (ChatGPT, Claude, Gemini, Grok, Codex, Cursor) can launch and drive the KVM Android emulator
// using only repo-native pass auth (X-Apps-Nonce / X-Apps-Ref), with ZERO API keys in GitHub or AI chats.
//
// Secret: GROK_BUILD_API_KEY (or CURSOR_API_KEY fallback) — stored ONLY on-host in
// <home>/holding-vault/grok-build-api-key.php (synced to ../secrets-extra-vault.php by tick.php)
// or ../secrets-extra.php (0600). NEVER logged, NEVER returned.

const GROK_EMU_API_BASE = 'https://api.cursor.com';
const GROK_EMU_DEFAULT_ENV = 'android-emulator';
const GROK_EMU_ID_RE = '/^[A-Za-z0-9._-]{4,120}$/';
const GROK_EMU_ENV_RE = '/^[A-Za-z0-9._-]{1,80}$/';

function grok_emu_api_key(): string {
    $k = trim(apps_secret('GROK_BUILD_API_KEY'));
    if ($k === '') $k = trim(apps_secret('CURSOR_API_KEY'));
    return $k;
}

function grok_emu_auth_headers(string $key): array {
    return [
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
}

function grok_emu_require_key(): string {
    $key = grok_emu_api_key();
    if ($key === '') {
        throw new RuntimeException('GROK_BUILD_API_KEY not configured on apps-host (save in holding-vault/grok-build-api-key.php or secrets-extra.php)');
    }
    return $key;
}

function grok_emu_check_id(string $id, string $label = 'agent_id'): string {
    $id = trim($id);
    if (!preg_match(GROK_EMU_ID_RE, $id)) {
        throw new RuntimeException("invalid $label");
    }
    return $id;
}

/** Probe key presence and (when key exists) verify live auth against Grok Build Cloud Agents API. */
function job_emu_probe(array $a): array {
    $key = grok_emu_api_key();
    if ($key === '') {
        return [
            'ok' => false,
            'key_configured' => false,
            'default_env' => GROK_EMU_DEFAULT_ENV,
            'note' => 'Place GROK_BUILD_API_KEY in holding-vault/grok-build-api-key.php (or apps-host/secrets-extra.php)',
        ];
    }
    [$code, $body] = apps_http('GET', GROK_EMU_API_BASE . '/v1/agents?limit=1', grok_emu_auth_headers($key), null, 25);
    $ok = ($code >= 200 && $code < 300);
    return [
        'ok' => $ok,
        'key_configured' => true,
        'default_env' => GROK_EMU_DEFAULT_ENV,
        'http' => $code,
        'agents_reachable' => $ok,
        'error' => $ok ? null : (is_array($body) ? ($body['error'] ?? $body['message'] ?? 'http ' . $code) : substr((string) $body, 0, 200)),
    ];
}

/**
 * Launch a new Cloud Agent on the named Android emulator environment (nested virtualization / KVM).
 * Params:
 *   prompt (required): task/test scenario for the emulator agent
 *   env_name (optional, default "android-emulator"): named Cloud Agent environment in Grok Build
 *   apk_url (optional): public/relay https URL of the APK to download, install, and test
 *   model (optional): explicit first-party model ID; omitted = account/env default (avoids 3rd-party surcharges)
 *   name (optional): display name (<= 100 chars)
 *   requester (optional): AI employee name for audit trail (e.g. chatgpt, gemini, claude)
 */
function job_emu_launch(array $a): array {
    $key = grok_emu_require_key();
    $prompt = trim((string) ($a['prompt'] ?? ''));
    if ($prompt === '' || strlen($prompt) > 24000) {
        throw new RuntimeException('prompt is required (1..24000 bytes)');
    }

    $envName = trim((string) ($a['env_name'] ?? GROK_EMU_DEFAULT_ENV));
    if ($envName === '') $envName = GROK_EMU_DEFAULT_ENV;
    if (!preg_match(GROK_EMU_ENV_RE, $envName)) {
        throw new RuntimeException('invalid env_name');
    }

    $apkUrl = trim((string) ($a['apk_url'] ?? ''));
    if ($apkUrl !== '') {
        if (!preg_match('#^https://[^\s<>"\']{8,2000}$#', $apkUrl)) {
            throw new RuntimeException('apk_url must be a valid https:// URL');
        }
    }

    $model = trim((string) ($a['model'] ?? ''));
    $allowThirdParty = !empty($a['allow_third_party']) && (string) $a['allow_third_party'] !== '0';
    if ($model !== '' && !$allowThirdParty) {
        // Guard against accidental prepaid API charges from third-party models on The X Subscription.
        if (preg_match('/^(claude|gpt|gemini|o1|o3|o4)/i', $model)) {
            throw new RuntimeException('third-party model blocked by default to avoid prepaid surcharge (use a first-party Grok/Composer model or pass allow_third_party=1)');
        }
    }

    $requester = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($a['requester'] ?? 'holding-ai'));
    $fullPrompt = $prompt;
    if ($apkUrl !== '') {
        $fullPrompt = "Target APK URL: {$apkUrl}\n"
            . "Download the APK, boot the Android emulator (AVD holding_pixel with KVM), install the APK via adb, execute the scenario below, save screenshots & logcat, then shut down the emulator cleanly with `adb emu kill`.\n\n"
            . $prompt;
    }

    $payload = [
        'prompt' => ['text' => $fullPrompt],
        'env' => ['type' => 'cloud', 'name' => $envName],
    ];
    if ($model !== '') {
        $payload['model'] = ['id' => $model];
    }
    $name = trim((string) ($a['name'] ?? ''));
    if ($name !== '') {
        $payload['name'] = substr($name, 0, 100);
    }

    [$code, $body] = apps_http(
        'POST',
        GROK_EMU_API_BASE . '/v1/agents',
        grok_emu_auth_headers($key),
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        45
    );
    if ($code < 200 || $code >= 300 || !is_array($body)) {
        $err = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300);
        throw new RuntimeException("Grok Build launch failed (HTTP $code): $err");
    }

    $agent = is_array($body['agent'] ?? null) ? $body['agent'] : $body;
    $run = is_array($body['run'] ?? null) ? $body['run'] : [];
    $agentId = (string) ($agent['id'] ?? '');
    apps_log('grok-emu', "launch by=$requester env=$envName agent=$agentId");

    return [
        'ok' => true,
        'agent_id' => $agentId,
        'run_id' => (string) ($run['id'] ?? $agent['latestRunId'] ?? ''),
        'status' => (string) ($agent['status'] ?? $run['status'] ?? ''),
        'run_status' => (string) ($run['status'] ?? ''),
        'url' => (string) ($agent['url'] ?? ''),
        'env_name' => $envName,
    ];
}

/** Poll status of an emulator Cloud Agent (and optionally its latest run). */
function job_emu_status(array $a): array {
    $key = grok_emu_require_key();
    $agentId = grok_emu_check_id((string) ($a['agent_id'] ?? ''));

    [$code, $body] = apps_http('GET', GROK_EMU_API_BASE . '/v1/agents/' . rawurlencode($agentId), grok_emu_auth_headers($key), null, 30);
    if ($code < 200 || $code >= 300 || !is_array($body)) {
        $err = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300);
        throw new RuntimeException("Grok Build status failed (HTTP $code): $err");
    }

    $res = [
        'ok' => true,
        'agent_id' => (string) ($body['id'] ?? $agentId),
        'name' => (string) ($body['name'] ?? ''),
        'status' => (string) ($body['status'] ?? ''),
        'latest_run_id' => (string) ($body['latestRunId'] ?? ''),
        'url' => (string) ($body['url'] ?? ''),
        'updated_at' => (string) ($body['updatedAt'] ?? ''),
    ];

    if ($res['latest_run_id'] !== '') {
        [$rcode, $rbody] = apps_http(
            'GET',
            GROK_EMU_API_BASE . '/v1/agents/' . rawurlencode($agentId) . '/runs/' . rawurlencode($res['latest_run_id']),
            grok_emu_auth_headers($key),
            null,
            25
        );
        if ($rcode >= 200 && $rcode < 300 && is_array($rbody)) {
            $res['run'] = $rbody;
        }
    }
    return $res;
}

/** Send a follow-up (or live steer) prompt to an existing emulator Cloud Agent. */
function job_emu_followup(array $a): array {
    $key = grok_emu_require_key();
    $agentId = grok_emu_check_id((string) ($a['agent_id'] ?? ''));
    $prompt = trim((string) ($a['prompt'] ?? ''));
    if ($prompt === '' || strlen($prompt) > 24000) {
        throw new RuntimeException('prompt is required (1..24000 bytes)');
    }

    $payload = ['prompt' => ['text' => $prompt]];
    if (!empty($a['steer']) && (string) $a['steer'] !== '0') {
        $payload['delivery'] = 'steer';
    }

    [$code, $body] = apps_http(
        'POST',
        GROK_EMU_API_BASE . '/v1/agents/' . rawurlencode($agentId) . '/runs',
        grok_emu_auth_headers($key),
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        35
    );
    if ($code < 200 || $code >= 300 || !is_array($body)) {
        $err = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300);
        throw new RuntimeException("Grok Build followup failed (HTTP $code): $err");
    }

    return [
        'ok' => true,
        'agent_id' => $agentId,
        'response' => $body,
    ];
}

/** List artifacts (screenshots, videos, logs) produced by an emulator Cloud Agent. */
function job_emu_artifacts(array $a): array {
    $key = grok_emu_require_key();
    $agentId = grok_emu_check_id((string) ($a['agent_id'] ?? ''));

    // Try v1 artifacts first, fall back to v0 artifacts endpoint documented by SpaceXSI.
    [$code, $body] = apps_http('GET', GROK_EMU_API_BASE . '/v1/agents/' . rawurlencode($agentId) . '/artifacts', grok_emu_auth_headers($key), null, 30);
    if ($code === 404) {
        [$code, $body] = apps_http('GET', GROK_EMU_API_BASE . '/v0/agents/' . rawurlencode($agentId) . '/artifacts', grok_emu_auth_headers($key), null, 30);
    }
    if ($code < 200 || $code >= 300 || !is_array($body)) {
        $err = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300);
        throw new RuntimeException("Grok Build artifacts failed (HTTP $code): $err");
    }

    return [
        'ok' => true,
        'agent_id' => $agentId,
        'artifacts' => $body['artifacts'] ?? $body['items'] ?? $body,
    ];
}
