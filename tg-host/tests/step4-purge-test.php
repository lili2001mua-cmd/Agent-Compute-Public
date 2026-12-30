<?php
// Unit test for tg-host Phase 12 (job_step4_purge_channel):
// Verifies tg_mp_with execution, status.json archive message_ids + analysis_message_id,
// messages.search + grouped_id album companions, source chat exclusion, and role fence.

$tmp = sys_get_temp_dir() . '/tg-step4-purge-test-' . getmypid();
@mkdir($tmp . '/var/jobs', 0700, true);
define('TG_BASE', $tmp);
define('TG_REPO', 'owner/repo');

function tg_var(string $rel = ''): string { return TG_BASE . '/var' . ($rel === '' ? '' : '/' . ltrim($rel, '/')); }
function tg_dir(string $p): string { if (!is_dir($p)) @mkdir($p, 0700, true); return $p; }
function tg_read_json(string $p): ?array { return is_file($p) ? (json_decode((string) file_get_contents($p), true) ?: null) : null; }
function tg_write_json(string $p, array $d): void { tg_dir(dirname($p)); file_put_contents($p, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
function tg_log(string $ch, string $msg): void {}
function tg_session_dir(): string { return TG_BASE . '/var/session'; }
function tg_mp_with(string $dir, callable $fn, int $budget = 0): array {
    $GLOBALS['mp_calls'] = ($GLOBALS['mp_calls'] ?? 0) + 1;
    return $fn($GLOBALS['fake_api']);
}
function tg_gh(string $method, string $path): array {
    if (str_contains($path, '/b8860/status.json')) {
        $doc = [
            'key' => 'b8860',
            'archive' => [
                'chat_id' => 3977407606,
                'chat_title' => 'Routine Trainer 1 & 2',
                'message_ids' => [1196],
                'analysis_message_id' => 1197,
            ],
        ];
        return [200, ['content' => base64_encode(json_encode($doc))]];
    }
    if (str_contains($path, '/b9491/status.json')) {
        $doc = [
            'key' => 'b9491',
            'archive' => [
                'link' => 'https://t.me/c/3977407606/1808',
                'forwarded_ids' => [1808, 1808, 1809, 1809],
            ],
        ];
        return [200, ['content' => base64_encode(json_encode($doc))]];
    }
    return [404, null];
}

// Seed allowlist with source (must be ignored) + archive (must be purged)
tg_write_json(tg_var('chain-chats.json'), [
    'chats' => [
        '336056723' => ['kind' => 'source', 'title' => 'Instant Saver'],
        '-1003977407606' => ['kind' => 'archive', 'title' => 'Routine Trainer 1 & 2'],
    ],
]);

$deletedCalls = [];
$GLOBALS['fake_api'] = new class($deletedCalls) {
    public $messages;
    public $channels;
    public function __construct(array &$deletedCalls) {
        $this->messages = new class {
            public function search(...$args): array {
                $q = $args['q'] ?? '';
                if ($q === 'b8860') {
                    return [
                        'messages' => [
                            ['id' => 1196, 'message' => "📦 b8860\nCaption", 'grouped_id' => '99991'],
                            ['id' => 1197, 'message' => "🧾 تحلیلِ کاملِ b8860 تا پیش از نگاشت"],
                        ],
                    ];
                }
                return ['messages' => []];
            }
            public function deleteMessages(...$args): array { return ['pts_count' => 0]; }
        };
        $this->channels = new class($deletedCalls) {
            private $del;
            public function __construct(array &$del) { $this->del = &$del; }
            public function getMessages(...$args): array {
                $ids = $args['id'] ?? [];
                $pool = [
                    1195 => ['id' => 1195, 'message' => '', 'grouped_id' => '99991'],
                    1196 => ['id' => 1196, 'message' => "📦 b8860\nCaption", 'grouped_id' => '99991'],
                    1197 => ['id' => 1197, 'message' => "🧾 تحلیلِ کاملِ b8860 تا پیش از نگاشت"],
                    1198 => ['id' => 1198, 'message' => "📦 b8862\nOther bundle"],
                    1808 => ['id' => 1808, 'message' => 'https://www.instagram.com/reel/DhXyihKRBY0/'],
                    1809 => ['id' => 1809, 'message' => ''],
                ];
                $out = [];
                foreach ($ids as $id) {
                    if (isset($pool[$id])) $out[] = $pool[$id];
                }
                return ['messages' => $out];
            }
            public function deleteMessages(...$args): array {
                $this->del[] = ['channel' => $args['channel'], 'id' => $args['id']];
                return ['pts_count' => count($args['id'] ?? [])];
            }
        };
    }
};

require_once __DIR__ . '/../files/app/jobs/phase12.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { echo "PASS: {$name}\n"; $pass++; }
    else { echo "FAIL: {$name}\n"; $fail++; }
}

// 1) Role fence: read role must be rejected
$rejected = false;
try { job_step4_purge_channel(['key' => 'b8860'], fn($x) => null, 'read'); }
catch (RuntimeException $e) { $rejected = true; }
ok($rejected, 'rejects read role');

// 2) Full purge with internal role: deletes 1195 (album companion), 1196 (main post), 1197 (analysis doc), ignores 1198 & source chat
$res = job_step4_purge_channel(['key' => 'b8860'], fn($x) => null, 'internal');
ok(($GLOBALS['mp_calls'] ?? 0) === 1, 'uses tg_mp_with exactly once');
ok(($res['total_deleted'] ?? 0) === 3, 'deletes 3 messages (album + post + analysis doc)');
ok(($res['deleted_ids']['Routine Trainer 1 & 2'] ?? []) === [1195, 1196, 1197], 'deletes exact IDs [1195, 1196, 1197] and skips 1198');
ok(count($deletedCalls) === 1 && $deletedCalls[0]['channel'] === -1003977407606, 'only touches archive channel, never source chat');

// 3) Button-delivered schema (b9491: archive.link + archive.forwarded_ids, no b9491 caption in search)
$res2 = job_step4_purge_channel(['key' => 'b9491'], fn($x) => null, 'admin');
ok(($res2['total_deleted'] ?? 0) === 2, 'deletes 2 button-delivered messages (1808, 1809) without caption');
ok(($res2['deleted_ids']['Routine Trainer 1 & 2'] ?? []) === [1808, 1809], 'deletes exact forwarded_ids [1808, 1809]');

// Cleanup
exec('rm -rf ' . escapeshellarg($tmp));
echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
