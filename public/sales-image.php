<?php
// One sales picture (logo, signature, hero photo) from sales/assets, for a signed-in panel admin only (SALES_MERGE_PLAN.md
// S6). These pictures are written there at run time, so they are served from there, never copied. Read-only: the name
// check is sales/panel/image.php (pm_image_pick); anything it refuses is a 404.
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../sales/panel/image.php';
web_boot();
auth_require(db()); // signed out: redirected to login.php and stopped here
session_write_close(); // read-only: the pictures of one page do not queue on the session lock

$pick = pm_image_pick($_GET['f'] ?? null, APP_ROOT . '/sales/assets');
if ($pick === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $pick['type']);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (string)filesize($pick['path']));
readfile($pick['path']);
