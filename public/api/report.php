<?php
// Problem report from a business's staff (owner 2026-12-03, app/report_terms.php). POST JSON only, no cookies, no sessions.
// Same key and domain check as api/licence.php (hms_authenticate). The hotel posts it server-side; a browser never calls this.
// Request: {"tenant", "domain", "key", "report": {"subject" (required), "message" (required), "page", "browser",
//           "user": {"name", "username", "role", "email"}, "version", "errors": [up to 10 strings]}}
// Response: {"ok": true, "ref": <id>} | 403 {"error":"off"} when Report a problem is off for the business | 400 bad_request.
// The report is stored first and answered; the email to the supplier's support address goes AFTER the answer is sent
// (the hotel never waits for mail). Nothing in the answer is an instruction to the hotel.

require_once __DIR__ . '/../../app/bootstrap.php';

/** Sends the JSON answer. Ends the script unless $keepGoing (then the caller lets the hotel go and sends the email). */
function report_reply(int $code, array $body, bool $keepGoing = false): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    if (!$keepGoing) {
        exit;
    }
}

set_exception_handler(function ($e) {
    error_log('report exception: ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) {
        report_reply(500, ['error' => 'unavailable']);
    }
    exit;
});

if (!is_https() && !in_array(client_ip(), ['127.0.0.1', '::1'], true)) {
    report_reply(403, ['error' => 'https_required']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    report_reply(405, ['error' => 'method']);
}
if (strpos(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json') !== 0) {
    report_reply(415, ['error' => 'content_type']);
}
$raw = file_get_contents('php://input', false, null, 0, RT_REPORT_BODY_MAX + 1);
if ($raw === false || $raw === '' || strlen($raw) > RT_REPORT_BODY_MAX) {
    report_reply(400, ['error' => 'bad_request']);
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    report_reply(400, ['error' => 'bad_request']);
}

$pdo = db();
if (!rate_limit_hit($pdo, 'rep-ip:' . client_ip(), 30, 3600)) {
    report_reply(429, ['error' => 'rate_limited']);
}
$tenant = hms_authenticate($pdo, $in);
if ($tenant === null) {
    report_reply(403, ['error' => 'denied']);
}
if (!rate_limit_hit($pdo, 'rep-t:' . sha1((string)$tenant['id']), 20, 3600)) {
    report_reply(429, ['error' => 'rate_limited']);
}
// Before migration 018 the column is missing: no table to store in, so the button is treated as off.
if (!array_key_exists('report_enabled', $tenant) || (int)$tenant['report_enabled'] !== 1) {
    report_reply(403, ['error' => 'off']);
}
$clean = rt_clean_report($in['report'] ?? null);
if ($clean === null) {
    report_reply(400, ['error' => 'bad_request']);
}
$id = rt_report_store($pdo, (int)$tenant['id'], $clean, client_ip(), time());
try {
    audit_log($pdo, null, 'problem_reported', (int)$tenant['id'], null, ['report' => $id, 'subject' => $clean['subject']]);
} catch (Throwable $e) {
    error_log('report audit: ' . get_class($e));
}

report_reply(200, ['ok' => true, 'ref' => $id], true);
// Let the hotel go first. When this server cannot do that, the email is not sent now: the report stays "Not sent yet" and
// the cron scripts/report-mail.php sends it, or the owner does from Problem reports (the hotel's answer must never wait for mail).
if (backup_finish_response()) {
    @set_time_limit(60);
    rt_report_send_mail($pdo, $id, 0);
}
exit;
