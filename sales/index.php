<?php
/**
 * ProManaged IT — Proposals
 * Fill in a client, generate the proposal/contract PDF, email it, and let the client sign online.
 * Locally: start.bat. Sign-in accounts (USER_* lines) and APP_URL (signing links) live in .env; see lib/auth.php.
 */
declare(strict_types=1);
require __DIR__ . '/lib/store.php';
pm_routes_load(); // the route map (pm_redirect, the moved-page redirect); the entry file has normally loaded it already
require __DIR__ . '/lib/auth.php'; // functions only; the gate runs below
pm_session_open(); // standalone: the sales session (httponly, Lax, secure on HTTPS); inside the panel: nothing, the panel's session is the only one
require __DIR__ . '/lib/pdf.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/agents.php';
require __DIR__ . '/lib/engage.php';
require_once __DIR__ . '/lib/wa_biz.php'; // WhatsApp Business: approved answers and campaigns are sent from here (off without keys in .env)
require __DIR__ . '/lib/social_growth.php';
require __DIR__ . '/lib/social_modules.php'; // Social extension registry + every lib/sx_*.php module
require __DIR__ . '/lib/page.php'; // the page shell inside the panel (view_head / view_foot of app/view.php)

// ---------- Access: sign-in accounts in .env, an admin manages them; inside the panel, the panel admin (lib/auth.php) ----------
pm_auth_gate(); // nothing below runs for someone signed out

$csrf = pm_csrf(); // inside the panel: the panel's csrf_token() (same $_SESSION['csrf'] key)

$settings = pm_settings();
$tpl = pm_template();
pm_tm_fix_once(); // Travel Malawi drafts from before the no-name, no-traveller opening rule
$tab = $_GET['tab'] ?? 'home';
$here = $tab . ($tab === 'social' && isset($_GET['view']) ? '&view=' . preg_replace('/[^a-z]/', '', (string)$_GET['view']) : '');
$moved = pm_ui_moved($here);
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $moved !== $here) { // an old link to a page that now lives elsewhere
    $keep = array_diff_key($_GET, ['tab' => 1, 'view' => 1]);
    header('Location: ' . pm_route_location($moved) . ($keep ? '&' . http_build_query($keep) : '')); // the entry file that owns the new place
    exit;
}
$section = preg_replace('/[^a-z]/', '', (string)($_GET['section'] ?? ''));
if (isset($_GET['brand'])) {
    $_SESSION['abrand'] = pm_brand_norm($_GET['brand']);
}
$vb = pm_auth_brand_gate(pm_brand_norm($_SESSION['abrand'] ?? 'promanaged')); // which brand's screens to show: only a business the signed-in person may open
$GLOBALS['PM_WHO'] = pm_user() ? pm_user()['name'] : (string)($_SESSION['who'] ?? ''); // which team member is working (for notes and ownership): the signed-in person
if ($tab === 'audit' && !pm_user_is_admin()) { // the Audit department watches the team: the admin's only (lib/sx_teamaudit.php)
    pm_auth_deny('Only an admin can open the Audit department.');
}
$flash = $_SESSION['pm_flash'] ?? null; // pm_flash, not flash: the panel keeps its own list of [type, msg] under 'flash'
unset($_SESSION['pm_flash']);

function pm_redirect(string $tab, string $msg = '', string $kind = 'ok'): never
{
    if ($msg !== '') {
        $_SESSION['pm_flash'] = [$kind, $msg];
    }
    $tab = pm_ui_moved($tab); // a page that moved: send them to its new place
    header('Location: ' . pm_route_location($tab)); // the owning entry file (sales/panel/routes.php, same tab check); $tab may carry filters or a #anchor
    exit;
}

function pm_next_ref(array $s, bool $consume): string
{
    $ref = sprintf('%s-%s-%03d', $s['ref_prefix'] ?: 'PM', date('Y'), (int)$s['next_ref']);
    if ($consume) { // each business has its own numbering
        $stored = pm_load('settings', 'pm_default_settings');
        if (pm_brand() === 'travel') {
            $stored['travel']['next_ref'] = (int)$s['next_ref'] + 1;
        } elseif (pm_brand_is_custom(pm_brand())) {
            $stored['brands'][pm_brand()]['next_ref'] = (int)$s['next_ref'] + 1;
        } else {
            $stored['next_ref'] = (int)$s['next_ref'] + 1;
        }
        pm_save('settings', $stored);
    }
    return $ref;
}

function pm_proposal_from_post(array $in, array $settings): array
{
    $t = fn($k) => trim((string)($in[$k] ?? ''));
    $extras = [];
    foreach ((array)($in['extras'] ?? []) as $i => $q) {
        if ((int)$q > 0) {
            $extras[(int)$i] = (int)$q;
        }
    }
    $num = fn($x) => (is_numeric($x) && (float)$x >= 0) ? (string)(float)$x : '';
    $extraPrice = [];
    foreach ((array)($in['extra_price'] ?? []) as $i => $x) {
        $extraPrice[(int)$i] = $num($x);
    }
    $cur = pm_currency($settings, $t('currency') ?: (string)($settings['default_quote_currency'] ?? $settings['currency']));
    $rate = (float)($in['rate'] ?? 0);
    // The lead (and the AI wording written for it) only carries over while the form is still about that business: typed over with another client,
    // the proposal is not recorded on the first lead, and the pipeline finds the right one by email or name instead.
    $leadId = (string)($_SESSION['draft']['lead_id'] ?? '');
    $sameLead = true;
    if ($leadId !== '') {
        $ld = pm_leads_read()[$leadId] ?? null;
        $norm = fn($v) => preg_replace('/[^a-z0-9]/', '', strtolower((string)$v));
        $sameLead = is_array($ld) && (($norm($ld['name'] ?? '') !== '' && $norm($ld['name'] ?? '') === $norm($t('business')))
            || (trim((string)($ld['email'] ?? '')) !== '' && strcasecmp(trim((string)$ld['email']), $t('email')) === 0));
        if (!$sameLead) {
            $leadId = '';
        }
    }
    return [
        'business' => $t('business'), 'contact' => $t('contact'), 'contact_title' => $t('contact_title'),
        'email' => $t('email'), 'phone' => $t('phone'), 'address' => $t('address'), 'tpin' => $t('tpin'),
        'package' => (int)($in['package'] ?? 0), 'extras' => $extras,
        'currency' => $cur['code'], 'rate' => $rate > 0 ? $rate : (float)$cur['rate'],
        'price_setup' => $num($in['price_setup'] ?? ''), 'price_monthly' => $num($in['price_monthly'] ?? ''),
        'extra_price' => $extraPrice,
        'discount_setup' => (float)($in['discount_setup'] ?? 0), 'discount_monthly' => (float)($in['discount_monthly'] ?? 0),
        'doc_type' => in_array($in['doc_type'] ?? '', ['pitch', 'contract', 'both'], true) ? $in['doc_type'] : 'both',
        'date' => $t('date') ?: date('Y-m-d'), 'start_date' => $t('start_date'), 'personal_note' => $t('personal_note'),
        'cc' => $t('cc'), 'subject' => $t('subject'), 'body' => (string)($in['body'] ?? ''),
        'ai_edited' => !empty($in['edit_use']) ? pm_parse_edit((array)($in['edit'] ?? [])) : null,
        'charge' => !empty($in['charge']), 'price_mode' => ($in['price_mode'] ?? '') === 'from' ? 'from' : 'exact',
        'ai' => !empty($in['clear_ai']) ? null : (!empty($in['edit_use']) ? pm_parse_edit((array)($in['edit'] ?? [])) : ($sameLead ? ($_SESSION['draft']['ai'] ?? null) : null)), 'lead_id' => $leadId,
    ];
}

/** Turn the "edit the wording" fields into the same structure the AI produces. */
function pm_parse_edit(array $e): ?array
{
    $lines = fn($k) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($e[$k] ?? '')))));
    $pains = [];
    foreach ($lines('pain_points') as $row) {
        $c = array_pad(array_map('trim', explode('|', $row, 4)), 4, '');
        if ($c[0] !== '' && $c[1] !== '') {
            $pains[] = ['pain' => $c[0], 'cost' => $c[1], 'fix' => $c[2], 'fact' => $c[3]];
        }
    }
    $ai = ['cover_hook' => trim((string)($e['cover_hook'] ?? '')), 'intro' => trim((string)($e['intro'] ?? '')), 'what_we_know' => $lines('what_we_know'), 'pain_points' => $pains, 'gains' => $lines('gains')];
    return ($ai['cover_hook'] || $ai['intro'] || $ai['what_we_know'] || $pains || $ai['gains']) ? $ai : null;
}

/** The template in this proposal's currency. */
function pm_tpl_for(array $settings, array $tpl, array $p): array
{
    $c = pm_currency($settings, $p['currency']);
    $type = (string)($tpl['packages'][(int)$p['package']]['type'] ?? '');
    $tpl['charging'] = !empty($p['charge']); // Travel Malawi onboarding: free unless "charge" is ticked
    $tpl['price_from'] = ($p['price_mode'] ?? 'exact') === 'from'; // quotation shows "From" prices
    $t = pm_template_in(pm_apply_line($tpl, $type), (float)$p['rate'], (float)$c['round']);
    return pm_apply_ai($t, $p['ai'] ?? null, $type);
}

// ---------- Branding kit pictures (download) ----------
if (isset($_GET['kit']) && pm_brand_valid((string)($_GET['b'] ?? '')) && preg_match('/^(profile-\d+|cover-\d+x\d+)\.png$/', (string)$_GET['kit'])) {
    $kf = pm_kit_dir($_GET['b']) . '/' . $_GET['kit'];
    if (!is_file($kf)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/png');
    if (isset($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9]/', '', pm_brand_name((string)$_GET['b'])) . '-' . $_GET['kit'] . '"');
    }
    readfile($kf);
    exit;
}

// ---------- Photos and logo read from the business's website (Brand > Brand kit) ----------
if (isset($_GET['sitepic']) && pm_brand_valid((string)($_GET['b'] ?? '')) && preg_match('/^(photo-\d+\.jpg|logo\.png)$/', (string)$_GET['sitepic']) && function_exists('pm_sl_dir')) {
    $sf = pm_sl_dir((string)$_GET['b']) . '/' . $_GET['sitepic'];
    if (!is_file($sf)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . (str_ends_with($sf, '.png') ? 'image/png' : 'image/jpeg'));
    header('Cache-Control: private, max-age=300');
    readfile($sf);
    exit;
}

// ---------- Cover studio pictures (drawn by code, cached) ----------
if (isset($_GET['studio']) && in_array($_GET['studio'], ['cover', 'profile'], true)) {
    $sb = (string)($_GET['b'] ?? '');
    if (!pm_brand_valid($sb)) {
        http_response_code(404);
        exit;
    }
    $sid = (string)($_GET['id'] ?? 'new');
    $sw = (int)($_GET['w'] ?? 800);
    $sh = $_GET['studio'] === 'profile' ? $sw : (int)($_GET['h'] ?? 420);
    if (!preg_match('/^([a-f0-9]{12}|saved|new)$/', $sid) || $sw < 64 || $sh < 64 || $sw > 3200 || $sh > 3200 || $sw * $sh > 6000000) {
        http_response_code(404);
        exit;
    }
    pm_brand_set($sb);
    $spec = pm_studio_get($sb, $sid);
    if (!empty($_GET['style']) && isset(PM_SD_STYLES[(string)$_GET['style']])) { // a style gallery thumbnail: this design in another style
        $spec['style'] = (string)$_GET['style'];
    }
    if (!empty($_GET['pstyle']) && isset(PM_SD_PSTYLES[(string)$_GET['pstyle']])) {
        $spec['pstyle'] = (string)$_GET['pstyle'];
    }
    $tk = preg_match('/^[a-z]{1,12}$/', (string)($_GET['t'] ?? '')) ? (string)$_GET['t'] : '';
    $sf = pm_studio_for_target($sb, $spec, (string)$_GET['studio'], $sw, $sh, $tk);
    if ($sf === '') {
        http_response_code(503);
        exit;
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=600');
    if (isset($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9]/', '', pm_brand_name($sb)) . '-' . ($tk !== '' ? $tk : $_GET['studio']) . '-' . $sw . 'x' . $sh . '.png"');
    }
    readfile($sf);
    exit;
}

// ---------- Social post pictures ----------
if (isset($_GET['simg']) && preg_match('/^[a-f0-9]{20}$/', (string)$_GET['simg'])) {
    $sf = pm_social_img_file((string)$_GET['simg'], (string)($_GET['size'] ?? 'sq'), (int)($_GET['slide'] ?? 0)); // unknown sizes fall back to the square
    if ($sf === '') {
        http_response_code(404);
        exit;
    }
    $sjpg = (bool)preg_match('/\.jpe?g$/i', $sf);
    header('Content-Type: ' . ($sjpg ? 'image/jpeg' : 'image/png'));
    header('Cache-Control: private, max-age=300');
    if (isset($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="post-' . $_GET['simg'] . (preg_match('/^[A-Za-z0-9]{1,8}$/', (string)($_GET['size'] ?? '')) ? '-' . $_GET['size'] : '') . ((int)($_GET['slide'] ?? 0) > 0 ? '-' . (int)$_GET['slide'] : '') . ($sjpg ? '.jpg' : '.png') . '"');
    }
    readfile($sf);
    exit;
}
if (isset($_GET['explainer']) && function_exists('pm_ex_serve')) { // a one-page ad's picture or PDF (lib/sx_explainer.php)
    pm_ex_serve();
}
if (isset($_GET['camp']) && function_exists('pm_camp_serve')) { // a campaign's flyer files or its zip pack (lib/sx_campaign.php)
    pm_camp_serve();
}
if (isset($_GET['sslides']) && preg_match('/^[a-f0-9]{20}$/', (string)$_GET['sslides'])) { // all slides of a carousel as one zip
    $sz = array_values(array_filter(pm_social_posts(), fn($p) => $p['id'] === $_GET['sslides']))[0] ?? null;
    $spaths = $sz && function_exists('pm_card_slides') ? array_values(array_filter((array)pm_card_slides($sz, '4x5'), 'is_file')) : [];
    if (!$spaths || !class_exists('ZipArchive')) {
        http_response_code($spaths ? 500 : 404);
        exit($spaths ? 'The server has no zip support (php-zip).' : 'No slides for this post.');
    }
    $ztmp = tempnam(sys_get_temp_dir(), 'sl');
    $zip = new ZipArchive();
    if ($zip->open($ztmp, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Could not make the zip.');
    }
    foreach ($spaths as $zi => $zf) {
        $zip->addFile($zf, sprintf('slide-%02d.png', $zi + 1));
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="slides-' . $_GET['sslides'] . '.zip"');
    header('Content-Length: ' . filesize($ztmp));
    readfile($ztmp);
    @unlink($ztmp);
    exit;
}
// ---------- Suggestions while typing in a "find a business" box (JSON; local = what we already know, web = one cached web search) ----------
$sgText = $_GET['names'] ?? $_GET['suggest'] ?? null; // "names" is the current parameter; "suggest" is what an older cached page still sends
if (is_string($sgText)) {
    $sgBrand = pm_brand_valid((string)($_GET['brand'] ?? '')) ? (string)$_GET['brand'] : pm_brand_norm($_SESSION['abrand'] ?? '');
    session_write_close(); // a slow web search must not freeze the user's other pages
    pm_brand_set($sgBrand);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    @set_time_limit(90);
    $sgRows = ($_GET['mode'] ?? '') === 'web' ? pm_suggest_web($sgText, $sgBrand) : pm_suggest_local($sgText, $sgBrand);
    $sgRows = array_values(array_filter($sgRows, fn($r) => pm_user_can_brand(pm_brand_norm($r['brand'] ?? $sgBrand)))); // only businesses this person may open
    echo json_encode(['rows' => $sgRows] + (!empty($GLOBALS['PM_SUGGEST_NOTE']) ? ['note' => (string)$GLOBALS['PM_SUGGEST_NOTE']] : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Scheduled posts go out when the app is in use too (throttled), unless the scheduler (cron) ran in the last 5 minutes.
    // The session is released first: a slow publish must not freeze every other page of this user.
    $hbAge = pm_social_heartbeat_age();
    if ($hbAge === null || $hbAge >= 300) {
        session_write_close();
        try {
            pm_social_due();
        } catch (Throwable) {
        }
        @session_start();
    }
    try {
        function_exists('pm_inbox_kick') && pm_inbox_kick(); // replies are read while the app is open even if the scheduled task stopped
    } catch (Throwable) {
    }
}

// ---------- Weekly data archive download (C3-G01): only a file from the archive list, never a path ----------
if (isset($_GET['archive']) && is_string($_GET['archive'])) {
    if (!pm_user_is_admin()) {
        pm_auth_deny('Only an admin can download the data archive (it holds every business).');
    }
    $af = pm_archive_path($_GET['archive']);
    if ($af === '') {
        http_response_code(404);
        exit('Not found');
    }
    pm_ta_log('action', 'download the data archive — ' . basename($af), '', ['area' => 'Operations', 'ok' => true, 'flag' => 'risk']);
    header('Content-Type: ' . (str_ends_with($af, '.zip') ? 'application/zip' : 'application/gzip'));
    header('Content-Disposition: attachment; filename="' . basename($af) . '"');
    header('Content-Length: ' . filesize($af));
    readfile($af);
    exit;
}

// ---------- Google Ads Editor CSV (Social > Google Ads) ----------
if (isset($_GET['gads_csv']) && function_exists('pm_gads_csv')) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9]/', '', pm_brand_name($vb)) . '-google-ads.csv"');
    echo pm_gads_csv($vb);
    exit;
}
// ---------- One-page offer download (a business added in the app) ----------
if (isset($_GET['onepager']) && is_string($_GET['onepager'])) {
    $opb = (string)$_GET['onepager'];
    if (!pm_brand_is_custom($opb)) {
        http_response_code(404);
        exit('Not found');
    }
    $opf = pm_build_onepager($opb);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9]/', '', pm_brand_name($opb)) . '-one-page-offer.pdf"');
    header('Content-Length: ' . filesize($opf));
    readfile($opf);
    exit;
}

// ---------- Photo desk: a small picture of a candidate cover photo (the library is private, so it is served here) ----------
if (isset($_GET['pdimg'])) {
    $pb = (string)($_GET['b'] ?? '');
    $pk = (string)$_GET['pdimg'];
    if (!pm_brand_valid($pb) || !preg_match('/^(current|site|lib-[A-Za-z0-9_-]{3,40})$/', $pk)) {
        http_response_code(404);
        exit;
    }
    pm_brand_set($pb);
    $pf = pm_pd_path($pb, $pk);
    $pj = $pf !== '' ? pm_pd_thumb($pf, 520) : '';
    if ($pj === '') {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=600');
    echo $pj;
    exit;
}
// ---------- Link thumbnail (data/ is private, so it is served here) ----------
if (isset($_GET['thumb'])) {
    $tf = pm_link_thumb_path(pm_brand_norm($_GET['thumb']));
    if (!is_file($tf)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=300');
    readfile($tf);
    exit;
}

// ---------- Live progress of the agents (polled by the Agents screen) ----------
if (isset($_GET['runstatus'])) {
    pm_brand_set((string)($_SESSION['abrand'] ?? 'promanaged'));
    $rs = pm_run_state();
    $new = 0;
    if (($rs['state'] ?? '') === 'running') {
        $since = (string)substr((string)($rs['started'] ?? ''), 0, 16);
        foreach (pm_leads() as $lx) {
            $new += (($lx['brand'] ?? 'promanaged') === pm_brand() && (string)($lx['created'] ?? '') >= $since) ? 1 : 0;
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['state' => $rs['state'] ?? 'idle', 'phase' => $rs['phase'] ?? '', 'step' => (int)($rs['step'] ?? 0), 'steps' => (int)($rs['steps'] ?? 7), 'done' => (int)($rs['done'] ?? 0), 'total' => (int)($rs['total'] ?? 0), 'new_leads' => $new]);
    exit;
}

// ---------- Serve a saved PDF ----------
if (isset($_GET['file'])) {
    $f = PM_OUT . '/' . basename((string)$_GET['file']);
    if (!is_file($f) || strtolower(pathinfo($f, PATHINFO_EXTENSION)) !== 'pdf') {
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . basename($f) . '"');
    readfile($f);
    exit;
}

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        pm_redirect($tab, 'That upload is bigger than this server accepts (post_max_size ' . ini_get('post_max_size') . ', upload_max_filesize ' . ini_get('upload_max_filesize') . '). Use a smaller file.', 'err');
    }
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        pm_redirect($tab, 'Your session expired. Please try again.', 'err');
    }
    $action = $_POST['action'] ?? '';
    if ($action === 'agents' && ($_POST['do'] ?? '') === 'delete_ticked') { // the leads list has one tick box per lead: its Delete ticked button is the admin's delete (checked just below)
        $action = $_POST['action'] = 'admin_delete';
        $_POST['what'] = 'leads';
        $_POST['back'] = 'agents&status=' . preg_replace('/[^a-z_]/', '', (string)($_POST['rs'] ?? 'active'));
    }
    register_shutdown_function(fn() => pm_ta_post_done((string)$action, $_POST, $vb)); // the activity log: who did what, and what the app said back (Audit department)
    if (($action === 'agents' && in_array($_POST['do'] ?? '', ['delete', 'lead_forget'], true)) || in_array($action, ['admin_delete', 'access', 'brand_create', 'brand_archive', 'brand_unhide', 'brand_delete', 'archive_restore', 'audit'], true) && !pm_user_is_admin()) {
        pm_redirect('home', 'Only an admin can do that.', 'err'); // accounts, adding or removing a business, restoring data, the audit
    }
    if (defined('PM_PANEL') && pm_route_billing_post($_POST)) { // S10: inside the panel, proposals and quotations live in Billing; nothing here is built, sent or saved
        pm_redirect('proposal', 'Proposals and quotations now live in Billing. Nothing was created, sent or saved here.', 'err');
    }
    if ($action === 'mail_log') { // Operations > Email > Sent emails (lib/maillog.php)
        $mlDo = (string)($_POST['do'] ?? '');
        if ($mlDo === 'clear') {
            $ok = pm_ml_clear((string)($_POST['id'] ?? ''));
            pm_redirect('settings&section=email#sentlog', $ok ? 'Marked as not sent: it can be sent again.' : 'That email is no longer waiting.', $ok ? 'ok' : 'err');
        }
        if ($mlDo === 'sync') {
            @set_time_limit(120);
            $mlLeads = pm_leads();
            $mlN = pm_ml_sync_sent($mlLeads, 365, $mlRep);
            ($mlN || !empty($mlRep['foldered'])) && pm_leads_save($mlLeads);
            pm_redirect((string)($_POST['back'] ?? '') === 'agents' ? 'agents&status=contacted' : 'settings&section=email#sentlog', 'Compared ' . (int)$mlRep['read'] . ' emails in the Sent folders with the leads: ' . count($mlRep['found']) . ' lead' . (count($mlRep['found']) === 1 ? ' was' : 's were') . ' emailed, ' . $mlN . ' of them newly marked contacted (out of Active), and all of them are in the folder "Already contacted".' . ($mlRep['boxes'] ? ' ' . implode('; ', $mlRep['boxes']) . '.' : ''));
        }
        pm_redirect('settings&section=email#sentlog');
    }
    if ($action === 'audit' && ($_POST['do'] ?? '') === 'talk_delete') { // Audit > Agent conversations: the admin deletes one day
        $tdDay = preg_match('/^\d{4}-\d\d-\d\d$/', (string)($_POST['day'] ?? '')) ? (string)$_POST['day'] : '';
        $tdOk = $tdDay !== '' && pm_talk_delete($tdDay);
        pm_redirect('audit&section=talk', $tdOk ? 'The agents\' conversation of ' . date('j M Y', strtotime($tdDay)) . ' was deleted.' : 'That day could not be deleted.', $tdOk ? 'ok' : 'err');
    }
    if ($action === 'audit') { // Audit department: run the AI audit now, the weekly audit on or off (lib/sx_teamaudit.php)
        [$auMsg, $auOk, $auTo] = pm_ta_action($_POST);
        pm_redirect($auTo, $auMsg, $auOk ? 'ok' : 'err');
    }
    if ($action === 'access') { // Team access: add, turn on or off, delete, set a password, choose businesses (lib/auth.php)
        [$acMsg, $acOk] = pm_auth_action($_POST);
        pm_redirect('settings&section=team#access', $acMsg, $acOk ? 'ok' : 'err');
    }
    if ($action === 'admin_delete') { // the admin deletes leads, archived leads, a message, a note or a proposal row (lib/sx_admin.php)
        $adW = (string)($_POST['what'] ?? '');
        $adId = (string)($_POST['id'] ?? '');
        $adI = (int)($_POST['i'] ?? -1);
        $adBack = (string)($_POST['back'] ?? '');
        $adTo = preg_match('/^[a-z]+(&[a-z_]+=[A-Za-z0-9_.\-]*)*(#[A-Za-z0-9_-]+)?$/', $adBack) ? $adBack : 'agents';
        $adIds = (array)($_POST['ids'] ?? []);
        [$adOk, $adMsg] = match ($adW) {
            'lead', 'leads' => ($n = pm_adm_delete_leads($adW === 'lead' ? [$adId] : $adIds)) ? [true, $n === 1 ? 'Lead deleted.' : "$n leads deleted."] : [false, 'Tick the leads to delete first.'],
            'archived' => ($n = pm_adm_delete_archived($adIds)) ? [true, "$n archived lead" . ($n === 1 ? '' : 's') . ' deleted for good.'] : [false, 'Tick the archived leads to delete first.'],
            'msg' => pm_adm_delete_msg($adId, $adI),
            'note' => pm_adm_delete_note($adId, $adI),
            'proposal' => pm_adm_delete_proposal($adI),
            default => [false, 'Nothing to delete.'],
        };
        pm_agent_log('Admin', 'Deleted ' . $adW . ($adId !== '' ? ' ' . $adId : '') . ($adOk ? '' : ' (failed)'));
        pm_redirect($adTo, $adMsg, $adOk ? 'ok' : 'err');
    }

    if ($action === 'proposal') {
        $p = pm_proposal_from_post($_POST, $settings);
        pm_brand_set(pm_brand_of_type((string)($tpl['packages'][$p['package']]['type'] ?? ''))); // Travel Malawi packages speak as Travel Malawi
        $settings = pm_settings();
        $_SESSION['draft'] = $p;
        $do = $_POST['do'] ?? 'preview';
        if (!empty($_POST['save_prices']) || $do === 'save_prices') {
            // Prices on this screen are in the quote currency; the standard price list is in the base currency.
            $toBase = fn($v) => round((float)$v / max(0.000001, (float)$p['rate']), 2);
            $pi = $p['package'];
            if (isset($tpl['packages'][$pi])) {
                if ($p['price_setup'] !== '') { $tpl['packages'][$pi]['setup'] = $toBase($p['price_setup']); }
                if ($p['price_monthly'] !== '') { $tpl['packages'][$pi]['monthly'] = $toBase($p['price_monthly']); }
            }
            foreach ($p['extra_price'] as $ei => $ep) {
                if ($ep !== '' && isset($tpl['extras'][$ei])) { $tpl['extras'][$ei]['price'] = $toBase($ep); }
            }
            pm_save('template', $tpl);
            if ($do === 'save_prices') {
                pm_redirect('proposal', 'Standard prices updated (stored in ' . $settings['currency'] . '). Every new proposal uses them from now on.');
            }
        }
        if ($p['business'] === '') {
            pm_redirect('proposal', 'Enter the client\'s business name first.', 'err');
        }

        if ($do === 'polish') {
            @set_time_limit(300); // two AI passes can take a minute
            $pkg = $tpl['packages'][(int)$p['package']] ?? [];
            $lead = pm_leads()[$p['lead_id']] ?? null;
            try {
                $ai = pm_agent_polish($p, pm_apply_line($tpl, (string)($pkg['type'] ?? '')), $pkg, $lead);
            } catch (Throwable $e) {
                pm_redirect('proposal', 'The AI could not tailor this proposal: ' . $e->getMessage(), 'err');
            }
            $p['ai'] = ['cover_hook' => (string)($ai['cover_hook'] ?? ''), 'intro' => (string)($ai['intro'] ?? ''), 'pain_points' => (array)$ai['pain_points']];
            $p['personal_note'] = trim((string)($ai['personal_note'] ?? '')) ?: $p['personal_note'];
            $p['subject'] = trim((string)($ai['email_subject'] ?? '')) ?: $p['subject'];
            $p['body'] = trim((string)($ai['email_body'] ?? '')) ?: $p['body'];
            $_SESSION['draft'] = $p;
            pm_redirect('proposal', 'Tailored for ' . $p['business'] . '. Preview the PDF and read the email before you send: the AI only used facts we hold about them.');
        }

        $tplQ = pm_tpl_for($settings, $tpl, $p);
        pm_set_free(!empty($tplQ['free']));
        pm_set_from(!empty($tplQ['price_from']));
        // A pitch has nothing to sign but still gets a tracked link (opens are counted, the client can answer with one tap).
        $canSign = pm_app_url() !== '' && ($p['doc_type'] === 'pitch' || !empty($settings['online_signing']));

        if ($do === 'preview') {
            $ref = pm_next_ref($settings, false) . '-DRAFT';
            $file = pm_build_pdf($settings, $tplQ, $p, $ref, ['sign_url' => $canSign ? pm_sign_url(str_repeat('0', 32)) : '']);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . basename($file) . '"');
            readfile($file);
            @unlink($file);
            exit;
        }

        if ($do === 'email') { // never to someone who asked us to stop
            $lx = pm_leads();
            $lxl = $lx[$p['lead_id']] ?? null;
            if (($lxl['status'] ?? '') === 'optout' || pm_suppressed($lx, (string)$p['email'], (string)($lxl['id'] ?? ''))) {
                pm_redirect('proposal', ($p['business'] ?: 'That address') . ' asked not to be contacted. Nothing was sent.', 'err');
            }
        }
        if ($do === 'email') { // email bodies never carry prices: they are in the attached proposal
            $rawMail = $tplQ['emails'][$p['doc_type']] ?? $tplQ['emails']['both'];
            $baseM = $tpl['emails'][$p['doc_type']] ?? $tpl['emails']['both'];
            $rawBody = (trim($p['body']) === '' || trim($p['body']) === trim($baseM['body'])) ? $rawMail['body'] : $p['body'];
            if (pm_has_price($rawBody)) {
                pm_redirect('proposal', 'The email text mentions a price. Prices belong in the attached proposal, not the email: remove the amount from the email and try again.', 'err');
            }
        }

        // Guard against prices that are missing zeros or missing altogether.
        $chk = pm_quote($tplQ, $p);
        $step = (float)pm_currency($settings, $p['currency'])['round'];
        foreach (['price_setup' => 'setup', 'price_monthly' => 'monthly'] as $f => $lab) {
            if ($p[$f] !== '' && (float)$p[$f] > 0 && $step >= 100 && (float)$p[$f] < $step * 10) {
                pm_redirect('proposal', "The $lab price you typed is {$p['currency']} " . number_format((float)$p[$f]) . '. Prices on this form are in ' . $p['currency'] . ' and are normally in the hundreds of thousands. Add the missing zeros, or clear the box to use the standard price.', 'err');
            }
        }
        if ($chk['setup'] <= 0 && $chk['monthly'] <= 0 && empty($tplQ['free'])) {
            pm_redirect('proposal', 'This package has no price yet. Type the setup and monthly price on the form, or set the package price in the Template tab.', 'err');
        }

        $ref = pm_next_ref($settings, true);
        $token = bin2hex(random_bytes(16));
        $p['sign_url'] = $canSign ? pm_sign_url($token) : '';
        $file = pm_build_pdf($settings, $tplQ, $p, $ref, ['sign_url' => $p['sign_url']]);
        $q = pm_quote($tplQ, $p);
        $docLabel = $p['doc_type'] === 'pitch' ? 'Proposal' : ($p['doc_type'] === 'contract' ? 'Service Agreement' : 'Proposal and Service Agreement');
        pm_record_save([
            'token' => $token, 'ref' => $ref, 'created' => date('Y-m-d H:i:s'), 'sent_at' => null,
            'doc_label' => $docLabel, 'brand' => pm_brand(), 'p' => $p, 'tpl' => $tplQ, 'file' => basename($file), 'hash' => hash_file('sha256', $file),
            'valid_until' => date('Y-m-d', strtotime($p['date'] . ' +' . (int)$tpl['valid_days'] . ' days')),
            'status' => 'created', 'viewed_at' => null, 'signed' => null,
        ]);
        $entry = [
            'token' => $token, 'ref' => $ref, 'when' => date('Y-m-d H:i'), 'business' => $p['business'], 'contact' => $p['contact'],
            'email' => $p['email'], 'package' => $q['package']['name'], 'currency' => $p['currency'], 'setup' => $q['setup'], 'monthly' => $q['monthly'],
            'doc_type' => $p['doc_type'], 'file' => basename($file), 'status' => 'Downloaded', 'proposal' => $p,
            'sign_url' => $p['sign_url'],
        ];

        if ($do === 'email') {
            $vars = pm_email_vars($settings, $tplQ, $p, $q, $ref);
            $mail = $tplQ['emails'][$p['doc_type']] ?? $tplQ['emails']['both'];
            $baseMail = $tpl['emails'][$p['doc_type']] ?? $tpl['emails']['both'];
            // The form is pre-filled with the standard email. If you left it unchanged, use this package's own wording.
            $useOwn = fn($posted, $base) => trim($posted) === '' || trim($posted) === trim($base);
            $subject = pm_fill($useOwn($p['subject'], $baseMail['subject']) ? $mail['subject'] : $p['subject'], $vars);
            $body = pm_fill($useOwn($p['body'], $baseMail['body']) ? $mail['body'] : $p['body'], $vars);
            $mres = pm_mail($settings, [
                'to' => $p['email'], 'cc' => $p['cc'], 'subject' => $subject, 'body' => $body, 'attachments' => [$file], 'kind' => 'proposal',
                'button' => $p['sign_url'] ? [$p['doc_type'] === 'pitch' ? 'View your proposal online' : 'Review and sign online', $p['sign_url']] : null, 'link' => pm_link_card(),
            ]);
            [$ok, $err] = $mres;
            $msgId = (string)($mres[2] ?? '');
            $entry['status'] = $ok ? 'Emailed ' . date('j M, H:i') : 'Email failed';
            if ($ok) {
                $rec = pm_record_load($token);
                $rec['sent_at'] = date('Y-m-d H:i:s');
                $rec['status'] = 'sent';
                pm_record_save($rec);
                $nowM = date('Y-m-d H:i');
                pm_funnel_mark((string)($p['lead_id'] ?? ''), (string)$p['email'], (string)$p['business'], 'proposal', [ // the pipeline moves on its own
                    'proposal_ref' => $ref, 'proposal_sent_at' => $nowM, 'last_out' => $nowM, 'awaiting_reply_since' => null,
                    'msg_ids' => pm_lead_msgids_merged((string)($p['lead_id'] ?? ''), (string)$p['email'], $msgId)]);
            }
            $h = pm_history();
            array_unshift($h, $entry);
            pm_save('history', $h);
            if ($ok) {
                unset($_SESSION['draft']);
                pm_redirect('history', "Sent $ref to {$p['email']}.");
            }
            pm_redirect('proposal', "The PDF was created ($ref) but the email did not send: $err", 'err');
        }

        $h = pm_history();
        array_unshift($h, $entry);
        pm_save('history', $h);
        if (!empty($p['lead_id'])) {
            pm_funnel_mark((string)$p['lead_id'], '', (string)$p['business'], 'proposal', ['proposal_ref' => $ref, 'proposal_sent_at' => date('Y-m-d H:i')]);
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }

    if ($action === 'agents') {
        @set_time_limit(300); // reading the inbox and asking the AI can take a while
        pm_brand_set((string)($_SESSION['abrand'] ?? 'promanaged'));
        $settings = pm_settings();
        $do = (string)($_POST['do'] ?? '');
        $acfg = pm_agents_config();
        $leads = pm_leads();
        $id = (string)($_POST['id'] ?? '');
        $lead = $leads[$id] ?? null;
        // After any action, return to exactly where the user was: the same lead (focused or in the list) with the same filters.
        $ctxS = preg_match('/^[a-z]+$/', (string)($_POST['rs'] ?? '')) ? $_POST['rs'] : '';
        $ctxT = (string)($_POST['rt'] ?? '');
        $keep = ($ctxS !== '' ? '&status=' . $ctxS : '') . ($ctxT !== '' ? '&type=' . urlencode($ctxT) : '') . ((int)($_POST['rp'] ?? 0) > 1 ? '&p=' . (int)$_POST['rp'] : '')
            . (preg_match('/^(&(q|city|has|min|sort|folder)=[A-Za-z0-9%._+-]*)*$/', (string)($_POST['rf'] ?? '')) ? (string)($_POST['rf'] ?? '') : ''); // the other filters of the list
        $back = function (string $m = '', string $k = 'ok') use (&$id, $do, $keep) {
            if ($m !== '' && function_exists('pm_talk') && in_array($do, ['send_now', 'followup_send', 'approve_send', 'turn_down', 'move_to', 'send', 'outbox_retry', 'run', 'research', 'followups_ai', 'followup_ai', 'draft_outreach'], true)) {
                pm_talk(pm_brand(), 'owner', html_entity_decode(strip_tags($m), ENT_QUOTES)); // what the owner decided, in the Audit's conversation
            }
            if (($_POST['bt'] ?? '') === 'whatsapp') {
                pm_redirect('whatsapp', $m, $k);
            }
            if (($_POST['bt'] ?? '') === 'scout') { // "I replied" on Social > Scouting
                pm_redirect('social&view=scout#posts', $m, $k);
            }
            if (in_array($_POST['bt'] ?? '', ['targeting', 'home', 'ops'], true)) { // the page the button was on
                pm_redirect(['home' => 'home', 'ops' => 'settings&section=connections'][$_POST['bt']] ?? 'targeting', $m, $k);
            }
            $noLead = in_array($do, ['delete', 'lead_forget', 'plan', 'run', 'find_names', 'config', 'director', 'refresh_models', 'check_replies', 'sync_all', 'add', 'approve_send', 'send_now', 'followup_send', 'unapprove_send', 'set_send_after', 'dismiss_unmatched', 'folder_add', 'folder_remove', 'folder_rename', 'folder_delete', 'outbox_retry', 'outbox_discard', 'move_to', 'turn_down', 'tb_strike'], true);
            if ($id !== '' && !$noLead) {
                pm_redirect(!empty($_POST['rl']) ? 'agents&lead=' . $id : 'agents' . $keep . '&at=' . rawurlencode($id) . '#l' . $id, $m, $k); // at= opens the page of the list that holds the lead
            }
            pm_redirect('agents' . (in_array($do, ['delete', 'plan', 'approve_send', 'send_now', 'followup_send', 'unapprove_send', 'set_send_after', 'folder_add', 'folder_remove', 'outbox_retry', 'outbox_discard', 'move_to', 'turn_down'], true) ? $keep : ''), $m, $k);
        };

        if ($do === 'run') {
            if (!pm_agents_ready()) {
                $back('Add ' . pm_agents_missing_key() . ' to .env first (see the notice on this page).', 'err');
            }
            $back(pm_agents_launch() ? 'The agents are out searching. This page shows progress; it takes a few minutes.' : (pm_can_spawn() ? 'The agents are already running.' : 'This server does not let the app start background work, so the agents run from the scheduled task (README: Scheduling on a server).'), pm_can_spawn() ? 'ok' : 'err');
        }
        if ($do === 'find_names') {
            if (!pm_agents_ready()) {
                $back('Add ' . pm_agents_missing_key() . ' to .env first.', 'err');
            }
            $back(pm_agents_launch('names') ? 'Looking for owner and manager names. This page shows progress.' : (pm_can_spawn() ? 'The agents are already running.' : 'This server does not let the app start background work, so the agents run from the scheduled task (README: Scheduling on a server).'), pm_can_spawn() ? 'ok' : 'err');
        }
        if ($do === 'lead_forget' && $id !== '') { // MARKETING.md MG-G03: privacy
            $r = function_exists('pm_lead_forget') ? pm_lead_forget($id) : ['ok' => false, 'msg' => 'Not available.'];
            pm_redirect('agents', $r['msg'], $r['ok'] ? 'ok' : 'err');
        }
        if ($do === 'restore_leads') { // MARKETING.md C3-G03: several archived leads at once
            [, $msgR] = pm_lead_unarchive_many((array)($_POST['ids'] ?? []));
            pm_redirect('agents&status=all', $msgR);
        }
        if ($do === 'restore_lead' && $id !== '') { // MARKETING.md C2-G02: bring a lead back from the archive
            [$okR, $msgR] = function_exists('pm_lead_unarchive') ? pm_lead_unarchive($id) : [false, 'Not available.'];
            pm_redirect('agents' . ($okR ? '&status=all&at=' . rawurlencode($id) . '#l' . $id : ''), $msgR, $okR ? 'ok' : 'err');
        }
        if ($do === 'export') { // MARKETING.md MG-G03: JSON export (no secrets)
            $json = function_exists('pm_data_export') ? pm_data_export(pm_brand()) : '{}';
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="promanaged-' . pm_brand() . '-export-' . date('Y-m-d') . '.json"');
            echo $json;
            exit;
        }
        if ($do === 'config') {
            $list = fn($k) => array_values(array_filter(array_map('trim', explode(',', (string)($_POST['cfg'][$k] ?? '')))));
            $grp = ($_POST['cfg']['_group'] ?? 'targeting') === 'ai' ? 'ai' : 'targeting'; // the Sales form saves who to look for, limits and replies; Operations saves the AI settings
            $c = $acfg;
            if ($grp === 'targeting') { $c['cities'] = $list('cities'); }
            if ($grp === 'targeting') { $c['no_limit'] = !empty($_POST['cfg']['no_limit']); } // the owner decides how many emails go out a day: no limit, no warm-up
            if ($grp === 'targeting' && isset($_POST['cfg']['markets'])) { $c['markets'] = $list('markets') ?: ['Malawi']; }
            if ($grp === 'targeting') { $c['sectors'] = $list('sectors'); }
            if ($grp === 'targeting') { $c['offerings'] = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['cfg']['offerings'] ?? ''))))); }
            if ($grp === 'ai') { $c['daily_token_budget'] = max(0, (int)($_POST['cfg']['daily_token_budget'] ?? 400000)); }
            if ($grp === 'ai') { $c['daily_usd_budget'] = max(0, round((float)($_POST['cfg']['daily_usd_budget'] ?? 1), 2)); }
            if ($grp === 'ai') { $c['quality'] = ($_POST['cfg']['quality'] ?? '') === 'balanced' ? 'balanced' : 'economy'; }
            $gm = (string)($_POST['cfg']['gemini_model'] ?? 'economy');
            if ($grp === 'targeting') { $c['reply_mode'] = ($_POST['cfg']['reply_mode'] ?? '') === 'auto' ? 'auto' : 'draft'; }
            if ($grp === 'targeting') { $c['wa_reply_mode'] = ($_POST['cfg']['wa_reply_mode'] ?? '') === 'draft' ? 'draft' : 'auto'; }
            if ($grp === 'ai') { $c['gemini_model'] = ($gm === 'auto' || $gm === 'economy' || preg_match('/^gemini-[a-z0-9.\-]+$/', $gm)) ? $gm : 'economy'; }
            foreach (($grp === 'ai' ? ['parallel' => [1, 6]] : ['new_per_day' => [1, 50], 'scouts_per_day' => [1, 12], 'send_cap' => [0, 2000], 'wa_cap' => [0, 150], 'followup_days' => [1, 30], 'max_followups' => [0, 5]]) as $k => [$lo, $hi]) {
                $c[$k] = max($lo, min($hi, (int)($_POST['cfg'][$k] ?? $c[$k])));
            }
            foreach ($grp === 'targeting' ? array_keys($c['enabled']) : [] as $k) {
                $c['enabled'][$k] = !empty($_POST['cfg']['enabled'][$k]);
            }
            $raw = pm_load('agents_config', 'pm_agents_default_config');
            if (pm_brand() !== 'promanaged') { // another business keeps its own targets and limits; the AI settings are shared
                $raw['reply_mode'] = $c['reply_mode'];
                $raw['wa_reply_mode'] = $c['wa_reply_mode'];
                $raw['gemini_model'] = $c['gemini_model'];
                $raw['parallel'] = $c['parallel'];
                $raw['daily_token_budget'] = $c['daily_token_budget'];
                $raw['daily_usd_budget'] = $c['daily_usd_budget'];
                $raw['quality'] = $c['quality'];
                $own = ['sectors', 'cities', 'markets', 'new_per_day', 'scouts_per_day', 'send_cap', 'no_limit', 'wa_cap', 'followup_days', 'max_followups', 'proposals_per_day', 'enabled'];
                $own[] = 'offerings'; // every business keeps its own list of what it offers
                if (pm_brand_is_custom(pm_brand())) {
                    $own = array_merge($own, ['existing_clients']);
                    if ($grp === 'targeting') { $c['existing_clients'] = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['cfg']['existing_clients'] ?? ''))))); }
                }
                $raw[pm_brand()] = array_intersect_key($c, array_flip($own));
                pm_save('agents_config', $raw);
            } else {
                foreach (pm_brands_custom(true) + ['travel' => 1] as $ob => $_unused) { // the other businesses' own blocks are kept as they are
                    if (isset($raw[$ob])) {
                        $c[$ob] = $raw[$ob];
                    }
                }
                pm_save('agents_config', $c);
            }
            $back('Agent settings saved.');
        }
        if ($do === 'lookup') {
            $b = pm_brand_valid((string)($_POST['brand'] ?? '')) ? (string)$_POST['brand'] : pm_brand();
            if (!empty($_POST['proposal']) && empty(pm_brand_profile($b)['proposals'])) { // proposals use ProManaged IT's own wording and terms
                pm_redirect('proposal', pm_brand_name($b) . ' has no proposal template yet. Use Sales > Leads to find and message the business instead.', 'err');
            }
            pm_brand_set($b);
            $_SESSION['abrand'] = $b;
            $settings = pm_settings();
            $acfg = pm_agents_config();
            $name = trim((string)($_POST['biz'] ?? $_POST['name'] ?? '')); // "biz" is the field now; "name" is what an older page still posts
            $city = trim((string)($_POST['city'] ?? ''));
            if ($name === '') {
                $back('Type the business name.', 'err');
            }
            try {
                $r = pm_agent_lookup($name, $city);
            } catch (Throwable $e) {
                $back('The search failed: ' . $e->getMessage(), 'err');
            }
            if (!$r) {
                $back("Could not find \"$name\"" . ($b === 'travel' ? ' as a place to stay' : '') . ' on the web. Check the spelling, add the city, or add it yourself below.', 'err');
            }
            $city = trim((string)($r['city'] ?? '')) ?: $city ?: 'Malawi';
            $nid = pm_lead_id((string)$r['name'], $city, $b);
            $dupe = function_exists('pm_lead_find_dupe') ? pm_lead_find_dupe($leads, ['name' => (string)$r['name'], 'city' => $city, 'website' => (string)($r['website'] ?? ''),
                'phone' => (string)($r['phone'] ?? ''), 'email' => (string)($r['email'] ?? '')], $b) : null;
            if ($dupe !== null && isset($leads[$dupe])) {
                $nid = $dupe; // the same business under another name or town: update it instead of adding a twin
            }
            $isNew = !isset($leads[$nid]);
            $nowLead = $leads[$nid] ?? ['id' => $nid, 'brand' => $b, 'name' => trim((string)$r['name']), 'type' => '', 'city' => $city, 'address' => '', 'website' => '', 'phone' => '', 'email' => '',
                'whatsapp' => '', 'contact' => '', 'contact_title' => '', 'evidence' => [], 'need_signals' => [], 'score' => 0, 'status' => 'qualified', 'notes' => [], 'drafts' => [], 'sent' => [],
                'followups' => 0, 'created' => date('Y-m-d H:i'), 'updated' => date('Y-m-d H:i')];
            foreach (['type', 'address', 'website', 'phone', 'email', 'contact', 'contact_title'] as $f) {
                if (trim((string)($r[$f] ?? '')) !== '' && trim((string)($nowLead[$f] ?? '')) === '') {
                    $nowLead[$f] = trim((string)$r[$f]);
                }
            }
            if ($nowLead['email'] !== '' && !filter_var($nowLead['email'], FILTER_VALIDATE_EMAIL)) {
                $nowLead['email'] = '';
            }
            $nowLead['evidence'] = array_values(array_unique(array_merge((array)$nowLead['evidence'], array_map('strval', (array)($r['evidence'] ?? [])))));
            foreach (['facebook', 'instagram'] as $sf) {
                if (trim((string)($r[$sf] ?? '')) !== '') {
                    $nowLead[$sf] = trim((string)$r[$sf]);
                }
            }
            $nowLead['social_gaps'] = array_values(array_filter(array_map('strval', (array)($r['social_gaps'] ?? []))));
            $nowLead['need_signals'] = array_values((array)($r['need_signals'] ?? []));
            $nowLead['offering'] = pm_clean_offering($r['offering'] ?? '');
            $nowLead['score'] = max(0, min(100, (int)($r['score'] ?? 0)));
            $nowLead['pain'] = (string)($r['pain'] ?? '');
            $nowLead['reason'] = (string)($r['reason'] ?? '');
            $maxPk = count($tpl['packages']) - 1;
            if ($b === 'travel') {
                $nowLead['package'] = pm_onboarding_index();
            } elseif (!pm_brand_is_custom($b)) {
                $nowLead['package'] = max(0, min($maxPk, (int)($r['package'] ?? 0)));
            }
            if (in_array($nowLead['status'], ['new'], true)) {
                $nowLead['status'] = 'qualified';
            }
            pm_lead_note($nowLead, 'Found by name search');
            $leads[$nid] = $nowLead;
            pm_leads_save($leads);
            if (empty($_POST['proposal'])) {
                $id = $nid;
                $_POST['rl'] = '1'; // jump straight into this business
                $back('Found ' . $nowLead['name'] . ' (' . $nowLead['city'] . '). Draft the outreach or create the proposal below.');
            }
            try {
                $pk = $tpl['packages'][$nowLead['package']] ?? [];
                $ai = pm_agent_polish(pm_lead_to_draft($nowLead), pm_apply_line($tpl, (string)($pk['type'] ?? '')), $pk, $nowLead);
            } catch (Throwable $e) {
                $back('Found ' . $nowLead['name'] . ', but the proposal step failed: ' . $e->getMessage(), 'err');
            }
            $leads[$nid]['proposal_ai'] = [
                'ai' => ['cover_hook' => (string)($ai['cover_hook'] ?? ''), 'intro' => (string)($ai['intro'] ?? ''), 'what_we_know' => (array)($ai['what_we_know'] ?? []), 'pain_points' => (array)$ai['pain_points'], 'gains' => (array)($ai['gains'] ?? [])],
                'personal_note' => (string)($ai['personal_note'] ?? ''), 'subject' => (string)($ai['email_subject'] ?? ''), 'body' => (string)($ai['email_body'] ?? ''), 'at' => date('Y-m-d H:i'),
            ];
            pm_leads_save($leads);
            $_SESSION['draft'] = pm_lead_to_draft($leads[$nid]);
            pm_redirect('proposal', 'Found ' . $nowLead['name'] . ' and tailored a proposal for ' . (pm_brand_name($b)) . '. Read it, edit anything below, preview the PDF, then send.');
        }
        if ($do === 'director') {
            @set_time_limit(120);
            $dbr = pm_director_brief(true);
            $back(trim((string)($dbr['note'] ?? '')) !== '' ? (string)$dbr['note'] : "Today's strategy refreshed.");
        }
        if ($do === 'sync_all') { // Leads > Sync: the Sent folders, then the replies, then the mailbox desk, so nothing is written twice (lib/sx_mailbox.php)
            [$syMsg, $syKind] = pm_mb_sync_all(pm_brand(), 'pm_send_reply');
            pm_redirect('agents', $syMsg, $syKind);
        }
        if ($do === 'check_replies') {
            try {
                [, $msg] = pm_inbox_poll('pm_send_reply');
            } catch (Throwable $e) {
                $back('Could not read the inbox: ' . $e->getMessage(), 'err');
            }
            $back($msg);
        }
        if ($do === 'tb_strike') { // the owner strikes a wrong note off the team board
            pm_tb_strike(pm_brand(), (string)($_POST['note'] ?? ''));
            pm_redirect((string)($_POST['bt'] ?? '') === 'home' ? 'home' : 'agents', 'Struck off: the agents no longer read that note.');
        }
        if ($do === 'sitdown') { // the team talks one lead over now (one cheap call) and decides how to approach it
            if (!pm_agents_ready()) {
                $back('The AI needs a key in .env first.', 'err');
            }
            if (!empty($lead['reply_draft']) || !empty($lead['awaiting_reply_since'])) { // they wrote back: the team talks their message over and writes the answer again
                @set_time_limit(120);
                try {
                    $rtMsg = pm_reply_rethink($leads[$id]);
                } catch (Throwable $e) {
                    $back('The sit-down could not be held: ' . $e->getMessage(), 'err');
                }
                pm_leads_save($leads);
                $back('The team talked over what ' . $lead['name'] . ' wrote: ' . $rtMsg . ' Read the answer before you send it (Undo new wording brings the old one back).');
            }
            try {
                $sdr = pm_sitdown_ask([['id' => $id] + $lead])[$id] ?? null;
            } catch (Throwable $e) {
                $back('The sit-down could not be held: ' . $e->getMessage(), 'err');
            }
            if (!$sdr) {
                $back('The team did not come back with a decision. Try again.', 'err');
            }
            $sdAct = pm_sitdown_apply($leads[$id], $sdr, pm_brand());
            pm_sitdown_reply_rewrites($leads); // a replied lead: the answer to them is written again with the angle
            pm_leads_save($leads);
            if ($sdAct === 'rewrite' && !empty($leads[$id]['rewrite_reason'])) { // written again now with the new angle
                $rw = ($leads[$id]['status'] ?? '') === 'contacted' ? pm_agent_followup([['id' => $id] + $leads[$id]]) : pm_agent_write([['id' => $id] + $leads[$id]]);
                $w = $rw[0] ?? null;
                if (is_array($w) && !empty($w['email_body'])) {
                    if (($leads[$id]['status'] ?? '') === 'contacted') {
                        pm_followup_store($leads[$id], $w, pm_brand());
                    } else {
                        $leads[$id]['drafts'] = ['email_subject' => (string)($w['email_subject'] ?? ''), 'email_body' => (string)$w['email_body'], 'whatsapp' => (string)($w['whatsapp'] ?? ''), 'source' => 'sitdown'];
                        $leads[$id]['status'] = 'drafted';
                        unset($leads[$id]['rewrite_reason']);
                    }
                    pm_leads_save($leads);
                }
            }
            $back('The team sat down over ' . $lead['name'] . ': ' . strtolower(PM_SD_ACTIONS[$sdAct]) . ($sdr['angle'] !== '' ? ' (' . $sdr['angle'] . ')' : '') . '. The talk is on the lead and in Audit > Agent conversations.');
        }
        if ($do === 'turn_down') { // the owner turns the ticked drafts down with a reason: the Writers learn it and write them again now
            $tdIds = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            if (!$tdIds) {
                $back('Tick the leads first.', 'err');
            }
            [$tdDone, $tdN, $tdMsg] = pm_leads_turn_down($tdIds, (string)($_POST['reason'] ?? ''));
            $back($tdMsg, $tdN ? 'ok' : 'err');
        }
        if ($do === 'move_to') { // the ticked leads go to another stage by hand (Active to Contacted, Won, Lost...)
            $mvIds = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            $mvTo = (string)($_POST['move_to'] ?? '');
            if (!$mvIds || !array_key_exists($mvTo, PM_LEAD_STATUSES)) {
                $back(!$mvIds ? 'Tick the leads first.' : 'Choose where to move them.', 'err');
            }
            $mvN = 0;
            $mvNo = [];
            foreach ($mvIds as $mi) {
                if (!isset($leads[$mi])) {
                    continue;
                }
                $err = pm_lead_set_status($leads[$mi], $mvTo, (string)($_POST['lost_reason'] ?? ''));
                $err === '' ? $mvN++ : $mvNo[] = $err;
            }
            $mvN && pm_leads_save($leads);
            $back("$mvN lead" . ($mvN === 1 ? '' : 's') . ' moved to ' . PM_LEAD_STATUSES[$mvTo] . '.' . ($mvTo === 'contacted' && $mvN ? ' They are out of Active, in the folder "Already contacted", and no first email goes to them again.' : '') . ($mvNo ? ' Not moved: ' . implode(' ', array_slice($mvNo, 0, 3)) : ''), $mvN ? 'ok' : 'err');
        }
        if (in_array($do, ['folder_add', 'folder_remove', 'folder_rename', 'folder_delete'], true)) { // the owner's own folders of leads (lib/leadfolders.php)
            $fIds = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            $fb = pm_brand();
            if ($do === 'folder_add') {
                $fName = pm_folder_name((string)($_POST['folder_new'] ?? '')) ?: pm_folder_name((string)($_POST['folder_to'] ?? ''));
                if ($fName === '' || !$fIds) {
                    $back($fName === '' ? 'Choose a folder or type a new folder name.' : 'Tick the leads first.', 'err');
                }
                $fn = pm_folder_add($leads, $fIds, $fName, $fb);
                pm_leads_save($leads);
                $back("$fn lead" . ($fn === 1 ? '' : 's') . " put in the folder \"$fName\".");
            }
            if ($do === 'folder_remove') {
                $fName = (string)($_POST['folder_to'] ?? '');
                $fn = pm_folder_remove($leads, $fIds, $fName);
                $fn && pm_leads_save($leads);
                $back($fn ? "$fn lead" . ($fn === 1 ? '' : 's') . " taken out of \"$fName\"." : 'None of the ticked leads were in that folder.', $fn ? 'ok' : 'err');
            }
            $fFrom = (string)($_POST['folder_from'] ?? '');
            $fTo = $do === 'folder_delete' ? '' : pm_folder_name((string)($_POST['folder_new'] ?? ''));
            if ($fFrom === '' || ($do === 'folder_rename' && $fTo === '')) {
                $back('Type the new name first.', 'err');
            }
            pm_folder_rename($leads, $fb, $fFrom, $fTo);
            pm_leads_save($leads);
            pm_redirect('agents', $do === 'folder_delete' ? "The folder \"$fFrom\" was deleted; its leads are still in the list." : "Renamed to \"$fTo\".");
        }
        if ($do === 'outbox_retry' || $do === 'outbox_discard') { // the Outbox: an email that did not go is sent again, or put aside
            $obId = (string)($_POST['ob'] ?? '');
            if ($do === 'outbox_discard') {
                pm_ml_resolve($obId, 'put aside by ' . ((string)($GLOBALS['PM_WHO'] ?? '') ?: 'the owner'));
                $back('Taken out of the Outbox.');
            }
            @set_time_limit(120);
            [$obOk, $obMsg] = pm_ml_retry($obId);
            function_exists('pm_send_advice_refresh') && pm_send_advice_refresh(pm_brand());
            $back($obMsg, $obOk ? 'ok' : 'err');
        }
        if ($do === 'send_now') { // the ticked first emails, sent now one after another, each with every check a single Send has (STOP, bounces, wording, never twice); no daily limit
            $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? [])))); // as many as were ticked: the owner decides
            if (!$ids) {
                $back('Tick the leads first.', 'err');
            }
            @set_time_limit(0);
            @ignore_user_abort(true); // a long batch finishes even if the browser stops waiting
            $sent = 0;
            $why = [];
            $notes = [];
            $queued = [];
            $room = function_exists('pm_ml_room_now') ? pm_ml_room_now(pm_brand()) : null; // what the mail provider takes in this hour (learned from its refusals); null = not known yet
            foreach ($ids as $qi => $i2) {
                if ($room !== null && $sent >= $room) { // the provider's own hour is full: the rest wait their turn instead of being refused
                    $queued = array_slice($ids, $qi);
                    break;
                }
                $res = pm_send_first($leads, $i2, ($leads[$i2]['status'] ?? '') === 'contacted' && !empty($leads[$i2]['followup_draft']['email_body']) ? 'followup_draft' : 'drafts'); // a contacted lead with its follow-up ready gets the follow-up
                if (!empty($res['ok'])) {
                    $sent++;
                    unset($leads[$i2]['awaiting_reply_since'], $leads[$i2]['approved_at'], $leads[$i2]['send_after']);
                    pm_leads_save($leads); // saved after each one: a stop half-way never loses what went out
                    if (str_contains((string)$res['msg'], ' Note: ')) {
                        $notes[] = substr((string)$res['msg'], strpos((string)$res['msg'], ' Note: ') + 7);
                    }
                    continue;
                }
                $why[] = ($leads[$i2]['name'] ?? 'A lead') . ': ' . $res['msg'];
                if (($res['kind'] ?? '') === 'smtp') { // the mail server refused: the rest would fail the same way
                    if (pm_smtp_rate_limited((string)$res['msg'])) {
                        array_pop($why); // not a fault of that lead: it is queued with the others
                        $queued = array_slice($ids, $qi);
                    }
                    break;
                }
            }
            if ($queued) { // they go out by themselves, one at a time, from just after the provider's hour
                $qn = pm_approve_for_send($leads, $queued);
                pm_ss_set_after($leads, $queued, date('Y-m-d H:i', time() + 3900));
                pm_leads_save($leads);
                $rate = function_exists('pm_ml_provider_rate') ? pm_ml_provider_rate(pm_brand()) : [];
                $notes[] = 'Your mail provider only takes ' . (isset($rate['per_hour']) ? 'about ' . $rate['per_hour'] . ' emails' : 'so many emails') . ' an hour from this mailbox, so ' . $qn . ' more ' . ($qn === 1 ? 'is' : 'are') . ' queued and go out by themselves from ' . date('H:i', time() + 3900) . ', one at a time. Nothing needs doing.';
            }
            function_exists('pm_send_advice_refresh') && pm_send_advice_refresh(pm_brand()); // the advice reads the new numbers
            $back($sent . ' of ' . count($ids) . ' email' . (count($ids) === 1 ? '' : 's') . ' sent now.' . ($why ? ' Not sent: ' . implode(' ', array_slice($why, 0, 3)) . (count($why) > 3 ? ' And ' . (count($why) - 3) . ' more (see the Outbox).' : '') : '') . ($notes ? ' Note: ' . implode(' ', array_slice(array_unique($notes), 0, 2)) : ''), $sent ? 'ok' : 'err');
        }
        if ($do === 'followup_send') { // Follow up: every ticked lead we wrote to that has not answered gets its next follow-up now, the one the Follow-up head prepared for that number
            $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            $fcfg = pm_agents_config();
            $ok = array_values(array_filter($ids, fn($i2) => isset($leads[$i2]) && pm_followup_open($leads[$i2], ['max_followups' => 99] + $fcfg))); // the owner decides past the usual limit
            if (!$ok) {
                $back($ids ? 'None of the ticked leads is waiting for a follow-up: they must be Contacted, with a first email sent, no reply yet, and a working email.' : 'Tick the leads first.', 'err');
            }
            @set_time_limit(0);
            @ignore_user_abort(true);
            $sent = 0;
            $why = [];
            $nums = [];
            $soon = count(array_filter($ok, fn($i2) => in_array(pm_followup_when($leads[$i2]), ['earlier today', 'yesterday'], true))); // the Follow-up head's eye on timing
            $room = function_exists('pm_ml_room_now') ? pm_ml_room_now(pm_brand()) : null;
            foreach ($ok as $qi => $i2) {
                if ($room !== null && $sent >= $room) {
                    $why[] = (count($ok) - $qi) . ' left for later: your mail provider takes no more this hour. Press Follow up again after the hour.';
                    break;
                }
                $nth = pm_followup_nth($leads[$i2]);
                $res = pm_send_first($leads, $i2, 'followup_draft');
                if (!empty($res['ok'])) {
                    $sent++;
                    $nums[$nth] = ($nums[$nth] ?? 0) + 1;
                    pm_leads_save($leads);
                    continue;
                }
                $why[] = ($leads[$i2]['name'] ?? 'A lead') . ': ' . $res['msg'];
                if (($res['kind'] ?? '') === 'smtp') {
                    break;
                }
            }
            pm_leads_save($leads);
            ksort($nums);
            $nl = implode(', ', array_map(fn($k, $v) => "$v as follow-up $k", array_keys($nums), $nums));
            function_exists('pm_send_advice_refresh') && pm_send_advice_refresh(pm_brand());
            $back($sent . ' of ' . count($ok) . ' follow-up' . (count($ok) === 1 ? '' : 's') . ' sent' . ($nl !== '' ? " ($nl)" : '') . '.' . (count($ids) > count($ok) ? ' ' . (count($ids) - count($ok)) . ' ticked lead' . (count($ids) - count($ok) === 1 ? ' was' : 's were') . ' not waiting for a follow-up.' : '')
                . ($why ? ' Not sent: ' . implode(' ', array_slice($why, 0, 3)) . (count($why) > 3 ? ' And ' . (count($why) - 3) . ' more.' : '') : '') . ($soon ? " Note from the Follow-up head: $soon of them had our previous email only yesterday or today. Each follow-up says so truthfully, but a gap of a few days usually gets more replies." : ''), $sent ? 'ok' : 'err');
        }
        if ($do === 'approve_send' || $do === 'unapprove_send') {
            $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            if (!$ids) {
                $back('Tick the leads first.', 'err');
            }
            if ($do === 'unapprove_send') {
                $n = 0;
                foreach ($ids as $i2) {
                    if (!empty($leads[$i2]['approved_at'])) {
                        unset($leads[$i2]['approved_at'], $leads[$i2]['send_after']);
                        pm_lead_note($leads[$i2], 'Taken out of the send queue');
                        $n++;
                    }
                }
                $n && pm_leads_save($leads);
                $back("$n taken out of the send queue.");
            }
            if (!function_exists('pm_approve_for_send')) {
                $back('Approve-and-send is not available in this install.', 'err');
            }
            $was = array_filter($ids, fn($i2) => !empty($leads[$i2]['approved_at']));
            $n = pm_approve_for_send($leads, $ids);
            $when = pm_ss_parse((string)($_POST['send_after'] ?? '')); // optional: not before this time
            $when !== '' && pm_ss_set_after($leads, array_diff($ids, $was), $when);
            $back($n . ' of ' . count($ids) . ' ticked email' . (count($ids) === 1 ? ' is' : 's are') . ' in the send queue. They go out one at a time in the sending hours' . ($when !== '' ? ', not before ' . $when : '') . ($n < count($ids) ? '; the rest need a verified email address and a clean draft.' : '.'), $n ? 'ok' : 'err');
        }
        if ($do === 'set_send_after') { // the send queue: give approved emails a "not before" time, or clear it
            $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? []))));
            $when = !empty($_POST['clear']) ? '' : pm_ss_parse((string)($_POST['send_after'] ?? ''));
            if (empty($_POST['clear']) && $when === '') {
                $back('Pick a time in the future first.', 'err');
            }
            $n = pm_ss_set_after($leads, $ids, $when);
            $back($when !== '' ? "$n scheduled to go no earlier than $when." : "$n cleared: they go out at the next open time.", $n ? 'ok' : 'err');
        }
        if ($do === 'attach_unmatched' || $do === 'dismiss_unmatched' || $do === 'unmatched_lead') {
            $uid = (string)($_POST['uid'] ?? '');
            if ($do === 'dismiss_unmatched') {
                pm_inbox_unmatched_take($uid);
                $back('Dismissed.');
            }
            if ($do === 'unmatched_lead') { // someone who is not a lead yet: a new lead waiting for our answer, no AI (lib/engage.php)
                $umFor = (string)($_POST['for'] ?? pm_brand());
                $umItem = current(array_filter(pm_inbox_unmatched_list(), fn($it) => ($it['uid'] ?? '') === $uid)) ?: null;
                if (!$umItem || !pm_brand_valid($umFor) || !pm_user_can_brand($umFor)) {
                    $back($umItem ? 'Pick a business you work on.' : 'That message is already handled.', 'err');
                }
                $umId = pm_lead_from_email($umFor, ['addr' => $umItem['from'] ?? ''] + $umItem, 'inbox');
                pm_inbox_unmatched_take($uid); // also when it has no message id
                $id = $umId;
                $back('Made a lead: ' . (string)(pm_leads()[$umId]['name'] ?? 'new lead') . ' (' . pm_brand_name($umFor) . '). Their email is on it, waiting for our answer: Team sit-down or Use interested answer drafts one.');
            }
            $to = (string)($_POST['to'] ?? '');
            $item = null;
            foreach (pm_inbox_unmatched_list() as $it) {
                if (($it['uid'] ?? '') === $uid) {
                    $item = $it;
                }
            }
            if (!$item || !isset($leads[$to])) {
                $back($item ? 'Pick the lead this reply belongs to.' : 'That message is already handled.', 'err');
            }
            pm_brand_set((string)($leads[$to]['brand'] ?? 'promanaged'));
            $id = $to;
            try {
                [$what] = pm_handle_incoming($leads[$to], (string)($item['text'] ?: $item['snippet']), 'email', [], 'draft', null);
            } catch (Throwable $e) {
                $back('The reply agent failed: ' . $e->getMessage(), 'err');
            }
            $from = strtolower((string)$item['from']);
            if ($from !== '' && $from !== strtolower((string)($leads[$to]['email'] ?? '')) && ($leads[$to]['status'] ?? '') !== 'optout') {
                $leads[$to]['alt_emails'] = array_slice(array_values(array_unique(array_merge((array)($leads[$to]['alt_emails'] ?? []), [$from]))), -5); // their next mail matches
            }
            if (!empty($item['msgid'])) {
                $leads[$to]['last_in_id'] = (string)$item['msgid'];
            }
            pm_leads_save($leads);
            pm_inbox_unmatched_take($uid);
            $back($leads[$to]['name'] . ': ' . $what . '.');
        }
        if ($do === 'refresh_models') {
            $m = pm_gemini_top_models(true);
            $back('Top Gemini models today: ' . implode(', ', $m) . '.');
        }
        if ($do === 'plan') {
            pm_plan_mark((string)($_POST['task'] ?? ''), !empty($_POST['done']));
            $back();
        }
        if ($do === 'add') {
            $name = trim((string)($_POST['name'] ?? ''));
            $city = trim((string)($_POST['city'] ?? ''));
            if ($name === '' || $city === '') {
                $back('Give the business a name and a city.', 'err');
            }
            $nid = pm_lead_id($name, $city, pm_brand());
            if (isset($leads[$nid])) {
                $back('That business is already in your leads.', 'err');
            }
            $dupe = function_exists('pm_lead_find_dupe') ? pm_lead_find_dupe($leads, ['name' => $name, 'city' => $city, 'website' => trim((string)($_POST['website'] ?? '')),
                'phone' => trim((string)($_POST['phone'] ?? '')), 'email' => trim((string)($_POST['email'] ?? ''))], pm_brand()) : null;
            if ($dupe !== null && isset($leads[$dupe])) {
                $back('That looks like ' . $leads[$dupe]['name'] . ' (' . $leads[$dupe]['city'] . '), already in your leads: same website, phone or email.', 'err');
            }
            $type = mb_substr(trim((string)($_POST['type'] ?? '')), 0, 60) ?: 'business';
            $leads[$nid] = ['id' => $nid, 'brand' => pm_brand(), 'name' => $name, 'type' => $type, 'city' => $city, 'address' => '', 'website' => trim((string)($_POST['website'] ?? '')),
                'phone' => trim((string)($_POST['phone'] ?? '')), 'email' => trim((string)($_POST['email'] ?? '')), 'whatsapp' => '', 'contact' => trim((string)($_POST['contact'] ?? '')),
                'contact_title' => '', 'evidence' => [], 'need_signals' => [], 'score' => 0, 'status' => 'new', 'notes' => [], 'drafts' => [], 'sent' => [], 'followups' => 0,
                'created' => date('Y-m-d H:i'), 'updated' => date('Y-m-d H:i')];
            pm_leads_save($leads);
            $back("Added $name. The next agent run will qualify it and draft a message.");
        }
        if ($do === 'followups_ai') { // draft every follow-up that is due, with the AI (drafts only; nothing is sent)
            @set_time_limit(300);
            $fr = pm_followup_draft_now(); // today's strategy was written in the morning and is not asked again (Refresh does); no AI key or the default chosen: the default follow-up
            $back(!$fr['due'] ? 'No follow-ups are due without a draft.' : $fr['drafted'] . ' follow-up' . ($fr['drafted'] === 1 ? '' : 's') . (pm_followup_by_default(pm_brand()) ? ' made from the default follow-up' : ' drafted') . ($fr['failed'] ? ', ' . $fr['failed'] . ' could not be (try again)' : '') . '. Read them, then send.', $fr['failed'] && !$fr['drafted'] ? 'err' : 'ok');
        }
        if ($do === 'fix_subjects') { // capital letters and names in the subject lines of unsent drafts (nothing is sent; hand-edited drafts are left alone)
            @set_time_limit(180);
            $sj = pm_subjects_fix_now();
            $back(!$sj['checked'] ? 'No subject line needed fixing.' : $sj['fixed'] . ' subject line' . ($sj['fixed'] === 1 ? '' : 's') . ' put right' . ($sj['ai'] ? ' (the AI checked the names)' : ' (without the AI: add a key in .env and press again for a second look)') . '. Nothing was sent.');
        }
        if ($do === 'tm_rewrite') { // redraft the unsent Travel Malawi emails in the new format (hand-edited and approved ones are left alone)
            if (pm_brand() !== 'travel') {
                $back('This is for Travel Malawi.', 'err');
            }
            if (!pm_agents_ready()) {
                $back('The AI needs a key in .env first.', 'err');
            }
            @set_time_limit(300);
            $rw = pm_tm_rewrite_drafts();
            $back($rw['rewritten'] . ' email' . ($rw['rewritten'] === 1 ? '' : 's') . ' redrafted in the new format' . ($rw['failed'] ? ', ' . $rw['failed'] . ' could not be (try again)' : '') . '. Read them before you approve.', $rw['failed'] ? 'err' : 'ok');
        }
        if (!$lead) {
            $back('That lead was not found.', 'err');
        }
        pm_brand_set((string)($lead['brand'] ?? 'promanaged')); // act as the brand this lead was approached by
        $settings = pm_settings();
        $acfg = pm_agents_config();
        if ($do === 'save_contact') { // an email, WhatsApp number, phone or name typed on the card (only the boxes that were filled in)
            [$cok, $cmsg] = pm_contact_save($id, $_POST);
            $back($cmsg, $cok ? 'ok' : 'err');
        }
        if ($do === 'use_hint') { // the owner confirms a possible name
            [$cok, $cmsg] = pm_contact_use_hint($id);
            $back($cmsg, $cok ? 'ok' : 'err');
        }
        if ($do === 'find_contact') { // read their website and search the web for the missing name, email and WhatsApp number
            if (!pm_agents_ready()) {
                $back('The AI needs a key in .env first. You can type the details in the boxes meanwhile.', 'err');
            }
            @set_time_limit(180);
            [$cok, $cmsg] = pm_contact_find_one($id);
            $back($cmsg, $cok ? 'ok' : 'err');
        }
        if ($do === 'send_test') { // the email as the lead will get it, sent to me; the words on screen are saved first
            $key = ($_POST['which'] ?? '') === 'followup' ? 'followup_draft' : 'drafts';
            foreach (['email_subject', 'email_body', 'whatsapp'] as $f) {
                if (isset($_POST[$f])) {
                    $leads[$id][$key][$f] = trim((string)$_POST[$f]);
                }
            }
            pm_leads_save($leads);
            $to = trim((string)($_POST['test_to'] ?? ''));
            $_SESSION['test_to'] = $to;
            @set_time_limit(90);
            [$tok, $tmsg] = pm_send_test($leads[$id], $key, $to);
            $back($tmsg, $tok ? 'ok' : 'err');
        }
        if ($do === 'save_draft') {
            $key = ($_POST['which'] ?? '') === 'followup' ? 'followup_draft' : 'drafts';
            $oldBody = trim((string)($lead[$key]['email_body'] ?? ''));
            $leads[$id][$key] = array_replace((array)($lead[$key] ?? []), ['email_subject' => trim((string)$_POST['email_subject']), 'email_body' => trim((string)$_POST['email_body']), 'whatsapp' => trim((string)($_POST['whatsapp'] ?? ($lead[$key]['whatsapp'] ?? '')))]); // no WhatsApp box when WhatsApp is off: the text is kept // other draft details (source, checks) are kept
            if (isset(PM_COMPOSE_TONES[(string)($_POST['fmt'] ?? '')])) {
                $leads[$id][$key]['fmt'] = (string)$_POST['fmt']; // written with Write with AI in this format: the firm learns which formats win replies
            }
            if ($key === 'drafts' && $oldBody !== '' && ($oldBody !== $leads[$id][$key]['email_body'] || !empty($lead[$key]['edited_at']))) {
                $leads[$id][$key]['edited_at'] = (string)($lead[$key]['edited_at'] ?? '') ?: date('Y-m-d H:i'); // written by hand: a bulk redraft never overwrites it
            }
            $newEmail = trim((string)($_POST['email'] ?? $lead['email'] ?? ''));
            if ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $back('That email address is not valid: nothing was saved.', 'err');
            }
            if (strcasecmp($newEmail, (string)($lead['email'] ?? '')) !== 0 && $newEmail !== '') {
                unset($leads[$id]['email_bad'], $leads[$id]['bounced_at'], $leads[$id]['email_rejected']); // a new address: the old bounce no longer applies
                $leads[$id]['email_src'] = 'owner';
            }
            $leads[$id]['email'] = $newEmail;
            $newPhone = trim((string)($_POST['phone'] ?? $lead['phone'] ?? ''));
            if ($newPhone !== trim((string)($lead['phone'] ?? '')) && $newPhone !== '' && pm_wa_number($newPhone)[1] !== 'landline') {
                $leads[$id]['whatsapp'] = $newPhone; // the box is "Phone / WhatsApp": a mobile typed here is the one WhatsApp uses
            }
            $leads[$id]['phone'] = $newPhone;
            $leads[$id]['contact'] = trim((string)($_POST['contact'] ?? $lead['contact'] ?? ''));
            if ($leads[$id]['contact'] !== trim((string)($lead['contact'] ?? '')) && $leads[$id]['contact'] !== '') {
                unset($leads[$id]['contact_hint']);
                pm_dm_greet($leads[$id]); // a name typed in the To box goes into the greetings now
            }
            if ($key === 'drafts' && in_array($lead['status'], ['new', 'qualified'], true)) {
                $leads[$id]['status'] = 'drafted';
            }
            pm_leads_save($leads);
            $back('Draft saved.');
        }
        if ($do === 'send') { // one path for every email to a lead, with every check (lib/outbound.php pm_send_first)
            $which = ($_POST['which'] ?? '') === 'followup' ? 'followup_draft' : 'drafts';
            $res = pm_send_first($leads, $id, $which);
            if (!empty($res['ok'])) {
                unset($leads[$id]['awaiting_reply_since']);
                pm_leads_save($leads);
            }
            $back((string)$res['msg'], !empty($res['ok']) ? 'ok' : 'err');
        }
        if ($do === 'paste_reply') {
            $text = trim((string)($_POST['text'] ?? ''));
            if ($text === '') {
                $back('Paste what they wrote first.', 'err');
            }
            try {
                [$what] = pm_handle_incoming($leads[$id], $text, ($_POST['ch'] ?? '') === 'wa' ? 'wa' : 'email', [], 'draft', null);
            } catch (Throwable $e) {
                $back('The reply agent failed: ' . $e->getMessage(), 'err');
            }
            pm_leads_save($leads);
            $back($lead['name'] . ': ' . $what . '.');
        }
        if ($do === 'reword' || $do === 'reword_undo') { // one small AI call writes the text on screen again (lib/sx_regen.php)
            $slot = isset($_POST['which']) ? (($_POST['which'] ?? '') === 'followup' ? 'followup_draft' : 'drafts') : 'reply_draft';
            if ($do === 'reword_undo') {
                $leads[$id] = pm_regen_lead_undo($leads[$id]);
                pm_leads_save($leads);
                $back('The old words are back.');
            }
            $cur = (array)($lead[$slot] ?? []);
            $fields = $slot === 'reply_draft'
                ? ['subject' => $_POST['subject'] ?? $cur['subject'] ?? '', 'body' => $_POST['body'] ?? $cur['body'] ?? '', 'whatsapp' => $_POST['whatsapp'] ?? $cur['whatsapp'] ?? '']
                : ['email_subject' => $_POST['email_subject'] ?? $cur['email_subject'] ?? '', 'email_body' => $_POST['email_body'] ?? $cur['email_body'] ?? '', 'whatsapp' => $_POST['whatsapp'] ?? $cur['whatsapp'] ?? ''];
            @set_time_limit(90);
            try {
                $leads[$id] = pm_regen_lead($leads[$id], $slot, $fields, (string)($_POST['reword_note'] ?? ''));
            } catch (Throwable $e) {
                $back('No new wording: ' . $e->getMessage(), 'err');
            }
            pm_leads_save($leads);
            $back('New wording for ' . $lead['name'] . '. Read it before it goes out' . ($slot === 'drafts' && !empty($lead['approved_at']) ? ' (it left the send queue: approve it again)' : '') . '.');
        }
        if ($do === 'save_reply') {
            $leads[$id]['reply_draft'] = array_merge((array)($lead['reply_draft'] ?? []), ['subject' => trim((string)($_POST['subject'] ?? ($lead['reply_draft']['subject'] ?? ''))), 'body' => trim((string)($_POST['body'] ?? ($lead['reply_draft']['body'] ?? ''))),
                'whatsapp' => trim((string)($_POST['whatsapp'] ?? ($lead['reply_draft']['whatsapp'] ?? ''))),
                'attach' => array_values(array_filter(array_map('strval', (array)($_POST['attach'] ?? [])), fn($x) => preg_match('/^[a-f0-9]{20}$/', $x) === 1))]); // the PDFs ticked under the email
            pm_leads_save($leads);
            $back('Reply saved.');
        }
        if ($do === 'reply_skip') { // their message needs no answer (often a polite no): out of Needs reply, nothing is sent
            $leads[$id]['reply_draft'] = null;
            unset($leads[$id]['awaiting_reply_since']);
            if (($leads[$id]['status'] ?? '') === 'replied') {
                $leads[$id]['status'] = 'contacted';
            }
            pm_lead_note($leads[$id], 'No answer needed (marked by ' . ((string)($GLOBALS['PM_WHO'] ?? '') ?: 'the owner') . ')');
            pm_leads_save($leads);
            $back($lead['name'] . ': marked as needing no answer. Nothing was sent.');
        }
        if ($do === 'progress_mark') { // their progress: where it stands now, and the update written for them (lib/sx_progress.php)
            $pgMsg = pm_pg_mark($leads[$id], (int)($_POST['pg_at'] ?? 0), (string)($_POST['pg_state'] ?? 'working'), (string)($_POST['pg_note'] ?? ''));
            pm_leads_save($leads);
            $back($pgMsg, str_starts_with($pgMsg, 'Saved') ? 'ok' : 'err');
        }
        if (in_array($do, ['progress_send', 'progress_wa', 'progress_skip'], true)) {
            if (empty($lead['progress']['msg'])) {
                $back('That update was already sent or skipped.', 'err');
            }
            if ($do === 'progress_skip') {
                pm_pg_sent($leads[$id], 'skipped');
                pm_leads_save($leads);
                $back('Update not sent.');
            }
            if ($do === 'progress_wa') {
                $pgWa = pm_wa_link($lead, pm_pg_wa_text($lead, trim((string)($_POST['whatsapp'] ?? $lead['progress']['msg']['whatsapp'] ?? ''))));
                if ($pgWa === '' || ($lead['status'] ?? '') === 'optout') {
                    $back('No WhatsApp number for this lead.', 'err');
                }
                pm_pg_sent($leads[$id], 'WhatsApp');
                pm_leads_save($leads);
                header('Location: ' . $pgWa);
                exit;
            }
            $pgSub = trim((string)($_POST['subject'] ?? ''));
            $pgBody = trim((string)($_POST['body'] ?? ''));
            if ($pgSub === '' || $pgBody === '' || !filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $back('This lead needs a valid email address, a subject and the update.', 'err');
            }
            [$okP, $whyP, $msgIdP] = pm_send_reply($lead, $pgSub, $pgBody);
            if (!$okP) {
                $back('Could not send: ' . pm_mail_fail($settings, (string)$whyP), 'err');
            }
            $leads[$id]['thread'][] = ['dir' => 'out', 'at' => date('Y-m-d H:i'), 'text' => mb_substr($pgBody, 0, 3000), 'ch' => 'email'];
            pm_pg_sent($leads[$id], 'email');
            pm_leads_save($leads);
            $back('Update sent to ' . $lead['name'] . '.');
        }
        if ($do === 'send_reply') {
            if (empty($lead['reply_draft']) && ($tr = pm_lead_other_touch($lead))) { // the answer went from another screen meanwhile
                $back(pm_lead_other_touch_msg($lead, $tr), 'err');
            }
            $rd = (array)($lead['reply_draft'] ?? []);
            $rd['subject'] = trim((string)($_POST['subject'] ?? $rd['subject'] ?? ''));
            $rd['body'] = trim((string)($_POST['body'] ?? $rd['body'] ?? '')); // what is on screen is what gets sent
            if (trim((string)($rd['body'] ?? '')) === '' || !filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $back('This lead needs a valid email address and a reply to send.', 'err');
            }
            if ($problems = pm_outreach_lint((string)$rd['subject'], (string)$rd['body'], false, true)) {
                $back('Not sent. ' . implode(' ', $problems), 'err');
            }
            $atts = pm_share_attachments((string)($lead['brand'] ?? pm_brand()), array_values(array_filter(array_map('strval', (array)($_POST['attach'] ?? [])), fn($x) => preg_match('/^[a-f0-9]{20}$/', $x) === 1))); // PDFs ticked under the email
            [$ok, $why, $msgId] = pm_send_reply($lead, (string)$rd['subject'], (string)$rd['body'], $atts);
            if (!$ok) {
                $back('Could not send: ' . pm_mail_fail($settings, (string)$why), 'err');
            }
            pm_reply_sent($leads[$id], (string)$rd['body'], 'email', (string)$msgId); // replied -> contacted, followups 0, last_out, no longer awaiting
            $leads[$id]['last_contacted'] = date('Y-m-d H:i');
            pm_lead_note($leads[$id], 'Reply sent to ' . $lead['email'] . ($atts ? ' with ' . implode(', ', array_map(fn($a) => $a[2], $atts)) . ' attached' : ''));
            pm_leads_save($leads);
            $back('Reply sent to ' . $lead['name'] . '.');
        }
        if ($do === 'onepager_send') { // a business added in the app sends its one-page offer instead of a proposal, only to someone who has written to it
            $opb = (string)($lead['brand'] ?? '');
            if (!pm_brand_is_custom($opb)) {
                $back('The one-page offer is for businesses you added. ProManaged IT and Travel Malawi send proposals.', 'err');
            }
            if (!pm_onepager_wrote($lead)) {
                $back('They have not written to you yet. The one-page offer goes to people who have: use a normal first email for a cold contact.', 'err');
            }
            if (!filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $back('This lead needs a valid email address.', 'err');
            }
            $opSub = trim((string)($_POST['subject'] ?? ''));
            $opBody = trim((string)($_POST['body'] ?? ''));
            if ($opSub === '' || $opBody === '') {
                $back('Write the subject and the message first.', 'err');
            }
            if ($opProbs = pm_onepager_status($opb)['problems']) {
                $back('The one-page offer is not ready: ' . implode(' ', $opProbs), 'err');
            }
            if ($problems = pm_outreach_lint($opSub, $opBody, false, true)) {
                $back('Not sent. ' . implode(' ', $problems), 'err');
            }
            $opPrev = pm_brand();
            pm_brand_set($opb);
            try {
                [$opOk, $opWhy, $opMid] = pm_send_reply($lead, $opSub, $opBody, [pm_build_onepager($opb)]);
                $opWhy = $opOk ? '' : pm_mail_fail(pm_settings(), (string)$opWhy); // explained as the business that sends it
            } finally {
                pm_brand_set($opPrev);
            }
            if (!$opOk) {
                $back('Could not send: ' . $opWhy, 'err');
            }
            pm_reply_sent($leads[$id], $opBody, 'email', (string)$opMid);
            $leads[$id]['last_contacted'] = date('Y-m-d H:i');
            pm_lead_note($leads[$id], 'One-page offer sent to ' . $lead['email']);
            pm_leads_save($leads);
            $back('Sent the one-page offer to ' . $lead['name'] . '.');
        }
        if ($do === 'send_reply_wa') { // C2-A04: an approved, drafted WhatsApp answer goes out through the Business API (inside the 24-hour window)
            $txt = trim((string)($_POST['whatsapp'] ?? ($lead['reply_draft']['whatsapp'] ?? '')));
            [$okW, $msgW] = pm_wa_biz_send_approved($leads[$id], $txt);
            $okW && pm_leads_save($leads);
            $back($msgW, $okW ? 'ok' : 'err');
        }
        if ($do === 'wa_optin' && isset($leads[$id])) { // C3-A01: the owner records that this person agreed to WhatsApp messages
            $was = pm_wa_optin_record($leads[$id], 'owner');
            $was && pm_lead_note($leads[$id], 'Recorded: agreed to WhatsApp messages');
            pm_leads_save($leads);
            $back($was ? 'Recorded. WhatsApp campaigns may now include ' . $lead['name'] . '.' : 'There is already a WhatsApp opt-in on record.');
        }
        if ($do === 'wa_optin_clear' && isset($leads[$id])) {
            pm_wa_optin_clear($leads[$id]);
            pm_lead_note($leads[$id], 'WhatsApp opt-in removed: no campaigns until they write again');
            pm_leads_save($leads);
            $back('Removed. WhatsApp campaigns will skip ' . $lead['name'] . ' until they write to you again.');
        }
        if (in_array($do, ['save_winback', 'send_winback', 'discard_winback', 'winback_wa_sent', 'winback_wa_biz'], true)) { // C2-A01: the win-back draft, reviewed by the owner
            $wb = (array)($lead['winback_draft'] ?? []);
            if ($do !== 'discard_winback' && isset($_POST['email_body'])) {
                $wb = ['email_subject' => trim((string)($_POST['email_subject'] ?? '')), 'email_body' => trim((string)$_POST['email_body']), 'whatsapp' => trim((string)($_POST['whatsapp'] ?? ''))];
                $leads[$id]['winback_draft'] = $wb;
            }
            if ($do === 'save_winback') {
                pm_leads_save($leads);
                $back('Win-back draft saved.');
            }
            if ($do === 'discard_winback') {
                unset($leads[$id]['winback_draft']);
                $leads[$id]['winback_at'] = date('Y-m-d'); // not drafted again for 90 days
                pm_lead_note($leads[$id], 'Win-back draft discarded');
                pm_leads_save($leads);
                $back('Win-back draft discarded.');
            }
            if ($do === 'winback_wa_sent') {
                $now = date('Y-m-d H:i');
                $leads[$id]['wa_sent'][] = $now;
                $leads[$id]['thread'][] = ['dir' => 'out', 'at' => $now, 'text' => mb_substr((string)($wb['whatsapp'] ?? ''), 0, 1500), 'ch' => 'wa'];
                $leads[$id]['last_contacted'] = $leads[$id]['last_out'] = $leads[$id]['winback_sent_at'] = $now;
                pm_lead_mark_by($leads[$id]);
                $leads[$id]['status'] = 'contacted';
                $leads[$id]['followups'] = (int)$acfg['max_followups'];
                unset($leads[$id]['winback_draft']);
                pm_lead_note($leads[$id], 'Win-back WhatsApp sent');
                pm_leads_save($leads);
                $back('Logged the win-back WhatsApp to ' . $lead['name'] . '. The lead is back in play.');
            }
            if ($do === 'winback_wa_biz') { // C3-A03: the same approval click, sent through WhatsApp Business inside the 24-hour window
                $resW = pm_send_wa_draft($leads, $id, 'winback');
                if (empty($resW['ok'])) {
                    pm_leads_save($leads); // keep the edits even when the send was refused
                }
                $back((string)$resW['msg'], !empty($resW['ok']) ? 'ok' : 'err');
            }
            $res = pm_send_first($leads, $id, 'winback_draft');
            if (empty($res['ok'])) {
                pm_leads_save($leads); // keep the edits even when the send was refused
            }
            $back((string)$res['msg'], !empty($res['ok']) ? 'ok' : 'err');
        }
        if (in_array($do, ['save_postsign', 'postsign_send', 'postsign_done', 'postsign_wa_biz', 'review_posted', 'review_undo'], true)) { // C2-A01: testimonial, review and referral asks after a signed deal
            $ps = (array)($lead['postsign'] ?? []);
            foreach (['testimonial', 'review', 'referral', 'thanks'] as $k) {
                if (isset($_POST['ps_' . $k])) {
                    $ps[$k] = trim((string)$_POST['ps_' . $k]);
                }
            }
            $leads[$id]['postsign'] = $ps;
            if ($do === 'postsign_done') {
                $leads[$id]['postsign_done'] = date('Y-m-d');
                pm_lead_note($leads[$id], 'Post-sign asks handled');
                pm_leads_save($leads);
                $back('Marked the thank-you asks as handled.');
            }
            if ($do === 'save_postsign') {
                pm_leads_save($leads);
                $back('Saved.');
            }
            if ($do === 'review_posted') { // C3-A07: counted on the Results screen; a thank-you is drafted, never sent by itself
                $counted = pm_review_mark_posted($leads[$id]);
                pm_leads_save($leads);
                $back($counted ? 'Counted. A thank-you is drafted under the asks: read it and send it if you like.' : 'That review was already counted.');
            }
            if ($do === 'review_undo') {
                unset($leads[$id]['review_posted_at']);
                pm_lead_note($leads[$id], 'Review count undone');
                pm_leads_save($leads);
                $back('Taken off the count.');
            }
            if ($do === 'postsign_wa_biz') {
                $resW = pm_send_wa_draft($leads, $id, (string)($_POST['which'] ?? ''));
                if (empty($resW['ok'])) {
                    pm_leads_save($leads);
                }
                $back((string)$resW['msg'], !empty($resW['ok']) ? 'ok' : 'err');
            }
            $res = pm_send_postsign($leads, $id, (string)($_POST['which'] ?? ''));
            if (empty($res['ok'])) {
                pm_leads_save($leads); // keep the edits even when the send was refused
            }
            $back((string)$res['msg'], !empty($res['ok']) ? 'ok' : 'err');
        }
        if ($do === 'reverify_seen') {
            $leads[$id]['reverify']['seen'] = true;
            pm_leads_save($leads);
            $back();
        }
        if ($do === 'research') {
            @set_time_limit(180);
            try {
                $rr = pm_agent_research($lead);
            } catch (Throwable $e) {
                $back('The research failed: ' . $e->getMessage(), 'err');
            }
            pm_apply_research($leads[$id], $rr);
            pm_lead_note($leads[$id], 'Researched: ' . count($rr['discoveries']) . ' discoveries, ' . count($rr['news']) . ' news items');
            pm_leads_save($leads);
            $back('Research done for ' . $lead['name'] . '. Draft the outreach now and it will use what we found.');
        }
        if ($do === 'followup_ai') { // one lead's follow-up, written now by the Follow-up agent
            if (!pm_agents_ready()) {
                $back('The AI needs a key in .env first.', 'err');
            }
            @set_time_limit(120);
            [$fok, $fmsg] = pm_followup_draft_one($id);
            $back($fmsg, $fok ? 'ok' : 'err');
        }
        if ($do === 'followup_default') { // the business's default follow-up, no AI, any time after the first email
            [$fdOk, $fdMsg] = pm_dm_followup_apply($leads[$id]);
            $fdOk && pm_leads_save($leads);
            $back($fdMsg, $fdOk ? 'ok' : 'err');
        }
        if (in_array($do, ['welcome_send', 'welcome_wa', 'welcome_skip'], true)) { // the welcome for a new customer (lib/sx_welcome.php)
            if (!pm_wl_due($lead)) {
                $back('That welcome was already sent or put aside.', 'err');
            }
            if ($do === 'welcome_skip') {
                pm_wl_sent($leads[$id], 'skipped');
                pm_leads_save($leads);
                $back('Welcome put aside.');
            }
            if ($do === 'welcome_wa') {
                $wlWa = pm_wa_link($lead, pm_pg_wa_text($lead, trim((string)($_POST['whatsapp'] ?? pm_wl_render($lead)['whatsapp']))));
                if ($wlWa === '' || ($lead['status'] ?? '') === 'optout') {
                    $back('No WhatsApp number for this lead.', 'err');
                }
                pm_wl_sent($leads[$id], 'WhatsApp');
                $leads[$id]['thread'][] = ['dir' => 'out', 'at' => date('Y-m-d H:i'), 'text' => mb_substr(trim((string)($_POST['whatsapp'] ?? '')), 0, 3000), 'ch' => 'wa'];
                pm_leads_save($leads);
                header('Location: ' . $wlWa);
                exit;
            }
            $wlSub = trim((string)($_POST['subject'] ?? ''));
            $wlBody = trim((string)($_POST['body'] ?? ''));
            if ($wlSub === '' || $wlBody === '' || !filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $back('This lead needs a valid email address, a subject and the welcome.', 'err');
            }
            if ($wlBad = pm_outreach_lint($wlSub, $wlBody, false, true)) {
                $back('Not sent: ' . implode(' ', $wlBad), 'err');
            }
            [$okW, $whyW] = pm_send_reply($lead, $wlSub, $wlBody);
            if (!$okW) {
                $back('Could not send: ' . pm_mail_fail($settings, (string)$whyW), 'err');
            }
            $leads[$id]['thread'][] = ['dir' => 'out', 'at' => date('Y-m-d H:i'), 'text' => mb_substr($wlBody, 0, 3000), 'ch' => 'email'];
            pm_wl_sent($leads[$id], 'email');
            pm_leads_save($leads);
            $back('Welcome sent to ' . $lead['name'] . '.');
        }
        if ($do === 'win_yes' || $do === 'win_no') { // a likely win confirmed or not (lib/sx_wins.php)
            $winMsg = pm_win_answer($leads[$id], $do === 'win_yes');
            pm_leads_save($leads);
            $back($winMsg);
        }
        if ($do === 'reply_default') { // the business's own answer for a lead who says they are interested, no AI
            [$rdOk, $rdMsg] = pm_dm_ok_apply($leads[$id]);
            $rdOk && pm_leads_save($leads);
            $back($rdMsg, $rdOk ? 'ok' : 'err');
        }
        if ($do === 'use_default') { // the business's default message instead of an AI draft
            [$udOk, $udMsg] = pm_dm_apply($leads[$id], !empty($_POST['plain']));
            $udOk && pm_leads_save($leads);
            $back($udMsg, $udOk ? 'ok' : 'err');
        }
        if ($do === 'draft_outreach') {
            try {
                $w = pm_agent_write([$lead])[0] ?? null;
            } catch (Throwable $e) {
                $back('The writer failed: ' . $e->getMessage(), 'err');
            }
            if (!$w || empty($w['email_body'])) {
                $back('The writer did not return a draft. Try again.', 'err');
            }
            $leads[$id]['drafts'] = ['email_subject' => (string)$w['email_subject'], 'email_body' => (string)$w['email_body'], 'whatsapp' => (string)($w['whatsapp'] ?? '')];
            if (in_array($lead['status'], ['new', 'qualified'], true)) {
                $leads[$id]['status'] = 'drafted';
            }
            pm_leads_save($leads);
            $back('Outreach drafted for ' . $lead['name'] . '. Read it before you send.');
        }
        if ($do === 'assign') {
            $o = (string)($_POST['owner'] ?? '');
            $leads[$id]['owner'] = in_array($o, (array)($settings['team'] ?? []), true) ? $o : '';
            pm_lead_note($leads[$id], $leads[$id]['owner'] !== '' ? 'Assigned to ' . $leads[$id]['owner'] : 'Unassigned');
            pm_leads_save($leads);
            $back();
        }
        if ($do === 'whatsapp_sent') { // recorded exactly as a message sent through the app: counted, in the thread, and the queue moves on
            $now = date('Y-m-d H:i');
            $leads[$id]['wa_sent'][] = $now;
            $leads[$id]['last_contacted'] = $leads[$id]['last_out'] = $now;
            pm_lead_mark_by($leads[$id]);
            if (count($leads[$id]['wa_sent']) > 1) {
                $leads[$id]['followups'] = (int)($lead['followups'] ?? 0) + 1;
                unset($leads[$id]['followup_draft']);
            }
            $leads[$id]['thread'][] = ['dir' => 'out', 'at' => $now, 'text' => '(WhatsApp sent from the phone)', 'ch' => 'wa'];
            if (in_array($lead['status'], ['new', 'qualified', 'drafted'], true)) {
                $leads[$id]['status'] = 'contacted';
            }
            pm_lead_note($leads[$id], 'WhatsApp message sent');
            pm_leads_save($leads);
            $back('Logged the WhatsApp message to ' . $lead['name'] . '.');
        }
        if ($do === 'status') {
            $stErr = pm_lead_set_status($leads[$id], (string)($_POST['status'] ?? ''), (string)($_POST['lost_reason'] ?? ''));
            $stErr === '' && pm_leads_save($leads);
            $back($stErr === '' ? 'Moved to ' . (PM_LEAD_STATUSES[(string)$_POST['status']] ?? '') . '.' : $stErr, $stErr === '' ? 'ok' : 'err');
        }
        if ($do === 'note') {
            if (trim((string)$_POST['text']) !== '') {
                pm_lead_note($leads[$id], trim((string)$_POST['text']));
                pm_leads_save($leads);
            }
            $back();
        }
        if ($do === 'proposal') {
            $_SESSION['draft'] = pm_lead_to_draft($lead);
            $_SESSION['abrand'] = (string)($lead['brand'] ?? 'promanaged');
            $pkg = $tpl['packages'][(int)($lead['package'] ?? 0)] ?? [];
            $unpriced = empty($pkg['setup']) && empty($pkg['monthly']);
            pm_redirect('proposal', 'Loaded ' . $lead['name'] . ' from your leads. Check the package and generate the proposal.' . ($unpriced ? ' This package has no price yet: type the price on the form or set it in the Template tab.' : ''), $unpriced ? 'err' : 'ok');
        }
        if ($do === 'delete') {
            pm_suppress_remember($leads[$id]); // a STOP outlives the lead
            unset($leads[$id]);
            pm_leads_save($leads);
            $back('Removed.');
        }
        $back();
    }

    if ($action === 'reuse') {
        $h = pm_history();
        $i = (int)($_POST['i'] ?? -1);
        if (isset($h[$i]['proposal'])) {
            $_SESSION['draft'] = $h[$i]['proposal'];
            $_SESSION['draft']['date'] = date('Y-m-d');
            unset($_SESSION['draft']['lead_id'], $_SESSION['draft']['ai']); // "use again" may be for another client: the pipeline matches by email or name, and the tailored wording is not reused
            $_SESSION['abrand'] = pm_brand_of_type((string)($tpl['packages'][(int)($h[$i]['proposal']['package'] ?? 0)]['type'] ?? ''));
        }
        pm_redirect('proposal', 'Loaded ' . ($h[$i]['business'] ?? 'proposal') . '. Change what you need and generate again.');
    }

    if ($action === 'clear') {
        unset($_SESSION['draft']);
        pm_redirect('proposal');
    }

    if ($action === 'template') {
        $in = $_POST['tpl'] ?? [];
        $rows = fn($k) => array_values(array_filter((array)($in[$k] ?? []), fn($r) => is_array($r) && implode('', array_map('strval', $r)) !== ''));
        $new = $tpl;
        foreach (['title', 'intro', 'cover_hook', 'pain_title', 'pain_intro', 'anchor_note', 'benefits_title', 'fees_note', 'steps_note', 'support_intro', 'support_note'] as $k) {
            $new[$k] = trim((string)($in[$k] ?? ''));
        }
        foreach (['pitch', 'contract', 'both'] as $et) {
            $new['emails'][$et] = [
                'subject' => trim((string)($in['emails'][$et]['subject'] ?? '')),
                'body' => str_replace("\r\n", "\n", (string)($in['emails'][$et]['body'] ?? '')),
            ];
        }
        $new['pain_points'] = array_map(fn($r) => [
            'type' => array_key_exists($r['type'] ?? '', pm_types()) ? $r['type'] : 'all',
            'pain' => trim($r['pain'] ?? ''), 'cost' => trim($r['cost'] ?? ''), 'fix' => trim($r['fix'] ?? ''),
        ], $rows('pain_points'));
        $new['valid_days'] = max(1, (int)($in['valid_days'] ?? 30));
        $new['packages'] = array_map(fn($r) => ['name' => trim($r['name'] ?? ''), 'type' => array_key_exists($r['type'] ?? '', pm_types()) ? $r['type'] : pm_guess_type($r['name'] ?? ''), 'suited' => trim($r['suited'] ?? ''), 'setup' => (float)($r['setup'] ?? 0), 'monthly' => (float)($r['monthly'] ?? 0)], $rows('packages'));
        $new['extras'] = array_map(fn($r) => ['name' => trim($r['name'] ?? ''), 'price' => (float)($r['price'] ?? 0), 'period' => in_array($r['period'] ?? '', ['month', 'once', 'note'], true) ? $r['period'] : 'note', 'note' => trim($r['note'] ?? '')], $rows('extras'));
        $pos = fn($k) => array_map(fn($r) => array_map(fn($v) => trim((string)$v), array_values($r)), $rows($k));
        $new['benefits'] = $pos('benefits');
        $new['steps'] = $pos('steps');
        $new['support'] = $pos('support');
        $new['terms'] = $pos('terms');
        $new['module_columns'] = array_values(array_filter(array_map('trim', explode(',', (string)($in['module_columns'] ?? '')))));
        $new['modules'] = array_map(function ($r) use ($new) {
            $r = array_map(fn($v) => trim((string)$v), array_values($r));
            return array_pad(array_slice($r, 0, 2 + count($new['module_columns'])), 2 + count($new['module_columns']), '');
        }, $rows('modules'));
        pm_save('template', $new);
        pm_redirect('template', 'Template saved. New PDFs use it straight away.');
    }

    if ($action === 'suggest_words') { // "Suggest the words with AI" (fetch): brand words from the facts, one small AI call, returns JSON, saves nothing
        header('Content-Type: application/json');
        @set_time_limit(60);
        pm_brand_set($vb);
        $swKind = (string)($_POST['kind'] ?? '');
        if (!isset(PM_SUGGEST_KINDS[$swKind]) || !pm_agents_ready()) {
            echo json_encode(['ok' => false, 'error' => pm_agents_ready() ? 'Unknown words.' : 'The AI needs a key first (Operations > Connections).']);
            exit;
        }
        try {
            echo json_encode(['ok' => true, 'fields' => pm_suggest_words($swKind, (array)($_POST['f'] ?? []), (string)($_POST['note'] ?? ''))], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
    if ($action === 'reword_text') { // "New wording" on any text box (fetch): one small AI call, returns JSON, saves nothing (lib/sx_regen.php)
        header('Content-Type: application/json');
        @set_time_limit(60);
        pm_brand_set($vb);
        $rtKind = in_array($_POST['kind'] ?? '', ['post', 'email', 'message'], true) ? $_POST['kind'] : 'message';
        $rtField = ['post' => 'caption', 'email' => 'email_body', 'message' => 'whatsapp'][$rtKind];
        $rtText = trim((string)($_POST['text'] ?? ''));
        if ($rtText === '' || !pm_agents_ready()) {
            echo json_encode(['ok' => false, 'error' => $rtText === '' ? 'There is no text to reword yet.' : 'The AI needs a key first (Operations > Connections).']);
            exit;
        }
        try {
            $rtNew = (string)(pm_regen_words([$rtField => $rtText], $rtKind === 'message' ? 'whatsapp' : $rtKind, (string)($_POST['note'] ?? ''))[$rtField] ?? $rtText);
            echo json_encode($rtNew === $rtText ? ['ok' => false, 'error' => 'The AI kept the same words (a new number or link would have been added). Try again or add a note.'] : ['ok' => true, 'text' => $rtNew]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
    if ($action === 'craft_chat' || $action === 'craft_remember') { // Talk it over under a message box (fetch): one turn of the chat with its agent, or Remember its rule (lib/sx_chat.php)
        header('Content-Type: application/json');
        @set_time_limit(60);
        pm_brand_set($vb);
        if ($action === 'craft_remember') {
            $ccMsg = pm_cc_remember($vb, (string)($_POST['lesson'] ?? ''), (string)($_POST['for'] ?? 'voice'));
            echo json_encode($ccMsg === '' ? ['ok' => false, 'error' => 'Nothing to remember.'] : ['ok' => true, 'msg' => $ccMsg], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $ccText = trim((string)($_POST['text'] ?? ''));
        $ccAsk = trim((string)($_POST['ask'] ?? ''));
        if ($ccAsk === '' || !pm_agents_ready()) {
            echo json_encode(['ok' => false, 'error' => $ccAsk === '' ? 'Type what you would like changed.' : 'The AI needs a key first (Operations > Connections).']);
            exit;
        }
        try {
            $ccKind = pm_cc_kind((string)($_POST['kind'] ?? ''), (string)($_POST['name'] ?? ''), (string)($_POST['do'] ?? ''), (string)($_POST['which'] ?? ''));
            $ccChat = json_decode((string)($_POST['chat'] ?? '[]'), true);
            echo json_encode(['ok' => true] + pm_cc_turn($ccKind, $ccText, $ccAsk, is_array($ccChat) ? $ccChat : [], pm_cc_lead((string)($_POST['id'] ?? '')), trim((string)($_POST['subject'] ?? '')), (int)($_POST['max'] ?? 0)), JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
    if ($action === 'compose') { // AI message composer (fetch): returns JSON, saves nothing
        header('Content-Type: application/json');
        @set_time_limit(90);
        $lw = pm_leads()[(string)($_POST['id'] ?? '')] ?? null;
        $pick = fn($k, $allowed, $def) => in_array($_POST[$k] ?? '', $allowed, true) ? $_POST[$k] : $def;
        if (!$lw) {
            echo json_encode(['ok' => false, 'error' => 'Lead not found.']);
            exit;
        }
        try {
            $channel = $pick('channel', ['email', 'whatsapp'], 'email');
            $m = pm_agent_compose($lw, $channel, $pick('tone', array_keys(PM_COMPOSE_TONES), 'human'), $pick('length', array_keys(PM_COMPOSE_LENGTHS), 'short'),
                $pick('angle', array_keys(PM_COMPOSE_ANGLES), 'need'), $pick('lang', ['english', 'chichewa'], 'english'));
            if ($channel === 'whatsapp' && !empty($_POST['signed'])) {
                $m['body'] = pm_wa_text($lw, $m['body'], empty($lw['wa_sent'])); // queue cards show the message exactly as it will be sent (a first message carries the share-kit links)
            }
            echo json_encode(['ok' => true, 'subject' => $m['subject'], 'body' => $m['body'], 'words' => str_word_count($m['body'])]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'wa_log') { // WhatsApp queue / reply box: checked and logged just before the chat opens (the browser then opens WhatsApp)
        header('Content-Type: application/json');
        $leadsW = pm_leads();
        $idw = (string)($_POST['id'] ?? '');
        if (!isset($leadsW[$idw])) {
            echo json_encode(['ok' => false, 'error' => 'Lead not found.']);
            exit;
        }
        pm_brand_set((string)($leadsW[$idw]['brand'] ?? 'promanaged'));
        $textW = trim((string)($_POST['text'] ?? ''));
        $isReply = !empty($_POST['reply']);
        $lw = &$leadsW[$idw];
        if (($lw['status'] ?? '') === 'optout') {
            echo json_encode(['ok' => false, 'error' => $lw['name'] . ' asked not to be contacted.']);
            exit;
        }
        $lintW = pm_outreach_lint('WhatsApp message', pm_wa_own_words($textW), !$isReply && empty($lw['wa_sent'])); // the business's own links and sign-off are not counted against the message
        if (($tw = pm_lead_other_touch($lw)) && (!$isReply || empty($lw['reply_draft']))) { // a teammate already wrote to them today (or already sent this answer)
            echo json_encode(['ok' => false, 'error' => pm_lead_other_touch_msg($lw, $tw)]);
            exit;
        }
        if ($isReply) { // an answer to what they wrote: not a first message, not counted in the daily cap; the lint is advice only
            $lintW = array_values(array_filter($lintW, fn($x) => !str_starts_with($x, 'The message is')));
            pm_reply_sent($lw, $textW, 'wa');
            pm_lead_note($lw, 'WhatsApp reply sent');
            unset($lw);
            pm_leads_save($leadsW);
            echo json_encode(['ok' => true, 'warn' => implode(' ', $lintW)]);
            exit;
        }
        if (pm_phone_suppressed($leadsW, $lw) || (filter_var($lw['email'] ?? '', FILTER_VALIDATE_EMAIL) && pm_suppressed($leadsW, (string)$lw['email'], $idw))) {
            echo json_encode(['ok' => false, 'error' => 'That number or company asked not to be contacted (to this business or another).']);
            exit;
        }
        $capW = (int)pm_agents_config()['wa_cap'];
        if (pm_wa_sent_today($leadsW) >= $capW) {
            echo json_encode(['ok' => false, 'error' => 'Daily WhatsApp limit reached.']);
            exit;
        }
        if (empty($lw['wa_sent'])) { // a first message: same rules as the first email
            $lwCopy = $lw;
            if (function_exists('pm_company_contacted_recently') && pm_company_contacted_recently($leadsW, $lwCopy, 7)) {
                echo json_encode(['ok' => false, 'error' => 'Someone at this company was already contacted this week. Wait a week so one company is not messaged twice.']);
                exit;
            }
            if ($lintW) {
                echo json_encode(['ok' => false, 'error' => 'Not sent. ' . implode(' ', $lintW) . ' Edit the message and try again.']);
                exit;
            }
        }
        $lw['wa_sent'][] = date('Y-m-d H:i');
        $lw['last_contacted'] = $lw['last_out'] = date('Y-m-d H:i');
        pm_lead_mark_by($lw);
        if (in_array($lw['status'], ['new', 'qualified', 'drafted'], true)) {
            $lw['status'] = 'contacted';
        }
        if (empty($lw['owner']) && ($GLOBALS['PM_WHO'] ?? '') !== '') {
            $lw['owner'] = $GLOBALS['PM_WHO'];
        }
        if (count($lw['wa_sent']) > 1) {
            $lw['followups'] = (int)($lw['followups'] ?? 0) + 1;
            unset($lw['followup_draft']);
        }
        $lw['thread'][] = ['dir' => 'out', 'at' => date('Y-m-d H:i'), 'text' => mb_substr($textW, 0, 1500), 'ch' => 'wa'];
        pm_lead_note($lw, 'WhatsApp message sent');
        unset($lw);
        pm_leads_save($leadsW);
        echo json_encode(['ok' => true, 'left' => max(0, $capW - pm_wa_sent_today($leadsW))]);
        exit;
    }

    if ($action === 'social' || $action === 'social_x') {
        require __DIR__ . '/lib/social_actions.php';
        pm_social_action($vb, $action);
    }

    if ($action === 'social_ext') { // module forms: POST action=social_ext&do=<name> -> pm_do_<name>($vb) returns [msg, kind, to]
        @set_time_limit(300);
        pm_brand_set($vb);
        $xr = pm_social_ext_run((string)($_POST['do'] ?? ''), $vb);
        pm_redirect($xr['to'], $xr['msg'], $xr['kind']);
    }

    if ($action === 'social_accounts') { // one part per page: links (Operations > Connections), kit (Brand > Brand kit), channels (Social > Plan)
        $b = $vb;
        $cfg = pm_social_settings($b);
        $do = (string)($_POST['do'] ?? 'save');
        $sec = preg_replace('/[^a-z]/', '', (string)($_POST['_sec'] ?? ''));
        $part = fn(string $n) => $sec === '' || $sec === $n;
        $home = ['links' => 'settings&section=connections', 'kit' => 'social&view=kit', 'channels' => 'social'][$sec] ?? 'social&view=kit';
        $back = fn($m, $k = 'ok') => pm_redirect($home, $m, $k);
        if ($do === 'apply_profile' || $do === 'apply_cover') {
            [$ok, $m] = pm_fb_apply($b, $do === 'apply_cover' ? 'cover' : 'profile');
            $back($m, $ok ? 'ok' : 'err');
        }
        if ($part('links')) {
            foreach (array_keys(pm_platforms()) as $pk) {
                $u = trim((string)($_POST['url'][$pk] ?? ''));
                $cfg['urls'][$pk] = $u === '' ? '' : (preg_match('#^https?://#i', $u) ? $u : 'https://' . $u);
            }
        }
        if ($part('kit')) {
            $cfg['cover_head'] = mb_substr(trim((string)($_POST['cover_head'] ?? $cfg['cover_head'])), 0, 80);
            $cfg['cover_line'] = mb_substr(trim((string)($_POST['cover_line'] ?? $cfg['cover_line'])), 0, 90);
        }
        if ($part('channels')) {
            foreach (['facebook', 'instagram', 'linkedin'] as $chn) {
                $cfg['channels'][$chn] = !empty($_POST['channels'][$chn]);
            }
        }
        if ($part('kit') && !empty($_FILES['hero']['tmp_name']) && is_uploaded_file($_FILES['hero']['tmp_name'])) {
            $hi = @getimagesize($_FILES['hero']['tmp_name']);
            if (!$hi || !in_array($hi[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                $back('The hero photo must be a JPG or PNG.', 'err');
            }
            foreach (glob(PM_ROOT . '/assets/' . $b . '_hero.*') as $old) {
                @unlink($old);
            }
            move_uploaded_file($_FILES['hero']['tmp_name'], PM_ROOT . '/assets/' . $b . '_hero.' . ($hi[2] === IMAGETYPE_PNG ? 'png' : 'jpg'));
        }
        if ($part('kit') && !empty($_POST['remove_hero'])) {
            foreach (glob(PM_ROOT . '/assets/' . $b . '_hero.*') as $old) {
                @unlink($old);
            }
        }
        pm_social_settings_save($b, $cfg);
        if ($part('kit') && ($do === 'kit' || !empty($_FILES['hero']['tmp_name']) || !empty($_POST['remove_hero']))) {
            pm_kit_build($b);
            $back('Saved. The profile pictures and covers for every platform were made again.');
        }
        $back('Saved.');
    }

    if ($action === 'fbm') { // manage the Facebook Page: posts, comments, inbox, audit, connect
        @set_time_limit(180);
        pm_brand_set($vb);
        $do = (string)($_POST['do'] ?? '');
        $view = in_array($_POST['view'] ?? '', ['page', 'inbox', 'audit', 'accounts'], true) ? $_POST['view'] : 'page';
        $id = (string)($_POST['id'] ?? '');
        $to = 'social&view=' . $view . (($_POST['post'] ?? '') !== '' && preg_match('/^[0-9_]+$/', $_POST['post']) ? '&post=' . $_POST['post'] . '#p' . $_POST['post'] : ($id !== '' && $do !== 'delete' ? '&post=' . $id . '#p' . $id : ''));
        if ($do === 'connect') { // turn a token from Graph API Explorer into a permanent Page token
            $appId = preg_replace('/\D/', '', (string)($_POST['app_id'] ?? ''));
            $secret = trim((string)($_POST['app_secret'] ?? '')) ?: (string)(pm_env()['FB_APP_SECRET'] ?? '');
            $appId = $appId ?: (string)(pm_env()['FB_APP_ID'] ?? '');
            if ($appId === '' || $secret === '' || trim((string)($_POST['user_token'] ?? '')) === '') {
                pm_redirect('settings&section=connections', 'Fill in the App ID, App Secret and the token from Graph API Explorer.', 'err');
            }
            pm_env_set(['FB_APP_ID' => $appId, 'FB_APP_SECRET' => $secret]);
            [$ok, $pages, $longTok] = pm_fb_connect_pages($appId, $secret, trim((string)$_POST['user_token'])) + [2 => ''];
            if (!$ok) {
                pm_redirect('settings&section=connections', $pages, 'err');
            }
            if ($longTok !== '') {
                pm_env_set(['FB_USER_TOKEN' => $longTok]); // for ads (about 60 days)
            }
            $_SESSION['fb_pages'] = array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'token' => $p['access_token']], $pages);
            pm_redirect('settings&section=connections', count($pages) . ' Page(s) found. Choose which one belongs to ' . (pm_brand_name($vb)) . '.');
        }
        if ($do === 'app_save') { // the Facebook app's ID and secret (and the Login for Business configuration), once
            $kv = [];
            if (isset($_POST['app_id'])) {
                $kv['FB_APP_ID'] = preg_replace('/\D/', '', (string)$_POST['app_id']);
            }
            if (trim((string)($_POST['app_secret'] ?? '')) !== '') {
                $kv['FB_APP_SECRET'] = preg_replace('/[^A-Za-z0-9]/', '', (string)$_POST['app_secret']);
            }
            if (isset($_POST['config_id'])) {
                $kv['FB_LOGIN_CONFIG_ID'] = preg_replace('/\D/', '', (string)$_POST['config_id']);
            }
            $kv && pm_env_set($kv);
            $e1 = $kv + pm_env(); // pm_env() is read once per request
            $readyA = preg_replace('/\D/', '', (string)($e1['FB_APP_ID'] ?? '')) !== '' && trim((string)($e1['FB_APP_SECRET'] ?? '')) !== '';
            pm_redirect('settings&section=connections', $readyA ? 'Saved. Now press Continue with Facebook.' : 'Saved. Both the App ID and the App Secret are needed.', $readyA ? 'ok' : 'err');
        }
        if ($do === 'oauth_start') { // Continue with Facebook: off to Facebook's login, back at fb_connect.php
            [$okO, $urlO] = pm_fbo_start($vb);
            if (!$okO) {
                pm_redirect('settings&section=connections', $urlO, 'err');
            }
            header('Location: ' . $urlO);
            exit;
        }
        if ($do === 'connect_state' || $do === 'connect_saved') { // a Page from the login just made, or from the login kept from last time
            $list = $do === 'connect_state' ? (array)(pm_fbo_get((string)($_POST['state'] ?? ''))['pages'] ?? []) : pm_fbo_saved_pages();
            $pickO = null;
            foreach ($list as $p) {
                if ($p['id'] === (string)($_POST['page'] ?? '')) {
                    $pickO = $p;
                }
            }
            if (!$pickO) {
                pm_redirect('settings&section=connections', 'That Page is not in the list any more: press Continue with Facebook again.', 'err');
            }
            [$okC, $msgC] = pm_fbo_connect($vb, $pickO);
            $do === 'connect_state' && pm_fbo_update(function (array &$all) {
                unset($all[(string)($_POST['state'] ?? '')]);
            });
            pm_redirect('settings&section=connections', $msgC, $okC ? 'ok' : 'err');
        }
        if ($do === 'connect_pick') {
            $pick = null;
            foreach ((array)($_SESSION['fb_pages'] ?? []) as $p) {
                if ($p['id'] === ($_POST['page'] ?? '')) {
                    $pick = $p;
                }
            }
            if (!$pick) {
                pm_redirect('settings&section=connections', 'Choose a Page.', 'err');
            }
            $pre = pm_brand_env_prefix($vb);
            pm_env_set([$pre . 'FB_PAGE_ID' => $pick['id'], $pre . 'FB_PAGE_TOKEN' => $pick['token']]);
            // Instagram account linked to the Page, if any
            [$okI, $dI] = pm_graph('GET', $pick['id'], ['fields' => 'instagram_business_account'], $pick['token']);
            if ($okI && !empty($dI['instagram_business_account']['id'])) {
                pm_env_set([$pre . 'IG_USER_ID' => $dI['instagram_business_account']['id']]);
            }
            unset($_SESSION['fb_pages']);
            pm_update('social_page', function (array $all) use ($vb) {
                unset($all[$vb]);
                return $all;
            }, fn() => []);
            $info = pm_fb_token_info($pick['token']);
            pm_redirect('settings&section=connections', 'Connected "' . $pick['name'] . '" with a permanent Page token' . ($okI && !empty($dI['instagram_business_account']['id']) ? ' and its linked Instagram account' : '') . '.'
                . ($info['missing'] ? ' Still missing: ' . implode(', ', $info['missing']) . ' (generate the token again with those ticked).' : ''), $info['missing'] ? 'err' : 'ok');
        }
        if ($do === 'audit') {
            try {
                pm_agent_page_audit($vb);
            } catch (Throwable $e) {
                pm_redirect('social&view=audit', 'Audit failed: ' . $e->getMessage(), 'err');
            }
            pm_redirect('social&view=audit', 'Audit done.');
        }
        if ($do === 'draft_reply') {
            try {
                $_SESSION['fbdraft'][$id] = pm_agent_social_reply(['post' => (string)($_POST['post_text'] ?? ''), 'from' => (string)($_POST['from'] ?? ''), 'message' => (string)($_POST['comment'] ?? '')]);
            } catch (Throwable $e) {
                pm_redirect($to, 'Could not draft: ' . $e->getMessage(), 'err');
            }
            pm_redirect($to, 'Reply drafted. Read it, then press Reply.');
        }
        if ($do === 'draft_message') {
            $tid = (string)($_POST['tid'] ?? '');
            try {
                $_SESSION['fbdraft'][$tid] = pm_agent_social_reply(['post' => 'A private Messenger conversation with our Page', 'from' => (string)($_POST['from'] ?? ''), 'message' => (string)($_POST['last'] ?? '')]);
            } catch (Throwable $e) {
                pm_redirect('social&view=inbox', 'Could not draft: ' . $e->getMessage(), 'err');
            }
            pm_redirect('social&view=inbox', 'Answer drafted. Read it, then press Send.');
        }
        if ($do === 'message') {
            $txt = trim((string)($_POST['text'] ?? ''));
            if ($txt === '') {
                pm_redirect('social&view=inbox', 'Write the answer first.', 'err');
            }
            [$ok, $m] = pm_fb_message($vb, (string)($_POST['psid'] ?? ''), $txt);
            unset($_SESSION['fbdraft'][(string)($_POST['tid'] ?? '')]);
            pm_agent_log('Social', ($ok ? 'Messenger answer sent to ' : 'Messenger answer failed for ') . (string)($_POST['from'] ?? ''));
            pm_redirect('social&view=inbox', $m, $ok ? 'ok' : 'err');
        }
        if (in_array($do, ['edit', 'delete', 'reply', 'like', 'unlike', 'hide', 'unhide', 'delete_comment'], true)) {
            $txt = trim((string)($_POST['text'] ?? ''));
            if (in_array($do, ['edit', 'reply'], true) && $txt === '') {
                pm_redirect($to, 'Write the text first.', 'err');
            }
            [$ok, $m] = pm_fb_action($vb, $do, $id, $txt);
            if ($ok && $do === 'reply') {
                unset($_SESSION['fbdraft'][$id]);
                $dr = pm_fb_drafts();
                unset($dr[$id]);
                pm_save('fb_drafts', $dr);
            }
            pm_agent_log('Social', 'Page ' . $do . ($ok ? '' : ' failed') . ': ' . mb_substr($txt ?: $id, 0, 50));
            pm_redirect($do === 'delete' ? 'social&view=page' : $to, $m, $ok ? 'ok' : 'err');
        }
        pm_redirect('social&view=' . $view);
    }

    if ($action === 'fbg') { // growth: playbook, autopilot, clean-up, ads
        @set_time_limit(240);
        pm_brand_set($vb);
        $do = (string)($_POST['do'] ?? '');
        $view = in_array($_POST['view'] ?? '', ['growth', 'cleanup', 'ads', 'inbox', 'page'], true) ? $_POST['view'] : 'growth';
        $to = 'social&view=' . $view;
        try {
            if ($do === 'autopilot') {
                $c = pm_social_settings($vb);
                $c['autopilot'] = in_array($_POST['level'] ?? '', ['off', 'safe', 'bold'], true) ? $_POST['level'] : 'safe';
                pm_social_settings_save($vb, $c);
                pm_redirect($to, 'Autopilot set to ' . $c['autopilot'] . '.');
            }
            if ($do === 'judge') {
                $k = pm_agent_junk_judge($vb);
                $n = array_sum(array_map(fn($g) => count($g['items']), pm_fb_suggestions($vb)));
                pm_redirect($to, $n ? "$n suggestion(s) ready." : 'Checked: nothing needs you on the Page.');
            }
            if ($do === 'group') {
                [$n, $f] = pm_fb_do_group($vb, (string)($_POST['act'] ?? ''));
                pm_redirect($to, "$n done" . ($f ? ", $f failed (see the list)" : '') . '.', $f ? 'err' : 'ok');
            }
            if ($do === 'item') {
                [$ok, $m] = pm_fb_do_item($vb, (string)($_POST['id'] ?? ''), (string)($_POST['how'] ?? ''), (string)($_POST['text'] ?? ''));
                pm_redirect($to, $m, $ok ? 'ok' : 'err');
            }
            if ($do === 'autopilot_now') {
                pm_redirect($to, pm_social_autopilot($vb, true) . '.');
            }
            if ($do === 'playbook') { // "Make it again": other businesses than the playbook it replaces, the unknown ones researched first
                $pb = pm_agent_engage_playbook($vb, true);
                pm_redirect($to, count($pb['tasks']) . ' engagement task(s) for today' . (!empty($pb['researched']) ? ', ' . (int)$pb['researched'] . ' business(es) researched first' : '') . (!empty($pb['research_errors']) ? '. Research problems: ' . implode('; ', (array)$pb['research_errors']) : '') . '.');
            }
            if ($do === 'pb_research') { // one playbook business studied now by the Researcher
                $n = (int)($_POST['n'] ?? -1);
                $tk = array_values(array_filter((array)(pm_load('engage_playbook', fn() => [])[$vb]['tasks'] ?? []), fn($x) => (int)$x['n'] === $n))[0] ?? null;
                $lid = (string)($tk['lead_id'] ?? (str_starts_with((string)($tk['ref'] ?? ''), 'l:') ? substr((string)$tk['ref'], 2) : ''));
                $lsr = pm_leads();
                if ($lid === '' || !isset($lsr[$lid])) {
                    pm_redirect($to . '#pt' . $n, 'That business is not in the leads.', 'err');
                }
                $rr = pm_agent_research($lsr[$lid]);
                pm_apply_research($lsr[$lid], $rr);
                pm_lead_note($lsr[$lid], 'Researched from the social playbook: ' . count($rr['discoveries']) . ' discoveries');
                pm_leads_save($lsr);
                pm_redirect($to . '#pt' . $n, 'Research done for ' . $lsr[$lid]['name'] . ': ' . count($rr['discoveries']) . ' discoveries. Press New wording to use it, or Make it again for a new playbook.');
            }
            if ($do === 'task_done') {
                pm_playbook_tick($vb, (int)($_POST['n'] ?? -1), null, isset($_POST['text']) ? (string)$_POST['text'] : null);
                pm_redirect($to . '#pt' . (int)($_POST['n'] ?? 0));
            }
            if ($do === 'pb_send') { // a playbook task sent from the playbook itself: reply under their comment, or a Messenger answer
                [$pbOk, $pbMsg] = pm_playbook_send($vb, (int)($_POST['n'] ?? -1), (string)($_POST['text'] ?? ''));
                pm_redirect($to . '#pt' . (int)($_POST['n'] ?? 0), $pbMsg, $pbOk ? 'ok' : 'err');
            }
            if ($do === 'capture') {
                $n = pm_fb_capture_buyers($vb);
                pm_redirect($to, $n ? "$n buyer(s) added to the leads (status Replied)." : 'No new buyers found.');
            }
            if ($do === 'cleanup') {
                $cl = pm_agent_page_cleanup($vb);
                pm_redirect($to, 'Review done: ' . count(array_filter($cl['items'], fn($i) => $i['action'] !== 'keep')) . ' change(s) proposed. Tick the ones you agree with.');
            }
            if ($do === 'cleanup_apply') {
                [$n, $fail] = pm_page_cleanup_apply($vb, array_map('strval', (array)($_POST['ids'] ?? [])), (array)($_POST['text'] ?? []));
                pm_redirect($to, "$n change(s) made on the Page." . ($fail ? ' Failed: ' . implode(' | ', array_slice($fail, 0, 2)) : ''), $fail ? 'err' : 'ok');
            }
            if ($do === 'profile_apply') {
                [$ok, $m] = pm_page_profile_apply($vb, (string)($_POST['about'] ?? ''), (string)($_POST['description'] ?? ''));
                pm_redirect($to, $m, $ok ? 'ok' : 'err');
            }
            if ($do === 'ads_account') {
                pm_env_set([(pm_brand_env_prefix($vb)) . 'FB_AD_ACCOUNT_ID' => preg_replace('/\D/', '', (string)($_POST['acct'] ?? ''))]);
                pm_redirect($to, 'Ad account connected.');
            }
            if ($do === 'ads_plan') {
                $p = pm_agent_ads_plan($vb);
                pm_redirect($to, count($p['campaigns']) . ' campaign(s) planned.');
            }
            if ($do === 'ads_create') {
                [$ok, $m] = pm_ads_create($vb, (int)($_POST['i'] ?? -1));
                pm_redirect($to, $m, $ok ? 'ok' : 'err');
            }
        } catch (Throwable $e) {
            pm_redirect($to, $e->getMessage(), 'err');
        }
        pm_redirect($to);
    }

    if ($action === 'health_check') { // C3-G02: one setup-health row's own check (logs in or reads; sends and posts nothing)
        $hk = (string)($_POST['key'] ?? '');
        [$hok, $hmsg] = pm_health_check($hk);
        $hrow = array_values(array_filter(pm_setup_health(), fn($r) => $r['key'] === $hk))[0]['label'] ?? $hk;
        pm_redirect('settings&section=health', $hrow . ': ' . ($hok ? 'ok, ' : 'did not work: ') . $hmsg . '.', $hok ? 'ok' : 'err');
    }

    if ($action === 'archive_restore') { // C3-G01: put one file back from a weekly archive
        if (empty($_POST['confirm'])) {
            pm_redirect('settings&section=health', 'Tick "I understand" before restoring a file.', 'err');
        }
        [$rok, $rmsg] = pm_archive_restore((string)($_POST['archive'] ?? ''), (string)($_POST['file'] ?? ''));
        pm_redirect('settings&section=health', $rmsg, $rok ? 'ok' : 'err');
    }

    if ($action === 'social_check') {
        $b = pm_brand_norm($_POST['brand'] ?? '');
        $pg = pm_social_page($b, true);
        pm_redirect('settings&section=connections&brand=' . $b, !empty($pg['ok']) ? 'Connected to the Facebook Page "' . $pg['name'] . '" (' . number_format($pg['followers']) . ' followers).' : 'Facebook: ' . ($pg['error'] ?? 'not connected'), !empty($pg['ok']) ? 'ok' : 'err');
    }

    if ($action === 'who') {
        $w = (string)($_POST['who'] ?? '');
        $_SESSION['who'] = in_array($w, (array)($settings['team'] ?? []), true) ? $w : '';
        pm_redirect(in_array($_POST['back'] ?? '', ['home', 'agents', 'whatsapp', 'proposal', 'history', 'template', 'settings'], true) ? $_POST['back'] : 'home');
    }

    if ($action === 'link_refresh') {
        $b = pm_brand_norm($_POST['brand'] ?? '');
        $m = pm_link_refresh($b);
        pm_redirect('settings&section=business&brand=' . $b, $m['url'] === '' ? 'Add a link first.' : ($m['ok'] ? 'Preview updated from ' . $m['url'] . '.' : 'Could not read ' . $m['url'] . '. Check the address.'), $m['ok'] ? 'ok' : 'err');
    }

    if ($action === 'page_reset') { // "Reset this page to defaults" and its Undo (lib/sx_reset.php)
        [$rsMsg, $rsKind, $rsTo] = pm_rs_run((string)($_POST['key'] ?? ''), $vb, !empty($_POST['undo']));
        pm_redirect($rsTo, $rsMsg, $rsKind);
    }
    if ($action === 'sendschedule') { // the days, hours and spacing of sending emails (lib/sendschedule.php)
        $b = pm_brand_norm($_POST['brand'] ?? '');
        [$ssMsg, $ssKind] = pm_ss_save($b);
        pm_redirect('targeting#sendschedule', $ssMsg, $ssKind);
    }

    if ($action === 'msgdefault') { // the default first email and WhatsApp message, and the signature (lib/msgdefaults.php)
        $b = pm_brand_norm($_POST['brand'] ?? '');
        [$dmMsg, $dmKind] = pm_dm_save($b);
        pm_redirect('targeting#defaultmsg', $dmMsg, $dmKind);
    }

    if ($action === 'opener') { // the first-email plan: the owner's wording, back to the team's, or the team sits down again (lib/opener.php)
        $b = pm_brand_norm($_POST['brand'] ?? '');
        [$opMsg, $opKind] = pm_op_handle(preg_replace('/[^a-z_]/', '', (string)($_POST['do'] ?? '')), $b);
        pm_redirect('targeting#openerplan', $opMsg, $opKind);
    }

    if ($action === 'share') { // the share kit: PDFs and website links added to a business's emails and WhatsApp messages (lib/sharekit.php)
        $b = pm_brand_norm($_POST['brand'] ?? '');
        pm_brand_set($b);
        [$kitMsg, $kitKind] = pm_share_handle(preg_replace('/[^a-z_]/', '', (string)($_POST['do'] ?? '')), $b);
        pm_redirect('settings&section=business&brand=' . $b . '#share', $kitMsg, $kitKind);
    }

    if ($action === 'smtp_check') { // log in to the mail server without sending anything
        $b = pm_brand_norm($_POST['brand'] ?? '');
        pm_brand_set($b);
        $ss = pm_settings();
        $sm = $ss['smtp'];
        if (trim($sm['host']) === '' || trim($sm['username']) === '') {
            pm_redirect('settings&section=email&brand=' . $b, (pm_brand_name($b)) . ': no mail server is set up yet.', 'err');
        }
        [$okC, $msgC] = pm_smtp_login_check($sm); // the same check as Setup health, with the reason and what to do when it fails
        pm_redirect('settings&section=email&brand=' . $b, pm_brand_name($b) . ' mail: ' . ($okC ? ucfirst($msgC) . '.' : 'could not log in. ' . $msgC), $okC ? 'ok' : 'err');
    }

    if ($action === 'lines') {
        $ln = (string)($_POST['line'] ?? '');
        if (!isset(pm_line_names()[$ln])) {
            pm_redirect('template', 'Unknown business line.', 'err');
        }
        $in = $_POST['ln'] ?? [];
        $cur = $tpl['lines'][$ln];
        foreach (array_keys(PM_LINE_TEXT) as $k) {
            $cur[$k] = trim((string)($in[$k] ?? ''));
        }
        foreach (PM_LINE_LISTS as $k => [, $cols]) {
            $cur[$k] = pm_text_to_rows((string)($in[$k] ?? ''), $cols);
        }
        foreach (['pitch', 'contract', 'both'] as $et) {
            $cur['emails'][$et] = ['subject' => trim((string)($in['emails'][$et]['subject'] ?? '')), 'body' => str_replace("\r\n", "\n", (string)($in['emails'][$et]['body'] ?? ''))];
        }
        $cur['show_first_year'] = !empty($in['show_first_year']);
        $tpl['lines'][$ln] = $cur;
        pm_save('template', $tpl);
        pm_redirect('template', pm_line_names()[$ln] . ' wording saved. Proposals for those packages use it straight away.');
    }

    if ($action === 'reset_line') {
        $ln = (string)($_POST['line'] ?? '');
        if (isset(pm_line_names()[$ln])) {
            $tpl['lines'][$ln] = pm_default_lines()[$ln];
            pm_save('template', $tpl);
        }
        pm_redirect('template', 'Wording put back to the original.');
    }

    // ---------- Businesses: add one with a short questionnaire, change one, hide one ----------
    if ($action === 'brand_cancel') {
        unset($_SESSION['bwiz']);
        pm_redirect('business&new=1');
    }
    if ($action === 'brand_draft') {
        $answers = [];
        foreach (['name', 'sells', 'customers', 'sell_to', 'market', 'cities', 'targets', 'facts', 'magnet', 'voice', 'email', 'phone', 'website', 'socials', 'never', 'notes'] as $k) {
            $answers[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $answers['notes'] = mb_substr($answers['notes'], 0, 6000);
        $_SESSION['bwiz'] = ['answers' => $answers];
        if ($bad = pm_brand_check_answers($answers)) {
            pm_redirect('business&new=1', implode(' ', $bad), 'err');
        }
        @set_time_limit(240); // up to five pages of the website, one web search for its social pages and listings, up to four of those, then one AI call
        $r = pm_brand_draft($answers);
        $_SESSION['bwiz'] = ['answers' => $answers, 'draft' => $r['draft'], 'ai' => $r['ai'], 'note' => $r['note'], 'pages' => $r['pages'], 'rounds' => 0];
        pm_redirect('business&step=2');
    }
    if ($action === 'brand_redraft') { // the owner answered the AI's questions: draft again, keeping their edits and not reading the website again
        $wz = (array)($_SESSION['bwiz'] ?? []);
        $ans = (array)($wz['answers'] ?? []);
        if (!$ans) {
            pm_redirect('business&new=1', 'Start with the questions first.', 'err');
        }
        $in = (array)($_POST['d'] ?? []);
        $lines = fn($v) => implode("\n", array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$v) ?: []))));
        foreach (['facts' => 'facts'] as $dk => $ak) {
            if (isset($in[$dk])) {
                $ans[$ak] = $lines($in[$dk]);
            }
        }
        foreach (['sectors' => 'targets', 'cities' => 'cities', 'magnet' => 'magnet', 'never' => 'never', 'phone' => 'phone'] as $dk => $ak) {
            if (isset($in[$dk])) {
                $ans[$ak] = trim((string)$in[$dk]);
            }
        }
        if (isset($in['email']) && ($in['email'] === '' || filter_var(trim((string)$in['email']), FILTER_VALIDATE_EMAIL))) {
            $ans['email'] = trim((string)$in['email']);
        }
        $new = [];
        foreach ((array)($_POST['qa'] ?? []) as $i => $a) {
            $new[] = ['q' => is_scalar($_POST['qtext'][$i] ?? null) ? (string)$_POST['qtext'][$i] : '', 'a' => is_scalar($a) ? (string)$a : ''];
        }
        $ans['qa'] = pm_study_qa(array_merge((array)($ans['qa'] ?? []), $new));
        @set_time_limit(180);
        $r = pm_brand_draft($ans, (array)($wz['pages'] ?? []) ?: null);
        $_SESSION['bwiz'] = ['answers' => $ans, 'draft' => $r['draft'], 'ai' => $r['ai'], 'note' => $r['note'], 'pages' => $r['pages'], 'rounds' => (int)($wz['rounds'] ?? 0) + 1];
        pm_redirect('business&step=2', 'Drafted again with your answers. Your edits to the facts, kinds of business, towns and free step were kept.');
    }
    if ($action === 'brand_create') {
        $ans = (array)(($_SESSION['bwiz'] ?? [])['answers'] ?? []);
        if (!$ans) {
            pm_redirect('business&new=1', 'Start with the questions first.', 'err');
        }
        $in = (array)($_POST['d'] ?? []);
        $byLine = fn($v) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$v))));
        $pl = [];
        foreach ($byLine($in['pillars'] ?? '') as $ln) {
            if (preg_match('/^(.+?)\s*:\s*(\d{1,3})$/u', $ln, $m)) {
                $pl[] = ['name' => mb_substr(trim($m[1]), 0, 40), 'weight' => max(5, min(50, (int)$m[2]))];
            } else {
                $pl[] = ['name' => mb_substr($ln, 0, 40), 'weight' => 15];
            }
        }
        $wzs = (array)($_SESSION['bwiz'] ?? []);
        $segNames = array_column((array)($wzs['draft']['targeting']['segments'] ?? []), 'name');
        $extra = array_values(array_filter(array_map('strval', (array)($in['extra'] ?? [])), fn($n) => in_array($n, $segNames, true))); // kinds the AI also suggested, ticked by the owner
        $draft = ['about' => trim((string)($in['about'] ?? '')), 'offerings' => $byLine($in['offerings'] ?? ''), 'facts' => $byLine($in['facts'] ?? ''), 'audience' => trim((string)($in['audience'] ?? '')),
            'voice' => trim((string)($in['voice'] ?? '')), 'never' => trim((string)($in['never'] ?? '')), 'sectors' => pm_brand_list(array_merge(pm_brand_list($in['sectors'] ?? '', 10, 60), $extra), 10, 60), 'cities' => pm_brand_list($in['cities'] ?? '', 12, 40),
            'magnet' => trim((string)($in['magnet'] ?? '')), 'cta_keyword' => (string)($in['cta_keyword'] ?? ''), 'pillars' => array_slice($pl, 0, 8),
            'email' => trim((string)($in['email'] ?? '')), 'phone' => trim((string)($in['phone'] ?? '')), 'targeting' => (array)($wzs['draft']['targeting'] ?? []), // the advice itself is kept on the server, not posted back
            'pages_read' => array_column((array)($wzs['pages']['pages'] ?? []), 'url'), 'ai' => !empty($wzs['ai']),
            'sell_to' => (string)($in['sell_to'] ?? ''), 'presence' => (array)($wzs['draft']['presence'] ?? [])];
        [$newId, $errs] = pm_brand_create($ans, $draft);
        if ($errs) {
            pm_redirect('business&step=2', implode(' ', $errs), 'err');
        }
        unset($_SESSION['bwiz']);
        $_SESSION['abrand'] = $newId;
        $built = !empty($_POST['launch']) && pm_launch_start($newId);
        pm_redirect('business&id=' . $newId . '&welcome=1', pm_brand_name($newId) . ' was created. ' . ($built ? 'The AI is building it up now: watch the steps below.' : 'Nothing was sent and nothing was switched on.'));
    }
    if ($action === 'brand_launch') { // build an added business up (again), or only the steps that did not work
        $bid = pm_brand_norm((string)($_POST['id'] ?? ''));
        if (!pm_brand_is_custom($bid)) {
            pm_redirect('business', 'Only a business you added can be built up here.', 'err');
        }
        $ok = pm_launch_start($bid, !empty($_POST['missing']));
        pm_redirect('business&id=' . $bid . '&welcome=1', $ok ? 'The AI is building ' . pm_brand_name($bid) . ' up now.' : 'It is already being built: wait for the steps below to finish.', $ok ? 'ok' : 'err');
    }
    if ($action === 'brand_restudy') { // read the website again and show what is new; nothing changes until the owner ticks it
        $bid = pm_brand_norm((string)($_POST['id'] ?? ''));
        if (!pm_brand_is_custom($bid)) {
            pm_redirect('settings', 'Only a business you added can be studied again.', 'err');
        }
        if (!pm_agents_ready()) {
            pm_redirect('targeting&brand=' . $bid, 'The AI needs a key in .env first (see Operations > Health and backups).', 'err');
        }
        @set_time_limit(180);
        $r = pm_brand_draft(pm_study_answers_for($bid));
        $_SESSION['bstudy'] = ['id' => $bid, 'draft' => $r['draft'], 'ai' => $r['ai'], 'note' => $r['note'], 'pages' => $r['pages']];
        pm_redirect('business&id=' . $bid . '&study=1');
    }
    if ($action === 'brand_study_apply') {
        $bid = pm_brand_norm((string)($_POST['id'] ?? ''));
        $st = (array)($_SESSION['bstudy'] ?? []);
        if (($st['id'] ?? '') !== $bid || !pm_brand_is_custom($bid)) {
            pm_redirect('settings', 'That study has expired. Press "Study the business again" to start one.', 'err');
        }
        $msg = pm_study_apply($bid, pm_study_diff($bid, (array)$st['draft']), (array)($_POST['pick'] ?? []), (array)$st['draft'], (array)($st['pages'] ?? []), !empty($st['ai']));
        unset($_SESSION['bstudy']);
        pm_redirect('targeting&brand=' . $bid, $msg);
    }
    if ($action === 'brand_archive') {
        $bid = (string)($_POST['id'] ?? '');
        $nm = pm_brand_name($bid);
        if (empty($_POST['confirm']) || !pm_brand_archive($bid)) {
            pm_redirect('settings&brand=' . (pm_brand_is_custom($bid) ? $bid : 'promanaged'), 'Tick the box to hide a business. Only a business you added can be hidden.', 'err');
        }
        $_SESSION['abrand'] = 'promanaged';
        pm_redirect('settings', $nm . ' is hidden: no more daily runs, and it is gone from the menus. Its leads and posts are kept.');
    }
    if ($action === 'brand_unhide') {
        $bid = (string)($_POST['id'] ?? '');
        $nm = pm_brand_name($bid);
        if (!pm_brand_unarchive($bid)) {
            pm_redirect('settings', 'That business is not hidden.', 'err');
        }
        pm_redirect('settings&brand=' . $bid, $nm . ' is back in the menus and in the daily agent run.');
    }
    if ($action === 'brand_delete') { // an added business, hidden or not, removed for good (the typed name is the second "are you sure")
        $bid = (string)($_POST['id'] ?? '');
        $nm = pm_brand_name($bid);
        if (!isset(pm_brands_custom(true)[$bid]) || isset(PM_BUILTIN_BRANDS[$bid])) {
            pm_redirect('settings', 'Only a business you added can be deleted.', 'err');
        }
        if (mb_strtolower(trim((string)($_POST['confirm_name'] ?? ''))) !== mb_strtolower($nm)) {
            pm_redirect('settings&brand=' . $bid, 'Nothing was deleted: the name typed did not match "' . $nm . '".', 'err');
        }
        $r = pm_brand_delete($bid, !empty($_POST['keep_backup']));
        if (!$r['ok']) {
            pm_redirect('settings&brand=' . $bid, $r['message'], 'err');
        }
        $_SESSION['abrand'] = 'promanaged';
        pm_redirect('settings', $r['message']);
    }
    if ($action === 'brand_save') { // a business added in the app: one part per page (lib/settings_save.php)
        $bid = pm_brand_norm((string)($_POST['id'] ?? ''));
        if (!pm_brand_is_custom($bid)) {
            pm_redirect('settings', 'Only a business you added is edited here.', 'err');
        }
        require_once __DIR__ . '/lib/settings_save.php';
        $sr = pm_brand_save_custom($bid);
        pm_redirect($sr['to'], $sr['msg'], $sr['kind']);
    }

    if ($action === 'settings') { // one part of the settings per page: lib/settings_save.php
        require_once __DIR__ . '/lib/settings_save.php';
        $sr = pm_settings_save($settings, $vb);
        pm_redirect($sr['to'], $sr['msg'], $sr['kind']);
    }

}

$d = $_SESSION['draft'] ?? [];
if ($d && !isset($d['currency'])) {
    // Saved before quotes had a currency: those prices were in the base currency, so let the
    // form fill them again in the quote currency instead of showing USD figures as Kwacha.
    unset($d['price_setup'], $d['price_monthly'], $d['extra_price'], $d['rate']);
}
if (str_contains((string)($d['body'] ?? ''), 'Thank you for your time. Please find attached our proposal')) {
    unset($d['body'], $d['subject']); // wording from the first version of the app
}
$v = fn($k, $def = '') => pm_h((string)($d[$k] ?? $def));
$history = pm_history();
$cur = $settings['currency'];

/** Editable rows for a list in the template. $cols = [key => [label, type, width]] */
/** The package rows that belong to another business stay in the form (so saving keeps them) but are not shown: each row's type says which business it is for. */
function pm_rows_hide_other_brands(string $html, string $vb): string
{
    return (string)preg_replace_callback('#<tr>(?:(?!</tr>).)*?<option value="([a-z_]+)" selected(?:(?!</tr>).)*</tr>#s', function ($m) use ($vb) {
        return pm_brand_of_type($m[1]) !== $vb ? '<tr hidden>' . substr($m[0], 4) : $m[0];
    }, $html);
}

function pm_rows_editor(string $name, array $cols, array $rows, string $addLabel = 'Add row'): string
{
    $head = '<tr>';
    foreach ($cols as [$label, , $w]) {
        $head .= '<th style="width:' . $w . '">' . pm_h($label) . '</th>';
    }
    $head .= '<th class="w-icon"></th></tr>';
    $cell = function ($key, $col, $val, $i) use ($name) {
        [$label, $type] = $col;
        $n = "tpl[$name][$i][$key]";
        if (is_array($type)) {
            $o = '';
            foreach ($type as $optVal => $optLabel) {
                $o .= '<option value="' . pm_h((string)$optVal) . '"' . ((string)$val === (string)$optVal ? ' selected' : '') . '>' . pm_h($optLabel) . '</option>';
            }
            return '<td><select name="' . $n . '">' . $o . '</select></td>';
        }
        if ($type === 'textarea') {
            return '<td><textarea name="' . $n . '" rows="2">' . pm_h((string)$val) . '</textarea></td>';
        }
        return '<td><input type="' . ($type === 'number' ? 'number" step="any' : 'text') . '" name="' . $n . '" value="' . pm_h((string)$val) . '"></td>';
    };
    $body = '';
    foreach (array_values($rows) as $i => $r) {
        $body .= '<tr>';
        foreach ($cols as $key => $col) {
            $body .= $cell($key, $col, $r[$key] ?? '', $i);
        }
        $body .= '<td><button type="button" class="icon" onclick="this.closest(\'tr\').remove()" title="Remove" aria-label="Remove this row">&times;</button></td></tr>';
    }
    $blank = '<tr>';
    foreach ($cols as $key => $col) {
        $blank .= $cell($key, $col, '', '__i__');
    }
    $blank .= '<td><button type="button" class="icon" onclick="this.closest(\'tr\').remove()" title="Remove" aria-label="Remove this row">&times;</button></td></tr>';
    return '<table class="grid" data-next="' . count($rows) . '"><thead>' . $head . '</thead><tbody>' . $body . '</tbody></table>'
        . '<template>' . $blank . '</template><button type="button" class="link" onclick="addRow(this)">+ ' . pm_h($addLabel) . '</button>';
}
if ($tab === 'audit' && ($_GET['export'] ?? '') === 'csv') { // Audit > Activity log as a spreadsheet (the admin's only: checked at the top)
    $auR = pm_ta_range($_GET);
    pm_ta_log('action', 'audit · download the activity log', $auR['label'], ['area' => 'Audit', 'ok' => true]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="activity-log-' . $auR['from'] . '-to-' . $auR['to'] . '.csv"');
    $auOut = fopen('php://output', 'w');
    fputcsv($auOut, ['When', 'Kind', 'Username', 'Name', 'Role', 'Business', 'Area', 'What', 'Result', 'OK', 'Flag', 'IP']);
    foreach (pm_ta_read($auR['from'], $auR['to']) as $auX) {
        fputcsv($auOut, [$auX['at'] ?? '', PM_TA_KINDS[$auX['kind'] ?? ''] ?? ($auX['kind'] ?? ''), $auX['user'] ?? '', $auX['name'] ?? '', $auX['role'] ?? '', $auX['brand'] ?? '', $auX['area'] ?? '',
            $auX['what'] ?? '', $auX['detail'] ?? '', isset($auX['ok']) ? ($auX['ok'] ? 'yes' : 'no') : '', $auX['flag'] ?? '', $auX['ip'] ?? '']);
    }
    exit;
}
pm_ta_view((string)$tab, (string)($_GET['view'] ?? ''), $section, $vb); // the activity log: which page each person opened
$GLOBALS['PM_DEPT'] = pm_ui_dept_of($tab, (string)($_GET['view'] ?? ''), $section); // which department's screen this is: colours, label and tabs follow it
if (defined('PM_PANEL')): // inside the panel: the panel's view_head()/view_foot() are the shell, with no sales topbar or rail (lib/page.php)
    pm_page_panel_open((string)$tab, (string)($_GET['view'] ?? ''), $section, $vb, $settings, is_array($flash) ? $flash : null);
    require __DIR__ . '/lib/page_body.php';
    pm_page_panel_close((string)$tab, $vb, $csrf);
else: ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= pm_h($vb === 'promanaged' ? $settings['company_name'] : pm_brand_title($settings, $vb)) ?> · Marketing</title>
<style>:root{--accent:<?= pm_h(pm_ui_accent($settings, $vb)) ?>}</style>
<?php /* public/assets/sales/ holds copies of sales/assets app.css, app.js, ui.js and fonts (S6); S8 replaces app.css with a sales.css scoped under .sales-app. */ ?>
<link rel="stylesheet" href="assets/sales/app.css?v=<?= @filemtime(dirname(PM_ROOT) . '/public/assets/sales/app.css') ?>">
<?php if ($vb !== 'promanaged' && is_file(PM_ROOT . '/' . pm_brand_asset($vb, 'favicon'))): ?><link rel="icon" href="<?= pm_h(pm_asset_url(pm_brand_asset($vb, 'favicon'))) ?>"><?php endif; ?>
</head>
<body style="--dept:<?= pm_h(pm_ui_safe_accent(pm_ui_accent($settings, $vb))) ?>" data-dept="<?= pm_h($GLOBALS['PM_DEPT']) ?>" data-ai="<?= pm_agents_ready() ? '1' : '0' ?>">
<?php
$team = array_values(array_filter((array)($settings['team'] ?? [])));
echo pm_ui_topbar(['tab' => $tab, 'view' => (string)($_GET['view'] ?? ''), 'section' => $section, 'vb' => $vb, 'settings' => $settings, 'csrf' => $csrf, 'team' => $team, 'who' => $GLOBALS['PM_WHO'], 'hbAge' => pm_social_heartbeat_age()]);
?>
<main data-brand="<?= pm_h((string)($_SESSION['abrand'] ?? pm_brand())) ?>">
<?php if ($flash): ?><div class="flash <?= pm_h($flash[0]) ?>"><?= pm_h($flash[1]) ?></div><?php endif; ?>

<?php require __DIR__ . '/lib/page_body.php'; ?>
<?= pm_rs_bar((string)$tab, $vb, $csrf) ?>
</main>
<div id="busy" role="status" aria-live="polite"><div class="bcard"><div class="spin"></div><b id="busyMsg">Working…</b><span id="busyTime"></span><span>Please wait. Other buttons are paused so two tasks cannot clash.</span></div></div>
<script src="assets/sales/app.js?v=<?= @filemtime(dirname(PM_ROOT) . '/public/assets/sales/app.js') ?>"></script>
<script src="assets/sales/ui.js?v=<?= @filemtime(dirname(PM_ROOT) . '/public/assets/sales/ui.js') ?>"></script>
<script>
function addRow(btn) {
  const table = btn.previousElementSibling.previousElementSibling;
  const tpl = btn.previousElementSibling;
  const i = +table.dataset.next; table.dataset.next = i + 1;
  table.tBodies[0].insertAdjacentHTML('beforeend', tpl.innerHTML.replaceAll('__i__', 'n' + i));
}
</script>
</body>
</html>
<?php endif; ?>