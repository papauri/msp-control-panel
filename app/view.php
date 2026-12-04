<?php
// Output helpers. Everything user-derived goes through e().

function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Which sidebar link is the current one. Pages that belong to a section light up that section's link.
function view_nav_current(): string
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'tenant.php') {
        // tenant.php with an id is one business (Businesses); without one it is the add form.
        return (isset($_GET['id']) || isset($_POST['id'])) ? 'index.php' : 'tenant.php';
    }
    $parent = [
        'staff.php' => 'index.php', 'ai.php' => 'index.php',
        'client.php' => 'clients.php',
        'document.php' => 'invoices.php', 'recurring.php' => 'invoices.php', 'statement.php' => 'invoices.php',
    ];
    return $parent[$script] ?? $script;
}

// One 16px line icon as inline SVG (the panel's CSP allows no icon font, no CDN and no inline style).
// Presentation attributes only; the colour follows the text (currentColor). An unknown name gives ''.
function view_icon(string $name): string
{
    static $paths = [
        'business' => '<rect x="4" y="3" width="16" height="18" rx="1.5"/><path d="M9 7.5h2M13 7.5h2M9 11.5h2M13 11.5h2M10 21v-4h4v4"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'clients' => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/><path d="M16 5.2a3.2 3.2 0 0 1 0 5.6M18 14.4c2 .8 3 2.8 3 5.6"/>',
        'billing' => '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v4h4M9 12h7M9 16h7"/>',
        'reports' => '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
        'outbox' => '<path d="M21 3 3 10.5l7 2.5 2.5 7z"/><path d="M10 13 21 3"/>',
        'automations' => '<path d="M17 3l3 3-3 3"/><path d="M4 11V9a3 3 0 0 1 3-3h13"/><path d="M7 21l-3-3 3-3"/><path d="M20 13v2a3 3 0 0 1-3 3H4"/>',
        'maintenance' => '<path d="M15 5a4 4 0 0 0-3.6 5.6L4.5 17.5a1.8 1.8 0 0 0 2.5 2.5l6.9-6.9A4 4 0 0 0 19 9l-2.5 2.5-2-.5-.5-2L16.5 6.5A4 4 0 0 0 15 5z"/>',
        'deploy' => '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v4h16v-4"/>',
        'backups' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v12c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 12c0 1.7 3.1 3 7 3s7-1.3 7-3"/>',
        'audit' => '<rect x="5" y="4" width="14" height="17" rx="1.5"/><path d="M9 4V3h6v1M9 10h6M9 14h6M9 18h3"/>',
        'users' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.9 3.1-7 7-7s7 3.1 7 7"/>',
        'settings' => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="M11 12 20 3M16 7l3 3M14 9l2 2"/>',
        'account' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6.5 18.5c1.2-2 3.1-3 5.5-3s4.3 1 5.5 3"/>',
        'guide' => '<path d="M4 5.5A1.5 1.5 0 0 1 5.5 4H20v15H5.5A1.5 1.5 0 0 0 4 20.5z"/><path d="M4 20.5A1.5 1.5 0 0 0 5.5 22H20M8 8h8"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="1.5"/><path d="M9 7V4h6v3M3 13h18"/>',
        'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'logout' => '<path d="M9 4H5v16h4M16 8l4 4-4 4M20 12H9"/>',
        'chevron' => '<path d="M9 6l6 6-6 6"/>',
        'chevron_down' => '<path d="M6 9l6 6 6-6"/>',
        // For Phase B (buttons with an icon and a label).
        'save' => '<path d="M5 3h11l4 4v14H5z"/><path d="M8 3v5h7V3M8 21v-7h8v7"/>',
        'edit' => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13 7l4 4"/>',
        'download' => '<path d="M12 4v12M7 11l5 5 5-5"/><path d="M4 20h16"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="1.5"/><path d="M3 7l9 6 9-6"/>',
        'trash' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'close' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'eye' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'copy' => '<rect x="8" y="8" width="12" height="12" rx="1.5"/><path d="M16 8V5.5A1.5 1.5 0 0 0 14.5 4h-9A1.5 1.5 0 0 0 4 5.5v9A1.5 1.5 0 0 0 5.5 16H8"/>',
        'back' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'print' => '<path d="M7 9V3h10v6M7 17H4v-7h16v7h-3"/><rect x="7" y="14" width="10" height="7"/>',
        'flag' => '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
        'bell' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
        'terms' => '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v4h4M9 11h7M9 15h4"/><path d="M12.5 18l1.5 1.5 3-3"/>',
    ];
    if (!isset($paths[$name])) {
        return '';
    }
    return '<svg class="ic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . $paths[$name] . '</svg>';
}

// One sidebar link; $current is the href of the active page. The label sits in its own span (the command bar reads it).
function view_nav_link(string $href, string $label, string $current, string $extra = '', string $icon = ''): string
{
    $on = $href === $current;
    return '<a class="side-link' . ($on ? ' active' : '') . '" href="' . e($href) . '"' . ($on ? ' aria-current="page"' : '') . '>'
        . ($icon !== '' ? view_icon($icon) : '') . '<span class="side-label">' . e($label) . '</span>' . $extra . '</a>';
}

/* Hooks the shell and app.js use (the page scripts look these up, so they are named here too):
   - [data-cmdk]: any button that opens the command bar (Ctrl+K / Cmd+K, or "/" when no field has focus). It lists the
     sidebar links of the page and only navigates.
   - Tabs on one page (Phase B markup): <div data-tabs> holding <div class="tabs" role="tablist"> with
     <button type="button" role="tab" data-tab="NAME">, and one <section class="tab-panel" data-tab-panel="NAME"> per tab.
     app.js opens the tab holding, in this order: the element the URL #hash points at; a .flash (not .flash-info:
     those are standing notes), .error or [aria-invalid] element (a form that failed); an element marked data-tab-open; else the last tab used on this page
     (sessionStorage only); else the first. Without script every panel simply stays visible. */

function view_head(string $title, bool $nav = true): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow">'
        . '<title>' . e($title) . ' - Licence panel</title>'
        . '<link rel="preload" href="assets/fonts/Manrope.ttf" as="font" type="font/ttf" crossorigin>'
        . '<link rel="stylesheet" href="assets/app.css"><script src="assets/app.js" defer></script></head><body>';
    view_shell_state($nav);
    if ($nav) {
        // Outbox: emails waiting for approval (one cheap count; the nav still renders if it fails).
        $waiting = 0;
        try {
            $waiting = (int)db()->query("SELECT COUNT(*) FROM cp_outbox WHERE status = 'pending'")->fetchColumn();
        } catch (Throwable $ex) {
            $waiting = 0;
        }
        // Problem reports still open (0 before migration 018; never stops the nav).
        $openReports = rt_open_count(db());
        $repBadge = $openReports > 0
            ? '<span class="side-badge" title="' . $openReports . ' open problem report' . ($openReports === 1 ? '' : 's') . '">' . $openReports . '</span>'
            : '';
        $cur = view_nav_current();
        $badge = $waiting > 0
            ? '<span class="side-badge" title="' . $waiting . ' waiting for approval">' . $waiting . '</span>'
            : '';
        $groups = [
            'Businesses' => [['index.php', 'Businesses'], ['tenant.php', 'Add business'], ['clients.php', 'Clients']],
            'Billing' => [['invoices.php', 'Billing'], ['reports.php', 'Reports'], ['outbox.php', 'Outbox'], ['automations.php', 'Automations']],
            'Sales' => [['sales.php', 'Overview'], ['sales-leads.php', 'Leads'], ['sales-mailbox.php', 'Mailbox'], ['sales-whatsapp.php', 'WhatsApp'], ['sales-targeting.php', 'Targeting and messages']],
            'Marketing' => [['social.php', 'Social'], ['brand.php', 'Brand'], ['insights.php', 'Insights'], ['sales-audit.php', 'Sales audit']],
            'Operations' => [['problems.php', 'Problem reports'], ['maintenance.php', 'Maintenance'], ['whatsnew.php', 'What\'s new and banners'],
                ['terms.php', 'Licence terms'], ['deploy.php', 'Deployments'], ['backups.php', 'Backups'], ['audit.php', 'Audit log']],
            'Settings' => [['users.php', 'Users'], ['settings.php', 'Settings'], ['keys.php', 'Signing key'], ['account.php', 'My account'], ['sales-settings.php', 'Sales settings']],
            'Help' => [['guide.php', 'Guide'], ['guide-sales.php', 'Sales guide']],
        ];
        // One icon per link (see view_icon).
        $icons = ['index.php' => 'business', 'tenant.php' => 'plus', 'clients.php' => 'clients', 'invoices.php' => 'billing', 'reports.php' => 'reports',
            'outbox.php' => 'outbox', 'automations.php' => 'automations', 'maintenance.php' => 'maintenance', 'deploy.php' => 'deploy',
            'problems.php' => 'flag', 'whatsnew.php' => 'bell', 'terms.php' => 'terms', 'backups.php' => 'backups', 'audit.php' => 'audit', 'users.php' => 'users', 'settings.php' => 'settings', 'keys.php' => 'key',
            'account.php' => 'account', 'guide.php' => 'guide', 'guide-sales.php' => 'briefcase',
            'sales.php' => 'briefcase', 'sales-leads.php' => 'clients', 'sales-mailbox.php' => 'mail', 'sales-whatsapp.php' => 'outbox', 'sales-targeting.php' => 'flag',
            'social.php' => 'bell', 'brand.php' => 'edit', 'insights.php' => 'reports', 'sales-audit.php' => 'eye', 'sales-settings.php' => 'settings'];
        $menu = '';
        $crumb = '';
        foreach ($groups as $heading => $links) {
            $menu .= '<div class="side-group"><p class="side-h">' . e($heading) . '</p>';
            foreach ($links as [$href, $label]) {
                $menu .= view_nav_link($href, $label, $cur, $href === 'outbox.php' ? $badge : ($href === 'problems.php' ? $repBadge : ''), $icons[$href] ?? '');
                if ($href === $cur) {
                    // A page named like its section (Billing) shows the name once, not "Billing / Billing".
                    $crumb = $label === $heading ? '<strong>' . e($label) . '</strong>'
                        : '<span>' . e($heading) . '</span><span class="sep" aria-hidden="true">/</span><strong>' . e($label) . '</strong>';
                }
            }
            $menu .= '</div>';
        }
        // Who is signed in (display only; the page already required sign-in before it got here).
        $who = '';
        try {
            // A plain read by the session's admin id, not auth_current again: rendering never ends or changes the session.
            if (!empty($_SESSION['admin_id'])) {
                $st = db()->prepare('SELECT email FROM cp_admins WHERE id = ?');
                $st->execute([(int)$_SESSION['admin_id']]);
                $who = (string)($st->fetchColumn() ?: '');
            }
        } catch (Throwable $ex) {
            $who = '';
        }
        echo '<input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Show the menu">'
            . '<div class="app">'
            . '<header class="mobilebar"><a class="side-brand" href="index.php"><span class="brand-mark">L</span>Licence panel</a>'
            . '<button type="button" class="secondary icon-btn" data-cmdk aria-label="Search the menu">' . view_icon('search') . '</button>'
            . '<label for="nav-toggle" class="nav-btn">' . view_icon('menu') . 'Menu</label></header>'
            . '<aside class="sidebar" aria-label="Main menu"><a class="side-brand" href="index.php"><span class="brand-mark">L</span>Licence panel</a>'
            . '<nav class="side-nav">' . $menu . '</nav>'
            . '<div class="side-foot">' . ($who !== '' ? '<p class="side-user" title="' . e($who) . '"><span class="muted">Signed in as</span><span class="side-user-email">' . e($who) . '</span></p>' : '')
            . '<form method="post" action="logout.php" class="inline">' . csrf_field()
            . '<button type="submit" class="link">' . view_icon('logout') . 'Sign out</button></form></div></aside>'
            . '<div class="content"><div class="topbar"><div class="crumb">' . $crumb . '</div>'
            . '<button type="button" class="secondary cmdk-btn" data-cmdk aria-label="Search the menu (Ctrl K)">' . view_icon('search')
            . '<span class="cmdk-label">Jump to a page</span><span class="kbd-keys"><kbd>Ctrl</kbd> <kbd>K</kbd></span></button></div>';
    }
    if (!$nav) {
        // Sign-in pages (login, forgot, reset, setup): the brand above one centred card.
        echo '<main class="auth"><p class="auth-brand"><span class="brand-mark">L</span>Licence panel</p>';
        return;
    }
    echo '<main>';
}

// Remembers whether view_head opened the sidebar shell, so view_foot closes the same tags.
function view_shell_state(?bool $set = null): bool
{
    static $nav = false;
    if ($set !== null) {
        $nav = $set;
    }
    return $nav;
}

function view_foot(): void
{
    echo view_shell_state() ? '</main></div></div></body></html>' : '</main></body></html>';
}

// Page header: the title and one line of description on the left, the page's main action on the right.
// All arguments are HTML that is already escaped (use e() for anything user-derived). $eyebrowHtml is an optional small
// line above the title (a section name or breadcrumb). $metaHtml is an optional row of soft pills under the title (kind,
// hosted, trial words): put the page's labels there instead of inside the title. Put ONE primary action first in
// $actionsHtml and the rest as secondary / ghost buttons (or inside view_menu).
function view_page_head(string $titleHtml, string $descHtml = '', string $actionsHtml = '', string $eyebrowHtml = '', string $metaHtml = ''): string
{
    return '<div class="page-head"><div>' . ($eyebrowHtml !== '' ? '<p class="eyebrow">' . $eyebrowHtml . '</p>' : '') . '<h1>' . $titleHtml . '</h1>'
        . ($metaHtml !== '' ? '<div class="page-meta">' . $metaHtml . '</div>' : '')
        . ($descHtml !== '' ? '<p class="page-desc">' . $descHtml . '</p>' : '') . '</div>'
        . ($actionsHtml !== '' ? '<div class="page-actions">' . $actionsHtml . '</div>' : '') . '</div>';
}

// A "More" button that opens a short list of links ($itemsHtml: <a> tags, already escaped). app.js closes it on an outside click.
function view_menu(string $label, string $itemsHtml): string
{
    return '<details class="menu"><summary class="button secondary">' . e($label) . view_icon('chevron_down') . '</summary>'
        . '<div class="menu-list">' . $itemsHtml . '</div></details>';
}

function view_flash(): void
{
    foreach (flash_take() as $f) {
        echo '<p class="flash flash-' . e($f[0]) . '">' . e($f[1]) . '</p>';
    }
}

function view_pill(string $status, bool $override = false): string
{
    $labels = ['active' => 'Active', 'grace' => 'Grace', 'read_only' => 'Read only', 'suspended' => 'Suspended'];
    $label = $labels[$status] ?? $status;
    return '<span class="pill pill-' . e($status) . '">' . e($label) . '</span>'
        . ($override ? ' <span class="tag">override</span>' : '');
}

// Free-trial words ("Free trial – 12 days left" / "Trial ended") as a pill (Part 3). '' gives ''.
function view_trial_tag(string $words): string
{
    if ($words === '') {
        return '';
    }
    return '<span class="pill ' . ($words === 'Trial ended' ? 'pill-trial-ended' : 'pill-trial') . '">' . e($words) . '</span>';
}

// Column header: the name and a small "?" badge that holds the help text.
function view_th(string $name, string $help, string $short = ''): string
{
    // The "?" badge carries the full help (hover, focus or tap); the same text stays as the header tooltip.
    // $short is no longer shown as a second line: the badge replaces it.
    return '<th scope="col" title="' . e($help) . '">' . e($name) . view_q($help) . '</th>';
}

// The small "?" badge on its own (figure cards, totals, fact strips): what it counts, from where, for which period.
function view_q(string $help): string
{
    return '<span class="q" tabindex="0" role="note" data-help="' . e($help) . '" aria-label="' . e($help) . '">?</span>';
}

// One muted dash for any empty value, on every table.
// One fact in a <dl class="facts"> grid: a small grey name over its value ($html is already escaped). $class 'wide' makes
// it span the whole row (an address, notes).
function view_fact(string $name, string $html, string $help = '', string $class = ''): string
{
    return '<div' . ($class !== '' ? ' class="' . e($class) . '"' : '') . '><dt>' . e($name) . ($help !== '' ? view_q($help) : '') . '</dt><dd>' . $html . '</dd></div>';
}

function view_empty(): string
{
    return '<span class="muted" title="Nothing recorded">&ndash;</span>';
}

// Cell text kept on one line, cut with an ellipsis, full value in the tooltip.
function view_trunc($v): string
{
    return '<span class="trunc" title="' . e($v) . '">' . e($v) . '</span>';
}
