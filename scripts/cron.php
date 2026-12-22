<?php
declare(strict_types=1);
// CLI cron: php scripts/cron.php  (suggested daily) — prunes rate-limit rows.
// No provider/email jobs exist: those services are not connected.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/lib.php';
$r = run_cron(db());
echo 'rate_limits_pruned=' . $r['rate_limits_pruned'] . PHP_EOL;
