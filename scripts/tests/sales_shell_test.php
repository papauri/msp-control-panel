<?php
// The sales page shell inside the panel's own shell (SALES_MERGE_PLAN.md S7 and S9). Pure: no database, no network, never the real
// sales/data or any real .env, never app/bootstrap.php (it loads the LIVE panel .env). Only app/view.php is loaded from the panel
// (it has no requires), with stand-ins for the four functions it calls from elsewhere: db(), rt_open_count(), csrf_field() and
// flash_take(). Every render runs in its own child PHP process (view.php cannot be loaded twice).
//   php scripts/tests/sales_shell_test.php
// 1. Existing panel pages (S9): the sidebar of every page that existed before the Sales links is the same as it was: the same existing
//    links in the same order, the same highlight and crumb, and the whole rendered head the same once the new links are taken out
//    (a hash of it, captured from the app/view.php of the commit before S9; see SB_BASELINE).
// 2. Sales pages (S7, S9): each sales entry file opens with its sidebar link highlighted and the crumb "Sales / Leads" and so on, and the
//    sales shell (sales/lib/page.php) calls view_head, view_page_head, view_flash and view_foot with the right types (strict_types).
// (--child / --sales / --baseline are the child modes this suite starts itself; --baseline prints SB_BASELINE for a view.php given by path.)

require __DIR__ . '/_harness.php';
$root = dirname(__DIR__, 2);

/** The new sidebar links (S9). Everything else in the sidebar is the existing panel's. */
const SB_NEW_LINKS = ['sales.php', 'sales-leads.php', 'sales-mailbox.php', 'sales-whatsapp.php', 'sales-targeting.php', 'social.php', 'brand.php', 'insights.php', 'sales-audit.php', 'sales-settings.php'];

/** Every page name the panel has: the sidebar pages, the ones that light up a parent link, and a page that is not in the sidebar. */
const SB_PAGES = [
    'index.php', 'tenant.php', 'tenant.php?id=1', 'clients.php', 'invoices.php', 'reports.php', 'outbox.php', 'automations.php', 'problems.php', 'maintenance.php',
    'whatsnew.php', 'terms.php', 'deploy.php', 'backups.php', 'audit.php', 'users.php', 'settings.php', 'keys.php', 'account.php', 'guide.php', 'guide-sales.php',
    'staff.php', 'ai.php', 'client.php', 'document.php', 'recurring.php', 'statement.php', 'other.php',
];

/** What every existing page rendered before S9 (from `git show <commit before S9>:app/view.php`): [link that is highlighted, crumb text, sha1 of the head]. */
const SB_BASELINE = [
    'index.php' => ['index.php', 'Businesses', 'df3dcc12221a7cb09a8717f0b960179e72870ab0'],
    'tenant.php' => ['tenant.php', 'Businesses / Add business', '8a98003f23ffcbc25bf0a48e7ee87a744ce36055'],
    'tenant.php?id=1' => ['index.php', 'Businesses', 'df3dcc12221a7cb09a8717f0b960179e72870ab0'],
    'clients.php' => ['clients.php', 'Businesses / Clients', 'a5ae80ae7e4e8a9a9f3162e8aa285800f4baf228'],
    'invoices.php' => ['invoices.php', 'Billing', '8d726b62c14c3f77837b7e1618954dddae766a31'],
    'reports.php' => ['reports.php', 'Billing / Reports', '227147f49bb2c77c62679f777a6426cebdbf868c'],
    'outbox.php' => ['outbox.php', 'Billing / Outbox', 'ad0d2c2fd469435f8bc79e57ae4bd5c984e70a62'],
    'automations.php' => ['automations.php', 'Billing / Automations', 'f9bca3131f162c44b3006cff773cebadcd6a4873'],
    'problems.php' => ['problems.php', 'Operations / Problem reports', '67680fa117679e06b2c4650f84d359f00fb60d6b'],
    'maintenance.php' => ['maintenance.php', 'Operations / Maintenance', 'd6a20e10043e4e0c4c5b6c7157748cddb796928f'],
    'whatsnew.php' => ['whatsnew.php', 'Operations / What\'s new and banners', 'd7e40f67aeb26b9bf93f86c056050ef63716ac4a'],
    'terms.php' => ['terms.php', 'Operations / Licence terms', '7bb4030a72856107241d707921690c86223a9754'],
    'deploy.php' => ['deploy.php', 'Operations / Deployments', '33b73fd4dbfb87768cf87fd6f731360d9a976e66'],
    'backups.php' => ['backups.php', 'Operations / Backups', 'c923176014624a1fd26794d382242290d3635007'],
    'audit.php' => ['audit.php', 'Operations / Audit log', 'f603fd3124ebadd6934de9e0ccd40c8451de9ba1'],
    'users.php' => ['users.php', 'Settings / Users', '5f78a94020309f3bfd5c5636bb7477e034616685'],
    'settings.php' => ['settings.php', 'Settings', '395c1eec5014dff6ca98856350581c9f720e112f'],
    'keys.php' => ['keys.php', 'Settings / Signing key', 'cfc756237d3647f8534aba6c70f3bf03f6edcfb7'],
    'account.php' => ['account.php', 'Settings / My account', '9369c631b203b0b8e8bfe946ee4eebc3bc604131'],
    'guide.php' => ['guide.php', 'Help / Guide', '836c0270942b4d780b6e31b2b0aa92883a435d32'],
    'guide-sales.php' => ['guide-sales.php', 'Help / Sales guide', '81061a84420c74ee887ec76b95043038670a7b08'],
    'staff.php' => ['index.php', 'Businesses', 'df3dcc12221a7cb09a8717f0b960179e72870ab0'],
    'ai.php' => ['index.php', 'Businesses', 'df3dcc12221a7cb09a8717f0b960179e72870ab0'],
    'client.php' => ['clients.php', 'Businesses / Clients', 'a5ae80ae7e4e8a9a9f3162e8aa285800f4baf228'],
    'document.php' => ['invoices.php', 'Billing', '8d726b62c14c3f77837b7e1618954dddae766a31'],
    'recurring.php' => ['invoices.php', 'Billing', '8d726b62c14c3f77837b7e1618954dddae766a31'],
    'statement.php' => ['invoices.php', 'Billing', '8d726b62c14c3f77837b7e1618954dddae766a31'],
    'other.php' => ['', '', '8bfbadbc80f06dbd91376553d10dba642cca4d95'],
    '(no nav)' => ['', '', 'c5ef89f39eb4df9fe283385dba45a1282d711d99'],
];

// ============================== child modes ==============================
/** The four functions app/view.php calls from elsewhere, and a database stand-in that answers the two reads view_head makes. */
function sb_stubs(): void
{
    $_SESSION = ['admin_id' => 5, 'csrf' => 'tok'];
    $GLOBALS['sb_flash'] = [['ok', 'Panel note']];
    eval('class SbStmt { function execute($a = null) { return true; } function fetchColumn() { return $this->v; } public $v = 0; }
        class SbDb { function query($q) { $s = new SbStmt(); $s->v = 2; return $s; } function prepare($q) { $s = new SbStmt(); $s->v = "owner@example.com"; return $s; } }
        function db() { return new SbDb(); }
        function rt_open_count($db): int { return 3; }
        function csrf_token(): string { return "tok"; }
        function csrf_field(): string { return \'<input type="hidden" name="csrf" value="tok">\'; }
        function flash_take(): array { $f = $GLOBALS["sb_flash"]; $GLOBALS["sb_flash"] = []; return $f; }');
}

/** What a page tells: [active link hrefs, crumb text, the sidebar links in order as [href, label], the group headings in order]. */
function sb_read(string $html): array
{
    preg_match_all('#<a class="side-link( active)?" href="([^"]*)"[^>]*><svg.*?</svg><span class="side-label">([^<]*)</span>#s', $html, $m, PREG_SET_ORDER);
    $links = [];
    $active = [];
    foreach ($m as $x) {
        $links[] = [$x[2], html_entity_decode($x[3], ENT_QUOTES)];
        if ($x[1] !== '') {
            $active[] = $x[2];
        }
    }
    preg_match('#<div class="crumb">(.*?)</div>#s', $html, $c);
    preg_match_all('#<p class="side-h">([^<]*)</p>#', $html, $h);
    return ['active' => $active, 'crumb' => trim(preg_replace('/\s*\/\s*/', ' / ', html_entity_decode(strip_tags(str_replace('</span>', ' </span>', (string)($c[1] ?? ''))), ENT_QUOTES))), 'links' => $links, 'headings' => $h[1]];
}

/** The head of the page with the new Sales / Marketing links taken out, so it can be compared with what the panel rendered before them. */
function sb_without_new(string $html): string
{
    $html = preg_replace('#<div class="side-group"><p class="side-h">(Sales|Marketing)</p>.*?</div>#s', '', $html);
    return (string)preg_replace('#<a class="side-link[^"]*" href="sales-settings\.php"[^>]*>.*?</a>#s', '', $html);
}

if (($argv[1] ?? '') === '--child' || ($argv[1] ?? '') === '--baseline') {
    $viewFile = (string)($argv[2] ?? $root . '/app/view.php');
    [$script, $query] = array_pad(explode('?', (string)($argv[3] ?? 'index.php'), 2), 2, '');
    error_reporting(E_ALL);
    $errs = [];
    set_error_handler(function (int $no, string $msg, string $file, int $line) use (&$errs): bool {
        $errs[] = $msg . ' (' . basename($file) . ':' . $line . ')';
        return true;
    });
    sb_stubs();
    require $viewFile;
    $_SERVER['SCRIPT_NAME'] = '/' . $script;
    parse_str($query, $_GET);
    ob_start();
    view_head('Test page', ($argv[4] ?? '1') === '1');
    echo '<p>body</p>';
    view_foot();
    $html = (string)ob_get_clean();
    echo '@@' . json_encode(['html' => $html, 'errors' => $errs]);
    exit(0);
}

if (($argv[1] ?? '') === '--sales') { // the sales shell, with the panel's real view.php
    $tmp = (string)$argv[2];
    $entry = (string)$argv[3];
    parse_str((string)$argv[4], $_GET);
    putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
    putenv('PM_DATA_DIR=' . $tmp . '/data');
    putenv('PM_OUT_DIR=' . $tmp . '/out');
    putenv('PM_TEST=1');
    error_reporting(E_ALL);
    $errs = [];
    set_error_handler(function (int $no, string $msg, string $file, int $line) use (&$errs): bool {
        if (!(error_reporting() & $no)) {
            return true;
        }
        $errs[] = $msg . ' (' . basename($file) . ':' . $line . ')';
        return true;
    });
    sb_stubs();
    require $root . '/app/view.php';
    define('PM_PANEL', true);
    $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 5, 'email' => 'owner@example.com'];
    $_SERVER['SCRIPT_NAME'] = '/' . $entry;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    // the sales libraries the page index.php loads before it draws anything
    foreach (['store', 'auth', 'agents', 'engage', 'wa_biz', 'social_growth', 'social_modules', 'page'] as $lib) {
        require_once $root . '/sales/lib/' . $lib . '.php';
    }
    if (PM_DATA !== $tmp . '/data') {
        echo 'STOP: PM_DATA is not the temp folder';
        exit(1);
    }
    $tab = (string)($_GET['tab'] ?? 'home');
    $view = (string)($_GET['view'] ?? '');
    $section = (string)($_GET['section'] ?? '');
    $settings = pm_settings();
    $vb = pm_brand_norm((string)($_GET['brand'] ?? 'promanaged'));
    $GLOBALS['PM_DEPT'] = pm_ui_dept_of($tab, $view, $section);
    ob_start();
    $fatal = '';
    try {
        pm_page_panel_open($tab, $view, $section, $vb, $settings, ['ok', 'Sales note']);
        echo '<p>body</p>';
        pm_page_panel_close($tab, $vb, 'tok');
    } catch (Throwable $e) {
        $fatal = get_class($e) . ': ' . $e->getMessage();
    }
    echo '@@' . json_encode(['html' => (string)ob_get_clean(), 'errors' => $errs, 'fatal' => $fatal]);
    exit(0);
}

// ============================== parent ==============================
function sb_run(string $root, array $args): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($root . '/scripts/tests/sales_shell_test.php');
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $raw = (string)shell_exec($cmd . ' 2>&1');
    $pos = strrpos($raw, '@@');
    $r = $pos === false ? null : json_decode(substr($raw, $pos + 2), true);
    return is_array($r) ? $r : ['html' => '', 'errors' => ['no report: ' . substr($raw, 0, 300)], 'fatal' => 'no report'];
}

if (($argv[1] ?? '') === '--baseline-all') { // prints SB_BASELINE for the view.php at the path given (the one from before S9)
    $out = [];
    foreach (SB_PAGES as $p) {
        $r = sb_run($root, ['--child', (string)$argv[2], $p, '1']);
        $i = sb_read($r['html']);
        $out[$p] = [$i['active'][0] ?? '', $i['crumb'], sha1(sb_without_new($r['html']))];
    }
    $out['(no nav)'] = ['', '', sha1(sb_without_new(sb_run($root, ['--child', (string)$argv[2], 'login.php', '0'])['html']))];
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

// ---------- 1. the existing pages ----------
t_ok('the baseline is captured (28 pages and the no-sidebar page)', count(SB_BASELINE) === count(SB_PAGES) + 1);
$cur = [];
foreach (SB_PAGES as $p) {
    $r = sb_run($root, ['--child', $root . '/app/view.php', $p, '1']);
    t_eq("[$p] no PHP warning", [], $r['errors']);
    $i = sb_read($r['html']);
    $cur[$p] = $i;
    $base = SB_BASELINE[$p] ?? null;
    $own = array_values(array_filter($i['active'], fn($h) => !in_array($h, SB_NEW_LINKS, true)));
    t_eq("[$p] the highlighted link is the same", $base[0] ?? null, $own[0] ?? '');
    t_eq("[$p] one link highlighted at most", true, count($i['active']) <= 1);
    t_eq("[$p] the crumb is the same", $base[1] ?? null, $i['crumb']);
    t_eq("[$p] the whole sidebar and head is the same as before once the new links are taken out", $base[2] ?? null, sha1(sb_without_new($r['html'])));
}
$r = sb_run($root, ['--child', $root . '/app/view.php', 'login.php', '0']);
t_eq('[no sidebar] the sign-in shell is the same as before', SB_BASELINE['(no nav)'][2] ?? null, sha1(sb_without_new($r['html'])));

// the sidebar itself, read once
$all = $cur['index.php'];
t_eq('the sidebar headings, in order', ['Businesses', 'Billing', 'Sales', 'Marketing', 'Operations', 'Settings', 'Help'], $all['headings']);
$expected = [
    ['index.php', 'Businesses'], ['tenant.php', 'Add business'], ['clients.php', 'Clients'],
    ['invoices.php', 'Billing'], ['reports.php', 'Reports'], ['outbox.php', 'Outbox'], ['automations.php', 'Automations'],
    ['sales.php', 'Overview'], ['sales-leads.php', 'Leads'], ['sales-mailbox.php', 'Mailbox'], ['sales-whatsapp.php', 'WhatsApp'], ['sales-targeting.php', 'Targeting and messages'],
    ['social.php', 'Social'], ['brand.php', 'Brand'], ['insights.php', 'Insights'], ['sales-audit.php', 'Sales audit'],
    ['problems.php', 'Problem reports'], ['maintenance.php', 'Maintenance'], ['whatsnew.php', "What's new and banners"], ['terms.php', 'Licence terms'], ['deploy.php', 'Deployments'], ['backups.php', 'Backups'], ['audit.php', 'Audit log'],
    ['users.php', 'Users'], ['settings.php', 'Settings'], ['keys.php', 'Signing key'], ['account.php', 'My account'], ['sales-settings.php', 'Sales settings'],
    ['guide.php', 'Guide'], ['guide-sales.php', 'Sales guide'],
];
t_eq('the sidebar links and labels, in order (the existing ones where they were, the new ones after Billing and at the end of Settings)', $expected, $all['links']);
$existing = array_values(array_filter($all['links'], fn($l) => !in_array($l[0], SB_NEW_LINKS, true)));
t_eq('the existing links alone are exactly the old list, in the old order', array_values(array_filter($expected, fn($l) => !in_array($l[0], SB_NEW_LINKS, true))), $existing);

// ---------- 2. the sales pages in the panel shell ----------
$tmp = str_replace('\\', '/', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sales_shell_' . getmypid() . '_' . bin2hex(random_bytes(3)));
foreach ([$tmp, $tmp . '/data', $tmp . '/out'] as $dir) {
    mkdir($dir, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
register_shutdown_function(function () use ($tmp) {
    foreach (['/data', '/out', ''] as $sub) {
        foreach (glob($tmp . $sub . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($tmp . $sub);
    }
});

// entry file => [query the entry opens with, sidebar group, sidebar label, page title, links the strip must hold]
$entries = [
    'sales.php' => ['tab=home', 'Sales', 'Overview', 'Sales overview', []],
    'sales-leads.php' => ['tab=agents', 'Sales', 'Leads', 'Sales', ['sales-leads.php?tab=agents', 'sales-mailbox.php?tab=mailbox', 'sales-whatsapp.php?tab=whatsapp', 'sales-targeting.php?tab=targeting']],
    'sales-mailbox.php' => ['tab=mailbox', 'Sales', 'Mailbox', 'Sales', ['sales-leads.php?tab=agents']],
    'sales-whatsapp.php' => ['tab=whatsapp', 'Sales', 'WhatsApp', 'Sales', ['sales-leads.php?tab=agents']],
    'sales-targeting.php' => ['tab=targeting', 'Sales', 'Targeting and messages', 'Sales', ['sales-leads.php?tab=agents']],
    'social.php' => ['tab=social', 'Marketing', 'Social', 'Social', ['social.php?tab=social&amp;view=shop', 'social.php?tab=social&amp;view=inbox']],
    'brand.php' => ['tab=social&view=studio', 'Marketing', 'Brand', 'Brand', ['brand.php?tab=social&amp;view=kit', 'brand.php?tab=social&amp;view=cleanup']],
    'insights.php' => ['tab=social&view=results', 'Marketing', 'Insights', 'Insights', ['insights.php?tab=social&amp;view=audit', 'insights.php?tab=social&amp;view=numbers']],
    'sales-audit.php' => ['tab=audit', 'Marketing', 'Sales audit', 'Sales audit', ['sales-audit.php?tab=audit&amp;section=followups']],
    'sales-settings.php' => ['tab=settings', 'Settings', 'Sales settings', 'Sales settings', ['sales-settings.php?tab=settings&amp;section=email', 'sales-settings.php?tab=settings&amp;section=health']],
];
foreach ($entries as $entry => [$query, $group, $label, $title, $strip]) {
    $r = sb_run($root, ['--sales', $tmp, $entry, $query]);
    $h = (string)$r['html'];
    t_eq("[$entry] no PHP warning, notice or TypeError from the sales shell", [], $r['errors']);
    t_eq("[$entry] no exception", '', $r['fatal'] ?? '');
    $i = sb_read($h);
    t_eq("[$entry] its own sidebar link is the one highlighted", [$entry], $i['active']);
    t_eq("[$entry] the crumb", $group === $label ? $label : "$group / $label", $i['crumb']);
    t_ok("[$entry] the page title (view_head) names the department", str_contains($h, '<title>' . $title . ' - Licence panel</title>'));
    t_eq("[$entry] one page heading, the department's (the sales head is an h2)", 1, substr_count($h, '<h1>'));
    t_ok("[$entry] the page heading is $title", str_contains($h, '<h1>' . $title . '</h1>'));
    t_eq("[$entry] one panel <main> and one sales area", [1, 1], [substr_count($h, '<main>'), substr_count($h, '<div class="sales-app">')]);
    t_ok("[$entry] the scoped stylesheet is linked, the panel's and the unscoped one are not added", substr_count($h, 'assets/sales/sales.css?v=') === 1 && substr_count($h, 'href="assets/app.css"') === 1 && !str_contains($h, 'assets/sales/app.css'));
    t_ok("[$entry] the business switcher is in the page head", str_contains($h, 'class="page-actions"') && str_contains($h, 'class="dd biz"') && str_contains($h, 'aria-label="Switch business"'));
    t_ok("[$entry] the panel note and the sales note both show", substr_count($h, 'Panel note') === 1 && str_contains($h, '<div class="flash ok">Sales note</div>'));
    t_ok("[$entry] the sales topbar and app rail are not drawn", !str_contains($h, 'class="topbar"><div class="topin"') && !str_contains($h, 'apprail'));
    t_ok("[$entry] the Working overlay is outside <main> (app.js holds it from start; a soft swap would orphan it)", str_contains($h, '</div></main><div class="sales-app sales-app-busy"><div id="busy"') && substr_count($h, 'id="busy"') === 1);
    t_ok("[$entry] the scripts come after the sales area and the page closes the panel's tags", strpos($h, 'assets/sales/app.js') > strpos($h, '</div></main>') && str_ends_with($h, '</main></div></div></body></html>'));
    if ($strip === []) {
        t_ok("[$entry] a department with one page has no tab strip", !str_contains($h, '<nav class="tabs"'));
    } else {
        t_eq("[$entry] exactly one tab strip", 1, substr_count($h, '<nav class="tabs"'));
        foreach ($strip as $href) {
            t_ok("[$entry] the strip links to $href", str_contains($h, 'href="' . $href . '"'));
        }
        t_ok("[$entry] the strip marks the open page", substr_count($h, 'aria-current="page"') >= 2); // the sidebar link and the strip tab
        t_ok("[$entry] the strip never links to the proposal pages", !preg_match('/tab=(proposal|history|template)/', $h));
    }
}
// a tab of a department that is not the entry's default: the strip and the sidebar still follow the page
$r = sb_run($root, ['--sales', $tmp, 'sales-settings.php', 'tab=settings&section=email']);
t_ok('[settings, email section] the strip marks Email', (bool)preg_match('#<a href="sales-settings\.php\?tab=settings&amp;section=email" class="on" aria-current="page">Email</a>#', (string)$r['html']));
$r = sb_run($root, ['--sales', $tmp, 'sales.php', 'tab=home&brand=travel']);
t_eq('[travel] no PHP warning for another business', [], $r['errors']);

t_done('sales_shell_test');
