<?php
// Preview before sending (app/send_preview.php). Pure tests only: no database, nothing is built or sent.
//   php scripts/tests/send_preview_test.php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/view.php';
require __DIR__ . '/../../app/domain.php';
require __DIR__ . '/../../app/status.php';
require __DIR__ . '/../../app/catalog.php';
require __DIR__ . '/../../app/tenants.php';
require __DIR__ . '/../../app/billing.php'; // billing_once_issue / billing_once_consume
require __DIR__ . '/../../app/send_preview.php';

$_SESSION = [];
$now = 1_800_000_000;

// --- Snapshots: save, read back, owner, expiry, cap ---
$tok = send_preview_save(['kind' => 'invoice', 'id' => 7, 'opts' => ['to' => ['a@b.mw']], 'admin' => 3, 'page' => 'document',
    'fields' => ['action' => 'send', 'id' => '7', 'to' => 'a@b.mw', 'cc' => '', 'message' => 'Hi']], $now);
t_ok('token is 32 hex', (bool)preg_match('/^[a-f0-9]{32}$/D', $tok));
$snap = send_preview_get($tok, 3, $now + 10);
t_eq('snapshot kind kept', 'invoice', $snap['kind'] ?? null);
t_eq('snapshot opts kept exactly', ['to' => ['a@b.mw']], $snap['opts'] ?? null);
t_eq('another admin cannot read it', null, send_preview_get($tok, 4, $now + 10));
t_eq('expired after the TTL', null, send_preview_get($tok, 3, $now + SEND_PREVIEW_TTL + 1));
t_ok('still there at exactly the TTL (inclusive end)', send_preview_get($tok, 3, $now + SEND_PREVIEW_TTL) !== null);
t_eq('unknown token', null, send_preview_get(str_repeat('a', 32), 3, $now));
t_eq('malformed token', null, send_preview_get('../' . $tok, 3, $now));
t_eq('empty token', null, send_preview_get('', 3, $now));

$list = ['x' => ['at' => $now - SEND_PREVIEW_TTL - 1], 'y' => ['at' => $now], 'z' => 'junk', 5 => ['at' => $now]];
t_eq('prune drops expired, malformed and non-string keys', ['y'], array_keys(send_preview_prune($list, $now)));
$many = [];
for ($i = 0; $i < SEND_PREVIEW_MAX + 3; $i++) {
    $many['k' . $i] = ['at' => $now];
}
$kept = send_preview_prune($many, $now);
t_eq('prune keeps the newest ' . SEND_PREVIEW_MAX, SEND_PREVIEW_MAX, count($kept));
t_ok('the oldest are dropped first', !isset($kept['k0']) && isset($kept['k' . (SEND_PREVIEW_MAX + 2)]));

// --- Back to edit: fields only for the right page ---
$_SESSION['send_preview'][$tok]['at'] = time();
t_eq('draft for its page', 'Hi', send_preview_draft($tok, 3, 'document')['message'] ?? null);
t_eq('no draft for another page', [], send_preview_draft($tok, 3, 'statement'));
t_eq('no draft for another admin', [], send_preview_draft($tok, 9, 'document'));

// --- Steps: preview never consumes the token; a second Send now never sends twice ---
$once = billing_once_issue('send_doc_7');
t_eq('no confirm = preview', 'preview', send_preview_step('send_doc_7', '', $once));
t_eq('preview did not use the token', 'send', send_preview_step('send_doc_7', '1', $once));
t_eq('double click = repeat (not sent twice)', 'repeat', send_preview_step('send_doc_7', '1', $once));
t_eq('token from another document refused', 'repeat', send_preview_step('send_doc_8', '1', billing_once_issue('send_doc_7')));
t_eq('confirm without a token refused', 'repeat', send_preview_step('send_doc_7', '1', ''));
t_eq('confirm must be exactly 1', 'preview', send_preview_step('send_doc_7', 'yes', billing_once_issue('send_doc_7')));

// --- Headers: the email frame runs no script and may only be framed by this site ---
$csp = send_preview_email_csp();
t_ok('email CSP: default-src none', strpos($csp, "default-src 'none'") === 0);
t_ok('email CSP: no script source at all', stripos($csp, 'script') === false && stripos($csp, 'unsafe-eval') === false);
t_ok('email CSP: sandbox directive', (bool)preg_match('/(^|;\s*)sandbox\s*$/', $csp));
t_ok('email CSP: framed by this site only', strpos($csp, "frame-ancestors 'self'") !== false);
t_ok('email CSP: no forms, no remote images', strpos($csp, "form-action 'none'") !== false && strpos($csp, 'img-src data:;') !== false);
$pcsp = send_preview_pdf_csp();
t_ok('PDF CSP: framed by this site only', strpos($pcsp, "frame-ancestors 'self'") !== false && strpos($pcsp, "'none'") === false);
t_ok('PDF CSP: no script loosening', stripos($pcsp, 'script') === false && stripos($pcsp, 'unsafe') === false);

// --- Logo: cid: becomes a data: URI in the preview copy only ---
$html = '<p style="color:red">Hi</p><img src="cid:pmit-logo" alt="x">'; // MAIL_LOGO_CID (mailer.php)
$shown = send_preview_email_html($html, "\x89PNG");
t_ok('logo shown as data URI', strpos($shown, 'src="data:image/png;base64,' . base64_encode("\x89PNG") . '"') !== false);
t_ok('no cid left', strpos($shown, 'cid:') === false);
t_ok('the rest of the email unchanged', strpos($shown, '<p style="color:red">Hi</p>') === 0);
t_eq('no logo file = unchanged', $html, send_preview_email_html($html, ''));

// --- Hidden fields: escaped, arrays skipped ---
$h = send_preview_hidden(['to' => 'a@b.mw', 'message' => "\"><script>x</script>", 'bad' => ['x'], 'id' => 7]);
t_ok('values escaped', strpos($h, '<script>') === false && strpos($h, '&quot;&gt;&lt;script&gt;') !== false);
t_ok('array values skipped', strpos($h, 'name="bad"') === false);
t_ok('int kept', strpos($h, 'name="id" value="7"') !== false);
t_eq('three inputs', 3, substr_count($h, '<input'));

t_done('send_preview');
