<?php
declare(strict_types=1);
/**
 * Unit tests for code_parity_audit.php (read-only SHA-256 code parity comparator).
 */
require_once __DIR__ . '/../files/app/lib.php';
require_once __DIR__ . '/../files/app/code_parity_audit.php';

$pass = 0;
$fail = 0;
function cp_assert(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { echo "  [PASS] $name\n"; $pass++; }
    else { echo "  [FAIL] $name\n"; $fail++; }
}

echo "=== Code Parity Audit Unit Tests ===\n";

// 1) Identical maps with host-local config differences -> all_match = true
$p1 = [
    'core/Sms.php'                => 'aaa',
    'api/sync-ping.php'           => 'bbb',
    'config/database.php'         => 'host1-db-secret',
    'config/node-role.local.php'  => 'host1',
    'assets/js/ticktime.js'       => 'huge-legacy',
    'legacy.php.bak'              => 'old-bak',
];
$s1 = [
    'core/Sms.php'                => 'aaa',
    'api/sync-ping.php'           => 'bbb',
    'config/database.php'         => 'host2-db-secret',
    'config/node-role.local.php'  => 'host2',
];
$r1 = code_parity_compare_maps($p1, $s1);
cp_assert($r1['all_match'] === true && $r1['matched'] === 2 && $r1['mismatches'] === 0, 'Identical code maps ignore host-local configs and .bak files');

// 2) Modified file + missing file -> detected accurately
$p2 = [
    'core/Sms.php'        => 'aaa-new',
    'core/SmsCredit.php'  => 'ccc',
    'api/sync-ping.php'   => 'bbb',
];
$s2 = [
    'core/Sms.php'        => 'aaa-old',
    'api/sync-ping.php'   => 'bbb',
    'extra/orphan.php'    => 'ddd',
];
$r2 = code_parity_compare_maps($p2, $s2);
cp_assert($r2['all_match'] === false && $r2['mismatches'] === 3, 'Detects differ + only_in_primary + only_in_standby');
cp_assert($r2['differ'] === ['core/Sms.php'], 'Identifies exact differing filename');
cp_assert($r2['only_in_primary'] === ['core/SmsCredit.php'], 'Identifies file missing on standby');
cp_assert($r2['only_in_standby'] === ['extra/orphan.php'], 'Identifies file missing on primary');

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
