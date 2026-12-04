<?php
// The sales sign-in bridge (SALES_MERGE_PLAN.md S4, spec-check blockers B1 and B2). Pure: no database, no network, never the
// real sales/data or any real .env, never app/bootstrap.php (it loads the LIVE panel .env). Only app/csrf.php is loaded
// from the panel (pure). Every case that must stop the page (exit) runs in a child PHP process so the 403 can be seen.
//   php scripts/tests/sales_auth_test.php
// (--child <case> <tmp> is the child mode this suite starts itself.)

$root = dirname(__DIR__, 2);

/** Points the sales code at the temp folders, loads it, and stops unless PM_DATA is the temp folder. */
function sa_boot(string $root, string $tmp, string $envFile): void
{
    putenv('PM_ENV_FILE=' . $envFile);
    putenv('PM_DATA_DIR=' . $tmp . '/data');
    putenv('PM_OUT_DIR=' . $tmp . '/out');
    putenv('PM_TEST=1');
    require $root . '/sales/lib/store.php';
    if (PM_DATA !== $tmp . '/data' || PM_OUT !== $tmp . '/out') { // the guard: nothing else runs on any other folder
        echo "STOP: PM_DATA is not the temp folder\n";
        exit(1);
    }
    require_once $root . '/app/csrf.php';
    require_once $root . '/sales/lib/auth.php';
}

// ============================== child mode ==============================
if (($argv[1] ?? '') === '--child') {
    $case = (string)$argv[2];
    $tmp = (string)$argv[3];
    sa_boot($root, $tmp, str_starts_with($case, 's_acct') ? $tmp . '/accounts.env' : $tmp . '/empty.env');
    ini_set('session.save_path', $tmp . '/sess');
    register_shutdown_function(function () {
        echo "\n@@" . json_encode(['code' => http_response_code(), 'session' => $_SESSION ?? null, 'status' => session_status(), 'fatal' => (error_get_last()['type'] ?? 0) === E_ERROR ? error_get_last()['message'] : '']);
    });
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = $case === 's_local' ? '127.0.0.1' : '203.0.113.9';
    $_GET = $_POST = [];
    $panelFlash = [['ok', 'Panel saved'], ['err', 'Panel other']];
    $admin = ['id' => 5, 'email' => 'owner@example.com'];
    if (str_starts_with($case, 'p_')) {
        define('PM_PANEL', true);
        $_SESSION = ['admin_id' => 5, 'fp' => 'f', 'flash' => $panelFlash];
    }
    switch ($case) {
        case 'p_noadmin':
            break;
        case 'p_mismatch':
            $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 6, 'email' => 'other@example.com'];
            break;
        case 'p_noid':
            $GLOBALS['PM_PANEL_ADMIN'] = $admin;
            unset($_SESSION['admin_id']);
            break;
        case 'p_strid':
            $GLOBALS['PM_PANEL_ADMIN'] = $admin;
            $_SESSION['admin_id'] = '5';
            break;
        case 'p_zero':
            $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 0, 'email' => 'x@example.com'];
            $_SESSION['admin_id'] = 0;
            break;
        case 'p_noemail':
            $GLOBALS['PM_PANEL_ADMIN'] = ['id' => 5, 'email' => ''];
            break;
        case 'p_notarray':
            $GLOBALS['PM_PANEL_ADMIN'] = true;
            break;
        case 'p_match':
        case 'p_logout':
        case 'p_post_login':
        case 'p_redirect':
            $GLOBALS['PM_PANEL_ADMIN'] = $admin;
            break;
    }
    if ($case === 'p_logout') {
        $_GET['logout'] = '1';
    }
    if ($case === 'p_post_login') { // a sales sign-in form posted at the panel: ignored, the session is not touched
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['login_user' => 'someone', 'login_password' => 'anything'];
    }
    if ($case === 'p_user_noadmin') {
        $u = pm_user();
        echo 'RETURNED:' . json_encode($u);
        exit(0);
    }
    if ($case === 'p_authpage') {
        $GLOBALS['PM_PANEL_ADMIN'] = $admin;
        pm_auth_page();
    }
    if ($case === 'p_session' || $case === 's_session') {
        if ($case === 'p_session') {
            $_SESSION = null;
            unset($_SESSION);
        }
        pm_session_open();
        echo 'STATUS:' . session_status();
        exit(0);
    }
    if ($case === 'p_redirect') { // the real pm_redirect() from sales/index.php, lifted out by its tokens (ui.php's mover is already loaded; stubbed only if not)
        if (!function_exists('pm_ui_moved')) {
            function pm_ui_moved(string $t): string { return $t; }
        }
        $t = token_get_all((string)file_get_contents($root . '/sales/index.php'));
        $src = '';
        $on = false;
        $depth = 0;
        foreach ($t as $i => $tok) {
            if (!$on && is_array($tok) && $tok[0] === T_FUNCTION && is_array($t[$i + 2] ?? null) && $t[$i + 2][1] === 'pm_redirect') {
                $on = true;
            }
            if ($on) {
                $src .= is_array($tok) ? $tok[1] : $tok;
                if ($tok === '{') {
                    $depth++;
                } elseif ($tok === '}' && --$depth === 0) {
                    break;
                }
            }
        }
        require_once $root . '/sales/panel/routes.php'; // pm_redirect builds its Location with pm_route_location (S6)
        eval($src);
        pm_auth_gate();
        pm_redirect('home', 'Saved the lead');
    }
    pm_auth_gate();
    echo 'PASSED';
    if ($case === 's_local') {
        echo 'USER:' . json_encode(pm_user());
    }
    exit(0);
}

// ============================== parent ==============================
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$tmp = $norm(sys_get_temp_dir()) . '/pm_sales_auth_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out', '/sess'] as $d) {
    mkdir($tmp . $d, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
$acctLine = 'USER_bob=admin|on|*|Bob|not-a-real-hash'; // allow-secret (a fake test value)
file_put_contents($tmp . '/accounts.env', "# test accounts\n" . $acctLine . "\n");
$realData = is_dir($root . '/sales/data');
$realEnv = is_file($root . '/sales/.env');

define('PM_PANEL', true);
sa_boot($root, $tmp, $tmp . '/empty.env');
require __DIR__ . '/_harness.php';

/** Runs one child case: [exit code, text before the marker, shutdown info]. */
function sa_child(string $case): array
{
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $tmp = $GLOBALS['tmp'];
    $env = $base + ['PM_TEST' => '1', 'PM_ENV_FILE' => $tmp . '/empty.env', 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out'];
    $p = proc_open([PHP_BINARY, __FILE__, '--child', $case, $tmp], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    $at = strrpos($out, "\n@@");
    $info = $at === false ? null : json_decode(substr($out, $at + 3), true);
    if ($err !== '') {
        echo "($case stderr: " . trim($err) . ")\n";
    }
    return [$code, $at === false ? $out : substr($out, 0, $at), $info];
}

$panelFlash = [['ok', 'Panel saved'], ['err', 'Panel other']];

// --- B1: the gate fails CLOSED in panel mode
foreach (['p_noadmin' => 'no PM_PANEL_ADMIN', 'p_mismatch' => 'admin id is not the session admin_id', 'p_noid' => 'no admin_id in the session',
    'p_strid' => 'admin_id is not an int', 'p_zero' => 'id 0', 'p_noemail' => 'no email', 'p_notarray' => 'PM_PANEL_ADMIN not an array'] as $case => $why) {
    [$code, $out, $info] = sa_child($case);
    t_eq("panel gate, $why: 403", 403, $info['code'] ?? null);
    t_ok("panel gate, $why: the page stopped (nothing after the gate ran)", !str_contains($out, 'PASSED'));
    t_ok("panel gate, $why: no sales sign-in page", !str_contains($out, 'login_password'));
}
[$code, $out, $info] = sa_child('p_match');
t_eq('panel gate, matching admin: passes', 'PASSED', trim($out));
t_eq('panel gate, matching admin: no error code', false, $info['code'] ?? null);
t_eq('panel gate, matching admin: session untouched (panel flash list kept)', ['admin_id' => 5, 'fp' => 'f', 'flash' => $panelFlash], $info['session'] ?? null);
[$code, $out, $info] = sa_child('p_post_login');
t_eq('panel gate: a posted sales sign-in is ignored', 'PASSED', trim($out));
t_eq('panel gate: a posted sales sign-in leaves the session as it was', ['admin_id' => 5, 'fp' => 'f', 'flash' => $panelFlash], $info['session'] ?? null);

[$code, $out, $info] = sa_child('p_user_noadmin');
t_ok('pm_user() with no panel admin: never returns (no null)', !str_contains($out, 'RETURNED'));
t_eq('pm_user() with no panel admin: 403', 403, $info['code'] ?? null);
[$code, $out, $info] = sa_child('p_authpage');
t_eq('the sales sign-in page cannot be reached in the panel: 403', 403, $info['code'] ?? null);
t_ok('the sales sign-in page cannot be reached in the panel: no form', !str_contains($out, 'login_password') && !str_contains($out, '<form'));

// --- sign out in the panel: the panel's POST logout.php with its token, never a GET session wipe
[$code, $out, $info] = sa_child('p_logout');
t_ok('?logout=1: a POST form to the panel logout.php', (bool)preg_match('/<form method="post" action="logout\.php"/', $out));
t_ok('?logout=1: the form carries the csrf token', (bool)preg_match('/name="csrf" value="[0-9a-f]{64}"/', $out));
t_eq('?logout=1: the panel session is not wiped', 5, $info['session']['admin_id'] ?? null);
t_eq('?logout=1: the panel flash list is kept', $panelFlash, $info['session']['flash'] ?? null);
t_ok('?logout=1: the token in the form is the session token', isset($info['session']['csrf']) && str_contains($out, 'value="' . $info['session']['csrf'] . '"'));
t_ok('?logout=1: nothing after the gate ran', !str_contains($out, 'PASSED'));

// --- no sales session in the panel
[$code, $out] = sa_child('p_session');
t_eq('panel mode: pm_session_open() starts no session', 'STATUS:' . PHP_SESSION_NONE, trim($out));
[$code, $out] = sa_child('s_session');
t_eq('standalone: pm_session_open() still starts the sales session', 'STATUS:' . PHP_SESSION_ACTIVE, trim($out));
$idx = (string)file_get_contents($root . '/sales/index.php');
$head = implode("\n", array_slice(explode("\n", $idx), 0, 40));
t_ok('sales/index.php top: no session_set_cookie_params / session_start of its own', !str_contains($head, 'session_set_cookie_params(') && !str_contains($head, 'session_start('));
t_ok('sales/index.php top: pm_session_open() then pm_auth_gate() then pm_csrf()', preg_match('/pm_session_open\(\);.*pm_auth_gate\(\);.*\$csrf = pm_csrf\(\);/s', $head) === 1);
t_eq('sales/index.php: session_set_cookie_params is nowhere', 0, substr_count($idx, 'session_set_cookie_params('));
t_eq('sales/index.php: the only session_start is the resume after session_write_close', 1, substr_count($idx, 'session_start('));
t_ok('sales/index.php: that resume follows a session_write_close in the same block', (bool)preg_match('/session_write_close\(\);\s*try \{[^}]*\}\s*catch \(Throwable\) \{\s*\}\s*@session_start\(\);/', $idx));

// --- the sales flash is pm_flash; the panel's flash list is never touched
[$code, $out, $info] = sa_child('p_redirect');
t_eq('pm_redirect writes the sales flash to pm_flash', ['ok', 'Saved the lead'], $info['session']['pm_flash'] ?? null);
t_eq('pm_redirect leaves the panel flash list as it was', $panelFlash, $info['session']['flash'] ?? null);
t_eq('pm_redirect runs to its end with no fatal error', '', $info['fatal'] ?? 'no dump');
$flashUses = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/sales', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $norm($f->getPathname());
    if (str_contains($p, '/sales/vendor/') || !preg_match('/\.(php|js)$/', $p)) {
        continue;
    }
    if (preg_match_all('/_SESSION\s*\[\s*[\'"]flash[\'"]\s*\]/', (string)file_get_contents($p), $m)) {
        $flashUses[] = substr($p, strlen($norm($root)) + 1);
    }
}
t_eq("no sales file uses \$_SESSION['flash']", [], $flashUses);
t_ok("index.php reads and clears pm_flash", str_contains($idx, "\$flash = \$_SESSION['pm_flash'] ?? null;") && str_contains($idx, "unset(\$_SESSION['pm_flash']);"));
t_ok("sx_teamaudit.php reads pm_flash", str_contains((string)file_get_contents($root . '/sales/lib/sx_teamaudit.php'), "\$flash = \$_SESSION['pm_flash'] ?? null;"));

// ============ in-process, panel mode (PM_PANEL is defined in this process) with a matching admin
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_GET = $_POST = [];
$_SESSION = ['admin_id' => 7, 'flash' => $panelFlash];
$GLOBALS['PM_PANEL_ADMIN'] = ['id' => 7, 'email' => 'admin@example.com'];
t_ok('panel mode is on', pm_bridge_on());
pm_auth_gate();
t_ok('in-process gate passed (matching admin)', true);

// --- B2: every key callers read
$u = pm_user();
t_ok('pm_user() is never null in panel mode', is_array($u));
t_eq('pm_user() has every B2 key with the panel values',
    ['username' => 'admin@example.com', 'name' => 'admin@example.com', 'role' => 'admin', 'on' => true, 'brands' => ['*'], 'hash' => ''], $u);
t_ok('pm_user_is_admin() is true', pm_user_is_admin());
t_eq('pm_user_brands() is every business', pm_brand_ids(), pm_user_brands());
t_ok('there are businesses to check', count(pm_brand_ids()) >= 2);
foreach (pm_brand_ids() as $b) {
    t_ok("pm_user_can_brand($b)", pm_user_can_brand($b));
    $_GET = ['brand' => $b];
    t_eq("pm_auth_brand_gate allows $b", $b, pm_auth_brand_gate($b));
}
$_GET = [];
$av = pm_auth_avatar();
t_ok('the account menu signs out by the panel POST form', str_contains($av, 'action="logout.php"') && str_contains($av, 'name="csrf"') && !str_contains($av, 'logout=1'));

// --- csrf: the panel's token under the shared key
$c = pm_csrf();
t_eq('pm_csrf() is the panel csrf_token()', csrf_token(), $c);
t_eq('pm_csrf() is $_SESSION[csrf]', $_SESSION['csrf'], $c);
t_eq('the panel token length (64 hex)', 64, strlen($c));

// --- refusals: nothing is written to any env file
putenv('PM_ENV_FILE=' . $tmp . '/accounts.env');
$before = (string)file_get_contents($tmp . '/accounts.env');
$threw = false;
try {
    pm_user_write('eve', ['role' => 'admin', 'on' => true, 'brands' => ['*'], 'name' => 'Eve', 'hash' => 'x']);
} catch (RuntimeException $e) {
    $threw = true;
}
t_ok('pm_user_write refuses in panel mode', $threw);
$threw = false;
try {
    pm_user_write('bob', null);
} catch (RuntimeException $e) {
    $threw = true;
}
t_ok('pm_user_write refuses a delete in panel mode', $threw);
foreach (['add' => ['username' => 'eve', 'password' => 'long-enough-1', 'role' => 'admin'], 'toggle' => ['username' => 'bob'], 'delete' => ['username' => 'bob'], // allow-secret (fake test values)
    'password' => ['username' => 'bob', 'password' => 'long-enough-2'], 'brands' => ['username' => 'bob', 'brands' => ['travel']]] as $do => $in) { // allow-secret (fake test values)
    $r = pm_auth_action(['do' => $do] + $in);
    t_eq("pm_auth_action($do) refused", false, $r[1] ?? null);
    t_ok("pm_auth_action($do) says where accounts live", str_contains((string)($r[0] ?? ''), 'control panel'));
}
t_eq('the accounts file is byte for byte the same', $before, (string)file_get_contents($tmp . '/accounts.env'));
t_ok('no .env.bak was written', !is_file($tmp . '/accounts.env.bak'));
t_eq('the empty env file is still empty', '', (string)file_get_contents($tmp . '/empty.env'));
putenv('PM_ENV_FILE=' . $tmp . '/empty.env');

t_eq('the panel session keeps admin_id', 7, $_SESSION['admin_id'] ?? null);
t_eq('the panel flash list is unchanged after every call', $panelFlash, $_SESSION['flash'] ?? null);
t_ok('no pm_flash was set by the bridge', !isset($_SESSION['pm_flash']));

// ============ standalone (no PM_PANEL): the sales app gates as before
[$code, $out, $info] = sa_child('s_remote');
t_eq('standalone, no accounts, remote: 403', 403, $info['code'] ?? null);
t_ok('standalone, no accounts, remote: stopped', !str_contains($out, 'PASSED'));
[$code, $out] = sa_child('s_local');
t_ok('standalone, no accounts, this computer: open (as before)', str_starts_with(trim($out), 'PASSED'));
t_ok('standalone, no accounts: pm_user() is null (as before)', str_contains($out, 'USER:null'));
[$code, $out, $info] = sa_child('s_acct_remote');
t_ok('standalone with an account, signed out: the sales sign-in page', str_contains($out, 'name="login_password"') && !str_contains($out, 'PASSED'));
t_ok('standalone sign-in page: no panel logout form', !str_contains($out, 'logout.php'));

// ============ S11: Sales settings in the panel. The real front controller in panel mode (scripts/tests/sales_page_child.php), sending,
// process and network functions disabled. Saves land only in the temp folders / temp env files; the panel .env and the real sales/ are untouched.
$off = 'exec,popen,proc_open,shell_exec,passthru,system,mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,checkdnsrr,dns_get_record,gethostbyname,gethostbynamel,imap_open';
$page = function (string $envFile, string $method, string $query, array $post = []) use ($tmp, $off): array {
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $env = $base + ['PM_ENV_FILE' => $envFile, 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out', 'PM_TEST' => '1'];
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'disable_functions=' . $off, __DIR__ . '/sales_page_child.php', $tmp, $envFile, $method, $query, json_encode($post)],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    if ($method === 'PROBE') {
        return ['probe' => trim($out)];
    }
    $at = strrpos($out, '@@');
    $j = $at === false ? null : json_decode(substr($out, $at + 2), true);
    return is_array($j) ? $j : ['html' => '', 'session' => null, 'errors' => ['no report: ' . substr($out, 0, 300)], 'fatal' => '', 'data' => ''];
};
if ($page($tmp . '/empty.env', 'PROBE', '')['probe'] !== 'GUARD-OK') { // the page child's guard, before any page runs
    echo "STOP: the page child's PM_DATA / PM_OUT is not the temp folder\n";
    exit(1);
}
/** Files under $dir with their hashes ($skip: path prefixes left out). */
$tree = function (string $dir, array $skip = []) use ($norm): array {
    $o = [];
    if (!is_dir($dir)) {
        return $o;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($norm($f->getPathname()), strlen($norm($dir)) + 1);
        foreach ($skip as $s) {
            if (str_starts_with($rel, $s)) {
                continue 2;
            }
        }
        $o[$rel] = sha1_file($f->getPathname());
    }
    ksort($o);
    return $o;
};
$panelEnv = $root . '/.env';
$panelEnvHash = is_file($panelEnv) ? sha1_file($panelEnv) : 'none'; // compared, never printed
$salesTree = $tree($root . '/sales', ['vendor/']);
$salesEnvBak = is_file($root . '/sales/.env.bak');
$page($tmp . '/empty.env', 'GET', 'tab=home'); // the first request seeds the default files: the snapshots start after it

// the five Operations sections and "Add a business"
foreach (['business' => 'Business details', 'email' => 'Email', 'connections' => 'Connections', 'health' => 'Health and backups', 'team' => 'Team and currencies'] as $sec => $title) {
    $r = $page($tmp . '/empty.env', 'GET', 'tab=settings&section=' . $sec);
    t_eq("[settings $sec] PM_DATA is the temp folder", $tmp . '/data', $r['data']);
    t_eq("[settings $sec] no PHP warning, notice or fatal", [[], ''], [$r['errors'], $r['fatal']]);
    t_ok("[settings $sec] shows $title", str_contains((string)$r['html'], pm_h($title)));
}
$r = $page($tmp . '/empty.env', 'GET', 'tab=settings');
t_ok('Sales settings links every section', count(array_filter(['business', 'email', 'connections', 'health', 'team'], fn($s) => str_contains((string)$r['html'], 'tab=settings&amp;section=' . $s))) === 5);
t_ok('Sales settings has "Add a business"', str_contains((string)$r['html'], 'href="?tab=business&amp;new=1"') && str_contains((string)$r['html'], 'Add a business'));
$r = $page($tmp . '/empty.env', 'GET', 'tab=business&new=1');
t_eq('[Add a business] no PHP warning, notice or fatal', [[], ''], [$r['errors'], $r['fatal']]);

// the Team account editor is hidden; the rest of the Team and currencies page stays
$r = $page($tmp . '/accounts.env', 'GET', 'tab=settings&section=team');
$html = (string)$r['html'];
t_eq('[team] no PHP warning, notice or fatal', [[], ''], [$r['errors'], $r['fatal']]);
t_ok('[team] no account form (action=access) in the panel', !str_contains($html, 'name="action" value="access"'));
t_ok('[team] no "Add a person", password or account list', !str_contains($html, 'Add a person') && !str_contains($html, 'name="password"') && !str_contains($html, 'acc-list') && !str_contains($html, '@bob'));
t_ok('[team] points at the panel Users page', str_contains($html, '<a href="users.php">Users</a>'));
t_ok('[team] the marketing team, agent names and currencies form stays', str_contains($html, 'name="_sec" value="team"') && str_contains($html, '<h2>Currencies</h2>') && str_contains($html, 'name="s[team]"'));

// every Team account action through the front controller: refused, the accounts file byte for byte the same
$acctBefore = (string)file_get_contents($tmp . '/accounts.env');
$dataBefore = $tree($tmp . '/data', ['audit/']);
foreach (['add' => ['username' => 'eve', 'password' => 'long-enough-1', 'role' => 'admin'], 'toggle' => ['username' => 'bob'], 'delete' => ['username' => 'bob'], // allow-secret (fake test values)
    'password' => ['username' => 'bob', 'password' => 'long-enough-2'], 'brands' => ['username' => 'bob', 'brands' => ['travel']]] as $do => $in) { // allow-secret (fake test values)
    $r = $page($tmp . '/accounts.env', 'POST', 'tab=settings&section=team', ['action' => 'access', 'do' => $do] + $in);
    t_eq("POST access $do: refused (err)", 'err', $r['session']['pm_flash'][0] ?? null);
    t_ok("POST access $do: says accounts live in the control panel", str_contains((string)($r['session']['pm_flash'][1] ?? ''), 'control panel'));
    t_eq("POST access $do: no PHP warning, notice or fatal", [[], ''], [$r['errors'], $r['fatal']]);
}
t_ok('the accounts file is byte for byte the same after the POSTs', $acctBefore === (string)file_get_contents($tmp . '/accounts.env'));
t_ok('no accounts .env.bak was written', !is_file($tmp . '/accounts.env.bak'));
t_eq('no data file changed by the refused account POSTs', $dataBefore, $tree($tmp . '/data', ['audit/']));

// Email, Team and currencies, Connections: each save writes only its own file under the temp data folder
$saves = [
    'email' => [['action' => 'settings', '_sec' => 'email', 's' => ['smtp' => ['host' => 'smtp.example.test', 'username' => 'sales@example.test', 'from_email' => 'sales@example.test', 'from_name' => 'Sales', 'port' => '587', 'encryption' => 'tls']]], 'smtp.example.test', 'settings.json'],
    'team' => [['action' => 'settings', '_sec' => 'team', 's' => ['team' => "Ann\nBob", 'currency' => 'MWK', 'currencies' => [['code' => 'MWK', 'name' => 'Kwacha', 'mpu' => '1', 'round' => '1'], ['code' => 'USD', 'name' => 'Dollar', 'mpu' => '1750', 'round' => '1']]]], '"Ann"', 'settings.json'],
    'connections' => [['action' => 'social_accounts', '_sec' => 'links', 'url' => ['facebook' => 'facebook.com/example-test']], 'facebook.com/example-test', null],
];
foreach ($saves as $what => [$post, $needle, $file]) {
    $b = $tree($tmp . '/data', ['audit/']);
    $r = $page($tmp . '/empty.env', 'POST', 'tab=settings', $post);
    $a = $tree($tmp . '/data', ['audit/']);
    $changed = array_keys(array_diff_assoc($a, $b) + array_diff_key($b, $a));
    t_eq("POST $what save: no PHP warning, notice or fatal", [[], ''], [$r['errors'], $r['fatal']]);
    t_eq("POST $what save: saved", 'ok', $r['session']['pm_flash'][0] ?? null);
    t_eq("POST $what save: one file changed", 1, count($changed));
    t_ok("POST $what save: it holds the new value", $changed !== [] && str_contains((string)file_get_contents($tmp . '/data/' . $changed[0]), $needle));
    if ($file !== null) {
        t_eq("POST $what save: the file is $file", [$file], $changed);
    }
}
t_eq('the empty env file is still empty after the saves', '', (string)file_get_contents($tmp . '/empty.env'));

// a Connections key written to the env (pm_env_set): the sales env file named by PM_ENV_FILE, with its .bak beside it
file_put_contents($tmp . '/conn.env', "# connections\n");
$r = $page($tmp . '/conn.env', 'POST', 'tab=social&view=ads', ['action' => 'fbg', 'do' => 'ads_account', 'acct' => 'act_12345', 'view' => 'ads']);
t_eq('POST ad account: no PHP warning, notice or fatal', [[], ''], [$r['errors'], $r['fatal']]);
t_eq('POST ad account: saved', ['ok', 'Ad account connected.'], $r['session']['pm_flash'] ?? null);
t_eq('pm_env_set wrote the temp env file (PM_ENV_FILE)', "# connections\nFB_AD_ACCOUNT_ID=12345\n", (string)file_get_contents($tmp . '/conn.env'));
t_eq('pm_env_set kept its backup beside that file', "# connections\n", (string)@file_get_contents($tmp . '/conn.env.bak'));

// nothing outside the temp folders: the panel .env, the real sales/ folder, its .env and .env.bak
t_ok('the panel .env is byte for byte the same (hash compared, never printed)', $panelEnvHash === (is_file($panelEnv) ? sha1_file($panelEnv) : 'none'));
t_ok('the real sales/ folder is unchanged (every file outside vendor/)', $salesTree === $tree($root . '/sales', ['vendor/']));
t_ok('no real sales/.env.bak was written', is_file($root . '/sales/.env.bak') === $salesEnvBak);

t_ok('the real sales/data was not created', is_dir($root . '/sales/data') === $realData);
t_ok('no real sales/.env was created', is_file($root . '/sales/.env') === $realEnv);

$rm = function (string $d) use (&$rm, $tmp): void {
    if (!str_starts_with($d, $tmp)) {
        return;
    }
    foreach (array_diff((array)scandir($d), ['.', '..']) as $e) {
        is_dir("$d/$e") ? $rm("$d/$e") : @unlink("$d/$e");
    }
    @rmdir($d);
};
$rm($tmp);

t_done('sales_auth_test');
