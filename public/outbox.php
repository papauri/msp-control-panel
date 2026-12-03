<?php
// Outbox (BILLING.md Part 2): automated emails waiting for the owner (Send / Skip, optional personal note), failed ones to
// retry, and the history of what went out automatically or by hand from here.
require_once __DIR__ . '/../app/bootstrap.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);
$adminId = (int)$admin['id'];
require_once __DIR__ . '/../app/billing_mail.php';
if (is_file(__DIR__ . '/../app/clients.php')) {
    require_once __DIR__ . '/../app/clients.php';
}

require_once __DIR__ . '/../app/email_log.php';

$tab = 'waiting';
if (isset($_GET['tab']) && is_string($_GET['tab']) && in_array($_GET['tab'], ['history', 'sent'], true)) {
    $tab = $_GET['tab'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $id = isset($_POST['id']) && is_string($_POST['id']) && ctype_digit($_POST['id']) ? (int)$_POST['id'] : 0;
    $note = isset($_POST['note']) && is_string($_POST['note']) ? mb_substr(trim($_POST['note']), 0, 2000) : '';
    if ($id <= 0 || !in_array($action, ['send', 'skip', 'delete'], true)) {
        http_response_code(400);
        echo 'Invalid request.';
        exit;
    }
    if ($action === 'delete') {
        // the whole row goes, its dedupe key too: the same email may be prepared again if its event happens again
        $err = outbox_delete($pdo, $id, $adminId);
        flash_set($err === '' ? 'ok' : 'error', $err === '' ? 'Deleted from the Outbox.' : 'Not deleted: ' . $err);
        header('Location: outbox.php' . (isset($_POST['tab']) && $_POST['tab'] === 'history' ? '?tab=history' : ''));
        exit;
    }
    $r = outbox_decide($pdo, $id, $action, $adminId, $note);
    if ($r['ok']) {
        flash_set('ok', $action === 'skip' ? 'Skipped: nothing was sent.'
            : 'Sent to ' . implode(', ', (array)($r['to'] ?? [])) . (!empty($r['test']) ? ' (test mode: it went to the MAIL_TEST_TO address only).' : '.'));
    } else {
        flash_set('error', ($action === 'skip' ? 'Not skipped: ' : 'Not sent: ') . $r['error']);
    }
    header('Location: outbox.php');
    exit;
}

$counts = outbox_counts($pdo);
$hasClientPage = is_file(__DIR__ . '/client.php');
$clientLink = static function (array $o) use ($hasClientPage): string {
    $name = (string)($o['client_name'] ?? '');
    if ($name === '') {
        return view_empty();
    }
    return $hasClientPage && !empty($o['client_id']) ? '<a href="client.php?id=' . (int)$o['client_id'] . '">' . e($name) . '</a>' : e($name);
};
$docLink = static function (array $o): string {
    if (empty($o['document_id']) || (string)($o['document_number'] ?? '') === '') {
        return '';
    }
    $word = ($o['document_kind'] ?? '') === 'quote' ? 'Quotation ' : 'Invoice ';
    return '<a href="document.php?id=' . (int)$o['document_id'] . '">' . e($word . $o['document_number']) . '</a>';
};
$deleteForm = static function (array $o, string $tab): string {
    if (outbox_send_state($o) === 'sending') {
        return '';
    }
    return '<form method="post" action="outbox.php" class="inline" data-confirm="Delete this email from the Outbox? It is removed for good (the audit log keeps a copy). '
        . 'If its event happens again, the same email may be prepared again, and sent by itself if that automation sends automatically.">' . csrf_field()
        . '<input type="hidden" name="id" value="' . (int)$o['id'] . '"><input type="hidden" name="tab" value="' . e($tab) . '">'
        . '<input type="hidden" name="action" value="delete"><button type="submit" class="danger">' . view_icon('trash') . 'Delete</button></form>';
};
$statusPill = static function (array $o): string {
    $s = (string)$o['status'];
    $state = outbox_send_state($o);
    $cls = ['pending' => 'pill-grace', 'sent' => 'pill-active', 'failed' => 'pill-suspended', 'skipped' => 'pill-read_only'][$s] ?? '';
    $label = ['pending' => 'Waiting', 'sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped'][$s] ?? $s;
    if ($state !== '') {
        $cls = $state === 'sending' ? 'pill-grace' : 'pill-suspended';
        $label = $state === 'sending' ? 'Sending' : 'Interrupted';
    }
    return '<span class="pill ' . $cls . '">' . e($label) . '</span>';
};

view_head('Outbox');
echo view_page_head('Outbox', 'Emails the automations prepared, waiting for you to send or skip them. Nothing here is ever sent twice, unless you delete it and its event happens again.',
    '<a class="button secondary" href="automations.php">' . view_icon('automations') . 'Automations</a>');
view_flash();
echo '<nav class="tabs"><a href="outbox.php"' . ($tab === 'waiting' ? ' class="active"' : '') . '>Waiting (' . (int)($counts['pending'] + $counts['failed']) . ')</a>'
    . '<a href="outbox.php?tab=history"' . ($tab === 'history' ? ' class="active"' : '') . '>History</a>'
    . '<a href="outbox.php?tab=sent"' . ($tab === 'sent' ? ' class="active"' : '') . '>Sent</a></nav>';

if ($tab === 'waiting') {
    $rows = outbox_list($pdo, ['pending', 'failed'], 50, true);
    if (!$rows) {
        echo '<div class="state"><strong>Nothing is waiting</strong>Every automated email has been sent or skipped.</div>';
    }
    foreach ($rows as $o) {
        $p = outbox_preview($pdo, $o);
        $failed = $o['status'] === 'failed';
        $state = outbox_send_state($o);
        echo '<section class="card au-item">'
            . '<div class="au-head"><h2>' . e(billing_mail_kind_label((string)$o['kind'])) . '</h2> ' . $statusPill($o) . '</div>'
            . '<p class="au-meta"><span>' . e((string)$o['reason']) . '</span><span>Client: ' . $clientLink($o) . '</span>'
            . ($docLink($o) !== '' ? '<span>' . $docLink($o) . '</span>' : '')
            . '<span class="muted">Prepared ' . e(billing_date((string)$o['created_at'])) . ' ' . e(substr((string)$o['created_at'], 11, 5)) . '</span></p>';
        if ($state === 'sending') {
            echo '<p class="muted">This email is being sent right now. Refresh the page in a minute.</p>';
        } elseif ($state === 'interrupted') {
            echo '<p class="flash flash-error">The last send was interrupted before it finished, so this email may or may not have gone out. '
                . 'Check your Sent mail first: if it is there, skip this one; if not, retry it.</p>';
        } elseif ($failed && trim((string)$o['error']) !== '') {
            echo '<p class="flash flash-error">Last attempt failed: ' . e((string)$o['error']) . '</p>';
        }
        if ($p['ok']) {
            echo '<dl class="au-preview">'
                . '<dt>Subject</dt><dd>' . e($p['subject']) . '</dd>'
                . '<dt>To</dt><dd>' . ($p['to'] ? e(implode(', ', $p['to'])) : '<span class="bill-overdue">No email address on the client yet: add one, then send.</span>') . '</dd>'
                . ($p['cc'] ? '<dt>Copy</dt><dd>' . e(implode(', ', $p['cc'])) . '</dd>' : '')
                . '<dt>Attached</dt><dd>' . ($p['attachments'] ? e(implode(', ', $p['attachments'])) : 'Nothing') . '</dd>'
                . '</dl><pre class="au-text">' . e(implode("\n", $p['lines'])) . "\n&hellip;</pre>";
        } else {
            echo '<p class="flash flash-error">Cannot be sent as it stands: ' . e($p['error']) . '</p>';
        }
        if ($state === 'sending') {
            echo '</section>';
            continue;
        }
        echo '<form method="post" action="outbox.php" class="au-decide">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$o['id'] . '">'
            . '<label>Personal note (optional; shown at the top of the email, or kept as the reason if you skip)'
            . '<textarea name="note" rows="2" maxlength="2000"></textarea></label>'
            . '<div class="au-actions"><button type="submit" name="action" value="send">' . view_icon('mail') . ($failed ? 'Retry send' : 'Send') . '</button>'
            . '<button type="submit" name="action" value="skip" class="secondary">' . view_icon('close') . 'Skip</button></div></form>'
            . $deleteForm($o, 'waiting')
            . '</section>';
    }
} elseif ($tab === 'sent') {
    // Read-only log of every email the panel recorded (cp_email_log). No buttons: nothing here sends or deletes.
    $kinds = email_log_kinds($pdo);
    $flt = email_log_filter($_GET, array_map('strval', array_keys($kinds)));
    $log = email_log_list($pdo, $flt);
    $filtered = $flt['q'] !== '' || $flt['business'] !== '' || $flt['kind'] !== '';
    $selOpt = static fn(string $cur, string $val): string => $cur === $val ? ' selected' : '';
    echo '<section class="card"><h2>Sent</h2><p class="muted">Every email this panel has recorded as sent, failed or sent in test mode, newest first: '
        . 'invoices, quotations, receipts, reminders, statements, maintenance notices, problem reports and password mails. '
        . 'Key emails are never recorded. This list is read-only.</p>';
    echo '<form method="get" action="outbox.php" class="bill-filter"><input type="hidden" name="tab" value="sent">'
        . '<label>Search<input type="text" name="q" maxlength="' . (int)EMAIL_LOG_Q_MAX . '" value="' . e($flt['q']) . '" placeholder="Email address or subject"></label>'
        . '<label>Business<select name="business"><option value="">Any</option>'
        . '<option value="none"' . $selOpt($flt['business'], 'none') . '>None (not linked to a business)</option>';
    foreach (email_log_businesses($pdo) as $b) {
        echo '<option value="' . (int)$b['id'] . '"' . $selOpt($flt['business'], (string)$b['id']) . '>' . e($b['name']) . '</option>';
    }
    echo '</select></label><label>Kind<select name="kind"><option value="">Any</option>';
    foreach ($kinds as $k => $label) {
        echo '<option value="' . e($k) . '"' . $selOpt($flt['kind'], (string)$k) . '>' . e($label) . '</option>';
    }
    echo '</select></label><button type="submit" class="secondary">' . view_icon('search') . 'Show</button>'
        . ($filtered ? ' <a class="button secondary" href="outbox.php?tab=sent">Clear</a>' : '') . '</form>';
    if (!$log['rows']) {
        echo '<p class="empty">' . ($filtered ? 'No recorded emails match.' : 'No emails have been recorded yet.') . '</p>';
    } else {
        $shown = count($log['rows']);
        echo '<p class="muted">' . ($log['total'] > $shown
            ? 'Showing the newest ' . (int)$shown . ' of ' . (int)$log['total'] . ' matching emails. Narrow the search to reach older ones.'
            : (int)$log['total'] . ' matching ' . ($log['total'] === 1 ? 'email' : 'emails') . '.') . '</p>';
        echo '<div class="scroll"><table data-paginate><thead><tr>'
            . view_th('When', 'When the panel logged the email (date and time).')
            . view_th('Kind', 'What kind of email it was. A link opens the invoice or quotation it was about, when there is one.')
            . view_th('To', 'The address or addresses the email was meant for, including copies. For a Test row the email itself went only to the test address.')
            . view_th('Subject', 'The subject line of the email.')
            . view_th('Business / client', 'The business (licence) and the client the email was for. Empty for emails not about either, such as password mails.')
            . view_th('Result', 'Sent, Test (test mode: sent to the test address only) or Failed (with the reason).')
            . '</tr></thead><tbody>';
        foreach ($log['rows'] as $l) {
            $pill = ['sent' => 'active', 'test' => 'grace', 'failed' => 'suspended'][(string)$l['status']] ?? 'read_only';
            $word = ['sent' => 'Sent', 'test' => 'Test', 'failed' => 'Failed'][(string)$l['status']] ?? (string)$l['status'];
            $biz = !empty($l['business_id']) && (string)$l['business_name'] !== ''
                ? '<a href="tenant.php?id=' . (int)$l['business_id'] . '">' . e((string)$l['business_name']) . '</a>' : '';
            $cli = (string)($l['client_name'] ?? '') !== '' ? $clientLink($l) : '';
            echo '<tr><td data-label="When" class="nw">' . e(billing_date((string)$l['created_at'])) . ' ' . e(substr((string)$l['created_at'], 11, 5)) . '</td>'
                . '<td data-label="Kind">' . e(email_log_kind_label((string)$l['kind'])) . ($docLink($l) !== '' ? '<br><small>' . $docLink($l) . '</small>' : '') . '</td>'
                . '<td data-label="To">' . view_trunc($l['to_email']) . '</td>'
                . '<td data-label="Subject">' . view_trunc($l['subject']) . '</td>'
                . '<td data-label="Business / client">' . ($biz !== '' ? $biz : '') . ($biz !== '' && $cli !== '' ? '<br><small>' . $cli . '</small>' : $cli)
                . ($biz === '' && $cli === '' ? view_empty() : '') . '</td>'
                . '<td data-label="Result"><span class="pill pill-' . e($pill) . '">' . e($word) . '</span>'
                . ((string)($l['error'] ?? '') !== '' ? '<br><small class="muted">' . e((string)$l['error']) . '</small>' : '') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
} else {
    $rows = outbox_list($pdo, ['sent', 'skipped', 'failed'], 200);
    if (!$rows) {
        echo '<p class="empty">No automated emails yet.</p>';
    } else {
        echo '<section class="card"><h2>History</h2><p class="muted">The last 200 automated emails, newest first.</p>';
        echo '<div class="scroll"><table data-paginate><thead><tr>' . view_th('Prepared', 'When the automation prepared it.') . view_th('Email', 'What kind of email.')
            . view_th('Client', 'Who it is for.') . view_th('Why', 'What triggered it.') . view_th('Status', 'Sent, skipped or failed.')
            . view_th('Decided', 'When it was sent or skipped, and how.')
            . view_th('', 'Delete removes the row for good (the audit log keeps a copy). If its event happens again, the same email may be prepared again, and sent by itself if that automation sends automatically.', 'Delete')
            . '</tr></thead><tbody>';
        foreach ($rows as $o) {
            $how = $o['decided_at'] ? e(billing_date((string)$o['decided_at']) . ' ' . substr((string)$o['decided_at'], 11, 5)) . ' '
                . ($o['decided_by'] ? '<span class="muted">by hand</span>' : '<span class="muted">automatically</span>') : view_empty();
            echo '<tr><td data-label="Prepared" class="nw">' . e(billing_date((string)$o['created_at'])) . '</td>'
                . '<td data-label="Email">' . e(billing_mail_kind_label((string)$o['kind'])) . ($docLink($o) !== '' ? '<br><small>' . $docLink($o) . '</small>' : '') . '</td>'
                . '<td data-label="Client">' . $clientLink($o) . '</td>'
                . '<td data-label="Why">' . e((string)$o['reason']) . (trim((string)$o['error']) !== '' ? '<br><small class="muted">' . e((string)$o['error']) . '</small>' : '') . '</td>'
                . '<td data-label="Status">' . $statusPill($o) . '</td>'
                . '<td data-label="Decided" class="nw">' . $how . '</td>'
                . '<td data-label="">' . $deleteForm($o, 'history') . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
}
echo '<script src="assets/billing.js" defer></script>';
view_foot();
