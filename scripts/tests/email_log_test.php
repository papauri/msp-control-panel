<?php
// Outbox "Sent" tab (app/email_log.php). Pure tests only: no database, no network, nothing is sent.
//   php scripts/tests/email_log_test.php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/billing_mail.php';
require __DIR__ . '/../../app/email_log.php';

$kinds = ['invoice', 'quote', 'maintenance', 'password_reset'];

// --- LIKE escaping: \ % _ are literal ---
t_eq('plain term wrapped in %', '%anna%', email_log_like('anna'));
t_eq('percent escaped', '%100\\%%', email_log_like('100%'));
t_eq('underscore escaped', '%a\\_b%', email_log_like('a_b'));
t_eq('backslash escaped', '%a\\\\b%', email_log_like('a\\b'));

// --- No filters ---
$f = email_log_filter([], $kinds);
t_eq('no filters: where is neutral', '1=1', $f['where']);
t_eq('no filters: no args', [], $f['args']);
t_eq('no filters: empty q/business/kind', ['', '', ''], [$f['q'], $f['business'], $f['kind']]);

// --- q: searches to_email and subject, escaped, as arguments only ---
$f = email_log_filter(['q' => '50%_off'], $kinds);
t_eq('q: where', '(l.to_email LIKE ? OR l.subject LIKE ?)', $f['where']);
t_eq('q: both args escaped', ['%50\\%\\_off%', '%50\\%\\_off%'], $f['args']);
$f = email_log_filter(['q' => "x' OR 1=1 --"], $kinds);
t_ok('q: the text is never in the SQL', !str_contains($f['where'], 'OR 1=1') && !str_contains($f['where'], "x'"));
t_eq('q: kept as an argument', "%x' OR 1=1 --%", $f['args'][0]);
$f = email_log_filter(['q' => '  anna  '], $kinds);
t_eq('q: trimmed', 'anna', $f['q']);
$f = email_log_filter(['q' => str_repeat('a', 250)], $kinds);
t_eq('q: capped at 100 characters', 100, mb_strlen($f['q']));
$f = email_log_filter(['q' => str_repeat('é', 250)], $kinds);
t_eq('q: cap counts characters, not bytes', 100, mb_strlen($f['q']));
$f = email_log_filter(['q' => "a\0b\x07c"], $kinds);
t_eq('q: control characters dropped', 'abc', $f['q']);
$f = email_log_filter(['q' => ['x']], $kinds);
t_eq('q: an array is ignored', '1=1', $f['where']);
$f = email_log_filter(['q' => '   '], $kinds);
t_eq('q: blank is no search', '1=1', $f['where']);

// --- business: id, none, junk ---
$f = email_log_filter(['business' => '7'], $kinds);
t_eq('business id: where', '(l.tenant_id = ? OR c.tenant_id = ?)', $f['where']);
t_eq('business id: args as ints', [7, 7], $f['args']);
t_eq('business id: kept for the form', '7', $f['business']);
$f = email_log_filter(['business' => 'none'], $kinds);
t_eq('business none: rows with neither', '(l.tenant_id IS NULL AND c.tenant_id IS NULL)', $f['where']);
t_eq('business none: no args', [], $f['args']);
foreach (['0', '-1', '7 OR 1=1', '1.5', 'abc', '', '12345678901', ' '] as $bad) {
    $f = email_log_filter(['business' => $bad], $kinds);
    t_eq('business ignored: ' . var_export($bad, true), '1=1', $f['where']);
}
t_eq('business array ignored', '1=1', email_log_filter(['business' => ['1']], $kinds)['where']);
t_eq('business leading zeros normalised', '7', email_log_filter(['business' => '007'], $kinds)['business']);

// --- kind: only a value that exists in the log ---
$f = email_log_filter(['kind' => 'maintenance'], $kinds);
t_eq('kind: where', 'l.kind = ?', $f['where']);
t_eq('kind: arg', ['maintenance'], $f['args']);
foreach (['key', 'INVOICE', "invoice' OR '1'='1", 'invoic', ''] as $bad) {
    $f = email_log_filter(['kind' => $bad], $kinds);
    t_eq('kind not in the list is ignored: ' . var_export($bad, true), '1=1', $f['where']);
    t_eq('kind ignored: empty kind kept', '', $f['kind']);
}
t_eq('kind array ignored', '1=1', email_log_filter(['kind' => ['invoice']], $kinds)['where']);
t_eq('kind with an empty known list is ignored', '1=1', email_log_filter(['kind' => 'invoice'], [])['where']);

// --- All together: order and argument alignment ---
$f = email_log_filter(['q' => 'a_b', 'business' => '3', 'kind' => 'invoice'], $kinds);
t_eq('combined where', '(l.to_email LIKE ? OR l.subject LIKE ?) AND (l.tenant_id = ? OR c.tenant_id = ?) AND l.kind = ?', $f['where']);
t_eq('combined args line up with the placeholders', ['%a\\_b%', '%a\\_b%', 3, 3, 'invoice'], $f['args']);
t_eq('placeholder count equals argument count', substr_count($f['where'], '?'), count($f['args']));

// --- Labels ---
t_eq('maintenance label', 'Maintenance notice', email_log_kind_label('maintenance'));
t_eq('problem report label', 'Problem report', email_log_kind_label('problem_report'));
t_eq('password reset label', 'Password reset link', email_log_kind_label('password_reset'));
t_eq('password changed label', 'Password changed notice', email_log_kind_label('password_changed'));
t_eq('billing kinds use the billing label', billing_mail_kind_label('thank_you_payment'), email_log_kind_label('thank_you_payment'));
t_eq('invoice label', 'Invoice', email_log_kind_label('invoice'));
t_eq('unknown kind gets plain words', 'Something new', email_log_kind_label('something_new'));

// --- Read-only and key emails stay unlogged ---
$src = (string)file_get_contents(__DIR__ . '/../../app/email_log.php');
t_ok('the module only reads (no INSERT/UPDATE/DELETE/REPLACE)', !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|DROP|ALTER)\b/', preg_replace('#//.*#', '', $src)));
$page = (string)file_get_contents(__DIR__ . '/../../public/outbox.php');
$start = (int)strpos($page, "elseif (\$tab === 'sent')");
$end = (int)strpos($page, "\n} else {\n    \$rows = outbox_list(\$pdo, ['sent'");
$sentBranch = $end > $start ? substr($page, $start, $end - $start) : '';
t_ok('the Sent branch was found', strlen($sentBranch) > 500);
t_ok('the Sent tab has no form that posts', !str_contains($sentBranch, 'method="post"') && !str_contains($sentBranch, 'csrf_field'));
t_ok('the Sent tab has no buttons that send or delete', !str_contains($sentBranch, 'name="action"') && !str_contains($sentBranch, 'Delete'));
t_ok('key emails are still not logged', !str_contains((string)file_get_contents(__DIR__ . '/../../app/key_mail.php'), 'INSERT INTO cp_email_log'));

t_done('email_log_test');
