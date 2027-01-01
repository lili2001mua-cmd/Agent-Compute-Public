<?php
// The only jobs the door accepts. role = minimum key role; args = allowlist with type rules; retry = resume after a kill;
// tg = loads MadelineProto (tick.php ends the tick after it: one library instance per process).
return [
    'ping'      => ['role' => 'read',  'args' => [], 'retry' => true],
    'probe'     => ['role' => 'read',  'args' => [], 'retry' => true],
    'calibrate' => ['role' => 'read',  'args' => ['minutes' => 'int:1:25', 'mode' => 'enum:idle,cpu'], 'retry' => false],
    'bigfile'   => ['role' => 'read',  'args' => ['mb' => 'int:1:400'], 'retry' => false],
    // phase 2 — login (never retried: a resent code or a replayed password must never happen behind the user's back)
    'login_start'    => ['role' => 'admin', 'args' => ['reset' => 'enum:0,1'], 'retry' => false, 'tg' => true],
    'login_code'     => ['role' => 'admin', 'args' => ['code' => 'str:[0-9]{5,6}'], 'retry' => false, 'tg' => true],
    'login_password' => ['role' => 'admin', 'args' => ['password' => 'str:.{1,256}'], 'retry' => false, 'tg' => true],
    'login_state'    => ['role' => 'read',  'args' => [], 'retry' => true],
    'tg_self'        => ['role' => 'admin', 'args' => [], 'retry' => true, 'tg' => true],
    // phase 3 — read-only (a read key may only name an allowlisted chat; see phase3.php)
    'read_recent' => ['role' => 'read', 'args' => ['query' => 'str:.{1,80}', 'limit' => 'int:1:500'], 'retry' => true, 'tg' => true],
    'last_video'  => ['role' => 'read', 'args' => ['query' => 'str:.{1,80}', 'max_scan' => 'int:1:2000'], 'retry' => true, 'tg' => true],
    'fetch'       => ['role' => 'read', 'args' => ['target' => 'str:(saved|all|@?[A-Za-z0-9_]{3,64}|-?[0-9]{1,20})', 'per_chat' => 'int:1:3000', 'all_files' => 'enum:0,1'], 'retry' => true, 'tg' => true],
    'batches'     => ['role' => 'read', 'args' => ['query' => 'str:.{1,80}', 'sets' => 'int:1:200', 'scan' => 'int:1:5000', 'offset' => 'int:0:2000', 'sleep' => 'int:0:120', 'dry' => 'enum:0,1'], 'retry' => true, 'tg' => true],
    // phase 5 — delete (admin, fenced: allowlisted chat, host-staged ids only, single-use confirm token)
    'delete'      => ['role' => 'admin', 'args' => ['query' => 'str:.{1,80}', 'ids' => 'str:[0-9]{1,12}(,[0-9]{1,12}){0,59}', 'confirm' => 'str:([0-9a-f]{32})?'], 'retry' => false, 'tg' => true],
    // phase 6 — the four-step chain (chain-host-migration v4): named ops only, lease-bound, never retried blindly (journal in var/ops)
    'chain_ops'   => ['roles' => ['chain'], 'args' => ['run' => 'str:[A-Za-z0-9_.:-]{6,80}', 'lease' => 'int:1:2000000000', 'ops' => 'json'], 'retry' => false, 'tg' => true],
    'chain_alert' => ['roles' => [], 'args' => ['text' => 'str:.{1,1000}'], 'retry' => true, 'tg' => true],
    'chain_admin' => ['roles' => ['admin'], 'args' => ['ops' => 'json'], 'retry' => false, 'tg' => true],
    // phase 8 (B1) — internal only (no door role): the tick enqueues it at the night slot; read-only history, dry plan file
    'host_plan'   => ['roles' => [], 'args' => ['date' => 'str:[0-9]{4}-[0-9]{2}-[0-9]{2}'], 'retry' => true, 'tg' => true],
    // phase 10 (B2) — internal only: mode live, one planned bundle Telegram → Drive per job slice (resumable)
    'host_pull'   => ['roles' => [], 'args' => ['date' => 'str:[0-9]{4}-[0-9]{2}-[0-9]{2}', 'key' => 'str:b[0-9]{1,12}'], 'retry' => true, 'tg' => true],
    // phase 11 — internal only: host-bridge one-button intake, delivery, and temporary Drive link cleanup (zero private Actions)
    'button_intake'       => ['roles' => [], 'args' => ['key' => 'str:(b[0-9]{1,8})?', 'req_id' => 'str:.{0,40}'], 'retry' => true, 'tg' => true],
    'button_deliver'      => ['roles' => [], 'args' => ['key' => 'str:b[0-9]{1,8}'], 'retry' => true, 'tg' => true],
    'button_revoke_drive' => ['roles' => [], 'args' => ['key' => 'str:.{0,20}', 'permissions' => 'json'], 'retry' => true],
    // phase 12 — internal tick + admin: purge a closed bundle's own posts from allowlisted Trainer Telegram channels on Step 4 close
    'step4_purge_channel' => ['roles' => ['admin'], 'args' => ['key' => 'str:b[0-9]{1,8}'], 'retry' => false, 'tg' => true],
    // phase 13 — internal tick + admin: Zero-Secret repo-native delivery (media + analysis + verify + archive + safe source purge + menu sync)
    'repo_deliver'        => ['roles' => ['admin'], 'args' => ['key' => 'str:b[0-9]{1,8}', 'source_message_ids' => 'json', 'purge_source' => 'enum:0,1', 'sync_menu' => 'enum:0,1', 'requested_by' => 'str:.{0,80}'], 'retry' => false, 'tg' => true],
    'menu_sync'           => ['roles' => ['admin'], 'args' => ['budget_s' => 'int:60:240', 'dedupe_key' => 'str:(b[0-9]{1,8})?'], 'retry' => false, 'tg' => true],
];
