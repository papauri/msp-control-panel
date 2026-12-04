<?php
// Sales config and data folders (SALES_MERGE_PLAN.md S3). Pure: no database, no network, never the real sales/data or
// any real .env. Everything runs on temp folders and temp env files; child PHP processes get their own environment.
//   php scripts/tests/sales_config_test.php
// (--child <store.php> [panel env file] is the child mode this suite starts itself; it only loads the files and prints JSON.)

if (($argv[1] ?? '') === '--child') {
    require $argv[2];
    $out = ['data' => PM_DATA, 'out' => PM_OUT, 'live' => pm_live(), 'sales_key' => pm_env()['SALES_ONLY_KEY_T'] ?? null,
        'panel_key_in_sales' => pm_env()['PANEL_ONLY_KEY_T'] ?? null, 'live_in_env' => pm_env()['SALES_LIVE'] ?? null];
    if (($argv[3] ?? '') !== '') {
        require dirname(__DIR__, 2) . '/app/env.php';
        env_load($argv[3]);
        $out['panel_key'] = env('PANEL_ONLY_KEY_T');
        $out['sales_key_in_panel'] = env('SALES_ONLY_KEY_T');
    }
    echo json_encode($out);
    exit(0);
}

$root = dirname(__DIR__, 2);
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$tmp = $norm(sys_get_temp_dir()) . '/pm_sales_cfg_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out'] as $d) {
    mkdir($tmp . $d, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
$realData = is_dir($root . '/sales/data');
$realOut = is_dir($root . '/sales/output');
putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
putenv('PM_DATA_DIR=' . $tmp . '/data');
putenv('PM_OUT_DIR=' . $tmp . '/out');
putenv('PM_TEST=1');

require $root . '/sales/lib/store.php';
if (PM_DATA !== $tmp . '/data' || PM_OUT !== $tmp . '/out') { // the guard: nothing else runs on any other folder
    echo "STOP: PM_DATA is not the temp folder\n";
    exit(1);
}
require __DIR__ . '/_harness.php';

/** Runs this suite as a child with exactly $env (plus what Windows needs to start PHP): [exit code, stdout, stderr]. */
function cfg_child(array $env, string $store, string $panelEnv = ''): array
{
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $cmd = [PHP_BINARY, __FILE__, '--child', $store, $panelEnv];
    $p = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $base + $env + ['PM_TEST' => '1']);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), (string)$out, (string)$err];
}

$store = $root . '/sales/lib/store.php';
$env = ['PM_ENV_FILE' => $tmp . '/empty.env', 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out'];

// --- 1. the folders are the temp ones
t_eq('PM_DATA is the temp data folder', $tmp . '/data', PM_DATA);
t_eq('PM_OUT is the temp output folder', $tmp . '/out', PM_OUT);
t_eq('PM_REC sits under the temp data folder', $tmp . '/data/proposals', PM_REC);

// --- 2. a folder that is set but missing is refused (no fall back, no path on the page)
foreach (['PM_DATA_DIR', 'PM_OUT_DIR'] as $k) {
    $missing = $tmp . '/missing_' . strtolower($k);
    [$code, $out, $err] = cfg_child([$k => $missing] + $env, $store);
    t_eq("$k missing: exit 1", 1, $code);
    t_eq("$k missing: nothing on stdout", '', $out);
    t_ok("$k missing: the reason goes to stderr", str_contains($err, 'does not exist'));
    t_ok("$k missing: the folder is not created", !is_dir($missing));
}
$src = (string)file_get_contents($root . '/sales/lib/store.php');
$stop = substr($src, (int)strpos($src, 'function pm_store_stop'), 700);
t_ok('the web stop page is a fixed message with no folder path', (bool)preg_match("/\n    echo '[^'\$]+';\r?\n    exit\(1\);/", $stop));
t_ok('missing folder: the bundled sales/data was not used or created', is_dir($root . '/sales/data') === $realData);

// --- 3. PM_DATA_DIR / PM_OUT_DIR from the sales env file (not the environment)
file_put_contents($tmp . '/folders.env', "PM_DATA_DIR={$tmp}/data\nPM_OUT_DIR=\"{$tmp}/out\"\n");
[$code, $out] = cfg_child(['PM_ENV_FILE' => $tmp . '/folders.env'], $store);
$j = json_decode($out, true);
t_eq('folders from the env file: exit 0', 0, $code);
t_eq('folders from the env file: PM_DATA', $tmp . '/data', $j['data'] ?? null);
t_eq('folders from the env file: PM_OUT (quotes stripped)', $tmp . '/out', $j['out'] ?? null);

// --- 4. unset: the default folder is made 0700 with a deny .htaccess (a temp copy of sales/lib, never the real one)
$made = pm_store_dir('', $tmp . '/fresh/data');
t_eq('pm_store_dir default: path returned', $tmp . '/fresh/data', $made);
t_ok('pm_store_dir default: folder created', is_dir($tmp . '/fresh/data'));
t_eq('pm_store_dir default: deny .htaccess', "Require all denied\n", @file_get_contents($tmp . '/fresh/data/.htaccess'));
if (PHP_OS_FAMILY !== 'Windows') {
    t_eq('pm_store_dir default: mode 0700', 0700, fileperms($tmp . '/fresh/data') & 0777);
}
file_put_contents($tmp . '/fresh/data/.htaccess', "keep\n");
pm_store_dir('', $tmp . '/fresh/data');
t_eq('pm_store_dir default: an existing .htaccess is kept', "keep\n", file_get_contents($tmp . '/fresh/data/.htaccess'));

mkdir($tmp . '/copy/lib', 0700, true);
foreach (glob($root . '/sales/lib/*') as $f) {
    if (is_file($f)) {
        copy($f, $tmp . '/copy/lib/' . basename($f));
    }
}
[$code, $out, $err] = cfg_child(['PM_ENV_FILE' => $tmp . '/empty.env'], $tmp . '/copy/lib/store.php');
$j = json_decode($out, true);
t_eq('unset (temp copy): exit 0', 0, $code);
// (the child sees the long Windows path of the temp folder; this process may hold its 8.3 short name)
t_ok('unset (temp copy): PM_DATA is the copy\'s data folder', str_ends_with((string)($j['data'] ?? ''), '/' . basename($tmp) . '/copy/data'));
t_ok('unset (temp copy): PM_OUT is the copy\'s output folder', str_ends_with((string)($j['out'] ?? ''), '/' . basename($tmp) . '/copy/output'));
foreach (['data', 'output'] as $d) {
    t_eq("unset (temp copy): $d has the deny .htaccess", "Require all denied\n", @file_get_contents("$tmp/copy/$d/.htaccess"));
    if (PHP_OS_FAMILY !== 'Windows') {
        t_eq("unset (temp copy): $d is 0700", 0700, fileperms("$tmp/copy/$d") & 0777);
    }
}

// --- 5. the panel and sales settings never see each other's keys
file_put_contents($tmp . '/panel.env', "PANEL_ONLY_KEY_T=panel-value\nAPP_URL=https://panel.invalid\n");
file_put_contents($tmp . '/sales.env', "SALES_ONLY_KEY_T=sales-value\n");
[$code, $out] = cfg_child(['PM_ENV_FILE' => $tmp . '/sales.env'] + array_slice($env, 1, null, true), $store, $tmp . '/panel.env');
$j = json_decode($out, true);
t_eq('two env files: exit 0', 0, $code);
t_eq('pm_env() sees its own sales key', 'sales-value', $j['sales_key'] ?? null);
t_ok('pm_env() does not see a panel-only key', array_key_exists('panel_key_in_sales', (array)$j) && $j['panel_key_in_sales'] === null);
t_eq('panel env() sees its own key', 'panel-value', $j['panel_key'] ?? null);
t_ok('panel env() does not see a sales-only key', array_key_exists('sales_key_in_panel', (array)$j) && $j['sales_key_in_panel'] === null);

// in this process: a panel-style file loaded by the panel loader, and a key only in the real environment
require $root . '/app/env.php';
env_load($tmp . '/panel.env');
t_eq('in-process: panel env() has its key', 'panel-value', env('PANEL_ONLY_KEY_T'));
t_ok('in-process: pm_env() does not see the panel key', !array_key_exists('PANEL_ONLY_KEY_T', pm_env()));
t_ok('in-process: pm_env() does not see the panel APP_URL', !array_key_exists('APP_URL', pm_env()));
putenv('PUTENV_ONLY_KEY_T=x');
t_ok('pm_env() does not see a key that is only in the environment', !array_key_exists('PUTENV_ONLY_KEY_T', pm_env()));
putenv('PUTENV_ONLY_KEY_T');

// --- 6. SALES_LIVE: only the sales env file can turn sales on
t_eq('empty env file: dormant', false, pm_live());
putenv('SALES_LIVE=1');
t_eq('SALES_LIVE only via putenv (this process): still dormant', false, pm_live());
[, $out] = cfg_child(['SALES_LIVE' => '1'] + $env, $store);
$j = json_decode($out, true);
t_eq('SALES_LIVE only in the environment (fresh process): dormant', false, $j['live'] ?? null);
putenv('SALES_LIVE');
file_put_contents($tmp . '/live.env', "SALES_LIVE=1\n");
[, $out] = cfg_child(['PM_ENV_FILE' => $tmp . '/live.env'] + array_slice($env, 1, null, true), $store);
$j = json_decode($out, true);
t_eq('SALES_LIVE=1 in the sales env file: live (control)', true, $j['live'] ?? null);
foreach (['off', '0', 'no', ''] as $v) {
    file_put_contents($tmp . '/off.env', "SALES_LIVE=$v\n");
    [, $out] = cfg_child(['PM_ENV_FILE' => $tmp . '/off.env'] + array_slice($env, 1, null, true), $store);
    t_eq("SALES_LIVE=$v: dormant", false, json_decode($out, true)['live'] ?? null);
}

// --- the real sales folders were never touched
t_ok('the real sales/data was not created', is_dir($root . '/sales/data') === $realData);
t_ok('the real sales/output was not created', is_dir($root . '/sales/output') === $realOut);
t_ok('no real sales/.env was created', !is_file($root . '/sales/.env'));

// clean up only our own temp folder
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

t_done('sales_config_test');
