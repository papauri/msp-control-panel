<?php
// Every sales screen body inside the panel (SALES_MERGE_PLAN.md S7). Pure: no database, no network, never the real sales/data or any
// real .env, never app/bootstrap.php (it loads the LIVE panel .env). Each screen is one GET run in its own child PHP process that
// requires the real sales/index.php in panel mode (PM_PANEL, the bridge admin, an empty env file, empty temp folders), with plain
// stand-ins for the four panel shell functions (the shell itself is sales_shell_test.php). The child runs with the sending, process
// and network functions disabled, and fails on ANY PHP warning, notice or deprecation.
//   php scripts/tests/sales_render_test.php
// (--probe / --list / --child ... are the child modes this suite starts itself.)

require __DIR__ . '/_harness.php';
$root = dirname(__DIR__, 2);

/** Points the sales code at the temp folders (the same guard as sales_auth_test.php). */
function sr_env(string $tmp): void
{
    putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
    putenv('PM_DATA_DIR=' . $tmp . '/data');
    putenv('PM_OUT_DIR=' . $tmp . '/out');
    putenv('PM_TEST=1');
}

// ============================== child modes ==============================
if (($argv[1] ?? '') === '--probe') { // the guard: nothing else runs unless PM_DATA is the temp folder
    $tmp = (string)$argv[2];
    sr_env($tmp);
    require $root . '/sales/lib/store.php';
    echo PM_DATA === $tmp . '/data' && PM_OUT === $tmp . '/out' ? 'GUARD-OK' : 'GUARD-BAD';
    exit(0);
}

if (($argv[1] ?? '') === '--list') { // the screens to open: every page of the department registry, plus the ones it does not list
    $tmp = (string)$argv[2];
    sr_env($tmp);
    define('PM_PANEL', true);
    $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 5, 'email' => 'owner@example.com'];
    $_SESSION = ['admin_id' => 5];
    require $root . '/sales/lib/store.php';
    $out = [];
    foreach (pm_ui_nav() as $d) {
        foreach ($d['groups'] as $items) {
            foreach (array_keys($items) as $href) {
                parse_str((string)parse_url($href, PHP_URL_QUERY), $q);
                if (!in_array((string)($q['tab'] ?? ''), ['proposal', 'history', 'template'], true)) {
                    $out[] = ltrim($href, '?');
                }
            }
        }
    }
    echo json_encode(array_values(array_unique($out)));
    exit(0);
}

if (($argv[1] ?? '') === '--child') {
    $tmp = (string)$argv[2];
    $query = (string)$argv[3];
    sr_env($tmp);
    define('PM_PANEL', true);
    $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 5, 'email' => 'owner@example.com'];
    // a real (file) session in the temp folder: index.php releases and resumes the session around the due-post step (session_write_close / session_start),
    // and a resume with no session store would empty $_SESSION; in the panel the session always exists
    mkdir($tmp . '/sess', 0700, true);
    ini_set('session.save_path', $tmp . '/sess');
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    session_id('salesrender' . substr(md5($query), 0, 8));
    session_start();
    $_SESSION = ['admin_id' => 5, 'fp' => 'f'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/sales.php';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    parse_str($query, $_GET);
    $_POST = [];
    $errors = [];
    error_reporting(E_ALL);
    set_error_handler(function (int $no, string $msg, string $file, int $line) use (&$errors): bool {
        if (!(error_reporting() & $no)) { // an @-silenced call is the code's own choice
            return true;
        }
        $errors[] = $msg . ' (' . basename($file) . ':' . $line . ')';
        return true;
    });
    // The name lookups are switched off like the rest, but a screen may ask (the e-mail health card does, today, on page load: SALES_MERGE_PLAN.md
    // LATER list). They answer "no" here and are counted, so the answer is visible and no real lookup ever runs.
    function checkdnsrr(string $host, string $type = 'MX'): bool { $GLOBALS['sr_dns'][] = 'checkdnsrr ' . $host; return false; }
    function dns_get_record(string $host, int $type = 0): array { $GLOBALS['sr_dns'][] = 'dns_get_record ' . $host; return []; }
    function gethostbyname(string $host): string { $GLOBALS['sr_dns'][] = 'gethostbyname ' . $host; return $host; }
    function gethostbynamel(string $host): array|false { $GLOBALS['sr_dns'][] = 'gethostbynamel ' . $host; return false; }
    // the panel's form token (pure) and plain stand-ins for the panel shell functions
    require $root . '/app/csrf.php';
    function view_head(string $title, bool $nav = true): void { echo '[[HEAD:' . $title . ']]'; }
    function view_page_head(string $titleHtml, string $descHtml = '', string $actionsHtml = '', string $eyebrowHtml = '', string $metaHtml = ''): string { return '<h1>' . $titleHtml . '</h1>' . $actionsHtml; }
    function view_flash(): void {}
    function view_foot(): void { echo '[[FOOT]]'; }
    $exited = true;
    register_shutdown_function(function () use (&$errors, $tmp) {
        $out = ob_get_level() ? ob_get_clean() : '';
        $fatal = error_get_last();
        echo '@@' . json_encode(['html' => $out, 'errors' => $errors, 'data' => defined('PM_DATA') ? PM_DATA : null, 'out' => defined('PM_OUT') ? PM_OUT : null,
            'dns' => $GLOBALS['sr_dns'] ?? [], 'code' => http_response_code(), 'fatal' => $fatal && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $fatal['message'] . ' (' . basename($fatal['file']) . ':' . $fatal['line'] . ')' : '']);
    });
    ob_start();
    require $root . '/sales/index.php';
    exit(0);
}

// ============================== parent ==============================
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sales_render_' . getmypid() . '_' . bin2hex(random_bytes(3));
$tmp = str_replace('\\', '/', $tmp);
foreach ([$tmp, $tmp . '/data', $tmp . '/out'] as $dir) {
    mkdir($dir, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
register_shutdown_function(function () use ($tmp) {
    foreach (['/data', '/out', '/sess', ''] as $sub) {
        foreach (glob($tmp . $sub . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($tmp . $sub);
    }
});

// The sending, process and network functions are switched off in every child (a page that calls one fails the test). curl_init is not on the
// list: the sales code runs every request through pm_curl_exec(), which does nothing while dormant, so a handle is built and never used.
$off = 'exec,popen,proc_open,shell_exec,passthru,system,mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,checkdnsrr,dns_get_record,gethostbyname,gethostbynamel,imap_open';
function sr_run(string $root, string $off, array $args): string
{
    $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d disable_functions=' . escapeshellarg($off) . ' ' . escapeshellarg($root . '/scripts/tests/sales_render_test.php');
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    return (string)shell_exec($cmd . ' 2>&1');
}

$probe = sr_run($root, $off, ['--probe', $tmp]);
if (trim($probe) !== 'GUARD-OK') {
    echo "STOP: PM_DATA / PM_OUT is not the temp folder: $probe\n";
    exit(1);
}
t_ok('the guard: PM_DATA and PM_OUT are the temp folders', true);

$list = json_decode(sr_run($root, $off, ['--list', $tmp]), true);
t_ok('the department registry lists the pages to open', is_array($list) && count($list) > 25);
$list = (array)$list;
t_ok('the proposal, history and template pages are not in the list (billing)', count(preg_grep('/tab=(proposal|history|template)(&|$)/', $list)) === 0);
$dnsPages = [];
$cases = array_merge($list, ['tab=guide', 'tab=business', 'tab=home&brand=travel', 'tab=agents&brand=travel', 'tab=mailbox&brand=travel', 'tab=social&brand=travel', 'tab=settings&brand=travel', 'tab=agents&status=all&q=none', 'tab=agents&p=2']);
$cases = array_values(array_unique($cases));

foreach ($cases as $query) {
    $raw = sr_run($root, $off, ['--child', $tmp, $query]);
    $pos = strrpos($raw, '@@');
    $r = $pos === false ? null : json_decode(substr($raw, $pos + 2), true);
    if (!is_array($r)) {
        t_ok("[$query] the page ran and reported (got: " . substr($raw, 0, 300) . ')', false);
        continue;
    }
    $html = (string)$r['html'];
    if ($r['dns']) {
        $dnsPages[$query] = $r['dns'];
    }
    t_eq("[$query] PM_DATA is the temp folder", $tmp . '/data', $r['data']);
    t_eq("[$query] no PHP warning, notice or deprecation", [], $r['errors']);
    t_eq("[$query] no fatal error", '', $r['fatal']);
    t_ok("[$query] the panel shell is used (view_head first, view_foot last)", str_starts_with($html, '[[HEAD:') && str_ends_with($html, '[[FOOT]]'));
    t_ok("[$query] one sales area", substr_count($html, '<div class="sales-app">') === 1);
    t_ok("[$query] one stylesheet: the scoped assets/sales/sales.css, never the panel's or the unscoped sales one",
        substr_count($html, 'href="assets/sales/sales.css?v=') === 1 && !str_contains($html, 'assets/app.css') && !str_contains($html, 'assets/sales/app.css'));
    t_ok("[$query] no doctype, html, head or body tag (view_head owns them)", !preg_match('/<!doctype|<html|<head[ >]|<body/i', $html));
    t_ok("[$query] no link to index.php (the panel dashboard)", !preg_match('/index\.php/', $html));
    t_ok("[$query] no sales topbar or app rail", !preg_match('/class="(topbar|apprail)\b/', $html));
    t_ok("[$query] the Working overlay is outside <main> (app.js holds it from start; a soft swap would orphan it)", str_contains($html, '</div></main><div class="sales-app sales-app-busy"><div id="busy"') && substr_count($html, 'id="busy"') === 1);
    t_ok("[$query] the sales scripts load after the sales area", strpos($html, 'assets/sales/app.js') > strpos($html, '</div></main>'));
}

// Known, listed so it cannot grow unseen (SALES_MERGE_PLAN.md REVIEW NOTES, LATER): the e-mail health card asks DNS on page load, even while dormant.
// A read-only name lookup, nothing is sent. When it is guarded by pm_live() this list becomes empty and this line is changed to [].
$dnsKeys = array_keys($dnsPages);
sort($dnsKeys);
t_eq('the only pages that ask DNS while dormant', ['tab=agents', 'tab=agents&brand=travel', 'tab=agents&p=2', 'tab=agents&status=all&q=none', 'tab=settings&section=email'], $dnsKeys);

t_done('sales_render_test');
