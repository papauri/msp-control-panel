<?php
// CLI only (owner 2026-12-04). Emails the problem reports from the businesses that are not sent yet to the support address
// on Settings > Supplier and version (app/report_terms.php rt_report_cron_run: up to 7 days old, a failed one again at
// most once an hour and while fewer than 3 failed sends of it are logged, 10 per run, one run at a time).
// cPanel > Cron Jobs, every 15 minutes:
//   */15 * * * * cd /home/CPANELUSER/msp-control-panel && /usr/local/bin/php scripts/report-mail.php >> logs/report-mail.log 2>&1
// --dry-run lists what it would send and changes nothing.
// Exit code 0 when everything worked (or there was nothing to do), 1 when a send failed or another run held the lock.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/vendor.php';
require_once __DIR__ . '/../app/report_terms.php';

$r = rt_report_cron_run(db(), time(), in_array('--dry-run', $argv, true));
echo date('Y-m-d H:i:s') . ' problem reports: ' . $r['summary'] . "\n";
exit($r['ok'] ? 0 : 1);
