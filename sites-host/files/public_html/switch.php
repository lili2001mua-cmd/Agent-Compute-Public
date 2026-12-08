<?php
declare(strict_types=1);
/**
 * Independent Cluster Switchover & Failover Console UI served directly from sites.hohedoc.ir/switch.php
 * (mirror of stylistcrm/portal/switch/index.html so it works BOTH on switch.stylistcrm.ir AND sites.hohedoc.ir/switch.php).
 */
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
readfile(__DIR__ . '/switch.html');
