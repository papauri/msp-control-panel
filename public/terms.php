<?php
// Licence terms (owner 2026-12-03, app/report_terms.php). One draft is edited here; Publish turns it into the next version
// number and every business's administrator is asked to accept it in their system (never a lock: their staff keep working).
// Published versions are never changed. Acceptances: who accepted which version, when, and how (in their system, recorded
// automatically, or on this panel). Every change is in the audit log.
require_once __DIR__ . '/../app/bootstrap.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);
$me = (int)$admin['id'];
$ready = rt_ready($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    if (!$ready || !in_array($action, ['save', 'publish', 'new_draft'], true)) {
        http_response_code(400);
        echo 'Invalid request.';
        exit;
    }
    if ($action === 'save') {
        $title = isset($_POST['title']) && is_string($_POST['title']) ? $_POST['title'] : '';
        $body = isset($_POST['body']) && is_string($_POST['body']) ? $_POST['body'] : '';
        [$err, $clean] = rt_terms_validate($title, $body);
        if ($err) {
            $_SESSION['terms_form'] = ['title' => mb_substr($title, 0, 500), 'body' => mb_substr($body, 0, RT_TERMS_MAX + 1000)];
            flash_set('error', implode(' ', $err));
        } else {
            rt_terms_save_draft($pdo, $clean, $me);
            flash_set('ok', 'Draft saved. The businesses see nothing until you publish it.');
        }
        header('Location: terms.php#draft');
        exit;
    }
    if ($action === 'publish') {
        [$err, $ver] = rt_terms_publish($pdo, $me);
        flash_set($err === '' ? 'ok' : 'error', $err === '' ? 'Published as version ' . $ver . '. Each business\'s administrator is asked to accept it after its next check-in (within the hour).' : $err);
        header('Location: terms.php' . ($err === '' ? '#versions' : '#draft'));
        exit;
    }
    // new_draft: a copy of the latest published version, when there is no draft.
    if (rt_terms_draft($pdo) === null) {
        $cur = rt_terms_current($pdo);
        rt_terms_save_draft($pdo, ['title' => $cur ? (string)$cur['title'] : 'Software licence terms', 'body' => $cur ? (string)$cur['body'] : ''], $me);
        flash_set('ok', 'New draft started from the latest published version.');
    }
    header('Location: terms.php#draft');
    exit;
}

$when = static fn($v): string => $v !== null && (string)$v !== '' ? e(date('D j M Y, H:i', (int)strtotime((string)$v))) : view_empty();

view_head('Licence terms');
echo view_page_head('Licence terms', 'The terms each business\'s administrator accepts in their system.');
view_flash();
if (!$ready) {
    echo '<p class="flash flash-error">Licence terms are not set up on this panel yet. Apply migration 018 (<code>php scripts/migrate.php</code>) and reload this page.</p>';
    view_foot();
    exit;
}

$draft = rt_terms_draft($pdo);
$cur = rt_terms_current($pdo);
$form = is_array($_SESSION['terms_form'] ?? null) ? $_SESSION['terms_form'] : null;
unset($_SESSION['terms_form']);
$published = $pdo->query("SELECT v.*, a.email AS published_email FROM cp_terms_versions v LEFT JOIN cp_admins a ON a.id = v.published_by
    WHERE v.status = 'published' ORDER BY v.version DESC")->fetchAll();
$tenants = $pdo->query('SELECT id, name FROM cp_tenants ORDER BY name')->fetchAll();
$nextVer = $cur ? (int)$cur['version'] + 1 : 1;

// Who accepted the current version.
$accCur = [];
if ($cur) {
    $st = $pdo->prepare('SELECT tenant_id FROM cp_terms_acceptances WHERE version = ?');
    $st->execute([(int)$cur['version']]);
    $accCur = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
}
$waiting = array_values(array_filter($tenants, static fn($t) => !isset($accCur[(int)$t['id']])));

echo '<section class="card"><h2>Now</h2><dl class="facts">'
    . view_fact('Published', $cur ? 'Version ' . (int)$cur['version'] . ', ' . e(substr((string)$cur['published_at'], 0, 10)) : 'Nothing published yet',
        'The highest published version is the one every business is asked to accept. Before the first one is published the businesses see "No licence terms published yet".')
    . view_fact('Accepted', $cur ? (count($tenants) - count($waiting)) . ' of ' . count($tenants) . ' businesses' : view_empty(),
        'Businesses with an acceptance of the published version (in their system, recorded automatically, or on this panel).')
    . view_fact('Draft', $draft ? 'Yes, not published' : 'None', 'At most one draft. The businesses never see a draft.')
    . '</dl>';
if ($cur && $waiting) {
    echo '<p class="muted">Not accepted yet: ' . implode(', ', array_map(static fn($t) => '<a href="tenant.php?id=' . (int)$t['id'] . '#terms">' . e($t['name']) . '</a>', $waiting)) . '.</p>';
}
echo '</section>';
?>
<div data-tabs>
<div class="tabs" role="tablist" aria-label="Licence terms">
    <button type="button" role="tab" data-tab="draft">Draft</button>
    <button type="button" role="tab" data-tab="versions">Published versions</button>
    <button type="button" role="tab" data-tab="acceptances">Acceptances</button>
</div>
<section class="tab-panel" data-tab-panel="draft" id="draft">
<?php if ($draft === null): ?>
<section class="card"><h2>Draft</h2><p class="muted">There is no draft. Start one from the latest published version to change the terms.</p>
<form method="post" action="terms.php"><?= csrf_field() ?><input type="hidden" name="action" value="new_draft">
<button type="submit"><?= view_icon('plus') ?>Start a new draft</button></form></section>
<?php else:
    $ft = $form !== null ? (string)$form['title'] : (string)$draft['title'];
    $fb = $form !== null ? (string)$form['body'] : (string)$draft['body']; ?>
<form method="post" action="terms.php" class="card" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h2>Draft <?= view_q('Plain text: no formatting. A blank line starts a new paragraph. The businesses see nothing until you publish it.') ?></h2>
    <label>Title <input type="text" name="title" required maxlength="<?= (int)RT_TITLE_MAX ?>" value="<?= e($ft) ?>"></label>
    <label>Text <small class="hint">At most <?= (int)RT_TERMS_MAX ?> characters</small>
        <textarea name="body" rows="24" required maxlength="<?= (int)RT_TERMS_MAX ?>"><?= e($fb) ?></textarea></label>
    <div class="actionbar"><button type="submit"><?= view_icon('save') ?>Save draft</button></div>
</form>
<form method="post" action="terms.php" class="card" data-confirm="Publish the saved draft as version <?= (int)$nextVer ?>? Each business's administrator is asked to accept it, and a published version can never be changed.">
    <?= csrf_field() ?><input type="hidden" name="action" value="publish">
    <h2>Publish</h2>
    <p class="muted">Publishes the <strong>saved</strong> draft (save your changes first) as version <?= (int)$nextVer ?>. After their next check-in, each business's administrators see the terms with an Accept button; nobody is ever locked out. A business set to record acceptance automatically gets it recorded at that check-in.</p>
    <button type="submit"><?= view_icon('check') ?>Publish as version <?= (int)$nextVer ?></button>
</form>
<?php endif; ?>
</section>

<section class="tab-panel" data-tab-panel="versions" id="versions">
<section class="card"><h2>Published versions <?= view_q('Every version published so far, newest first. Read only: a published version is never changed. To change the terms, edit the draft and publish it as a new version.') ?></h2>
<?php if (!$published): ?>
    <p class="empty">Nothing published yet.</p>
<?php else: foreach ($published as $p): ?>
    <details><summary>Version <?= (int)$p['version'] ?>: <?= e($p['title']) ?> <span class="muted">(published <?= $when($p['published_at']) ?><?= $p['published_email'] !== null ? ' by ' . e($p['published_email']) : '' ?>)</span></summary>
        <p><?= nl2br(e($p['body'])) ?></p></details>
<?php endforeach; endif; ?>
</section>
</section>

<section class="tab-panel" data-tab-panel="acceptances" id="acceptances">
<?php
$fTenant = isset($_GET['tenant']) && ctype_digit((string)$_GET['tenant']) ? (int)$_GET['tenant'] : 0;
$perIn = (string)($_GET['per'] ?? '10');
$perIn = in_array($perIn, ['10', '25', '50', 'all'], true) ? $perIn : '10';
$pageIn = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? (int)$_GET['page'] : 1;
$st = $pdo->prepare('SELECT a.*, t.name AS tenant_name FROM cp_terms_acceptances a LEFT JOIN cp_tenants t ON t.id = a.tenant_id'
    . ($fTenant > 0 ? ' WHERE a.tenant_id = ?' : '') . ' ORDER BY a.version DESC, a.accepted_at DESC, a.id DESC');
$st->execute($fTenant > 0 ? [$fTenant] : []);
[$shown, $page, $pages, $total] = rt_page($st->fetchAll(), $perIn, $pageIn);
$link = static function (array $over) use ($fTenant, $perIn, $page): string {
    $q = array_merge(['tenant' => $fTenant ?: null, 'per' => $perIn !== '10' ? $perIn : null, 'page' => $page > 1 ? $page : null], $over);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    return 'terms.php' . ($q ? '?' . http_build_query($q) : '') . '#acceptances';
};
?>
<section class="card"><h2>Acceptances</h2>
<form method="get" action="terms.php#acceptances" class="inline">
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
    <p class="empty">No acceptances recorded yet.</p>
<?php else: ?>
<div class="scroll"><table class="list"><thead><tr>
    <?= view_th('Business', 'The business that accepted.') ?>
    <?= view_th('Version', 'The terms version accepted. Only the first acceptance of each version by a business is kept.') ?>
    <?= view_th('Accepted by', 'The administrator who pressed Accept in their system, or the supplier\'s wording when it was recorded automatically.') ?>
    <?= view_th('When', 'When they accepted (their system\'s time, shown in the panel time zone).') ?>
    <?= view_th('How', 'Accepted in their system: an administrator pressed Accept. Recorded automatically: the business was live before the terms were published (set on its business page). Recorded on this panel: recorded by the supplier on this panel.') ?>
</tr></thead><tbody>
<?php foreach ($shown as $a): ?>
    <tr>
        <td data-label="Business"><?= $a['tenant_name'] !== null ? '<a href="tenant.php?id=' . (int)$a['tenant_id'] . '#terms">' . e($a['tenant_name']) . '</a>' : view_empty() ?></td>
        <td data-label="Version"><?= (int)$a['version'] ?></td>
        <td data-label="Accepted by"><?= view_trunc($a['accepted_by']) ?></td>
        <td data-label="When" class="nw"><?= $when($a['accepted_at']) ?></td>
        <td data-label="How"><?= e(rt_source_words((string)$a['source'])) ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if ($pages > 1): ?>
<p class="pager">
    <?php if ($page > 1): ?><a href="<?= e($link(['page' => $page - 1])) ?>">Newer page</a><?php endif; ?>
    <span class="muted">Page <?= (int)$page ?> of <?= (int)$pages ?> (<?= (int)$total ?> acceptances)</span>
    <?php if ($page < $pages): ?><a href="<?= e($link(['page' => $page + 1])) ?>">Next page</a><?php endif; ?>
</p>
<?php endif; ?>
<?php endif; ?>
</section>
</section>
</div>
<script src="assets/billing.js" defer></script>
<?php view_foot();
