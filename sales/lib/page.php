<?php
/**
 * The sales page shell inside the MSP control panel (SALES_MERGE_PLAN.md S7). In panel mode the panel's own view_head() /
 * view_page_head() / view_flash() / view_foot() (app/view.php) are the shell: sidebar, crumb, sign-out. The sales app adds only
 * its own area inside that shell: a stylesheet scoped under .sales-app (assets/sales/sales.css), a page head with the business
 * switcher, ONE tab strip with the pages of the department that is open, and the sales scripts. The sales topbar and app rail
 * are not drawn here. The body of the screen is lib/page_body.php.
 *   pm_page_title($dept)   the page title of a department (the sidebar names the same places)
 *   pm_page_strip(...)     the tab strip: this department's own pages, each linking to the entry file that owns it
 *   pm_page_panel_open()   everything before the body
 *   pm_page_panel_close()  everything after the body
 * Names are pm_page_*: the pm_panel_* prefix is the Social module slot registry (lib/social_nav.php).
 * The panel functions are called with plain strings (this file is strict_types: a wrong type is a TypeError, sales_shell_test.php).
 */

declare(strict_types=1);

/** Page title per department (key = pm_ui_nav() key). The sidebar says Sales, Marketing and "Sales settings". */
const PM_PAGE_TITLES = [
    'hq' => 'Sales overview', 'sales' => 'Sales', 'social' => 'Social', 'brand' => 'Brand', 'insights' => 'Insights',
    'ops' => 'Sales settings', 'audit' => 'Sales audit',
];

function pm_page_title(string $dept): string
{
    return PM_PAGE_TITLES[$dept] ?? 'Sales';
}

/**
 * The one tab strip of the screen: the pages of the department it belongs to (pm_ui_nav()), each as "entry file + ?tab=..." so a
 * click opens the entry that owns the page and the sidebar highlights it. A page with no entry (the proposal pages, S10) is left out.
 * '' when the department has a single page. data-nosoft: the links cross entry files, so they always load a whole page.
 */
function pm_page_strip(string $tab, string $view = '', string $section = ''): string
{
    pm_routes_load();
    $dept = pm_ui_dept_of($tab, $view, $section);
    $items = [];
    $on = '';
    foreach (pm_ui_dept_pages($dept) as $href => $label) {
        parse_str((string)parse_url($href, PHP_URL_QUERY), $q);
        $entry = pm_route_entry(is_string($q['tab'] ?? null) ? $q['tab'] : '', is_string($q['view'] ?? null) ? $q['view'] : '');
        if ($entry === null) {
            continue;
        }
        $to = $entry . $href;
        $items[$to] = [pm_h($label), $to];
        if ($on === '' && pm_ui_href_on($href, $tab, $view, $section)) {
            $on = $to;
        }
    }
    return count($items) > 1 ? '<div data-nosoft>' . pm_ui_tabs($items, $on, (string)(pm_ui_nav()[$dept]['label'] ?? 'Sales')) . '</div>' : '';
}

/** S10: what a proposal, history or template page shows inside the panel (and any tab with no screen of its own): a pointer to Billing. */
function pm_page_billing_note(): string
{
    return '<div class="card empty nofold"><b>Proposals and quotations now live in Billing.</b><br>'
        . '<span class="muted">Create, send and track them in the control panel\'s Billing.</span>'
        . '<div class="btns" style="justify-content:center"><a class="btn primary" href="invoices.php">Open Billing</a></div></div>';
}

/** Everything before the body: the panel shell, the scoped stylesheet, the page head with the business switcher, the tab strip, the notes. */
function pm_page_panel_open(string $tab, string $view, string $section, string $vb, array $settings, ?array $flash): void
{
    $dept = (string)($GLOBALS['PM_DEPT'] ?? pm_ui_dept_of($tab, $view, $section));
    $title = pm_page_title($dept);
    view_head($title);
    // view_head() has no hook for a second stylesheet: the link sits right after it, inside the page body.
    echo '<link rel="stylesheet" href="assets/sales/sales.css?v=' . (int)@filemtime(dirname(PM_ROOT) . '/public/assets/sales/sales.css') . '">';
    echo '<div class="sales-app">';
    echo view_page_head(pm_h($title), pm_h((string)(pm_ui_nav()[$dept]['job'] ?? '')), '<div data-nosoft>' . pm_ui_biz_menu($settings, $vb, $tab, $view) . '</div>');
    echo pm_page_strip($tab, $view, $section);
    view_flash(); // the panel's own notes
    if ($flash) { // the sales note ($_SESSION['pm_flash'] = [kind, text], read at the top of the sales front controller)
        echo '<div class="flash ' . pm_h((string)($flash[0] ?? '')) . '">' . pm_h((string)($flash[1] ?? '')) . '</div>';
    }
}

/**
 * Everything after the body. The sales scripts and the "Working" overlay go AFTER the sales area's closing </main>: the soft page swap
 * in app.js replaces the contents of <main> (a swap would orphan the overlay app.js already holds) and loads a whole page when it finds a script in there. view_foot() then closes the panel's tags
 * (its own </main> finds none open and is ignored by the browser).
 */
function pm_page_panel_close(string $tab, string $vb, string $csrf): void
{
    echo pm_rs_bar($tab, $vb, $csrf);
    echo '</div></main>'; // .sales-app, then the panel's <main>
    // The "Working" overlay stays OUTSIDE <main>: app.js looks it up once at start, and a soft page swap replaces everything inside <main>.
    echo '<div class="sales-app sales-app-busy"><div id="busy" role="status" aria-live="polite"><div class="bcard"><div class="spin"></div><b id="busyMsg">Working…</b><span id="busyTime"></span><span>Please wait. Other buttons are paused so two tasks cannot clash.</span></div></div></div>';
    if (pm_agents_ready()) { // app.js reads this from <body>, which is the panel's
        echo '<script>document.body.setAttribute("data-ai","1");</script>';
    }
    $dir = dirname(PM_ROOT) . '/public/assets/sales/';
    echo '<script src="assets/sales/app.js?v=' . (int)@filemtime($dir . 'app.js') . '"></script>';
    echo '<script src="assets/sales/ui.js?v=' . (int)@filemtime($dir . 'ui.js') . '"></script>';
    echo '<script>function addRow(btn) {const table = btn.previousElementSibling.previousElementSibling; const tpl = btn.previousElementSibling; const i = +table.dataset.next; table.dataset.next = i + 1; table.tBodies[0].insertAdjacentHTML("beforeend", tpl.innerHTML.replaceAll("__i__", "n" + i));}</script>';
    view_foot();
}
