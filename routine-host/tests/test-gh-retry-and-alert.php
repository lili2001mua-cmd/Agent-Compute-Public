<?php
declare(strict_types=1);
// Unit tests for r_gh_get() transient retry and r_format_unknown_alert() grouped notifications.
require_once __DIR__ . '/../files/app/dispatch.php';

$pass = 0;
$fail = 0;

function t_assert(string $label, bool $cond): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$label}\n";
    } else {
        $fail++;
        echo "  ✗ {$label}\n";
    }
}

// 1) Transient HTTP 0 retries once and succeeds with 200
$calls = 0;
$r = r_gh_get('Memory-Workflow/nightly-pool/runs/x.done.json', 'application/vnd.github.raw+json', 2, 0, function () use (&$calls) {
    $calls++;
    return $calls === 1 ? ['code' => 0, 'body' => ''] : ['code' => 200, 'body' => '{"status":"done"}'];
});
t_assert('1) HTTP 0 retries once and returns 200', $calls === 2 && $r['code'] === 200 && $r['body'] === '{"status":"done"}');

// 2) Transient HTTP 502 retries once and returns 404 (absent)
$calls = 0;
$r = r_gh_get('Memory-Workflow/nightly-pool/runs/y.done.json', 'application/vnd.github.raw+json', 2, 0, function () use (&$calls) {
    $calls++;
    return $calls === 1 ? ['code' => 502, 'body' => ''] : ['code' => 404, 'body' => ''];
});
t_assert('2) HTTP 502 retries once and returns 404', $calls === 2 && $r['code'] === 404);

// 3) 404 does NOT retry (only 1 call)
$calls = 0;
$r = r_gh_get('Memory-Workflow/nightly-pool/runs/z.done.json', 'application/vnd.github.raw+json', 2, 0, function () use (&$calls) {
    $calls++;
    return ['code' => 404, 'body' => ''];
});
t_assert('3) HTTP 404 does not retry', $calls === 1 && $r['code'] === 404);

// 4) Persistent 503 stops after max attempts
$calls = 0;
$r = r_gh_get('Memory-Workflow/nightly-pool/runs/w.done.json', 'application/vnd.github.raw+json', 2, 0, function () use (&$calls) {
    $calls++;
    return ['code' => 503, 'body' => ''];
});
t_assert('4) Persistent HTTP 503 stops after 2 attempts', $calls === 2 && $r['code'] === 503);

// 5) Empty list returns null
t_assert('5) Empty unknown list returns null', r_format_unknown_alert([], 'https://routine.hohe1.ir') === null);

// 6) Single run produces concise alert with host label
$m1 = r_format_unknown_alert(['nightly-pool-20261226-0807'], 'https://routine.hohe1.ir');
t_assert('6) Single unknown run includes host and run_id', is_string($m1)
    && str_contains($m1, '(routine.hohe1.ir)')
    && str_contains($m1, 'nightly-pool-20261226-0807')
    && !str_contains($m1, "\n• "));

// 7) Multiple runs produce one grouped alert with deduplication
$m3 = r_format_unknown_alert([
    'nightly-pool-20261226-0307',
    'nightly-pool-20261226-0807',
    'nightly-pool-20261226-0307',
    'nightly-health-weekly-review-20261226-0300',
], 'https://routine.hohedoc.ir');
t_assert('7) Multiple unknown runs grouped into one message with count 3', is_string($m3)
    && str_contains($m3, '(routine.hohedoc.ir)')
    && str_contains($m3, '3 اجرا')
    && substr_count($m3, "\n• ") === 3);

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
