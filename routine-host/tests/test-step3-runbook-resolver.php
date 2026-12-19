<?php
// Offline test of the step-3 runbook resolver. No network: r_gh_get is stubbed.
define('R_ROOT', sys_get_temp_dir());
function r_log(string $m): void { $GLOBALS['logs'][] = $m; }
function r_gh_get(string $path, string $accept = ''): array { return $GLOBALS['fake'] ?? ['code' => 0, 'body' => '']; }
// Load only the resolver functions from step3-fire.php (the file's top requires dispatch.php).
$src = file_get_contents(__DIR__ . '/../files/app/step3-fire.php');
preg_match('/const F_STEP3_DEFAULT_RUNBOOK.*?^}\n\nfunction f_step3_runbook\(\): string \{.*?^}\n/ms', $src, $m);
eval($m[0]);
$fail = 0; $n = 0;
function ck(string $name, $got, $want): void { global $fail, $n; $n++; if ($got === $want) echo "ok   $name\n"; else { $fail++; echo "FAIL $name got=$got\n"; } }
$live = json_decode((isset($argv[1]) ? file_get_contents($argv[1]) : file_get_contents(__DIR__ . '/fixtures/step3-executor.sample.json')), true);
ck('live key active=grok -> pool-step3-grok.md', f_step3_runbook_from($live), 'Memory-Routine-Runbook/pool-step3-grok.md');
ck('other active executor with its own runbook', f_step3_runbook_from(['active'=>'codex','executors'=>['codex'=>['status'=>'active','runbook'=>'Memory-Routine-Runbook/pool-step3-codex.md']]]), 'Memory-Routine-Runbook/pool-step3-codex.md');
ck('active executor without runbook -> default', f_step3_runbook_from(['active'=>'claude','executors'=>['claude'=>['status'=>'locked']]]), 'Memory-Routine-Runbook/pool-step3-grok.md');
ck('path traversal rejected', f_step3_runbook_from(['active'=>'x','executors'=>['x'=>['runbook'=>'Memory-Routine-Runbook/../../etc/passwd.md']]]), 'Memory-Routine-Runbook/pool-step3-grok.md');
ck('outside folder rejected', f_step3_runbook_from(['active'=>'x','executors'=>['x'=>['runbook'=>'Sys.scripts/evil.md']]]), 'Memory-Routine-Runbook/pool-step3-grok.md');
ck('null config -> default', f_step3_runbook_from(null), 'Memory-Routine-Runbook/pool-step3-grok.md');
$GLOBALS['fake'] = ['code'=>200,'body'=>json_encode($live)];
ck('fetch 200 live -> grok', f_step3_runbook(), 'Memory-Routine-Runbook/pool-step3-grok.md');
$GLOBALS['fake'] = ['code'=>404,'body'=>''];
ck('fetch 404 -> default', f_step3_runbook(), 'Memory-Routine-Runbook/pool-step3-grok.md');
$GLOBALS['fake'] = ['code'=>200,'body'=>'{bad json'];
ck('bad json -> default', f_step3_runbook(), 'Memory-Routine-Runbook/pool-step3-grok.md');
echo "checks: $n · failed: $fail\n";
exit($fail ? 1 : 0);
