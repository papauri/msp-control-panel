<?php
// Problem reports (owner 2026-12-03, app/report_terms.php): what a business's staff sent with "Report a problem" in their
// system (public/api/report.php). Open / Closed / All, one business, 10/25/50/All a page. Open one to read every detail,
// close or reopen it with a note, send its email to the support address again, or delete it (owner 2026-12-03; the audit
// log keeps a copy). Every change is in the audit log.
require_once __DIR__ . '/../app/bootstrap.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);
$me = (int)$admin['id'];
$ready = rt_ready($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $id = isset($_POST['id']) && is_string($_POST['id']) && ctype_digit($_POST['id']) ? (int)$_POST['id'] : 0;
    $note = isset($_POST['note']) && is_string($_POST['note']) ? $_POST['note'] : '';
    if (!$ready || $id <= 0 || !in_array($action, ['close', 'reopen', 'send_mail', 'delete'], true)) {
        http_response_code(400);
        echo 'Invalid request.';
        exit;
    }
    if ($action === 'delete') {
        $err = rt_report_delete($pdo, $id, $me);
        flash_set($err === '' ? 'ok' : 'error', $err === '' ? 'Report #' . $id . ' deleted.' : 'Not deleted: ' . $err);
        header('Location: problems.php' . ($err === '' ? '' : '?id=' . $id));
        exit;
    }
    if ($action === 'send_mail') {
        $r = rt_report_send_mail($pdo, $id, $me);
        flash_set($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Email sent to the support address.' : 'Not sent: ' . $r['error']);
    } else {
        $err = rt_report_set_status($pdo, $id, $action === 'close', $note, $me);
        flash_set($err === '' ? 'ok' : 'error', $err === '' ? ($action === 'close' ? 'Report #' . $id . ' closed.' : 'Report #' . $id . ' reopened.') : $err);
    }
    header('Location: problems.php?id=' . $id);
    exit;
}

$when = static fn($v): string => $v !== null && (string)$v !== '' ? e(date('D j M Y, H:i', (int)strtotime((string)$v))) : view_empty();
$txt = static fn($v): string => (string)$v !== '' ? e($v) : view_empty();
$mailPill = static function (string $s): string {
    $cls = in_array($s, ['sent', 'test'], true) ? 'active' : (in_array($s, ['pending', 'sending'], true) ? 'grace' : 'suspended');
    return '<span class="pill pill-' . $cls . '">' . e(rt_mail_words($s)) . '</span>';
};

view_head('Problem reports');
echo view_page_head('Problem reports', 'What the businesses\' staff reported with "Report a problem" in their system.');
view_flash();
if (!$ready) {
    echo '<p class="flash flash-error">Problem reports are not set up on this panel yet. Apply migration 018 (<code>php scripts/migrate.php</code>) and reload this page.</p>';
    view_foot();
    exit;
}

// ── One report (?id=) ───────────────────────────────────────────────────────
if (isset($_GET['id'])) {
    $rid = ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
    $r = $rid > 0 ? rt_report_find($pdo, $rid) : null;
    echo '<p><a class="button ghost" href="problems.php">' . view_icon('back') . 'Back to Problem reports</a></p>';
    if ($r === null) {
        echo '<p class="empty">That report does not exist.</p>';
        view_foot();
        exit;
    }
    $errs = json_decode((string)($r['errors_json'] ?? ''), true);
    $errs = is_array($errs) ? array_values(array_filter($errs, 'is_string')) : [];
    $open = $r['status'] === 'open';
    $closer = '';
    if (!$open && $r['closed_by'] !== null) {
        $st = $pdo->prepare('SELECT email FROM cp_admins WHERE id = ?');
        $st->execute([(int)$r['closed_by']]);
        $closer = (string)($st->fetchColumn() ?: '');
    }
    echo '<section class="card"><h2>#' . (int)$r['id'] . ' ' . e($r['subject']) . ' '
        . '<span class="pill pill-' . ($open ? 'grace' : 'active') . '">' . ($open ? 'Open' : 'Closed') . '</span></h2>'
        . '<dl class="facts">'
        . view_fact('Business', $r['tenant_name'] !== null ? '<a href="tenant.php?id=' . (int)$r['tenant_id'] . '">' . e($r['tenant_name']) . '</a>' : view_empty())
        . view_fact('Received', $when($r['created_at']), 'When this panel received the report (panel time zone).')
        . view_fact('Reported by', $txt(trim($r['reporter_name'] . ($r['reporter_username'] !== '' ? ' (' . $r['reporter_username'] . ')' : ''))), 'The staff member signed in when it was sent, as their system named them.')
        . view_fact('Role', $txt($r['reporter_role']))
        . view_fact('Their email', $txt($r['reporter_email']), 'The email on their staff account, if any. The support email is set to reply to it.')
        . view_fact('Page', $txt($r['page']), 'The page they were on when they opened Report a problem.')
        . view_fact('Browser', $txt($r['browser']))
        . view_fact('System version', $txt($r['version']), 'The version their system showed when they sent it.')
        . view_fact('Email', $mailPill((string)$r['mail_status']), 'Whether the report went by email to the support address on Settings > Supplier and version.')
        . (!$open ? view_fact('Closed', $when($r['closed_at']) . ($closer !== '' ? ' by ' . e($closer) : '')) : '')
        . '</dl>'
        . '<h3>What happened</h3><p>' . nl2br(e($r['message'])) . '</p>';
    echo '<h3>Last browser errors ' . view_q('Up to the last 10 errors the staff member\'s browser recorded before they sent the report. None = nothing went wrong in the page itself.') . '</h3>';
    if ($errs) {
        echo '<ol>';
        foreach ($errs as $x) {
            echo '<li><code>' . e($x) . '</code></li>';
        }
        echo '</ol>';
    } else {
        echo '<p class="muted">None.</p>';
    }
    if ((string)($r['note'] ?? '') !== '') {
        echo '<h3>Note</h3><p>' . nl2br(e($r['note'])) . '</p>';
    }
    echo '</section>';
    echo '<form method="post" action="problems.php" class="card">' . csrf_field()
        . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="action" value="' . ($open ? 'close' : 'reopen') . '">'
        . '<h2>' . ($open ? 'Close this report' : 'Reopen this report') . '</h2>'
        . '<label>Note<small class="hint">Optional: what was done, or why it is reopened. Only you see it.</small><textarea name="note" rows="3" maxlength="1000"></textarea></label>'
        . '<div class="actionbar"><button type="submit">' . view_icon($open ? 'check' : 'back') . ($open ? 'Close' : 'Reopen') . '</button></div></form>';
    if (!in_array((string)$r['mail_status'], ['sent', 'test'], true)) {
        echo '<form method="post" action="problems.php" class="card" data-confirm="Send this report to the support address now?">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="action" value="send_mail">'
            . '<h2>Email not sent</h2><p class="muted">' . e(rt_mail_words((string)$r['mail_status'])) . '. The panel tries again by itself for 7 days, at most 3 failed tries (once its cron job is set up, Guide section 16d), or send it to the support address on Settings > Supplier and version now.</p>'
            . '<button type="submit" class="secondary">' . view_icon('mail') . 'Send the email</button></form>';
    }
    if (rt_report_delete_error($r) === '') {
        echo '<form method="post" action="problems.php" class="card" data-confirm="Delete report #' . (int)$r['id'] . '? It is removed for good (the audit log keeps a copy).">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="action" value="delete">'
            . '<h2>Delete this report</h2><p class="muted">For a test or a duplicate. It is removed for good; the audit log keeps a copy.</p>'
            . '<button type="submit" class="danger">' . view_icon('trash') . 'Delete report</button></form>';
    }
    echo '<script src="assets/billing.js" defer></script>';
    view_foot();
    exit;
}

// ── The list ────────────────────────────────────────────────────────────────
$view = (string)($_GET['view'] ?? 'open');
$view = in_array($view, ['open', 'closed', 'all'], true) ? $view : 'open';
$fTenant = isset($_GET['tenant']) && ctype_digit((string)$_GET['tenant']) ? (int)$_GET['tenant'] : 0;
$perIn = (string)($_GET['per'] ?? '10');
$perIn = in_array($perIn, ['10', '25', '50', 'all'], true) ? $perIn : '10';
$pageIn = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? (int)$_GET['page'] : 1;
$tenants = $pdo->query('SELECT id, name FROM cp_tenants ORDER BY name')->fetchAll();

$st = $pdo->prepare('SELECT r.id, r.tenant_id, r.subject, r.page, r.version, r.reporter_name, r.reporter_username, r.reporter_role, r.status,
    r.mail_status, r.created_at, t.name AS tenant_name FROM cp_problem_reports r LEFT JOIN cp_tenants t ON t.id = r.tenant_id'
    . ($fTenant > 0 ? ' WHERE r.tenant_id = ?' : '') . ' ORDER BY r.id DESC');
$st->execute($fTenant > 0 ? [$fTenant] : []);
$counts = ['open' => 0, 'closed' => 0, 'all' => 0];
$rows = [];
foreach ($st->fetchAll() as $r) {
    $counts[$r['status'] === 'closed' ? 'closed' : 'open']++;
    $counts['all']++;
    if ($view === 'all' || $view === $r['status']) {
        $rows[] = $r;
    }
}
[$shown, $page, $pages, $total] = rt_page($rows, $perIn, $pageIn);
$link = static function (array $over) use ($view, $fTenant, $perIn, $page): string {
    $q = array_merge(['view' => $view, 'tenant' => $fTenant ?: null, 'per' => $perIn !== '10' ? $perIn : null, 'page' => $page > 1 ? $page : null], $over);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    return 'problems.php' . ($q ? '?' . http_build_query($q) : '') . '#reports';
};
?>
<section class="card" id="reports">
<nav class="jump" aria-label="Which reports">
    <?php foreach (['open' => 'Open', 'closed' => 'Closed', 'all' => 'All'] as $k => $w): ?>
        <a href="<?= e($link(['view' => $k, 'page' => null])) ?>"<?= $view === $k ? ' class="active" aria-current="page"' : '' ?>><?= e($w) ?> (<?= (int)$counts[$k] ?>)</a>
    <?php endforeach; ?>
</nav>
<form method="get" action="problems.php#reports" class="inline">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <label>Business <select name="tenant">
        <option value="">All businesses</option>
        <?php foreach ($tenants as $t): ?>
            <option value="<?= (int)$t['id'] ?>"<?= $fTenant === (int)$t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option>
        <?php endforeach; ?>
    </select></label>
    <label>Show <select name="per">
        <?php foreach (['10' => '10', '25' => '25', '50' => '50', 'all' => 'All'] as $k => $w): ?>
            <option value="<?= e($k) ?>"<?= $perIn === $k ? ' selected' : '' ?>><?= e($w) ?></option>
        <?php endforeach; ?>
    </select></label>
    <button type="submit" class="secondary">Show</button>
</form>
<?php if (!$shown): ?>
    <p class="empty">No reports here.</p>
<?php else: ?>
<div class="scroll"><table class="list"><thead><tr>
    <?= view_th('Ref', 'The report number. The staff member saw it as "Reference #N" when they sent it.') ?>
    <?= view_th('Business', 'The business whose staff sent it.') ?>
    <?= view_th('Subject', 'The short title the staff member typed. Open the report for the full message.') ?>
    <?= view_th('Who', 'The staff member signed in when it was sent (name, username and role, as their system named them).') ?>
    <?= view_th('Page', 'The page in their system they were on when they opened Report a problem.') ?>
    <?= view_th('Version', 'The system version their system showed when they sent it.') ?>
    <?= view_th('Received', 'When this panel received it (panel time zone).') ?>
    <?= view_th('Email', 'Whether the report went by email to the support address on Settings > Supplier and version. Not sent: the panel tries again by itself for 7 days, at most 3 failed tries (Guide section 16d), or open it and press Send the email.') ?>
</tr></thead><tbody>
<?php foreach ($shown as $r):
    $who = trim($r['reporter_name'] . ($r['reporter_username'] !== '' ? ' (' . $r['reporter_username'] . ')' : '') . ($r['reporter_role'] !== '' ? ', ' . $r['reporter_role'] : '')); ?>
    <tr>
        <td data-label="Ref"><a href="problems.php?id=<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?></a><?= $r['status'] === 'closed' ? ' <span class="tag">Closed</span>' : '' ?></td>
        <td data-label="Business"><?= $r['tenant_name'] !== null ? '<a href="tenant.php?id=' . (int)$r['tenant_id'] . '">' . e($r['tenant_name']) . '</a>' : view_empty() ?></td>
        <td data-label="Subject"><a href="problems.php?id=<?= (int)$r['id'] ?>"><?= view_trunc($r['subject']) ?></a></td>
        <td data-label="Who"><?= $who !== '' ? view_trunc($who) : view_empty() ?></td>
        <td data-label="Page"><?= $r['page'] !== '' ? view_trunc($r['page']) : view_empty() ?></td>
        <td data-label="Version" class="nw"><?= $txt($r['version']) ?></td>
        <td data-label="Received" class="nw"><?= $when($r['created_at']) ?></td>
        <td data-label="Email" class="nw"><?= $mailPill((string)$r['mail_status']) ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if ($pages > 1): ?>
<p class="pager">
    <?php if ($page > 1): ?><a href="<?= e($link(['page' => $page - 1])) ?>">Newer page</a><?php endif; ?>
    <span class="muted">Page <?= (int)$page ?> of <?= (int)$pages ?> (<?= (int)$total ?> reports)</span>
    <?php if ($page < $pages): ?><a href="<?= e($link(['page' => $page + 1])) ?>">Next page</a><?php endif; ?>
</p>
<?php endif; ?>
<?php endif; ?>
</section>
<?php view_foot();
