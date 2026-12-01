<?php
// Preview before sending (owner 2026-12-01): every manual email (quote, invoice, reminder, receipt, statement, payment
// request) is shown first: To, Copy to, subject, attachment names, the email exactly as billing_mail_build() makes it
// (same $opts as the send) and the PDF attachments inline. "Send now" posts the same fields back to the page's send
// action with a one-time token; "Back to edit" reopens the page with the fields kept.
// The preview never sends and never writes to the database: the snapshot (kind, id, opts, fields) lives in the session
// and public/send_preview.php rebuilds the email/PDF from it on GET (auth_require, read only).

const SEND_PREVIEW_TTL = 3600; // seconds a preview snapshot is kept
const SEND_PREVIEW_MAX = 10;   // snapshots kept per session (oldest dropped)

/** Pure: drops expired and malformed snapshots and keeps the newest SEND_PREVIEW_MAX. */
function send_preview_prune(array $list, int $now): array
{
    foreach ($list as $k => $p) {
        if (!is_string($k) || !is_array($p) || $now - (int)($p['at'] ?? 0) > SEND_PREVIEW_TTL) {
            unset($list[$k]);
        }
    }
    if (count($list) > SEND_PREVIEW_MAX) {
        $list = array_slice($list, -SEND_PREVIEW_MAX, null, true);
    }
    return $list;
}

/** Keeps a snapshot in the session; returns its token. */
function send_preview_save(array $snap, ?int $now = null): string
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = [];
    }
    $now = $now ?? time();
    $tok = bin2hex(random_bytes(16));
    $list = isset($_SESSION['send_preview']) && is_array($_SESSION['send_preview']) ? $_SESSION['send_preview'] : [];
    $list[$tok] = $snap + ['at' => $now];
    $_SESSION['send_preview'] = send_preview_prune($list, $now);
    return $tok;
}

/** The snapshot for $tok if it exists, is fresh and belongs to $adminId; null otherwise. Reads only. */
function send_preview_get(string $tok, int $adminId, ?int $now = null): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $tok) || !isset($_SESSION['send_preview'][$tok]) || !is_array($_SESSION['send_preview'][$tok])) {
        return null;
    }
    $p = $_SESSION['send_preview'][$tok];
    if (($now ?? time()) - (int)($p['at'] ?? 0) > SEND_PREVIEW_TTL || (int)($p['admin'] ?? 0) !== $adminId) {
        return null;
    }
    return $p;
}

/** The fields to put back in a page's form after "Back to edit" ([] when none). */
function send_preview_draft(string $tok, int $adminId, string $page): array
{
    $p = send_preview_get($tok, $adminId);
    return $p && ($p['page'] ?? '') === $page && is_array($p['fields'] ?? null) ? $p['fields'] : [];
}

/**
 * Pure: which step a send form is at. No confirm = 'preview' (show it, send nothing); confirm + a fresh one-time token =
 * 'send'; confirm with a used/unknown token = 'repeat' (a double click or a resubmitted page: never send twice).
 */
function send_preview_step(string $scope, string $confirm, string $once): string
{
    if ($confirm !== '1') {
        return 'preview';
    }
    return billing_once_consume($scope, $once) ? 'send' : 'repeat';
}

/** CSP for the email HTML in the preview frame: inline styles and data: images only, no script, no forms, sandboxed. */
function send_preview_email_csp(): string
{
    return "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'; "
        . "frame-ancestors 'self'; sandbox";
}

/** CSP for a PDF shown inline (the browser's PDF viewer needs 'self'); framing only by this site. */
function send_preview_pdf_csp(): string
{
    return "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";
}

/** Pure: the logo is cid: in the real email (mailer.php embeds it); a browser shows it only as a data: URI. Display only. */
function send_preview_email_html(string $html, string $logoBytes): string
{
    $cid = 'cid:' . (defined('MAIL_LOGO_CID') ? MAIL_LOGO_CID : 'pmit-logo');
    if ($logoBytes === '') {
        return $html;
    }
    return str_replace($cid, 'data:image/png;base64,' . base64_encode($logoBytes), $html);
}

/** Pure: hidden inputs for the posted fields (values escaped). */
function send_preview_hidden(array $fields): string
{
    $h = '';
    foreach ($fields as $k => $v) {
        if (is_string($k) && (is_string($v) || is_int($v))) {
            $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
        }
    }
    return $h;
}

/** Replaces the page security headers so this response may be framed by this site only. */
function send_preview_frame_headers(string $csp): void
{
    header('Content-Security-Policy: ' . $csp);
    header('X-Frame-Options: SAMEORIGIN');
    header('Cache-Control: no-store, private');
}

/** Streams a PDF to show in the browser (not a download) and ends the request. */
function send_preview_stream_pdf(string $bytes, string $filename): void
{
    $safe = preg_replace('/[^A-Za-z0-9 ._-]/', '', $filename);
    send_preview_frame_headers(send_preview_pdf_csp());
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $safe . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

/**
 * Shows the preview page and ends the request. Nothing is sent and nothing is written to the database.
 * $p: kind, id, opts (exactly the send's), scope (one-time token scope the send consumes), url (the page; the form posts
 * there and "Back to edit" returns there), anchor, page (document|client|statement), title, fields (the posted fields
 * to post again: action, id, to, cc, message, ...).
 */
function send_preview_show(PDO $pdo, array $p, int $adminId): void
{
    $b = billing_mail_build($pdo, (string)$p['kind'], (int)$p['id'], (array)$p['opts'], false);
    $tok = send_preview_save(['kind' => (string)$p['kind'], 'id' => (int)$p['id'], 'opts' => (array)$p['opts'], 'admin' => $adminId,
        'page' => (string)$p['page'], 'fields' => (array)$p['fields']]);
    $url = (string)$p['url'];
    $back = $url . (strpos($url, '?') === false ? '?' : '&') . 'draft=' . $tok . (string)($p['anchor'] ?? '');
    $part = 'send_preview.php?t=' . $tok . '&part=';

    view_head('Preview - ' . (string)$p['title']);
    echo view_page_head('Preview: ' . e((string)$p['title']), 'Nothing has been sent yet. Check the email and the attachment, then click Send now.');
    if (!$b['ok']) {
        echo '<p class="flash flash-error">' . e($b['error']) . '</p>'
            . '<div class="bill-actions"><a class="button secondary" href="' . e($back) . '">Back to edit</a></div>';
        view_foot();
        exit;
    }
    $once = billing_once_issue((string)$p['scope']);
    $actions = '<div class="bill-actions"><form method="post" action="' . e($url) . '" class="inline js-once">' . csrf_field()
        . send_preview_hidden((array)$p['fields']) . '<input type="hidden" name="confirm" value="1">'
        . '<input type="hidden" name="once" value="' . e($once) . '"><button type="submit">Send now</button></form>'
        . '<a class="button secondary" href="' . e($back) . '">Back to edit</a></div>';
    $names = (array)$b['names'];
    echo '<section class="card"><h2>Who gets it</h2><dl class="au-preview">'
        . '<dt>To</dt><dd>' . ($b['to'] ? e(implode(', ', (array)$b['to'])) : view_empty()) . '</dd>'
        . '<dt>Copy to</dt><dd>' . ($b['cc'] ? e(implode(', ', (array)$b['cc'])) : view_empty()) . '</dd>'
        . '<dt>Subject</dt><dd>' . e($b['subject']) . '</dd>'
        . '<dt>Attachments</dt><dd>' . ($names ? e(implode(', ', $names)) : 'None') . '</dd>'
        . '</dl>' . $actions . '</section>';
    echo '<section class="card"><h2>The email</h2><p class="muted">As the client will see it. Links in the preview do not open.</p>'
        . '<iframe class="preview-mail" sandbox="" referrerpolicy="no-referrer" title="Email preview" src="' . e($part . 'html') . '"></iframe></section>';
    if ($names) {
        echo '<section class="card"><h2>' . (count($names) === 1 ? 'Attachment' : 'Attachments') . '</h2>';
        foreach ($names as $i => $name) {
            $src = e($part . 'pdf&n=' . (int)$i);
            $frame = '<iframe class="preview-pdf" title="' . e($name) . '" src="' . $src . '"' . ($i > 0 ? ' loading="lazy"' : '') . '></iframe>'
                . '<p><a href="' . $src . '" target="_blank" rel="noopener">Open ' . e($name) . ' in a new tab</a></p>';
            echo $i === 0 ? '<h3>' . e($name) . '</h3>' . $frame : '<details><summary>' . e($name) . '</summary>' . $frame . '</details>';
        }
        echo '</section>';
    }
    echo '<div class="preview-foot">' . $actions . '</div>';
    echo '<script src="assets/billing.js" defer></script>';
    view_foot();
    exit;
}
