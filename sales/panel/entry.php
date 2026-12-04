<?php
/**
 * The one front controller for the sales screens inside the MSP control panel (SALES_MERGE_PLAN.md S5). Each public entry
 * file (public/sales.php, public/sales-leads.php, ...) defines PM_ENTRY_PAGE and requires this file at top level, so
 * everything here, and the sales/index.php it requires, runs at GLOBAL scope (the sales lib reads $GLOBALS['csrf'] etc.).
 *
 * Order matters:
 *   1. the panel boots and signs in: only a signed-in panel admin (password + 2-step code) gets past auth_require();
 *   2. PM_PANEL_ADMIN and PM_PANEL switch the sales code to the bridge (sales/lib/auth.php, fails closed without them);
 *   3. sales warnings go to logs/sales.log, so the panel's logs/app.log (read by the health page) stays the panel's;
 *   4. the sales-only CSP replaces the panel's for this response only;
 *   5. a GET for a page another entry owns goes there (fixed map only), then the sales app runs.
 */

declare(strict_types=1);

if (!defined('PM_ENTRY_PAGE') || !is_string(PM_ENTRY_PAGE)
    || basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== PM_ENTRY_PAGE) { // only through its own public entry file
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../app/bootstrap.php';
web_boot();
$GLOBALS['PM_PANEL_ADMIN'] = auth_require(db()); // signed out: redirected to login.php and stopped here
define('PM_PANEL', true);

if (is_dir(APP_ROOT . '/logs') && is_writable(APP_ROOT . '/logs')) {
    ini_set('error_log', APP_ROOT . '/logs/sales.log');
}

require __DIR__ . '/routes.php';
header('Content-Security-Policy: ' . pm_route_csp()); // replaces send_security_headers()' CSP (precedent: app/send_preview.php)

$pmRoute = pm_route_decide(PM_ENTRY_PAGE, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET);
if ($pmRoute['status'] === 302) {
    header('Location: ' . $pmRoute['location'], true, 302);
    exit;
}
if ($pmRoute['status'] !== 200) {
    http_response_code($pmRoute['status']);
    exit($pmRoute['status'] === 400 ? 'Bad request.' : '');
}
$_GET = $pmRoute['get'];
unset($pmRoute);

require __DIR__ . '/../index.php';
