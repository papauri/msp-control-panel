<?php
// The sales stylesheet inside the panel (SALES_MERGE_PLAN.md S8). Pure: reads two CSS files, nothing else.
// public/assets/sales/sales.css must not be able to restyle any panel page: every selector starts with .sales-app (also inside
// @media / @supports / @container), nothing styles html, body or :root, and the panel's own public/assets/app.css is only read.
// It must also follow the panel's look: no gradient, halo or blur, only custom properties that exist, none set to itself.
//   php scripts/tests/sales_css_scope_test.php

require __DIR__ . '/_harness.php';
$root = dirname(__DIR__, 2);
$file = $root . '/public/assets/sales/sales.css';
t_ok('public/assets/sales/sales.css exists', is_file($file));
$css = (string)@file_get_contents($file);
$panel = (string)@file_get_contents($root . '/public/assets/app.css');
t_ok('the panel stylesheet public/assets/app.css is there to read', $panel !== '');

/** Splits a selector list at the commas that are not inside (), [] or a string. */
function sc_split(string $sel): array
{
    $out = [];
    $cur = '';
    $paren = $bracket = 0;
    $q = '';
    for ($i = 0, $n = strlen($sel); $i < $n; $i++) {
        $c = $sel[$i];
        if ($q !== '') {
            $cur .= $c;
            if ($c === '\\') {
                $cur .= $sel[++$i] ?? '';
            } elseif ($c === $q) {
                $q = '';
            }
            continue;
        }
        if ($c === '"' || $c === "'") {
            $q = $c;
        } elseif ($c === '(') {
            $paren++;
        } elseif ($c === ')') {
            $paren--;
        } elseif ($c === '[') {
            $bracket++;
        } elseif ($c === ']') {
            $bracket--;
        } elseif ($c === ',' && $paren === 0 && $bracket === 0) {
            $out[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') {
        $out[] = trim($cur);
    }
    return $out;
}

/**
 * Walks a stylesheet (comments already removed) into rules: ['selectors' => [...], 'body' => string, 'at' => '@media ...'|''] and at-rules.
 * Block at-rules that hold rules are walked into; @keyframes bodies are kept raw (their steps are not selectors).
 */
function sc_walk(string $css, string $at, array &$rules, array &$atRules): void
{
    $i = 0;
    $n = strlen($css);
    while ($i < $n) {
        while ($i < $n && ctype_space($css[$i])) {
            $i++;
        }
        if ($i >= $n) {
            break;
        }
        $j = $i;
        $paren = $bracket = 0;
        $q = '';
        while ($j < $n) {
            $c = $css[$j];
            if ($q !== '') {
                if ($c === '\\') {
                    $j++;
                } elseif ($c === $q) {
                    $q = '';
                }
            } elseif ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '(') {
                $paren++;
            } elseif ($c === ')') {
                $paren--;
            } elseif ($c === '[') {
                $bracket++;
            } elseif ($c === ']') {
                $bracket--;
            } elseif ($paren === 0 && $bracket === 0 && ($c === '{' || $c === ';')) {
                break;
            }
            $j++;
        }
        $prelude = trim(substr($css, $i, $j - $i));
        if (($css[$j] ?? '') === ';') {
            $atRules[] = $prelude; // @import, @charset
            $i = $j + 1;
            continue;
        }
        $depth = 1;
        $k = $j + 1;
        $q = '';
        while ($k < $n && $depth > 0) {
            $c = $css[$k];
            if ($q !== '') {
                if ($c === '\\') {
                    $k++;
                } elseif ($c === $q) {
                    $q = '';
                }
            } elseif ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
            }
            $k++;
        }
        $body = substr($css, $j + 1, $k - $j - 2);
        if (str_starts_with($prelude, '@')) {
            $atRules[] = $prelude;
            if (preg_match('/^@(media|supports|container)\b/', $prelude)) {
                sc_walk($body, $prelude, $rules, $atRules);
            } elseif (preg_match('/^@keyframes\b/', $prelude)) {
                $rules[] = ['selectors' => [], 'body' => $body, 'at' => $prelude, 'keyframes' => true];
            }
        } else {
            $rules[] = ['selectors' => sc_split($prelude), 'body' => $body, 'at' => $at];
        }
        $i = $k;
    }
}

$allComments = [];
preg_match_all('#/\*.*?\*/#s', $css, $allComments);
$bare = (string)preg_replace('#/\*.*?\*/#s', '', $css);
$rules = [];
$atRules = [];
sc_walk($bare, '', $rules, $atRules);
t_ok('the stylesheet has rules (a real file, not an empty one)', count($rules) > 500);

// ---------- scope ----------
$bad = [];
$selectorCount = 0;
foreach ($rules as $r) {
    foreach ($r['selectors'] as $s) {
        $selectorCount++;
        if (!($s === '.sales-app' || preg_match('/^\.sales-app(?![\w-])/', $s))) {
            $bad[] = $s;
        }
    }
}
t_eq('every selector starts with .sales-app (inside @media / @supports / @container too)', [], array_slice($bad, 0, 5));
t_ok('there are selectors to check', $selectorCount > 800);
$global = [];
foreach ($rules as $r) {
    foreach ($r['selectors'] as $s) {
        if (preg_match('/(^|[\s>+~(,])(html|body|main|head)(?![\w-])|:root/', $s)) {
            $global[] = $s;
        }
    }
}
t_eq('no selector names html, body, main or :root (the panel draws those)', [], array_slice($global, 0, 5));
$shell = [];
foreach ($rules as $r) {
    foreach ($r['selectors'] as $s) {
        if (preg_match('/\.(topbar|apprail|navdd|navitem|appname|topsearch|side-[a-z]+|sidebar|content|app|mobilebar|nav-toggle|crumb)(?![\w-])/', $s)) {
            $shell[] = $s;
        }
    }
}
t_eq('no rule for the panel\'s own shell classes (sales topbar and rail are not drawn; the panel owns .sidebar, .content, .crumb)', [], array_slice($shell, 0, 5));
$kf = [];
foreach ($rules as $r) {
    if (!empty($r['keyframes']) && !preg_match('/^@keyframes sa-[a-z]+$/', $r['at'])) {
        $kf[] = $r['at'];
    }
}
t_eq('@keyframes names are prefixed sa- (they are global: a panel animation of the same name would be replaced)', [], $kf);
$rogue = array_values(array_filter($atRules, fn($a) => !preg_match('/^@(media|supports|container|keyframes sa-[a-z]+)\b/', $a)));
t_eq('no @import, @font-face, @charset or other global at-rule', [], $rogue);

// ---------- the panel's look ----------
t_eq('no gradient anywhere, comments included', 0, preg_match_all('/gradient/i', $css));
t_eq('no blur, halo or shimmer (backdrop-filter, blur(, shine)', 0, preg_match_all('/backdrop-filter|blur\(|shine|shimmer|glow/i', $css));
$halo = [];
foreach ($rules as $r) {
    if (preg_match_all('/box-shadow\s*:\s*0\s+0\s+(\d+)px\s+(\d+)?\s*[^;}]*rgba/i', $r['body'], $m)) {
        $halo[] = implode(',', $r['selectors']);
    }
}
t_eq('no soft halo box-shadow in a colour (0 0 Npx rgba)', [], $halo);
t_eq('no @font-face: the panel\'s Manrope is the font', 0, preg_match_all('/@font-face/', $css));

// ---------- custom properties ----------
// what the panel defines (read only) and what this file defines
preg_match_all('/(--[a-z0-9-]+)\s*:/i', $panel, $pm);
$panelVars = array_unique($pm[1]);
preg_match_all('/(--[a-z0-9-]+)\s*:/i', $bare, $sm);
$salesVars = array_unique($sm[1]);
t_ok('the panel defines its tokens (--accent, --radius, --font ...)', in_array('--accent', $panelVars, true) && in_array('--radius', $panelVars, true) && in_array('--font', $panelVars, true));
preg_match_all('/var\(\s*(--[a-z0-9-]+)\s*([,)])/i', $bare, $um, PREG_SET_ORDER);
$undefined = [];
foreach ($um as $u) {
    if ($u[2] === ')' && !in_array($u[1], $panelVars, true) && !in_array($u[1], $salesVars, true) && !in_array($u[1], ['--bz'], true)) { // --bz: set inline by view_home.php, one colour per business
        $undefined[$u[1]] = true; // used with no fallback and defined nowhere
    }
}
t_eq('every custom property used (without a fallback) is defined by the panel or by this file', [], array_keys($undefined));
$self = [];
foreach ($rules as $r) {
    if (preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;}]*)/i', $r['body'], $dm, PREG_SET_ORDER)) {
        foreach ($dm as $d) {
            if (preg_match('/var\(\s*' . preg_quote($d[1], '/') . '\s*[,)]/', $d[2])) {
                $self[] = $d[1];
            }
        }
    }
}
t_eq('no custom property is set to itself (that makes it invalid)', [], $self);
$tokenRule = null;
foreach ($rules as $r) {
    if ($r['selectors'] === ['.sales-app'] && str_contains($r['body'], '--dept')) {
        $tokenRule = $r['body'];
        break;
    }
}
t_ok('the token block is on .sales-app', $tokenRule !== null);
foreach (['--dept' => 'var(--accent)', '--r-ctl' => 'var(--radius-s)', '--r-card' => 'var(--radius)', '--ctl' => 'var(--control-h)', '--display' => 'var(--font-display)', '--line-strong' => 'var(--field-line)'] as $name => $val) {
    t_ok("$name is mapped to the panel's $val", $tokenRule !== null && preg_match('/' . preg_quote($name, '/') . '\s*:\s*' . preg_quote($val, '/') . '\s*;/', $tokenRule) === 1);
}
foreach (['--bg', '--surface', '--surface-2', '--line', '--ink', '--ink-2', '--muted', '--accent', '--font', '--s-1', '--s-6'] as $name) {
    t_ok("the panel's $name is inherited, not set again", $tokenRule !== null && !preg_match('/(^|[;\s{])' . preg_quote($name, '/') . '\s*:/', $tokenRule));
}

// ---------- the other stylesheets stay as they are ----------
t_ok('the panel stylesheet has no sales rule in it', !str_contains($panel, '.sales-app'));

t_done('sales_css_scope_test');
