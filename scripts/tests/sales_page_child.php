<?php
// Child runner (not a suite): one GET or POST through the real sales/index.php in panel mode, on temp folders only. Started by
// sales_route_test.php (S10) and sales_auth_test.php (S11) with the sending, process and network functions disabled (the
// sales_render_test.php pattern). Never app/bootstrap.php (it loads the LIVE panel .env): the four panel shell functions are
// plain stand-ins and only the pure app/csrf.php is loaded.
//   php -d disable_functions=... sales_page_child.php <tmp> <env file> <GET|POST> <query> <post json>
// Prints "@@" + JSON: html, session, errors, fatal, data. With PROBE as the method it prints GUARD-OK when PM_DATA / PM_OUT are the
// temp folders: the caller runs that first and stops otherwise.

$root = dirname(__DIR__, 2);
[, $tmp, $envFile, $method, $query, $postJson] = array_pad($argv, 6, '');
// The guard, before anything else runs: a temp folder (with data/ and out/) under the system temp folder, an env file inside it,
// and the sending, process and network functions disabled by the caller. Otherwise exit 1.
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$sysTmp = $norm(sys_get_temp_dir());
if ($tmp === '' || str_contains($tmp, '..') || !str_starts_with($norm($tmp), $sysTmp . '/') || !is_dir($tmp . '/data') || !is_dir($tmp . '/out')
    || !is_file($envFile) || !str_starts_with($norm($envFile), $norm($tmp) . '/')) {
    echo "STOP: not a temp folder with data/, out/ and an env file inside it\n";
    exit(1);
}
if (function_exists('mail') || function_exists('curl_exec') || function_exists('proc_open') || function_exists('checkdnsrr')) { // the caller must disable them
    echo "STOP: the sending, process and network functions are not disabled\n";
    exit(1);
}
putenv('PM_ENV_FILE=' . $envFile);
putenv('PM_DATA_DIR=' . $tmp . '/data');
putenv('PM_OUT_DIR=' . $tmp . '/out');
putenv('PM_TEST=1');
define('PM_PANEL', true);
$GLOBALS['PM_PANEL_ADMIN'] = ['id' => 5, 'email' => 'owner@example.com'];
if ($method === 'PROBE') { // the guard: the caller runs no page unless PM_DATA and PM_OUT are the temp folders (index.php loads store.php itself)
    require $root . '/sales/lib/store.php';
    echo PM_DATA === $tmp . '/data' && PM_OUT === $tmp . '/out' ? 'GUARD-OK' : 'GUARD-BAD';
    exit(0);
}
if (!is_dir($tmp . '/sess')) {
    mkdir($tmp . '/sess', 0700, true);
}
ini_set('session.save_path', $tmp . '/sess');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_id('salespage' . substr(md5($method . $query . $postJson . microtime()), 0, 8));
session_start();
$_SESSION = ['admin_id' => 5, 'fp' => 'f', 'csrf' => str_repeat('ab', 32)];
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['SCRIPT_NAME'] = '/sales.php';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
parse_str($query, $_GET);
$_POST = $method === 'POST' ? ((array)json_decode($postJson, true) + ['csrf' => str_repeat('ab', 32)]) : [];
$_FILES = [];
$errors = [];
error_reporting(E_ALL);
set_error_handler(function (int $no, string $msg, string $file, int $line) use (&$errors): bool {
    if (error_reporting() & $no) {
        $errors[] = $msg . ' (' . basename($file) . ':' . $line . ')';
    }
    return true;
});
if (true) { // name lookups answer "no" (declared in a block: the real ones are disabled above)
    function checkdnsrr(string $host, string $type = 'MX'): bool { return false; }
    function dns_get_record(string $host, int $type = 0): array { return []; }
    function gethostbyname(string $host): string { return $host; }
    function gethostbynamel(string $host): array|false { return false; }
}
require $root . '/app/csrf.php';
function view_head(string $title, bool $nav = true): void { echo '[[HEAD:' . $title . ']]'; }
function view_page_head(string $titleHtml, string $descHtml = '', string $actionsHtml = '', string $eyebrowHtml = '', string $metaHtml = ''): string { return '<h1>' . $titleHtml . '</h1>' . $actionsHtml; }
function view_flash(): void {}
function view_foot(): void { echo '[[FOOT]]'; }
register_shutdown_function(function () use (&$errors) {
    $out = ob_get_level() ? ob_get_clean() : '';
    $fatal = error_get_last();
    echo '@@' . json_encode(['html' => $out, 'session' => $_SESSION ?? null, 'errors' => $errors, 'data' => defined('PM_DATA') ? PM_DATA : null,
        'fatal' => $fatal && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $fatal['message'] . ' (' . basename($fatal['file']) . ':' . $fatal['line'] . ')' : '']);
});
ob_start();
require $root . '/sales/panel/routes.php'; // the entry file loads the route map first (sales/panel/entry.php)
require $root . '/sales/index.php';
exit(0);
