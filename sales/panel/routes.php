<?php
/**
 * The sales screens inside the MSP control panel (SALES_MERGE_PLAN.md S5): which public entry file owns which sales page,
 * and the sales-only Content-Security-Policy. Pure: no output, no files, no database; sales_route_test.php checks it.
 *   pm_route_entry($tab, $view)          the entry file that owns a page, or null for a page not in the map
 *   pm_route_decide($page, $method, $get) what an entry does with a request: 400, a 302 to the owning entry, or go on
 *   pm_route_csp()                        the CSP for the sales pages only (spec-check B3)
 *   pm_route_location($tab)               "entry?tab=..." for a page given as "tab[&view=..&..][#anchor]" (S6: redirects)
 *   pm_route_link($base, $tab)            the same page as a full address on $base (S6: links in staff emails), '' without a base
 *   pm_route_billing_post($post)          is this POST a proposal/quotation action? Refused in panel mode: Billing owns them (S10)
 * (Names are pm_route_*: the pm_panel_* prefix is the Social module slot registry, lib/social_nav.php.)
 */

declare(strict_types=1);

/** Each entry file and the page it opens when no tab is asked for. These names are the ONLY redirect targets. */
const PM_ROUTE_ENTRIES = [
    'sales.php' => ['tab' => 'home'],
    'sales-leads.php' => ['tab' => 'agents'],
    'sales-mailbox.php' => ['tab' => 'mailbox'],
    'sales-whatsapp.php' => ['tab' => 'whatsapp'],
    'sales-targeting.php' => ['tab' => 'targeting'],
    'social.php' => ['tab' => 'social'],
    'brand.php' => ['tab' => 'social', 'view' => 'studio'],
    'insights.php' => ['tab' => 'social', 'view' => 'results'],
    'sales-audit.php' => ['tab' => 'audit'],
    'sales-settings.php' => ['tab' => 'settings'],
];

/** tab => owning entry. tab=social is split by view below; a social view not listed there is the Social department's. */
const PM_ROUTE_TABS = [
    'home' => 'sales.php',
    'guide' => 'sales.php',
    'agents' => 'sales-leads.php',
    'mailbox' => 'sales-mailbox.php',
    'whatsapp' => 'sales-whatsapp.php',
    'targeting' => 'sales-targeting.php',
    'social' => 'social.php',
    'audit' => 'sales-audit.php',
    'settings' => 'sales-settings.php',
    'business' => 'sales-settings.php',
    // S10: proposals and quotations live in Billing. These pages only show a note pointing there (lib/page_body.php), on one entry.
    'proposal' => 'sales.php',
    'history' => 'sales.php',
    'template' => 'sales.php',
];

/** tab=social views owned by the Brand and Insights departments (pm_ui_nav(), sales/lib/ui.php). */
const PM_ROUTE_SOCIAL_VIEWS = [
    'studio' => 'brand.php',
    'kit' => 'brand.php',
    'optimise' => 'brand.php',
    'voice' => 'brand.php',
    'relearn' => 'brand.php',
    'cleanup' => 'brand.php',
    'results' => 'insights.php',
    'audit' => 'insights.php',
    'numbers' => 'insights.php',
];

/** The entry file that owns a sales page, or null for a page not in the map. */
function pm_route_entry(string $tab, string $view = ''): ?string
{
    if ($tab === 'social') {
        return PM_ROUTE_SOCIAL_VIEWS[$view] ?? 'social.php';
    }
    return PM_ROUTE_TABS[$tab] ?? null;
}

/**
 * What the entry $page does with this request:
 *   ['status' => 404]                          $page is not an entry
 *   ['status' => 400]                          tab, view or section is not a plain string
 *   ['status' => 302, 'location' => string]    a GET/HEAD for a page another entry owns: that entry, same query
 *   ['status' => 200, 'get' => array]          go on, with $_GET = 'get' (the entry's own page filled in when no tab was asked)
 */
function pm_route_decide(string $page, string $method, array $get): array
{
    if (!isset(PM_ROUTE_ENTRIES[$page])) {
        return ['status' => 404];
    }
    foreach (['tab', 'view', 'section'] as $k) {
        if (array_key_exists($k, $get) && !is_string($get[$k])) {
            return ['status' => 400];
        }
    }
    if (!isset($get['tab']) || $get['tab'] === '') {
        unset($get['tab']);
        $get = $get + PM_ROUTE_ENTRIES[$page]; // its own page (a view already asked for is kept, then checked below like any other)
    }
    $owner = pm_route_entry($get['tab'], (string)($get['view'] ?? ''));
    if ($owner !== null && $owner !== $page && in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
        $target = array_key_exists($owner, PM_ROUTE_ENTRIES) ? $owner : 'sales.php'; // only ever a name from the fixed map
        return ['status' => 302, 'location' => $target . '?' . http_build_query($get)];
    }
    return ['status' => 200, 'get' => $get];
}

/**
 * "<entry>?tab=<tab>" for a sales page given as "tab[&view=...&more][#anchor]" (pm_redirect and the moved-page redirect).
 * The tab string keeps the sanitising pm_redirect always had (plus D: no trailing newline); anything else is urlencoded
 * whole and goes to sales.php. The entry is always a name from the fixed map; a page with no entry (S10) goes to sales.php.
 */
function pm_route_location(string $tab): string
{
    $entry = 'sales.php';
    if (preg_match('/^[a-z]+([&#][A-Za-z0-9_=&%.+\-#]*)?$/D', $tab)) {
        parse_str(explode('#', 'tab=' . $tab, 2)[0], $q);
        $owner = pm_route_entry(is_string($q['tab'] ?? null) ? $q['tab'] : '', is_string($q['view'] ?? null) ? $q['view'] : '');
        $entry = $owner !== null && array_key_exists($owner, PM_ROUTE_ENTRIES) ? $owner : 'sales.php';
    } else {
        $tab = urlencode($tab);
    }
    return $entry . '?tab=' . $tab;
}

/** A sales page as a full address for a staff email: $base (APP_URL, the ONE base) + '/' + pm_route_location(). '' without a base. */
function pm_route_link(string $base, string $tab): string
{
    $base = rtrim($base, '/');
    return $base === '' ? '' : $base . '/' . pm_route_location($tab);
}

/**
 * Is this POST one of the proposal / quotation actions Billing now owns (S10)? In panel mode the sales front controller refuses it
 * before anything is read or written: no PDF, no email, no template, price, history or draft change. Pure.
 *   proposal (every do: tailor, preview, download, email, save prices), reuse, clear, template, lines, reset_line,
 *   admin_delete what=proposal (history remove), agents do=proposal (lead -> proposal), agents do=lookup with proposal ticked.
 */
function pm_route_billing_post(array $post): bool
{
    $action = is_string($post['action'] ?? null) ? $post['action'] : '';
    $do = is_string($post['do'] ?? null) ? $post['do'] : '';
    if (in_array($action, ['proposal', 'reuse', 'clear', 'template', 'lines', 'reset_line'], true)) {
        return true;
    }
    if ($action === 'admin_delete' && ($post['what'] ?? null) === 'proposal') {
        return true;
    }
    return $action === 'agents' && ($do === 'proposal' || ($do === 'lookup' && !empty($post['proposal'])));
}

/** The CSP for the sales pages only, replacing the panel's (spec-check B3). The panel pages keep theirs. Strict again at L4. */
function pm_route_csp(): string
{
    return "default-src 'self'; base-uri 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; "
        . "script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:";
}
