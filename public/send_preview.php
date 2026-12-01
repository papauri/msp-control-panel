<?php
// What the preview page frames (app/send_preview.php): ?t=<token>&part=html = the email HTML, &part=pdf&n=<i> = one
// attachment shown inline. GET only, read only: rebuilt from the session snapshot with billing_mail_build(); nothing is
// sent and nothing is written. The email HTML gets a CSP with no script and the sandbox directive.
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/send_preview.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo 'Method not allowed.';
    exit;
}
$tok = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';
$part = isset($_GET['part']) && in_array($_GET['part'], ['html', 'pdf'], true) ? (string)$_GET['part'] : '';
$n = isset($_GET['n']) && is_string($_GET['n']) && ctype_digit($_GET['n']) ? (int)$_GET['n'] : 0;
if ($part !== '') {
    send_preview_frame_headers($part === 'pdf' ? send_preview_pdf_csp() : send_preview_email_csp()); // errors show in the frame too
}
$snap = $part !== '' ? send_preview_get($tok, (int)$admin['id']) : null;
if (!$snap || !billing_has_mail() || ($part === 'pdf' && !billing_has_pdf())) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'This preview has expired. Go back to the page and click Preview again.';
    exit;
}
session_write_close(); // the frames load at the same time and building PDFs takes a while: do not hold the session lock

$b = billing_mail_build($pdo, (string)$snap['kind'], (int)$snap['id'], (array)$snap['opts'], $part === 'pdf');
if (!$b['ok']) {
    http_response_code(409);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'The preview could not be built: ' . $b['error'];
    exit;
}
if ($part === 'pdf') {
    $a = $b['attach'][$n] ?? null;
    if (!$a) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Attachment not found.';
        exit;
    }
    send_preview_stream_pdf((string)$a['bytes'], (string)$a['name']);
}

$logo = function_exists('mail_logo_path') && is_readable(mail_logo_path()) ? (string)file_get_contents(mail_logo_path()) : '';
header('Content-Type: text/html; charset=utf-8');
echo send_preview_email_html((string)$b['html'], $logo);
