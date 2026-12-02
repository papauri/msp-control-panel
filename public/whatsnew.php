<?php
// What's new and banners (owner 2026-12-03, app/report_terms.php).
// Release notes: one per system version. A business whose system version (Settings > Supplier and version, or its own
// override) equals a note's version, with "Show to hotels" on, shows its staff a "What's new in <version>" card once per browser.
// Banners: a short message (optional https link) at the top of the businesses' admin pages from one date to another, for
// every business or one. Each is closable by staff (per browser). At most 3 show at once (newest first). All audited.
require_once __DIR__ . '/../app/bootstrap.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);
$me = (int)$admin['id'];
$ready = rt_ready($pdo);
$tenants = $pdo->query('SELECT * FROM cp_tenants ORDER BY name')->fetchAll();
$tenantIds = array_map(static fn($t) => (int)$t['id'], $tenants);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $id = isset($_POST['id']) && is_string($_POST['id']) && ctype_digit($_POST['id']) ? (int)$_POST['id'] : 0;
    if (!$ready || !in_array($action, ['note_save', 'note_show', 'note_hide', 'notice_save', 'notice_on', 'notice_off'], true)) {
        http_response_code(400);
        echo 'Invalid request.';
        exit;
    }
    $keep = static function (string $key) {
        $_SESSION[$key] = array_map(static fn($v) => is_string($v) ? mb_substr($v, 0, 5000) : '', array_filter($_POST, 'is_string'));
    };
    if ($action === 'note_save') {
        [$err, $c] = rt_note_validate($_POST);
        $e2 = $err ? '' : rt_note_save($pdo, $id, $c, $me);
        if ($err || $e2 !== '') {
            $keep('note_form');
            flash_set('error', $err ? implode(' ', $err) : $e2);
            header('Location: whatsnew.php?note=' . ($id > 0 ? $id : 'new') . '#notes');
            exit;
        }
        flash_set('ok', 'Release note for ' . $c['version'] . ' saved.' . ($c['show'] ? ' Businesses on that version show it after their next check-in.' : ' It is not shown to the businesses.'));
        header('Location: whatsnew.php#notes');
        exit;
    }
    if ($action === 'note_show' || $action === 'note_hide') {
        rt_note_toggle($pdo, $id, $action === 'note_show', $me);
        flash_set('ok', $action === 'note_show' ? 'Shown to the businesses on that version.' : 'Hidden from the businesses.');
        header('Location: whatsnew.php#notes');
        exit;
    }
    if ($action === 'notice_save') {
        [$err, $c] = rt_notice_validate($_POST, $tenantIds);
        $e2 = $err ? '' : rt_notice_save($pdo, $id, $c, $me);
        if ($err || $e2 !== '') {
            $keep('notice_form');
            flash_set('error', $err ? implode(' ', $err) : $e2);
            header('Location: whatsnew.php?notice=' . ($id > 0 ? $id : 'new') . '#banners');
            exit;
        }
        flash_set('ok', 'Banner saved.' . ($c['active'] ? ' The businesses show it from its start date, after their next check-in.' : ' It is off.'));
        header('Location: whatsnew.php#banners');
        exit;
    }
    rt_notice_toggle($pdo, $id, $action === 'notice_on', $me);
    flash_set('ok', $action === 'notice_on' ? 'Banner on.' : 'Banner off: the businesses stop showing it after their next check-in.');
    header('Location: whatsnew.php#banners');
    exit;
}

$when = static fn($v): string => $v !== null && (string)$v !== '' ? e(date('D j M Y', (int)strtotime((string)$v))) : view_empty();
$names = array_column($tenants, 'name', 'id');

view_head('What\'s new and banners');
echo view_page_head('What\'s new and banners', 'Release notes the businesses\' staff see once per version, and short banners at the top of their admin pages.');
view_flash();
if (!$ready) {
    echo '<p class="flash flash-error">What\'s new and banners are not set up on this panel yet. Apply migration 018 (<code>php scripts/migrate.php</code>) and reload this page.</p>';
    view_foot();
    exit;
}

// Which version each business is on (the same resolver the licence answer uses).
$vSet = vendor_settings_load($pdo);
$inUse = [];
foreach ($tenants as $t) {
    $v = vendor_effective_version($vSet, $t)['version'];
    if ($v !== null) {
        $inUse[$v][] = (string)$t['name'];
    }
}
ksort($inUse);
$today = status_today();

$notes = $pdo->query('SELECT * FROM cp_release_notes ORDER BY id DESC')->fetchAll();
$notices = $pdo->query('SELECT * FROM cp_notices ORDER BY id DESC')->fetchAll();
$perOf = static fn(string $k): string => in_array((string)($_GET[$k] ?? '10'), ['10', '25', '50', 'all'], true) ? (string)($_GET[$k] ?? '10') : '10';
$pageOf = static fn(string $k): int => isset($_GET[$k]) && ctype_digit((string)$_GET[$k]) ? (int)$_GET[$k] : 1;
$nPer = $perOf('nper');
$bPer = $perOf('bper');
[$nShown, $nPage, $nPages, $nTotal] = rt_page($notes, $nPer, $pageOf('npage'));
[$bShown, $bPage, $bPages, $bTotal] = rt_page($notices, $bPer, $pageOf('bpage'));
$link = static function (array $over, string $anchor) use ($nPer, $bPer, $nPage, $bPage): string {
    $q = array_merge(['nper' => $nPer !== '10' ? $nPer : null, 'bper' => $bPer !== '10' ? $bPer : null, 'npage' => $nPage > 1 ? $nPage : null, 'bpage' => $bPage > 1 ? $bPage : null], $over);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    return 'whatsnew.php' . ($q ? '?' . http_build_query($q) : '') . '#' . $anchor;
};
$perPicker = static function (string $name, string $cur, string $anchor) use ($nPer, $bPer): string {
    $other = $name === 'nper' ? ['bper' => $bPer] : ['nper' => $nPer];
    $h = '<form method="get" action="whatsnew.php#' . e($anchor) . '" class="inline">';
    foreach ($other as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    $h .= '<label>Show <select name="' . e($name) . '">';
    foreach (['10' => '10', '25' => '25', '50' => '50', 'all' => 'All'] as $k => $w) {
        $h .= '<option value="' . e($k) . '"' . ($cur === $k ? ' selected' : '') . '>' . e($w) . '</option>';
    }
    return $h . '</select></label> <button type="submit" class="secondary">Show</button></form>';
};
$pager = static function (int $page, int $pages, int $total, string $pk, string $anchor, string $what) use ($link): string {
    if ($pages <= 1) {
        return '';
    }
    return '<p class="pager">' . ($page > 1 ? '<a href="' . e($link([$pk => $page - 1], $anchor)) . '">Newer page</a>' : '')
        . '<span class="muted">Page ' . $page . ' of ' . $pages . ' (' . $total . ' ' . e($what) . ')</span>'
        . ($page < $pages ? '<a href="' . e($link([$pk => $page + 1], $anchor)) . '">Next page</a>' : '') . '</p>';
};
$sw = static function (string $act, int $id, string $label, string $cls = 'secondary'): string {
    return '<form method="post" action="whatsnew.php" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="' . e($act) . '">'
        . '<input type="hidden" name="id" value="' . $id . '"><button type="submit" class="' . e($cls) . '">' . e($label) . '</button></form> ';
};

// Edit forms (?note=ID|new, ?notice=ID|new). A form sent back with an error keeps what was typed.
$noteForm = null;
if (isset($_GET['note'])) {
    $nid = ctype_digit((string)$_GET['note']) ? (int)$_GET['note'] : 0;
    $noteForm = ['id' => 0, 'version' => '', 'title' => '', 'body' => '', 'released' => '', 'show' => '1'];
    foreach ($notes as $n) {
        if ((int)$n['id'] === $nid) {
            $noteForm = ['id' => $nid, 'version' => $n['version'], 'title' => $n['title'], 'body' => $n['body'], 'released' => (string)($n['released'] ?? ''), 'show' => (string)(int)$n['show']];
        }
    }
    if (is_array($_SESSION['note_form'] ?? null)) {
        $noteForm = array_merge($noteForm, array_intersect_key($_SESSION['note_form'], $noteForm), ['show' => (string)($_SESSION['note_form']['show'] ?? '0')]);
    }
}
unset($_SESSION['note_form']);
$noticeForm = null;
if (isset($_GET['notice'])) {
    $bid = ctype_digit((string)$_GET['notice']) ? (int)$_GET['notice'] : 0;
    $noticeForm = ['id' => 0, 'message' => '', 'link' => '', 'starts_on' => $today, 'ends_on' => '', 'tenant_id' => '', 'active' => '1'];
    foreach ($notices as $b) {
        if ((int)$b['id'] === $bid) {
            $noticeForm = ['id' => $bid, 'message' => $b['message'], 'link' => $b['link'], 'starts_on' => (string)$b['starts_on'], 'ends_on' => (string)($b['ends_on'] ?? ''),
                'tenant_id' => (string)($b['tenant_id'] ?? ''), 'active' => (string)(int)$b['active']];
        }
    }
    if (is_array($_SESSION['notice_form'] ?? null)) {
        $noticeForm = array_merge($noticeForm, array_intersect_key($_SESSION['notice_form'], $noticeForm), ['active' => (string)($_SESSION['notice_form']['active'] ?? '0')]);
    }
}
unset($_SESSION['notice_form']);
$openTab = $noticeForm !== null ? 'banners' : 'notes';
?>
<div data-tabs>
<div class="tabs" role="tablist" aria-label="What's new and banners">
    <button type="button" role="tab" data-tab="notes">What's new</button>
    <button type="button" role="tab" data-tab="banners">Banners</button>
</div>
<section class="tab-panel" data-tab-panel="notes" id="notes"<?= $openTab === 'notes' && $noteForm !== null ? ' data-tab-open' : '' ?>>
<?php if ($noteForm !== null): ?>
<form method="post" action="whatsnew.php" class="card" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="note_save"><input type="hidden" name="id" value="<?= (int)$noteForm['id'] ?>">
    <h2><?= (int)$noteForm['id'] > 0 ? 'Edit the release note' : 'New release note' ?></h2>
    <div class="bill-grid">
        <label>Version <?= view_q('The system version this note is for, exactly as on Settings > Supplier and version or a business\'s override. Versions in use now are suggested.') ?>
            <input type="text" name="version" required maxlength="20" list="versions-in-use" pattern="[0-9A-Za-z][0-9A-Za-z.\-]*" value="<?= e($noteForm['version']) ?>"></label>
        <label>Release date<small class="hint hint-tag">Optional</small><input type="date" name="released" value="<?= e(substr((string)$noteForm['released'], 0, 10)) ?>"></label>
    </div>
    <datalist id="versions-in-use"><?php foreach (array_keys($inUse) as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?></datalist>
    <label>Title <input type="text" name="title" required maxlength="<?= (int)RT_TITLE_MAX ?>" value="<?= e($noteForm['title']) ?>"></label>
    <label>What changed <small class="hint">Plain text, at most <?= (int)RT_NOTE_BODY_MAX ?> characters. One change per line reads best.</small>
        <textarea name="body" rows="10" required maxlength="<?= (int)RT_NOTE_BODY_MAX ?>"><?= e($noteForm['body']) ?></textarea></label>
    <label class="check"><input type="checkbox" name="show" value="1"<?= $noteForm['show'] === '1' ? ' checked' : '' ?>> Show to hotels
        <?= view_q('On: staff of a business on this version see "What\'s new in <version>" once per browser. Off: nobody sees it.') ?></label>
    <div class="actionbar"><button type="submit"><?= view_icon('save') ?>Save</button><a class="button ghost" href="whatsnew.php#notes">Cancel</a></div>
</form>
<?php endif; ?>
<section class="card">
<h2>Release notes</h2>
<p class="muted">Versions in use now <?= view_q('The system version each business shows (the global version, or its own override), worked out the same way as its licence answer.') ?>:
    <?php if (!$inUse): ?>none.<?php else: $parts = []; foreach ($inUse as $v => $ns) { $parts[] = '<strong>' . e($v) . '</strong> (' . e(implode(', ', $ns)) . ')'; } echo implode('; ', $parts) . '.'; endif; ?></p>
<p><a class="button" href="whatsnew.php?note=new#notes"><?= view_icon('plus') ?>New release note</a></p>
<?= $perPicker('nper', $nPer, 'notes') ?>
<?php if (!$nShown): ?>
    <p class="empty">No release notes yet.</p>
<?php else: ?>
<div class="scroll"><table class="list"><thead><tr>
    <?= view_th('Version', 'The system version this note is for.') ?>
    <?= view_th('Title', 'The heading of the What\'s new card.') ?>
    <?= view_th('Released', 'The release date shown with it (optional).') ?>
    <?= view_th('In use by', 'Businesses on this version now. Only they see this note.') ?>
    <?= view_th('Show to hotels', 'On: shown once per browser to the staff of businesses on this version. Off: hidden.') ?>
    <?= view_th('', 'Edit the note, or switch it on or off.') ?>
</tr></thead><tbody>
<?php foreach ($nShown as $n): $on = (int)$n['show'] === 1; ?>
    <tr>
        <td data-label="Version" class="nw"><?= e($n['version']) ?></td>
        <td data-label="Title"><?= view_trunc($n['title']) ?></td>
        <td data-label="Released" class="nw"><?= $when($n['released']) ?></td>
        <td data-label="In use by"><?= isset($inUse[$n['version']]) ? e(implode(', ', $inUse[$n['version']])) : '<span class="muted">Nobody now</span>' ?></td>
        <td data-label="Show to hotels"><span class="pill pill-<?= $on ? 'active' : 'read_only' ?>"><?= $on ? 'On' : 'Off' ?></span></td>
        <td data-label="Actions"><a class="button secondary" href="whatsnew.php?note=<?= (int)$n['id'] ?>#notes"><?= view_icon('edit') ?>Edit</a>
            <?= $sw($on ? 'note_hide' : 'note_show', (int)$n['id'], $on ? 'Turn off' : 'Turn on') ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?= $pager($nPage, $nPages, $nTotal, 'npage', 'notes', 'notes') ?>
<?php endif; ?>
</section>
</section>

<section class="tab-panel" data-tab-panel="banners" id="banners"<?= $openTab === 'banners' ? ' data-tab-open' : '' ?>>
<?php if ($noticeForm !== null): ?>
<form method="post" action="whatsnew.php" class="card" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="notice_save"><input type="hidden" name="id" value="<?= (int)$noticeForm['id'] ?>">
    <h2><?= (int)$noticeForm['id'] > 0 ? 'Edit the banner' : 'New banner' ?></h2>
    <label>Message <small class="hint">One line, at most <?= (int)RT_NOTICE_MAX ?> characters</small>
        <input type="text" name="message" required maxlength="<?= (int)RT_NOTICE_MAX ?>" value="<?= e($noticeForm['message']) ?>"></label>
    <label>Link<small class="hint">Optional: an address starting with https://</small>
        <input type="url" name="link" maxlength="<?= (int)RT_LINK_MAX ?>" pattern="https://.*" value="<?= e($noticeForm['link']) ?>"></label>
    <div class="bill-grid">
        <label>From <?= view_q('The first day it shows (panel time zone).') ?><input type="date" name="starts_on" required value="<?= e(substr((string)$noticeForm['starts_on'], 0, 10)) ?>"></label>
        <label>Until<small class="hint">Optional: the last day it shows</small><input type="date" name="ends_on" value="<?= e(substr((string)$noticeForm['ends_on'], 0, 10)) ?>"></label>
    </div>
    <label>For <select name="tenant_id">
        <option value="">All businesses</option>
        <?php foreach ($tenants as $t): ?>
            <option value="<?= (int)$t['id'] ?>"<?= (string)$noticeForm['tenant_id'] === (string)$t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option>
        <?php endforeach; ?>
    </select></label>
    <label class="check"><input type="checkbox" name="active" value="1"<?= $noticeForm['active'] === '1' ? ' checked' : '' ?>> On</label>
    <div class="actionbar"><button type="submit"><?= view_icon('save') ?>Save</button><a class="button ghost" href="whatsnew.php#banners">Cancel</a></div>
</form>
<?php endif; ?>
<section class="card">
<h2>Banners</h2>
<p class="muted">A banner shows at the top of the businesses' admin pages from its start date to its end date, after their next check-in (within the hour). Staff can close it in their browser. At most <?= (int)RT_NOTICES_SENT ?> show at once, newest first.</p>
<p><a class="button" href="whatsnew.php?notice=new#banners"><?= view_icon('plus') ?>New banner</a></p>
<?= $perPicker('bper', $bPer, 'banners') ?>
<?php if (!$bShown): ?>
    <p class="empty">No banners yet.</p>
<?php else: ?>
<div class="scroll"><table class="list"><thead><tr>
    <?= view_th('Message', 'The words shown at the top of the admin pages.') ?>
    <?= view_th('Link', 'Optional address the banner links to.') ?>
    <?= view_th('From', 'First day it shows (panel time zone).') ?>
    <?= view_th('Until', 'Last day it shows. Empty = until it is turned off.') ?>
    <?= view_th('For', 'All businesses, or one business.') ?>
    <?= view_th('State', 'Showing: on and between its dates today. Scheduled: on, starts later. Ended: its last day has passed. Off: turned off.') ?>
    <?= view_th('', 'Edit the banner, or turn it on or off.') ?>
</tr></thead><tbody>
<?php foreach ($bShown as $b):
    $on = (int)$b['active'] === 1;
    $state = !$on ? ['Off', 'read_only'] : ((string)$b['starts_on'] > $today ? ['Scheduled', 'grace'] : ($b['ends_on'] !== null && (string)$b['ends_on'] < $today ? ['Ended', 'read_only'] : ['Showing', 'active'])); ?>
    <tr>
        <td data-label="Message"><?= view_trunc($b['message']) ?></td>
        <td data-label="Link"><?= (string)$b['link'] !== '' ? view_trunc($b['link']) : view_empty() ?></td>
        <td data-label="From" class="nw"><?= $when($b['starts_on']) ?></td>
        <td data-label="Until" class="nw"><?= $when($b['ends_on']) ?></td>
        <td data-label="For"><?= $b['tenant_id'] === null ? 'All businesses' : e($names[(int)$b['tenant_id']] ?? 'Business #' . (int)$b['tenant_id']) ?></td>
        <td data-label="State"><span class="pill pill-<?= e($state[1]) ?>"><?= e($state[0]) ?></span></td>
        <td data-label="Actions"><a class="button secondary" href="whatsnew.php?notice=<?= (int)$b['id'] ?>#banners"><?= view_icon('edit') ?>Edit</a>
            <?= $sw($on ? 'notice_off' : 'notice_on', (int)$b['id'], $on ? 'Turn off' : 'Turn on') ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?= $pager($bPage, $bPages, $bTotal, 'bpage', 'banners', 'banners') ?>
<?php endif; ?>
</section>
</section>
</div>
<?php view_foot();
