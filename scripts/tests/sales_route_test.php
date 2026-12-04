<?php
// The sales entry files, route map and sales-only CSP (SALES_MERGE_PLAN.md S5, spec-check B3). Pure: no database, no
// network, never the real sales/data or any real .env. sales/panel/entry.php is NEVER run here (it boots the panel, whose
// .env points at the LIVE database): it is checked by its tokens only. The route map (sales/panel/routes.php) is pure.
//   php scripts/tests/sales_route_test.php
// (--child <mode> is the child mode this suite starts itself, on the same temp env: it loads the sales lib the way a CLI
// script / fb_connect.php does, or the way an entry file does, and prints JSON.)

if (($argv[1] ?? '') === '--navchild') { // S10: the department registry and the sign link, in panel mode or standalone, on a temp env with APP_URL
    $r = dirname(__DIR__, 2);
    if ($argv[2] === 'panel') {
        define('PM_PANEL', true);
    }
    require $r . '/sales/lib/store.php';
    require_once $r . '/sales/lib/ui.php';
    $groups = [];
    foreach (pm_ui_nav() as $k => $d) {
        $groups[$k] = array_keys($d['groups']);
    }
    $hrefs = [];
    foreach (pm_ui_nav() as $d) {
        foreach ($d['groups'] as $items) {
            $hrefs = array_merge($hrefs, array_keys($items));
        }
    }
    echo json_encode(['data' => PM_DATA, 'app' => pm_app_url(), 'sign' => pm_sign_url(str_repeat('a', 32)), 'groups' => $groups, 'hrefs' => $hrefs]);
    exit(0);
}

if (($argv[1] ?? '') === '--child') {
    $r = dirname(__DIR__, 2);
    if ($argv[2] === 'entry') { // entry.php order: routes.php first, then the sales lib
        require $r . '/sales/panel/routes.php';
    }
    require $r . '/sales/lib/store.php';
    require $r . '/sales/lib/fb_oauth.php';
    $out = ['data' => PM_DATA, 'before' => function_exists('pm_route_link'), 'link' => pm_app_link('agents&lead=ab12')];
    pm_routes_load();
    pm_routes_load();
    $out['after'] = function_exists('pm_route_link') && function_exists('pm_route_entry');
    $out['settings'] = pm_route_entry('settings');
    $out['loc'] = pm_route_location('social&view=studio');
    echo json_encode($out);
    exit(0);
}

$root = dirname(__DIR__, 2);
$norm = fn(string $p): string => rtrim(strtr($p, chr(92), '/'), '/');
$tmp = $norm(sys_get_temp_dir()) . '/pm_sales_route_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out'] as $d) {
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
require_once $root . '/sales/lib/ui.php';
require_once $root . '/sales/panel/routes.php';

$entries = array_keys(PM_ROUTE_ENTRIES);
$expected = ['sales.php', 'sales-leads.php', 'sales-mailbox.php', 'sales-whatsapp.php', 'sales-targeting.php', 'social.php', 'brand.php',
    'insights.php', 'sales-audit.php', 'sales-settings.php'];
t_eq('the ten entry files of the plan', $expected, $entries);

// --- B3: the sales CSP, exactly
t_eq('pm_route_csp() is the B3 value', "default-src 'self'; base-uri 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:", pm_route_csp());
t_ok('the CSP never allows eval', !str_contains(pm_route_csp(), 'unsafe-eval'));
t_ok('the CSP is one header line', !preg_match('/[\r\n]/', pm_route_csp()));

// --- the map: every target is an entry
foreach (PM_ROUTE_TABS + PM_ROUTE_SOCIAL_VIEWS as $k => $owner) {
    t_ok("map target for $k is an entry ($owner)", in_array($owner, $entries, true));
}
foreach (PM_ROUTE_ENTRIES as $page => $def) {
    t_eq("$page opens its own page with no tab", ['status' => 200, 'get' => $def], pm_route_decide($page, 'GET', []));
    t_eq("$page owns its own default page", $page, pm_route_entry($def['tab'], $def['view'] ?? ''));
}

// --- every pm_ui_nav() page outside Proposals maps to exactly one entry, the one of its department
$deptEntry = ['hq' => 'sales.php', 'social' => 'social.php', 'brand' => 'brand.php', 'insights' => 'insights.php', 'ops' => 'sales-settings.php', 'audit' => 'sales-audit.php'];
$salesPages = ['agents' => 'sales-leads.php', 'mailbox' => 'sales-mailbox.php', 'whatsapp' => 'sales-whatsapp.php', 'targeting' => 'sales-targeting.php'];
$nav = pm_ui_nav();
t_ok('the nav has every department (audit included for an admin)', array_keys($nav) === ['hq', 'sales', 'social', 'brand', 'insights', 'ops', 'audit']);
$hrefs = [];
$used = [];
foreach ($nav as $dept => $d) {
    $hrefs[] = [$dept, '', (string)$d['href']];
    foreach ($d['groups'] as $group => $items) {
        foreach (array_keys($items) as $href) {
            $hrefs[] = [$dept, $group, (string)$href];
        }
    }
}
$count = 0;
foreach ($hrefs as [$dept, $group, $href]) {
    parse_str((string)parse_url(explode('#', $href)[0], PHP_URL_QUERY), $q);
    $owner = pm_route_entry((string)($q['tab'] ?? ''), (string)($q['view'] ?? ''));
    if ($group === 'Proposals') { // standalone only (S10: inside the panel the group is gone); the pages go to sales.php, which shows the Billing note
        t_eq("Proposals page $href goes to sales.php (S10)", 'sales.php', $owner);
        continue;
    }
    $count++;
    $want = $dept === 'sales' ? ($salesPages[$q['tab'] ?? ''] ?? '?') : $deptEntry[$dept];
    t_eq("$dept page $href -> one entry", $want, $owner);
    $used[(string)$owner] = true;
    foreach ($entries as $page) { // asked for on any entry: stays (its owner) or one 302 to the owner with the same query
        $r = pm_route_decide($page, 'GET', $q);
        $ok = $owner === $page ? ($r['status'] === 200 && $r['get'] === $q) : ($r === ['status' => 302, 'location' => $owner . '?' . http_build_query($q)]);
        t_ok("$href on $page: " . ($owner === $page ? 'stays' : "302 to $owner"), $ok);
        if ($owner !== $page) {
            $r2 = pm_route_decide($owner, 'GET', $q);
            t_ok("$href: the 302 target serves it (no loop)", $r2['status'] === 200);
        }
    }
}
t_ok('nav pages checked', $count >= 35);
t_eq('every entry owns at least one nav page', $entries, array_values(array_intersect($entries, array_keys($used))));

// --- redirects: only fixed map names, the query kept, GET/HEAD only
$r = pm_route_decide('social.php', 'GET', ['tab' => 'social', 'view' => 'studio', 'brand' => 'travel', 'x' => ['1', 'a b']]);
t_eq('the query is kept (http_build_query)', ['status' => 302, 'location' => 'brand.php?tab=social&view=studio&brand=travel&x%5B0%5D=1&x%5B1%5D=a+b'], $r);
t_eq('HEAD is redirected like GET', 302, pm_route_decide('sales.php', 'HEAD', ['tab' => 'agents'])['status']);
foreach (['POST', 'PUT', 'DELETE'] as $m) {
    t_eq("$m is never redirected", 200, pm_route_decide('sales.php', $m, ['tab' => 'agents'])['status']);
}
$r = pm_route_decide('brand.php', 'GET', ['tab' => 'social', 'view' => "studio\r\nLocation: https://evil.example/"]);
t_ok('a crafted view cannot add a header (encoded, own map target)', $r['status'] === 302 && str_starts_with($r['location'], 'social.php?') && !preg_match('/[\r\n]/', $r['location']));
$r = pm_route_decide('sales.php', 'GET', ['tab' => "https://evil.example/\r\n"]);
t_eq('an unknown tab is never a redirect', 200, $r['status']);
foreach (['proposal', 'history', 'template'] as $bt) { // S10: one entry shows the Billing note
    t_eq("$bt asked on another entry: one 302 to sales.php", ['status' => 302, 'location' => 'sales.php?tab=' . $bt], pm_route_decide('sales-leads.php', 'GET', ['tab' => $bt]));
    t_eq("$bt on sales.php: stays", 200, pm_route_decide('sales.php', 'GET', ['tab' => $bt])['status']);
    t_eq("$bt POSTed on another entry: not redirected (the front controller refuses it)", 200, pm_route_decide('sales-settings.php', 'POST', ['tab' => $bt])['status']);
}
foreach (['tab', 'view', 'section'] as $k) {
    t_eq("a non-string $k is refused (400)", ['status' => 400], pm_route_decide('sales.php', 'GET', [$k => ['x']]));
}
t_eq('an unknown entry is refused (404)', ['status' => 404], pm_route_decide('index.php', 'GET', []));
t_eq('a GET endpoint with no tab stays on its entry (fetches from a page)', ['status' => 200, 'get' => ['names' => 'ab', 'tab' => 'agents']], pm_route_decide('sales-leads.php', 'GET', ['names' => 'ab']));
t_eq('brand.php with only a view: its own view kept', ['status' => 200, 'get' => ['view' => 'kit', 'tab' => 'social']], pm_route_decide('brand.php', 'GET', ['view' => 'kit']));
t_eq('social.php with only a Brand view: sent to Brand', 'brand.php', strtok(pm_route_decide('social.php', 'GET', ['view' => 'kit'])['location'] ?? '', '?'));
$locs = [];
foreach ($entries as $page) {
    foreach (array_merge(array_keys(PM_ROUTE_TABS), ['proposal', 'x']) as $tab) {
        foreach (array_merge([''], array_keys(PM_ROUTE_SOCIAL_VIEWS), ['plan', 'zzz']) as $view) {
            $r = pm_route_decide($page, 'GET', $view === '' ? ['tab' => $tab] : ['tab' => $tab, 'view' => $view]);
            if ($r['status'] === 302) {
                $locs[strtok($r['location'], '?')] = true;
            }
        }
    }
}
t_eq('every redirect target seen is a map entry', [], array_values(array_diff(array_keys($locs), $entries)));

// --- the public entry files: define + require only, and no clash with a panel page
foreach ($entries as $page) {
    $f = $root . '/public/' . $page;
    $src = is_file($f) ? str_replace("\r\n", "\n", (string)file_get_contents($f)) : '';
    t_eq("public/$page: only the define and the require", "<?php\ndefine('PM_ENTRY_PAGE', '$page');\nrequire __DIR__ . '/../sales/panel/entry.php';\n", $src);
    $p = proc_open([PHP_BINARY, '-l', $f], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    t_ok("public/$page passes php -l", proc_close($p) === 0 && str_contains($out, 'No syntax errors'));
}
$shims = [];
foreach (glob($root . '/public/*.php') as $f) {
    if (str_contains((string)file_get_contents($f), 'sales/panel/entry.php')) {
        $shims[] = basename($f);
    }
}
sort($shims);
$sortedEntries = $entries;
sort($sortedEntries);
t_eq('the only public files that open the sales app are the ten entries (no panel page was taken over)', $sortedEntries, $shims);
foreach ($entries as $page) { // a panel page the sidebar already links (before S9) is never an entry name
    t_ok("$page is not an existing panel page", !in_array($page, ['index.php', 'login.php', 'logout.php', 'settings.php', 'audit.php', 'users.php', 'guide.php', 'guide-sales.php'], true));
}

// --- entry.php, by its tokens (never run)
$esrc = (string)file_get_contents($root . '/sales/panel/entry.php');
$t = token_get_all($esrc);
$depth = 0;
$requires = [];
foreach ($t as $i => $tok) {
    if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
        $depth++;
    } elseif ($tok === '}') {
        $depth--;
    } elseif (is_array($tok) && in_array($tok[0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
        $line = '';
        for ($k = $i; $k < count($t) && $t[$k] !== ';'; $k++) {
            $line .= is_array($t[$k]) ? $t[$k][1] : $t[$k];
        }
        $requires[] = [$depth, trim(preg_replace('/\s+/', ' ', $line))];
    } elseif (is_array($tok) && $tok[0] === T_FUNCTION) {
        t_ok('entry.php declares no function (it runs at global scope)', false);
    }
}
t_eq('entry.php requires, all at top level (global scope), in order', [
    [0, "require_once __DIR__ . '/../../app/bootstrap.php'"],
    [0, "require __DIR__ . '/routes.php'"],
    [0, "require __DIR__ . '/../index.php'"],
], $requires);
$pos = fn(string $s): int => ($p = strpos($esrc, $s)) === false ? -1 : $p;
$order = [
    'the 404 guard (no entry page) exits' => $pos("http_response_code(404);\n    exit;"),
    'bootstrap' => $pos("require_once __DIR__ . '/../../app/bootstrap.php';"),
    'web_boot' => $pos('web_boot();'),
    'PM_PANEL_ADMIN = auth_require(db())' => $pos("\$GLOBALS['PM_PANEL_ADMIN'] = auth_require(db());"),
    'define PM_PANEL' => $pos("define('PM_PANEL', true);"),
    'sales.log' => $pos("ini_set('error_log', APP_ROOT . '/logs/sales.log');"),
    'the CSP header' => $pos("header('Content-Security-Policy: ' . pm_route_csp());"),
    'the route decision' => $pos('pm_route_decide(PM_ENTRY_PAGE'),
    'the 302' => $pos("header('Location: ' . \$pmRoute['location'], true, 302);"),
    'sales/index.php' => $pos("require __DIR__ . '/../index.php';"),
];
$last = -1;
foreach ($order as $what => $at) {
    t_ok("entry.php: $what, in order", $at > $last);
    $last = max($last, $at);
}
t_ok('entry.php: the guard checks the script file name', str_contains($esrc, "basename((string)(\$_SERVER['SCRIPT_FILENAME'] ?? '')) !== PM_ENTRY_PAGE"));
t_ok('entry.php: a refused route stops', (bool)preg_match('/if \(\$pmRoute\[\'status\'\] !== 200\) \{\s*http_response_code\(\$pmRoute\[\'status\'\]\);\s*exit/', $esrc));
t_ok('entry.php: never sets its own Location from the request', substr_count($esrc, "header('Location:") === 1);
t_ok('entry.php: no PDF/mail library of the panel', !preg_match('#app/(pdf|mailer|billing_mail)\.php#', $esrc));

// --- S6: links and assets. No sales file names index.php (under public/ it is the PANEL dashboard).
$salesFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/sales', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($norm((string)$f), strlen($norm($root)) + 1);
    if (preg_match('#^sales/(vendor|data|output)/#', $rel) || !preg_match('/\.(php|js)$/', $rel)) {
        continue;
    }
    $salesFiles[$rel] = str_replace("\r\n", "\n", (string)file_get_contents((string)$f));
}
t_ok('sales files scanned', count($salesFiles) > 150);
$hits = [];
foreach ($salesFiles as $rel => $src) {
    foreach (explode("\n", $src) as $n => $line) {
        if (preg_match('/index.php/', $line)) { // the grep of the plan: "grep -rn index.php sales --exclude-dir=vendor"
            $hits[] = $rel . ':' . ($n + 1) . ': ' . trim($line);
        }
    }
}
t_eq('index.php is named only by entry.php (its comment and its require of sales/index.php)', [
    'sales/panel/entry.php:5: * everything here, and the sales/index.php it requires, runs at GLOBAL scope (the sales lib reads $GLOBALS[\'csrf\'] etc.).',
    'sales/panel/entry.php:47: require __DIR__ . \'/../index.php\';',
], $hits);
$webAsset = [];
foreach ($salesFiles as $rel => $src) {
    if (preg_match_all('#(?:src|href)=["\']assets/(?!sales/)|url\(assets/(?!sales/)|\'assets/\' \. basename#', $src, $m)) {
        $webAsset[] = $rel;
    }
}
t_eq('no web address points at assets/ itself (under public/ that is the PANEL\'s app.css/app.js)', [], $webAsset);
$idx = $salesFiles['sales/index.php'];
foreach (['app.css' => 'link rel="stylesheet" href="assets/sales/app.css?v=', 'app.js' => 'script src="assets/sales/app.js?v=', 'ui.js' => 'script src="assets/sales/ui.js?v='] as $what => $needle) {
    t_ok("sales/index.php loads $what from assets/sales/", substr_count($idx, $needle) === 1);
}
t_ok('the favicon goes through sales-image.php', str_contains($idx, "pm_h(pm_asset_url(pm_brand_asset(\$vb, 'favicon')))"));
t_ok('app.js posts to the page it is on, never a fixed file', substr_count($salesFiles['sales/assets/app.js'], 'fetch(location.pathname') === 7);
t_ok('the WhatsApp page posts to the page it is on', str_contains($salesFiles['sales/lib/view_whatsapp.php'], 'fetch(location.pathname, '));

// the web copies in public/assets/sales are the sales files, byte for byte; runtime pictures are never copied
$pub = $root . '/public/assets/sales';
$copies = ['app.css', 'app.js', 'ui.js'];
foreach (glob($root . '/sales/assets/fonts/*') as $f) {
    $copies[] = 'fonts/' . basename($f);
}
foreach ($copies as $c) {
    t_ok("public/assets/sales/$c is the same as sales/assets/$c", is_file("$pub/$c") && sha1_file("$pub/$c") === sha1_file($root . "/sales/assets/$c"));
}
$pubAll = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pub, FilesystemIterator::SKIP_DOTS)) as $f) {
    $pubAll[] = substr($norm((string)$f), strlen($norm($pub)) + 1);
}
sort($pubAll);
$want = array_merge($copies, ['sales.css']); // sales.css (S8) is made from app.css and scoped, not a byte copy: sales_css_scope_test.php checks it
sort($want);
t_eq('public/assets/sales holds only those copies and sales.css (no logo, signature or hero picture)', $want, $pubAll);
t_ok('the panel\'s own app.css is not the sales one', sha1_file($root . '/public/assets/app.css') !== sha1_file($pub . '/app.css'));

// redirects: pm_route_location sends each page to the entry that owns it, keeping pm_redirect's tab check
t_eq('a plain tab', 'sales-leads.php?tab=agents', pm_route_location('agents'));
t_eq('filters kept', 'sales-leads.php?tab=agents&status=all&lead=ab12', pm_route_location('agents&status=all&lead=ab12'));
t_eq('a Brand view with an anchor', 'brand.php?tab=social&view=studio#top', pm_route_location('social&view=studio#top'));
t_eq('an Insights view', 'insights.php?tab=social&view=results', pm_route_location('social&view=results'));
t_eq('a proposal page goes to sales.php (S10: the Billing note)', 'sales.php?tab=proposal', pm_route_location('proposal'));
t_eq('an unknown tab falls back to sales.php', 'sales.php?tab=zzz', pm_route_location('zzz'));
t_eq('a later tab= wins, as PHP reads it', 'sales-leads.php?tab=home&tab=agents', pm_route_location('home&tab=agents'));
t_eq('an address is never a target (urlencoded, sales.php)', 'sales.php?tab=https%3A%2F%2Fevil.example%2F', pm_route_location('https://evil.example/'));
t_eq('a header injection is urlencoded', 'sales.php?tab=agents%0D%0ALocation%3A+x', pm_route_location("agents\r\nLocation: x"));
t_eq('a trailing newline is refused by the tab check (D)', 'sales.php?tab=agents%0A', pm_route_location("agents\n"));
t_eq('brackets (view[]=) fail the tab check: urlencoded, sales.php', 'sales.php?tab=social%26view%5B%5D%3Dstudio', pm_route_location('social&view[]=studio'));
$lits = [];
foreach ($salesFiles as $rel => $src) {
    if (preg_match_all("/pm_redirect\\(\\s*'([^'\\\\]*)'\\s*[,)]/", $src, $m)) {
        foreach ($m[1] as $t) {
            $lits[$t] = $rel;
        }
    }
}
t_ok('literal pm_redirect targets found', count($lits) >= 20);
foreach ($lits as $t => $rel) {
    $loc = pm_route_location(pm_ui_moved($t));
    $entry = strtok($loc, '?');
    t_ok("pm_redirect('$t') ($rel) -> an entry ($entry)", array_key_exists($entry, PM_ROUTE_ENTRIES));
    parse_str((string)parse_url(explode('#', $loc)[0], PHP_URL_QUERY), $q);
    $owner = pm_route_entry((string)($q['tab'] ?? ''), is_string($q['view'] ?? null) ? $q['view'] : '');
    t_eq("pm_redirect('$t') lands on its owner", $owner ?? 'sales.php', $entry);
    t_eq("pm_redirect('$t') needs no second hop", 200, pm_route_decide($entry, 'GET', $q)['status']);
}
t_ok('sales/index.php loads the route map itself', str_contains($idx, "pm_routes_load();"));
t_ok('pm_redirect and the moved-page redirect use pm_route_location', str_contains($idx, "header('Location: ' . pm_route_location(\$tab));")
    && str_contains($idx, "header('Location: ' . pm_route_location(\$moved) . (\$keep ? '&' . http_build_query(\$keep) : ''));"));
t_eq('the sales header search opens Leads', 1, substr_count($salesFiles['sales/lib/ui.php'], "action=\"' . pm_h(pm_route_entry('agents') ?? 'sales.php') . '\""));

// staff emails: APP_URL (the ONE base) + '/' + the entry file
t_eq('email link: Leads', 'https://panel.example/sales-leads.php?tab=agents&lead=ab12', pm_route_link('https://panel.example/', 'agents&lead=ab12'));
t_eq('email link: Social inbox', 'https://panel.example/x/social.php?tab=social&view=inbox', pm_route_link('https://panel.example/x', 'social&view=inbox'));
t_eq('email link: Social playbook', 'https://panel.example/social.php?tab=social&view=growth', pm_route_link('https://panel.example', 'social&view=growth'));
t_eq('email link: no APP_URL, no link', '', pm_route_link('', 'agents'));
t_eq('email link: only slashes, no link', '', pm_route_link('///', 'agents'));
t_eq('pm_app_link with no APP_URL (empty env): no link', '', pm_app_link('agents&lead=ab12'));
foreach (['sales/lib/outbound.php' => 1, 'sales/lib/poll_run.php' => 2, 'sales/lib/sx_inbound.php' => 2] as $rel => $n) {
    t_eq("$rel builds its email links with pm_app_link", $n, substr_count($salesFiles[$rel], 'pm_app_link('));
    t_ok("$rel has no hand-built page address", !preg_match('#\$app\s*\.\s*\'/|\$app/|pm_app_url\(\)\s*\.\s*\'/#', $salesFiles[$rel]));
}
// the route map loads by itself where no entry file ran (poll_run, send_due, fb_connect.php), and never twice
foreach (['cli' => false, 'entry' => true] as $mode => $loadedFirst) {
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $env = $base + ['PM_ENV_FILE' => $tmp . '/empty.env', 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out', 'PM_TEST' => '1'];
    $p = proc_open([PHP_BINARY, __FILE__, '--child', $mode], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    $j = json_decode($out, true);
    t_ok("child $mode ran on the temp data folder" . ($code !== 0 || !is_array($j) ? " (exit $code: $out $err)" : ''), $code === 0 && is_array($j) && $j['data'] === $tmp . '/data');
    t_eq("child $mode: the route map was " . ($loadedFirst ? 'loaded by the entry' : 'not loaded'), $loadedFirst, $j['before'] ?? null);
    t_eq("child $mode: pm_app_link with no APP_URL is ''", '', $j['link'] ?? null);
    t_eq("child $mode: loaded once, usable", [true, 'sales-settings.php', 'brand.php?tab=social&view=studio'], [$j['after'] ?? null, $j['settings'] ?? null, $j['loc'] ?? null]);
}

t_ok('the Facebook return goes to Sales settings', str_contains($salesFiles['sales/lib/fb_oauth.php'], "pm_routes_load();\n"
    . '    $back = rtrim((string)$s[\'origin\'], \'/\') . \'/\' . (pm_route_entry(\'settings\') ?? \'sales.php\') . \'?tab=settings&section=connections&brand=\''));
t_eq('settings is owned by sales-settings.php', 'sales-settings.php', pm_route_entry('settings'));

// ============ S10: billing out (hide, not delete), panel mode
foreach ([
    [['action' => 'proposal', 'do' => 'email'], true, 'proposal send'], [['action' => 'proposal'], true, 'proposal, any do'], [['action' => 'reuse', 'i' => '0'], true, 'reuse into a proposal'],
    [['action' => 'clear'], true, 'clear the proposal form'], [['action' => 'template'], true, 'template save'], [['action' => 'lines', 'line' => 'it'], true, 'line wording'],
    [['action' => 'reset_line', 'line' => 'it'], true, 'line wording put back'], [['action' => 'admin_delete', 'what' => 'proposal', 'i' => '0'], true, 'history remove'],
    [['action' => 'agents', 'do' => 'proposal', 'id' => 'x'], true, 'lead -> proposal'], [['action' => 'agents', 'do' => 'lookup', 'proposal' => '1'], true, 'AI-found lead -> proposal'],
    [['action' => 'agents', 'do' => 'lookup'], false, 'a plain lead lookup'], [['action' => 'agents', 'do' => 'lookup', 'proposal' => ''], false, 'a lookup with proposal unticked'],
    [['action' => 'admin_delete', 'what' => 'leads'], false, 'deleting leads'], [['action' => 'admin_delete', 'what' => ['proposal']], false, 'what as an array (no branch matches it)'],
    [['action' => ['proposal']], false, 'action as an array (no branch matches it)'], [['action' => 'settings'], false, 'a settings save'], [[], false, 'no action'],
    [['action' => 'agents', 'do' => 'note'], false, 'a lead note'], [['action' => 'Proposal'], false, 'another case (the front controller compares exactly)'],
] as [$post, $want, $what]) {
    t_eq("billing POST predicate: $what", $want, pm_route_billing_post($post));
}
$srcIdx = (string)file_get_contents($root . '/sales/index.php');
$gPos = strpos($srcIdx, "if (defined('PM_PANEL') && pm_route_billing_post(\$_POST)) {");
t_ok('index.php refuses the billing POSTs in panel mode', $gPos !== false);
t_ok('the refusal comes after the csrf check and before every action branch', $gPos > strpos($srcIdx, "if (!hash_equals(\$csrf, (string)(\$_POST['csrf'] ?? '')))")
    && $gPos < strpos($srcIdx, "if (\$action === 'mail_log')") && $gPos < strpos($srcIdx, "if (\$action === 'proposal') {"));
t_ok('the library is kept (L2 deletes later): pm_template, pm_build_pdf, pm_record_save, pm_adm_delete_proposal still defined',
    str_contains((string)file_get_contents($root . '/sales/lib/store.php'), 'function pm_template(') && str_contains((string)file_get_contents($root . '/sales/lib/pdf.php'), 'function pm_build_pdf(')
    && str_contains((string)file_get_contents($root . '/sales/lib/store.php'), 'function pm_record_save(') && str_contains((string)file_get_contents($root . '/sales/lib/sx_admin.php'), 'function pm_adm_delete_proposal('));

// the registry and the sign link: a child per mode, on a temp env that HAS an APP_URL (with none, the link is '' anyway and proves nothing)
file_put_contents($tmp . '/app.env', "APP_URL=https://panel.example\n");
$navRun = function (string $mode) use ($tmp): ?array {
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $env = $base + ['PM_ENV_FILE' => $tmp . '/app.env', 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out', 'PM_TEST' => '1'];
    $p = proc_open([PHP_BINARY, __FILE__, '--navchild', $mode], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    $j = json_decode($out, true);
    return is_array($j) && ($j['data'] ?? '') === $tmp . '/data' ? $j : null;
};
$navP = $navRun('panel');
$navS = $navRun('standalone');
t_ok('nav children ran on the temp data folder', $navP !== null && $navS !== null);
t_eq('both children read the temp APP_URL', ['https://panel.example', 'https://panel.example'], [$navP['app'] ?? null, $navS['app'] ?? null]);
t_eq('panel mode: pm_sign_url() is empty even with an APP_URL', '', $navP['sign'] ?? null);
t_eq('standalone: pm_sign_url() still builds the link (unchanged)', 'https://panel.example/sign.php?t=' . str_repeat('a', 32), $navS['sign'] ?? null);
t_eq('panel mode: the Sales department has no Proposals group', ['Pipeline'], $navP['groups']['sales'] ?? null);
t_eq('panel mode: no nav page is a proposal, history or template page', [], array_values(preg_grep('/tab=(proposal|history|template)(&|$)/', (array)($navP['hrefs'] ?? []))));
t_eq('standalone: the Proposals group is still there', ['Pipeline', 'Proposals'], $navS['groups']['sales'] ?? null);
t_eq('panel mode: every other department is unchanged', array_diff_key((array)($navS['groups'] ?? []), ['sales' => 1]), array_diff_key((array)($navP['groups'] ?? []), ['sales' => 1]));

// the real front controller in panel mode (scripts/tests/sales_page_child.php), sending, process and network functions disabled
$off = 'exec,popen,proc_open,shell_exec,passthru,system,mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,checkdnsrr,dns_get_record,gethostbyname,gethostbynamel,imap_open';
$page = function (string $method, string $query, array $post = []) use ($tmp, $off): array {
    $base = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'PATH', 'Path', 'WINDIR', 'windir', 'HOME'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = getenv($k);
        }
    }
    $env = $base + ['PM_ENV_FILE' => $tmp . '/empty.env', 'PM_DATA_DIR' => $tmp . '/data', 'PM_OUT_DIR' => $tmp . '/out', 'PM_TEST' => '1'];
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'disable_functions=' . $off, __DIR__ . '/sales_page_child.php', $tmp, $tmp . '/empty.env', $method, $query, json_encode($post)],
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
if ($page('PROBE', '')['probe'] !== 'GUARD-OK') { // the page child's guard, before any page runs
    echo "STOP: the page child's PM_DATA / PM_OUT is not the temp folder\n";
    exit(1);
}
t_ok('the page child guard: PM_DATA and PM_OUT are the temp folders', true);
/** Every file under the temp data and output folders with its hash, minus the activity log (data/audit: it records each request). */
$snap = function () use ($tmp): array {
    $o = [];
    foreach (['data', 'out'] as $sub) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp . '/' . $sub, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = $sub . '/' . strtr(substr($f->getPathname(), strlen($tmp . '/' . $sub) + 1), chr(92), '/');
            if (!str_starts_with($rel, 'data/audit/')) {
                $o[$rel] = sha1_file($f->getPathname());
            }
        }
    }
    ksort($o);
    return $o;
};
$histRow = ['ref' => 'PM-2026-001', 'when' => '2026-12-01 10:00', 'business' => 'Test Co', 'contact' => 'Ann', 'package' => 'Basic', 'setup' => 100000, 'monthly' => 50000,
    'currency' => 'MWK', 'status' => 'Downloaded', 'file' => 'PM-2026-001.pdf', 'proposal' => ['business' => 'Test Co', 'package' => 0, 'email' => 'ann@example.com']];
file_put_contents($tmp . '/data/history.json', json_encode([$histRow]));
$page('GET', 'tab=home'); // the first request seeds the default files (template, settings): the snapshots start after it
foreach (['tab=proposal', 'tab=history', 'tab=template', 'tab=zzz', 'tab=proposal&brand=travel'] as $q) {
    $r = $page('GET', $q);
    $html = (string)$r['html'];
    t_eq("[$q] PM_DATA is the temp folder", $tmp . '/data', $r['data']);
    t_eq("[$q] no PHP warning, notice or fatal", [[], ''], [$r['errors'], $r['fatal']]);
    t_ok("[$q] the note: proposals and quotations now live in Billing", str_contains($html, 'Proposals and quotations now live in Billing.'));
    t_ok("[$q] the note links to invoices.php", str_contains($html, '<a class="btn primary" href="invoices.php">'));
    t_ok("[$q] no proposal form, history list, template editor, reuse or remove button", !preg_match('/name="action" value="(proposal|reuse|clear|template|lines|reset_line)"|class="grid hist"|PM-2026-001|name="tpl\[/', $html));
    t_ok("[$q] the panel shell drew it", str_starts_with($html, '[[HEAD:') && str_ends_with($html, '[[FOOT]]'));
}
$r = $page('GET', 'tab=agents');
t_ok('[tab=agents] a normal page is not the note', !str_contains((string)$r['html'], 'now live in Billing') && $r['errors'] === [] && $r['fatal'] === '');

$refusal = ['err', 'Proposals and quotations now live in Billing. Nothing was created, sent or saved here.'];
$before = $snap();
t_ok('the seeded history row is there before the POSTs', str_contains((string)@file_get_contents($tmp . '/data/history.json'), 'PM-2026-001'));
foreach ([
    'proposal send (email)' => ['action' => 'proposal', 'do' => 'email', 'business' => 'Test Co', 'email' => 'ann@example.com', 'package' => '0', 'setup' => '100000', 'monthly' => '50000'],
    'proposal download (PDF)' => ['action' => 'proposal', 'do' => 'download', 'business' => 'Test Co', 'package' => '0'],
    'proposal: save standard prices' => ['action' => 'proposal', 'do' => 'save_prices', 'package' => '0', 'setup' => '1', 'monthly' => '1'],
    'reuse into a proposal' => ['action' => 'reuse', 'i' => '0'],
    'template save' => ['action' => 'template', 'tpl' => ['title' => 'Changed']],
    'line wording' => ['action' => 'lines', 'line' => (string)(array_key_first(function_exists('pm_line_names') ? pm_line_names() : []) ?? 'it'), 'ln' => ['intro' => 'Changed']],
    'line wording put back' => ['action' => 'reset_line', 'line' => 'it'],
    'history remove' => ['action' => 'admin_delete', 'what' => 'proposal', 'i' => '0', 'back' => 'history'],
    'lead -> proposal' => ['action' => 'agents', 'do' => 'proposal', 'id' => 'x'],
    'AI-found lead -> proposal' => ['action' => 'agents', 'do' => 'lookup', 'proposal' => '1', 'biz' => 'Test Co', 'brand' => 'promanaged'],
] as $what => $post) {
    $r = $page('POST', 'tab=proposal', $post);
    t_eq("POST $what: refused with the Billing note", $refusal, $r['session']['pm_flash'] ?? null);
    t_eq("POST $what: no PHP warning, notice or fatal", [[], ''], [$r['errors'], $r['fatal']]);
    t_ok("POST $what: no draft put in the session", !isset($r['session']['draft']));
    t_ok("POST $what: the panel session kept (admin_id)", ($r['session']['admin_id'] ?? null) === 5);
    t_eq("POST $what: nothing written (data and output folders, minus the activity log)", $before, $snap());
}
t_eq('no PDF was made', [], array_values(array_filter(array_keys($snap()), fn($k) => str_starts_with($k, 'out/'))));
t_ok('the history row is still there', str_contains((string)file_get_contents($tmp . '/data/history.json'), 'PM-2026-001'));
$r = $page('POST', 'tab=proposal', ['action' => 'proposal', 'do' => 'email', 'csrf' => 'wrong']);
t_ok('control: a bad csrf token is turned away by the csrf check, not the Billing note', ($r['session']['pm_flash'] ?? null) !== $refusal && isset($r['session']['pm_flash']));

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

t_done('sales_route_test');
