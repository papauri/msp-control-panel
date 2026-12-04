<?php
// The sales dormant switch (SALES_MERGE_PLAN.md S3b). Pure: no database, no network, no process started, nothing sent.
// With an empty sales env file every chokepoint returns its no-op value, notes PM_DORMANT_LOG and writes nothing; then a
// structural check proves every raw outbound / spawn primitive in sales/ (not vendor) sits inside a function that starts
// with the pm_live() guard, or in an entry script that exits on that guard first.
//   php scripts/tests/sales_dormant_test.php

$root = dirname(__DIR__, 2);
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$tmp = $norm(sys_get_temp_dir()) . '/pm_sales_dormant_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out', '/swarm'] as $d) {
    mkdir($tmp . $d, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
putenv('PM_DATA_DIR=' . $tmp . '/data');
putenv('PM_OUT_DIR=' . $tmp . '/out');
putenv('PM_TEST=1');

$realData = is_dir($root . '/sales/data');
$realEnv = is_file($root . '/sales/.env');
require $root . '/sales/lib/store.php';
if (PM_DATA !== $tmp . '/data' || PM_OUT !== $tmp . '/out') { // the guard: nothing else runs on any other folder
    echo "STOP: PM_DATA is not the temp folder\n";
    exit(1);
}
require __DIR__ . '/_harness.php';
$GLOBALS['t_finished'] = false;
register_shutdown_function(function () { // a chokepoint that ran on and exited (an entry script) must fail the suite
    if (!$GLOBALS['t_finished']) {
        echo "FAIL: the suite stopped before the end\n";
        exit(1);
    }
});

require_once $root . '/sales/vendor/autoload.php';
require_once $root . '/sales/lib/engage.php';     // agents.php, store.php
require_once $root . '/sales/lib/mail.php';
require_once $root . '/sales/lib/swarm.php';
require_once $root . '/sales/lib/brand_launch.php';
require_once $root . '/sales/lib/relearn.php';
require_once $root . '/sales/lib/sx_ops.php';
require_once $root . '/sales/lib/social.php';

$list = function (): array {
    $all = [];
    foreach ([PM_DATA, PM_OUT, $GLOBALS['tmp'] . '/swarm'] as $d) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $all[] = $f->getPathname() . ':' . $f->getSize();
        }
    }
    sort($all);
    return $all;
};
$noted = function (string $what, callable $call) {
    $GLOBALS['PM_DORMANT_LOG'] = [];
    $r = $call();
    t_eq("$what: noted in PM_DORMANT_LOG", [$what], $GLOBALS['PM_DORMANT_LOG']);
    return $r;
};
$spied = [];
$spy = function (string $name) use (&$spied) {
    return function () use ($name, &$spied) {
        $spied[] = $name;
        return [true, 'stub', ''];
    };
};

// --- the switch itself
t_eq('empty env file: dormant', false, pm_live());
t_eq('no spawn while dormant', false, pm_can_spawn());
foreach (['exec', 'popen', 'proc_open', 'passthru'] as $fn) {
    t_eq("pm_can_call($fn) false while dormant", false, pm_can_call($fn));
}

$before = $list();

// --- web calls: nothing is tried (a real try on port 9 fails with curl error 7)
$ch = curl_init('http://127.0.0.1:9/');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 1]);
t_eq('pm_curl_exec returns false', false, $noted('curl', fn() => pm_curl_exec($ch)));
t_eq('pm_curl_exec: no connection was tried (curl errno 0)', 0, curl_errno($ch));
t_eq('pm_curl_exec: no time spent on the wire', 0.0, (float)curl_getinfo($ch, CURLINFO_TOTAL_TIME));

// --- email: guard comes before the test stubs, so the stubs (spies) are never reached
$GLOBALS['PM_MAIL_STUB'] = $spy('mail');
$GLOBALS['PM_SMTP_PROBE_STUB'] = $spy('probe');
$GLOBALS['PM_SMTP_CHECK_STUB'] = $spy('check');
$smtp = ['host' => '127.0.0.1', 'port' => 9, 'username' => 'dormant-test', 'password' => 'not-a-secret', 'encryption' => 'ssl', 'from_email' => 'sales@example.invalid']; // allow-secret (a fake test value)
$r = $noted('pm_mail', fn() => pm_mail(['smtp' => $smtp], ['to' => 'someone@example.com', 'subject' => 'x', 'body' => 'x']));
t_eq('pm_mail: [false, reason, ""] (the normal failure shape)', [false, ''], [$r[0] ?? null, $r[2] ?? null]);
t_ok('pm_mail: a plain reason is given', is_string($r[1] ?? null) && str_contains($r[1], 'dormant'));
[$ok, $why] = $r; // callers destructure [ok, why]
t_eq('pm_mail: destructures as [ok, why]', false, $ok);
$r = $noted('pm_smtp_login_check', fn() => pm_smtp_login_check($smtp));
t_eq('pm_smtp_login_check: [false, reason]', false, $r[0] ?? null);
t_eq('pm_smtp_login_check: two values', 2, count($r));
t_eq('pm_smtp_probe: false', false, $noted('pm_smtp_probe', fn() => pm_smtp_probe('127.0.0.1', 9)));
$pm = new PHPMailer\PHPMailer\PHPMailer(true);
$pm->isSMTP();
$pm->Host = '127.0.0.1';
$pm->Port = 9;
$r = $noted('pm_mail_send_via', fn() => pm_mail_send_via($pm, $smtp));
t_eq('pm_mail_send_via: [false, reason, via, note]', [false, '', ''], [$r[0] ?? null, $r[2] ?? null, $r[3] ?? null]);
t_eq('no mail stub was reached', [], $spied);

// --- inbox reading
$r = $noted('pm_imap_open', fn() => pm_imap_open(['secure' => 'ssl', 'host' => '127.0.0.1', 'port' => 9, 'hosts' => ['127.0.0.1']], 1));
t_ok('pm_imap_open: no stream', array_key_exists(0, $r) && $r[0] === null);
t_eq('pm_imap_open: host kept', '127.0.0.1', $r[1] ?? null);
t_ok('pm_imap_open: a reason', ($r[2] ?? '') !== '');
t_eq('pm_inbox_kick: false', false, $noted('pm_inbox_kick', fn() => pm_inbox_kick()));

// --- social publishing from a page load
t_eq('pm_social_due: 0 published', 0, $noted('pm_social_due', fn() => pm_social_due(true)));
t_ok('pm_social_due: no stamp written', !is_file(PM_DATA . '/social_due.stamp'));
t_ok('pm_social_due: no lock opened', !is_file(PM_DATA . '/social.lock'));

// --- spawners and their in-process fall backs
t_eq('pm_agents_launch: false', false, $noted('pm_agents_launch', fn() => pm_agents_launch('')));
t_ok('pm_agents_launch: no run state written', !is_file(PM_DATA . '/agent_run.json'));
$noted('pm_agents_run_here', fn() => pm_agents_run_here('promanaged', ''));
t_ok('pm_agents_run_here: the run did not start', !defined('PM_RUN_HERE'));
t_eq('pm_launch_start: false', false, $noted('pm_launch_start', fn() => pm_launch_start('dormanttest', false)));
t_eq('pm_rl_start: false', false, $noted('pm_rl_start', fn() => pm_rl_start('promanaged')));
$jobs = ['a' => ['agent' => 'scout', 'leads' => []], 'b' => ['agent' => 'writer', 'leads' => []]];
$r = $noted('pm_swarm', fn() => pm_swarm($jobs, 2, $tmp . '/swarm'));
t_eq('pm_swarm: one failed result per job, same keys', ['a', 'b'], array_keys($r));
t_eq('pm_swarm: the pm_agent_job failure shape', ['ok' => false, 'data' => null, 'error' => 'sales is dormant'], $r['a'] ?? null);
t_eq('pm_swarm: no worker job file written', [], glob($tmp . '/swarm/*') ?: []);

t_eq('nothing was written to the data, output or swarm folders', $before, $list());

// ============================== structural check ==============================

const DT_CALLS = ['curl_exec', 'curl_multi_exec', 'stream_socket_client', 'fsockopen', 'pfsockopen', 'popen', 'exec', 'shell_exec',
    'system', 'proc_open', 'passthru', 'pcntl_exec', 'mail', 'get_headers', 'socket_connect', 'imap_open'];
const DT_METHODS = ['send', 'smtpconnect', 'postsend'];
const DT_URL_READS = ['file_get_contents', 'fopen', 'readfile', 'file', 'copy', 'get_headers', 'getimagesize', 'simplexml_load_file'];

/** The next / previous meaningful token index (skips whitespace and comments). */
function dt_next(array $t, int $i, int $dir = 1): int
{
    for ($i += $dir; $i >= 0 && $i < count($t); $i += $dir) {
        if (!is_array($t[$i]) || !in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $i;
        }
    }
    return -1;
}

function dt_is(array $t, int $i, $what): bool
{
    if ($i < 0 || !isset($t[$i])) {
        return false;
    }
    return is_array($t[$i]) ? (is_int($what) ? $t[$i][0] === $what : strtolower($t[$i][1]) === strtolower($what)) : $t[$i] === $what;
}

/** Does the block that opens at token $open start with: if (!pm_live()) { ... pm_dormant_note ... return|exit ... } ? */
function dt_guarded_block(array $t, int $open): bool
{
    $seq = [T_IF, '(', '!', 'pm_live', '(', ')', ')', '{'];
    $i = $open;
    foreach ($seq as $want) {
        $i = dt_next($t, $i);
        if (!dt_is($t, $i, $want)) {
            return false;
        }
    }
    return dt_guard_body($t, $i, true);
}

/** The guard's own block (opening brace at $open) notes or answers, and then returns or exits. */
function dt_guard_body(array $t, int $open, bool $needNote): bool
{
    $depth = 0;
    $note = false;
    $leave = false;
    for ($i = $open; $i < count($t); $i++) {
        $tok = $t[$i];
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($tok === '}') {
            if (--$depth === 0) {
                break;
            }
        } elseif (is_array($tok)) {
            $note = $note || ($tok[0] === T_STRING && $tok[1] === 'pm_dormant_note');
            $leave = $leave || in_array($tok[0], [T_RETURN, T_EXIT], true);
        }
    }
    return $leave && ($note || !$needNote);
}

/**
 * Every primitive in $code: [line, what, where, allowed]. A hit inside a function is allowed when the nearest NAMED enclosing
 * function starts with the guard; a top-level hit is allowed when a top-level guard that exits comes earlier in the file.
 */
function dt_scan(string $code): array
{
    $t = token_get_all($code);
    $stack = []; // [name, depth at which the body opened, guarded]
    $depth = 0;
    $pendingFn = null;
    $topGuardAt = -1;
    $hits = [];
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        $tok = $t[$i];
        if (is_array($tok) && $tok[0] === T_FUNCTION) {
            $nx = dt_next($t, $i);
            if (dt_is($t, $nx, '&')) {
                $nx = dt_next($t, $nx);
            }
            $pendingFn = dt_is($t, $nx, T_STRING) ? $t[$nx][1] : '{closure}';
            continue;
        }
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            if ($pendingFn !== null && $tok === '{') {
                $stack[] = [$pendingFn, $depth, $pendingFn !== '{closure}' && dt_guarded_block($t, $i)];
                $pendingFn = null;
            }
            continue;
        }
        if ($tok === ';' && $pendingFn !== null && $depth >= 0) { // abstract / interface method
            $pendingFn = null;
        }
        if ($tok === '}') {
            if ($stack && end($stack)[1] === $depth) {
                array_pop($stack);
            }
            $depth--;
            continue;
        }
        // a top-level guard: if (!pm_live()) { ... exit/return }
        if ($depth === 0 && !$stack && dt_is($t, $i, T_IF) && $topGuardAt < 0) {
            $j = $i;
            $ok = true;
            foreach (['(', '!', 'pm_live', '(', ')', ')', '{'] as $want) {
                $j = dt_next($t, $j);
                if (!dt_is($t, $j, $want)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok && dt_guard_body($t, $j, false)) {
                $topGuardAt = $i;
            }
        }
        $what = null;
        if ($tok === '`') {
            $what = 'backtick shell';
        } elseif (is_array($tok) && in_array($tok[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            $name = strtolower(ltrim($tok[1], '\\'));
            $prev = dt_next($t, $i, -1);
            $next = dt_next($t, $i);
            $isCall = dt_is($t, $next, '(');
            $afterArrow = dt_is($t, $prev, T_OBJECT_OPERATOR) || dt_is($t, $prev, T_NULLSAFE_OBJECT_OPERATOR);
            $plain = !$afterArrow && !dt_is($t, $prev, T_DOUBLE_COLON) && !dt_is($t, $prev, T_FUNCTION) && !dt_is($t, $prev, T_NEW) && !dt_is($t, $prev, T_CONST);
            if ($isCall && $plain && in_array($name, DT_CALLS, true)) {
                $what = $name . '()';
            } elseif ($isCall && $afterArrow && in_array($name, DT_METHODS, true)) {
                $what = '->' . $name . '()';
            } elseif ($isCall && $plain && in_array($name, DT_URL_READS, true)) {
                $a = dt_next($t, $next);
                $a2 = dt_is($t, $a, '"') ? dt_next($t, $a) : -1;
                foreach ([$a, $a2] as $k) {
                    if ($k >= 0 && is_array($t[$k]) && in_array($t[$k][0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                        && preg_match('#^["\']?(https?|ftps?)://#i', $t[$k][1])) {
                        $what = $name . '(URL)';
                    }
                }
            } elseif (dt_is($t, $prev, T_NEW) && preg_match('/(^|\\\\)client$|anthropic|guzzle/i', $tok[1])) {
                $what = 'new ' . $tok[1];
            }
        } elseif (is_array($tok) && in_array($tok[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && preg_match('/^\\\\?(Anthropic|GuzzleHttp)\\\\/i', $tok[1])) {
            $prev = dt_next($t, $i, -1);
            if (!dt_is($t, $prev, T_USE)) {
                $what = 'uses ' . $tok[1];
            }
        }
        if ($what === null) {
            continue;
        }
        $named = null;
        for ($s = count($stack) - 1; $s >= 0; $s--) {
            if ($stack[$s][0] !== '{closure}') {
                $named = $stack[$s];
                break;
            }
        }
        $line = is_array($tok) ? $tok[2] : 0;
        if ($line === 0) {
            for ($k = $i; $k >= 0 && $line === 0; $k--) {
                $line = is_array($t[$k]) ? $t[$k][2] : 0;
            }
        }
        if ($named !== null) {
            $hits[] = [$line, $what, $named[0], $named[2]];
        } elseif ($stack) {
            $hits[] = [$line, $what, '{top-level closure}', $topGuardAt >= 0 && $topGuardAt < $i];
        } else {
            $hits[] = [$line, $what, '{top level}', $topGuardAt >= 0 && $topGuardAt < $i];
        }
    }
    return $hits;
}

// --- the checker catches what it must (self-check on synthetic code)
$self = dt_scan('<?php
function bad_one() { exec("x"); }
function good_one(): bool { if (!pm_live()) { pm_dormant_note("g"); return false; } exec("y"); $f = function () { popen("z", "r"); }; return true; }
function half_guard() { if (!pm_live()) { } curl_exec($ch); }
function late_guard() { $a = 1; if (!pm_live()) { pm_dormant_note("l"); return; } fsockopen("h", 1); }
function methods($m) { $m->send(); $m->exec("not a primitive"); Foo::exec(); }
function urls() { file_get_contents("https://example.invalid/x"); file_get_contents($local); $c = new \Anthropic\Client(); }
exec("top");
');
$by = [];
foreach ($self as [$line, $what, $where, $allowed]) {
    $by[] = "$where:$what:" . ($allowed ? 'ok' : 'FLAG');
}
t_eq('self-check: every primitive found and judged', [
    'bad_one:exec():FLAG', 'good_one:exec():ok', 'good_one:popen():ok', 'half_guard:curl_exec():FLAG', 'late_guard:fsockopen():FLAG',
    'methods:->send():FLAG', 'urls:file_get_contents(URL):FLAG', 'urls:new \Anthropic\Client:FLAG', '{top level}:exec():FLAG',
], $by);
$self2 = dt_scan('<?php
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
if (!pm_live()) { echo "dormant\n"; exit(0); }
passthru("x");
');
t_eq('self-check: a top-level primitive after a top-level guard is allowed', [[4, 'passthru()', '{top level}', true]], $self2);

// --- the real sales code
$files = array_merge(glob($root . '/sales/*.php'), glob($root . '/sales/lib/*.php'), glob($root . '/sales/panel/*.php'));
t_ok('sales files found', count($files) > 150);
t_ok('the panel entry files are scanned too (sales/panel/)', count(glob($root . '/sales/panel/*.php')) >= 2);
$flagged = [];
$gatedFns = [];
$total = 0;
foreach ($files as $f) {
    foreach (dt_scan((string)file_get_contents($f)) as [$line, $what, $where, $allowed]) {
        $total++;
        $rel = substr($norm($f), strlen($norm($root)) + 1);
        if ($allowed) {
            $gatedFns[$rel . ':' . $where] = true;
        } else {
            $flagged[] = "$rel:$line $what in $where";
        }
    }
}
t_ok('primitives found in sales code (the scan sees them)', $total >= 15);
t_eq('every raw outbound / spawn primitive sits behind the pm_live() guard', [], $flagged);
foreach (['sales/lib/store.php:pm_curl_exec', 'sales/lib/mail.php:pm_mail_send_via', 'sales/lib/mail.php:pm_smtp_probe', 'sales/lib/engage.php:pm_imap_open',
    'sales/lib/engage.php:pm_inbox_kick', 'sales/lib/sx_ops.php:pm_smtp_login_check', 'sales/lib/agents.php:pm_agents_launch',
    'sales/lib/brand_launch.php:pm_launch_start', 'sales/lib/relearn.php:pm_rl_start', 'sales/lib/swarm.php:pm_swarm',
    'sales/lib/run_agents.php:{top level}'] as $want) {
    t_ok("guarded primitive site: $want", isset($gatedFns[$want]));
}

// chokepoints without a primitive of their own still start with the guard
$guardedNames = [];
foreach ($files as $f) {
    $t = token_get_all((string)file_get_contents($f));
    foreach ($t as $i => $tok) {
        if (is_array($tok) && $tok[0] === T_FUNCTION && dt_is($t, $nx = dt_next($t, $i), T_STRING)) {
            $j = $nx;
            while ($j < count($t) && $t[$j] !== '{' && $t[$j] !== ';') {
                $j++;
            }
            if (($t[$j] ?? '') === '{' && dt_guarded_block($t, $j)) {
                $guardedNames[] = $t[$nx][1];
            }
        }
    }
}
foreach (['pm_social_due', 'pm_agents_run_here', 'pm_mail_send_via', 'pm_inbox_kick', 'pm_mail', 'pm_imap_open', 'pm_smtp_login_check'] as $fn) {
    t_ok("$fn starts with the pm_live() guard", in_array($fn, $guardedNames, true));
}

// --- entry scripts: the dormant exit comes before any library, shutdown hook or primitive (structural only: never run)
foreach (['sales/cron.php', 'sales/lib/run_agents.php', 'sales/lib/send_due.php', 'sales/lib/poll_run.php', 'sales/lib/social_run.php',
    'sales/lib/agent_worker.php', 'sales/lib/run_relearn.php', 'sales/lib/run_launch.php'] as $rel) {
    $t = token_get_all((string)file_get_contents($root . '/' . $rel));
    $guard = -1;
    $first = PHP_INT_MAX;
    foreach ($t as $i => $tok) {
        if ($guard < 0 && dt_is($t, $i, T_IF) && dt_is($t, dt_next($t, $i), '(') && dt_is($t, dt_next($t, dt_next($t, $i)), '!')
            && dt_is($t, dt_next($t, dt_next($t, dt_next($t, $i))), 'pm_live')) {
            $j = $i;
            for ($k = 0; $k < 7; $k++) {
                $j = dt_next($t, $j);
            }
            $guard = dt_is($t, $j, '{') && dt_guard_body($t, $j, false) ? $i : -2;
        }
        if (is_array($tok) && in_array($tok[0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            $line = '';
            for ($k = $i; $k < count($t) && $t[$k] !== ';'; $k++) {
                $line .= is_array($t[$k]) ? $t[$k][1] : $t[$k];
            }
            if (!str_contains($line, 'store.php')) {
                $first = min($first, $i);
            }
        }
        if (is_array($tok) && $tok[0] === T_STRING && in_array(strtolower($tok[1]), array_merge(DT_CALLS, ['register_shutdown_function', 'pm_env', 'set_time_limit', 'ignore_user_abort']), true)
            && dt_is($t, dt_next($t, $i), '(')) {
            $first = min($first, $i);
        }
    }
    t_ok("$rel: dormant exit comes first", $guard >= 0 && $guard < $first);
}
$cron = (string)file_get_contents($root . '/sales/cron.php');
t_ok('sales/cron.php: answers 404 while dormant', (bool)preg_match('/if \(!pm_live\(\)\) \{[^}]*http_response_code\(404\);\s*exit;/', $cron));
foreach (['run_agents', 'send_due', 'poll_run', 'social_run', 'agent_worker', 'run_relearn', 'run_launch'] as $s) {
    $src = (string)file_get_contents($root . "/sales/lib/$s.php");
    t_ok("$s.php: prints the dormant line and exits 0", (bool)preg_match('/if \(!pm_live\(\)\) \{[^}]*echo "sales is dormant[^"]*\\\\n";\s*exit\(0\);/', $src));
}

// --- Anthropic\Client is imported by agents.php but never made (AI calls go through pm_curl_exec)
$agents = (string)file_get_contents($root . '/sales/lib/agents.php');
t_ok('agents.php never instantiates the Anthropic SDK client', !preg_match('/new\s+\\\\?(Anthropic\\\\)?Client\b|Client::/', $agents));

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

$GLOBALS['t_finished'] = true;
t_done('sales_dormant_test');
