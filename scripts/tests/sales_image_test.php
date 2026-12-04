<?php
// public/sales-image.php and its name check pm_image_pick (sales/panel/image.php), SALES_MERGE_PLAN.md S6. Pure: no
// database, no network, never the real sales/data or any real .env. sales-image.php is NEVER run here (it boots the
// panel, whose .env points at the LIVE database): it is checked by its tokens only. Nothing is written into sales/assets.
//   php scripts/tests/sales_image_test.php

$root = dirname(__DIR__, 2);
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$tmp = $norm(sys_get_temp_dir()) . '/pm_sales_img_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out', '/dir', '/dir/sub.png', '/dir/fonts'] as $d) {
    mkdir($tmp . $d, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
putenv('PM_DATA_DIR=' . $tmp . '/data');
putenv('PM_OUT_DIR=' . $tmp . '/out');
putenv('PM_TEST=1');
$realData = is_dir($root . '/sales/data');
$assetsBefore = scandir($root . '/sales/assets');

require $root . '/sales/lib/store.php';
if (PM_DATA !== $tmp . '/data' || PM_OUT !== $tmp . '/out') { // the guard: nothing else runs on any other folder
    echo "STOP: PM_DATA is not the temp folder\n";
    exit(1);
}
require __DIR__ . '/_harness.php';
require_once $root . '/sales/panel/image.php';

$dir = $tmp . '/dir';
foreach (['a.jpg', 'b.jpeg', 'c.webp', 'd.gif', 'e.png', 'x.svg', 'x.php', 'x.html', 'x.png.php', 'fonts/f.png', '.htaccess'] as $f) {
    file_put_contents("$dir/$f", 'not really a picture');
}
file_put_contents($tmp . '/outside.png', 'outside');

// accepted: a plain name in the folder, the right Content-Type
$assets = $root . '/sales/assets';
$p = pm_image_pick('logo.png', $assets);
t_eq('the real sales/assets/logo.png is served in place', ['path' => realpath($assets . '/logo.png'), 'type' => 'image/png'], $p);
foreach (['a.jpg' => 'image/jpeg', 'b.jpeg' => 'image/jpeg', 'c.webp' => 'image/webp', 'd.gif' => 'image/gif', 'e.png' => 'image/png'] as $n => $type) {
    $p = pm_image_pick($n, $dir);
    t_ok("$n is served as $type", $p !== null && $p['type'] === $type && $p['path'] === realpath("$dir/$n"));
}

// refused: paths, other types, odd names, missing files
$bad = [
    '../outside.png', '..\\outside.png', '../dir/e.png', './e.png', 'fonts/f.png', 'fonts\\f.png', 'fonts', 'sub.png',
    'C:/Windows/win.png', 'C:\\x.png', '/etc/x.png', '\\\\server\\share\\x.png', 'x.svg', 'x.php', 'x.html', 'x.png.php',
    'x.php.png', '.htaccess', 'app.css', 'app.js', 'E.PNG', 'e.PNG', 'e.png ', ' e.png', "e.png\n", "e.png\0", "e.png\0.php",
    'e.png:stream', 'e.png::$DATA', 'e.png/', 'e.png?x=1', 'e.png%00', '%2e%2e%2foutside.png', 'missing.png', '', '.png',
    str_repeat('a', 81) . '.png', 'e.png.', 'e.webp.svg', 'e.svgz',
];
foreach ($bad as $n) {
    t_eq('refused: ' . json_encode($n), null, pm_image_pick($n, $dir));
}
foreach ([null, 1, 1.5, true, ['e.png'], ['f' => 'e.png']] as $n) {
    t_eq('refused, not a string: ' . json_encode($n), null, pm_image_pick($n, $dir));
}
t_eq('refused: the folder does not exist', null, pm_image_pick('e.png', $tmp . '/nope'));
t_eq('refused: outside.png is not in the folder', null, pm_image_pick('outside.png', $dir));
t_ok('accepted names are 80 characters at most', pm_image_pick(str_repeat('a', 80) . '.png', $dir) === null && !is_file($dir . '/' . str_repeat('a', 80) . '.png'));
if (@symlink($tmp . '/outside.png', $dir . '/link.png')) { // where links can be made (not always on Windows)
    t_eq('refused: a link that points outside the folder', null, pm_image_pick('link.png', $dir));
} else {
    t_ok('symlink not available here: the realpath check covers it (skipped)', true);
}

// every picture name the sales code asks for (pm_brand_asset -> pm_asset_url) passes the check's pattern
foreach (['promanaged', 'travel', 'acme9', 'Acme-Solar!'] as $b) {
    foreach (['logo', 'signature', 'favicon', 'hero'] as $what) {
        $url = pm_asset_url(pm_brand_asset($b, $what));
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        t_ok("pm_asset_url($b, $what) = sales-image.php?f=<a name the check accepts> ($url)", str_starts_with($url, 'sales-image.php?f=')
            && preg_match('/^[a-z0-9_]{1,80}\.(png|jpe?g|webp|gif)$/D', (string)($q['f'] ?? '')) === 1);
    }
}
foreach (['promanaged', 'travel', 'acme9'] as $b) {
    t_ok("the $b hero photo name passes ({$b}_hero.jpg / .png)", preg_match('/^[a-z0-9_]{1,80}\.(png|jpe?g|webp|gif)$/D', $b . '_hero.jpg') === 1);
}
t_eq('a bundled logo carries its version', 'sales-image.php?f=logo.png&v=' . filemtime($assets . '/logo.png'), pm_asset_url('assets/logo.png'));
t_eq('a full path in sales/assets: by its name', 'sales-image.php?f=travel_logo.png&v=' . filemtime($assets . '/travel_logo.png'), pm_asset_url(PM_ROOT . '/assets/travel_logo.png'));
t_eq('a picture not there yet: no version', 'sales-image.php?f=nosuch_hero.jpg', pm_asset_url(PM_ROOT . '/assets/nosuch_hero.jpg'));

// public/sales-image.php, by its tokens (never run)
$f = $root . '/public/sales-image.php';
$src = str_replace("\r\n", "\n", (string)file_get_contents($f));
$pos = fn(string $s): int => ($p = strpos($src, $s)) === false ? -1 : $p;
$order = [
    'bootstrap' => $pos("require_once __DIR__ . '/../app/bootstrap.php';"),
    'the name check' => $pos("require_once __DIR__ . '/../sales/panel/image.php';"),
    'web_boot' => $pos('web_boot();'),
    'auth_require(db())' => $pos('auth_require(db());'),
    'pm_image_pick on sales/assets' => $pos("pm_image_pick(\$_GET['f'] ?? null, APP_ROOT . '/sales/assets');"),
    '404 when refused' => $pos("if (\$pick === null) {\n    http_response_code(404);\n    exit;\n}"),
    'Content-Type from the check' => $pos("header('Content-Type: ' . \$pick['type']);"),
    'nosniff' => $pos("header('X-Content-Type-Options: nosniff');"),
    'readfile' => $pos("readfile(\$pick['path']);"),
];
$last = -1;
foreach ($order as $what => $at) {
    t_ok("sales-image.php: $what, in order", $at > $last);
    $last = max($last, $at);
}
t_eq('sales-image.php reads one file only', 1, substr_count($src, 'readfile('));
t_ok('sales-image.php never writes, includes or runs anything else', !preg_match('/file_put_contents|fopen|unlink|rename|copy\(|move_uploaded_file|include|eval|exec|system\(|passthru|shell_exec|popen|proc_open/', $src));
t_ok('sales-image.php is not a sales entry file', !str_contains($src, 'sales/panel/entry.php'));
$p = proc_open([PHP_BINARY, '-l', $f], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
fclose($pipes[0]);
$out = (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
t_ok('public/sales-image.php passes php -l', proc_close($p) === 0 && str_contains($out, 'No syntax errors'));

t_eq('sales/assets is unchanged by this test', $assetsBefore, scandir($root . '/sales/assets'));
t_ok('the real sales/data was not created', is_dir($root . '/sales/data') === $realData);

$rm = function (string $d) use (&$rm, $tmp): void {
    if (!str_starts_with($d, $tmp)) {
        return;
    }
    foreach (array_diff((array)scandir($d), ['.', '..']) as $e) {
        is_dir("$d/$e") && !is_link("$d/$e") ? $rm("$d/$e") : @unlink("$d/$e");
    }
    @rmdir($d);
};
$rm($tmp);

t_done('sales_image_test');
