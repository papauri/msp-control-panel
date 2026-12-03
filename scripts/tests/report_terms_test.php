<?php
// Report a problem, licence terms, What's new and banners (app/report_terms.php, 2026-12-03). Pure: no database, no network,
// nothing sent. The checks must match the hotel's so the panel never sends a value the hotel would drop
// (.claude/SPEC_2026-12-03_report-terms-whatsnew.md).
//   php scripts/tests/report_terms_test.php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/vendor.php';
require __DIR__ . '/../../app/report_terms.php';
require __DIR__ . '/../../app/email_templates.php';

// ── multi-line text (terms text, What's new body) ──
t_eq('CRLF becomes LF', "a\nb", rt_clean_multiline("a\r\nb", 100));
t_eq('lone CR becomes LF', "a\nb", rt_clean_multiline("a\rb", 100));
t_eq('tab refused', null, rt_clean_multiline("a\tb", 100));
t_eq('NUL refused', null, rt_clean_multiline("a\x00b", 100));
t_eq('DEL refused', null, rt_clean_multiline("a\x7Fb", 100));
t_eq('invalid UTF-8 refused', null, rt_clean_multiline("caf\xC3\x28", 100));
t_eq('empty refused', null, rt_clean_multiline("  \n ", 100));
t_eq('20000 bytes accepted', 20000, strlen((string)rt_clean_multiline(str_repeat('a', 20000), RT_TERMS_MAX)));
t_eq('20001 bytes refused', null, rt_clean_multiline(str_repeat('a', 20001), RT_TERMS_MAX));
t_eq('19999 + a 2-byte character = 20001 bytes refused', null, rt_clean_multiline(str_repeat('a', 19999) . "\u{00E9}", RT_TERMS_MAX));
t_eq('19998 + a 2-byte character = 20000 bytes accepted', 20000, strlen((string)rt_clean_multiline(str_repeat('a', 19998) . "\u{00E9}", RT_TERMS_MAX)));
t_eq('form text: tabs become spaces', "a b\nc", rt_form_text("a\tb\r\nc"));

// ── links ──
t_eq('no link', '', rt_valid_link(''));
t_eq('https link', 'https://example.com/x?a=1', rt_valid_link('https://example.com/x?a=1'));
t_eq('http link refused', null, rt_valid_link('http://example.com'));
t_eq('javascript refused', null, rt_valid_link('javascript:alert(1)'));
t_eq('quote in link refused', null, rt_valid_link('https://e.com/"x'));
t_eq('256 bytes refused', null, rt_valid_link('https://e.com/' . str_repeat('a', 242)));

// ── hotel text cut ──
t_eq('cut on a character boundary', str_repeat('a', 119), rt_cut(str_repeat('a', 119) . "\u{00E9}", 120));
t_eq('control characters to spaces, one line', 'a b', rt_cut("a\n\tb", 50));
t_eq('multi keeps newlines', "a\nb", rt_cut("a\r\nb", 50, true));
t_eq('not a string = empty', '', rt_cut(['x'], 50));
t_ok('invalid UTF-8 repaired (json_encode works)', json_encode(rt_cut("caf\xC3\x28", 50)) !== false);

// ── problem report ──
$ok = rt_clean_report(['subject' => 'Till froze', 'message' => "It froze\r\nat 10:00", 'page' => '/admin/pos.php',
    'user' => ['name' => 'Ann', 'username' => 'ann', 'role' => 'manager', 'email' => 'ann@example.com'], 'version' => '2026.12.1',
    'errors' => array_fill(0, 15, 'TypeError: x is null')]);
t_ok('valid report kept', is_array($ok) && $ok['subject'] === 'Till froze' && $ok['message'] === "It froze\nat 10:00");
t_eq('errors capped at 10', 10, count($ok['errors'] ?? []));
t_eq('reporter fields', ['Ann', 'ann', 'manager', 'ann@example.com'], [$ok['reporter_name'], $ok['reporter_username'], $ok['reporter_role'], $ok['reporter_email']]);
t_eq('missing subject = bad request', null, rt_clean_report(['message' => 'x']));
t_eq('spaces-only message = bad request', null, rt_clean_report(['subject' => 'x', 'message' => "  \n "]));
t_eq('subject not a string = bad request', null, rt_clean_report(['subject' => 5, 'message' => 'x']));
t_eq('report not an object = bad request', null, rt_clean_report('hello'));
$long = rt_clean_report(['subject' => str_repeat('s', 500), 'message' => str_repeat('m', 9000), 'errors' => [str_repeat('e', 400), 7, '']]);
t_eq('long subject cut to 120 bytes', 120, strlen($long['subject']));
t_eq('long message cut to 4000 bytes', 4000, strlen($long['message']));
t_eq('error cut to 300, non-strings and empties dropped', [300], array_map('strlen', $long['errors']));
t_eq('missing optional fields are empty', ['', '', ''], [$long['page'], $long['reporter_name'], $long['version']]);

// ── terms_accepted from the hotel ──
$now = 1765000000;
t_eq('valid acceptance', ['version' => 2, 'by' => 'Jane Admin', 'at' => $now - 60], rt_clean_terms_accepted(['version' => 2, 'by' => 'Jane Admin', 'at' => $now - 60], $now));
t_eq('version 0 refused', null, rt_clean_terms_accepted(['version' => 0, 'by' => 'x', 'at' => $now], $now));
t_eq('version as string refused', null, rt_clean_terms_accepted(['version' => '1', 'by' => 'x', 'at' => $now], $now));
t_eq('empty by refused', null, rt_clean_terms_accepted(['version' => 1, 'by' => "\n", 'at' => $now], $now));
t_eq('future at replaced by now', $now, rt_clean_terms_accepted(['version' => 1, 'by' => 'x', 'at' => $now + 2 * 86400], $now)['at']);
t_eq('missing at = now', $now, rt_clean_terms_accepted(['version' => 1, 'by' => 'x'], $now)['at']);
t_eq('by cut to 120 bytes, control chars gone', 'a b', rt_clean_terms_accepted(['version' => 1, 'by' => "a\x01b", 'at' => $now], $now)['by']);

// ── report_problem ──
t_eq('before migration 018: left out', null, rt_report_problem_field(['id' => 1]));
t_eq('on, all', ['enabled' => true, 'who' => 'all'], rt_report_problem_field(['report_enabled' => '1', 'report_who' => 'all']));
t_eq('off, managers', ['enabled' => false, 'who' => 'managers'], rt_report_problem_field(['report_enabled' => 0, 'report_who' => 'managers']));
t_eq('unknown who = all', 'all', rt_report_problem_field(['report_enabled' => 1, 'report_who' => 'owners'])['who']);

// ── terms ──
$row = ['version' => '3', 'title' => 'Software licence terms', 'body' => "Line 1\r\nLine 2", 'published_at' => '2026-12-04 09:15:00'];
t_eq('nothing published = null', null, rt_terms_field(null, false));
t_eq('not accepted: text sent', ['version' => 3, 'title' => 'Software licence terms', 'published' => '2026-12-04', 'accepted' => false, 'text' => "Line 1\nLine 2"], rt_terms_field($row, false));
t_eq('accepted: text still sent (spec change 2026-12-03)', "Line 1\nLine 2", rt_terms_field($row, true)['text']);
t_eq('accepted: accepted true', true, rt_terms_field($row, true)['accepted']);
$threw = false;
try {
    rt_terms_field(['version' => 1, 'title' => "Bad\ttitle", 'body' => 'x', 'published_at' => '2026-12-04 00:00:00'], false);
} catch (RuntimeException $e) {
    $threw = true;
}
t_ok('a title the hotel refuses throws (field left out)', $threw);
$threw = false;
try {
    rt_terms_field(['version' => 1, 'title' => 'T', 'body' => str_repeat('a', 20001), 'published_at' => '2026-12-04 00:00:00'], false);
} catch (RuntimeException $e) {
    $threw = true;
}
t_ok('text over 20000 bytes throws', $threw);
$threw = false;
try {
    rt_terms_field(['version' => 1, 'title' => 'T', 'body' => str_repeat('a', 20001), 'published_at' => '2026-12-04 00:00:00'], true);
} catch (RuntimeException $e) {
    $threw = true;
}
t_ok('accepted: text over 20000 bytes also throws (never sent)', $threw);

// ── whats_new ──
$note = ['version' => '2026.12.1', 'title' => 'December update', 'body' => "New: reports\r\nFixed: POS", 'released' => '2026-12-03', 'show' => '1'];
t_eq('shown note', ['version' => '2026.12.1', 'title' => 'December update', 'body' => "New: reports\nFixed: POS", 'released' => '2026-12-03'], rt_whats_new_field($note));
t_eq('hidden note = null', null, rt_whats_new_field(['show' => 0] + $note));
t_eq('no note = null', null, rt_whats_new_field(null));
t_eq('no release date = ""', '', rt_whats_new_field(['released' => null] + $note)['released']);
t_eq('body over 4000 bytes = null', null, rt_whats_new_field(['body' => str_repeat('b', 4001)] + $note));
t_eq('bad version = null', null, rt_whats_new_field(['version' => '.bad'] + $note));

// ── notices ──
$today = '2026-12-10';
$n = static fn(int $id, array $o = []): array => $o + ['id' => $id, 'message' => 'Notice ' . $id, 'link' => '', 'starts_on' => '2026-12-01', 'ends_on' => null, 'active' => 1];
$got = rt_notices_field([$n(1), $n(2), $n(3), $n(4), $n(5)], $today);
t_eq('at most 3, newest first', [5, 4, 3], array_column($got, 'id'));
t_eq('notice shape', ['id' => 5, 'message' => 'Notice 5', 'link' => '', 'until' => null], $got[0]);
t_eq('starts tomorrow: not yet', [], rt_notices_field([$n(1, ['starts_on' => '2026-12-11'])], $today));
t_eq('starts today: shown', [1], array_column(rt_notices_field([$n(1, ['starts_on' => $today])], $today), 'id'));
t_eq('ends today: still shown (inclusive)', '2026-12-10', rt_notices_field([$n(1, ['ends_on' => $today])], $today)[0]['until'] ?? 'missing');
t_eq('ended yesterday: gone', [], rt_notices_field([$n(1, ['ends_on' => '2026-12-09'])], $today));
t_eq('off: gone', [], rt_notices_field([$n(1, ['active' => 0])], $today));
t_eq('http link: notice dropped', [], rt_notices_field([$n(1, ['link' => 'http://x.com'])], $today));
t_eq('a bad one never takes a place of the 3', [4, 3, 1], array_column(rt_notices_field([$n(1), $n(2, ['link' => 'http://x']), $n(3), $n(4)], $today), 'id'));
t_eq('message over 300 bytes dropped', [], rt_notices_field([$n(1, ['message' => str_repeat('m', 301)])], $today));

// ── answer size ──
$big = ['v' => 1, 'terms' => ['version' => 1, 'title' => 'T', 'published' => '2026-12-04', 'accepted' => false, 'text' => str_repeat('x', 30000)],
    'whats_new' => ['version' => '1', 'title' => 'T', 'body' => str_repeat('y', 4000), 'released' => ''], 'notices' => []];
$fit = rt_fit_answer($big, 32000);
t_ok('whats_new dropped first, terms kept when that is enough', !isset($fit['whats_new']) && isset($fit['terms']) && isset($fit['notices']));
$fit = rt_fit_answer($big, 20000);
t_ok('then terms with text', !isset($fit['whats_new']) && !isset($fit['terms']) && isset($fit['notices']) && $fit['v'] === 1);
t_eq('small answer untouched', $big, rt_fit_answer($big, 100000));

// ── forms ──
[$err, $c] = rt_terms_validate('Software licence terms', "A\r\n\tB");
t_eq('terms form: tab to space, CRLF to LF', ['title' => 'Software licence terms', 'body' => "A\n B"], $c);
[$err] = rt_terms_validate('', 'x');
t_ok('terms form: empty title refused', count($err) === 1);
[$err, $c] = rt_note_validate(['version' => '2026.12.1', 'title' => 'T', 'body' => 'B', 'released' => '', 'show' => '1']);
t_eq('note form ok', ['version' => '2026.12.1', 'title' => 'T', 'body' => 'B', 'released' => null, 'show' => 1], $c);
[$err] = rt_note_validate(['version' => '2026 12', 'title' => 'T', 'body' => 'B', 'released' => '2026-02-30']);
t_eq('note form: bad version and bad date', 2, count($err));
[$err, $c] = rt_notice_validate(['message' => 'Hi', 'link' => '', 'starts_on' => '2026-12-01', 'ends_on' => '', 'tenant_id' => '2', 'active' => '1'], [1, 2]);
t_eq('notice form ok', ['message' => 'Hi', 'link' => '', 'starts_on' => '2026-12-01', 'ends_on' => null, 'tenant_id' => 2, 'active' => 1], $c);
[$err] = rt_notice_validate(['message' => 'Hi', 'starts_on' => '2026-12-05', 'ends_on' => '2026-12-04', 'tenant_id' => '9'], [1, 2]);
t_eq('notice form: until before from, unknown business', 2, count($err));
[$err] = rt_notice_validate(['message' => 'Hi', 'link' => 'http://x.com', 'starts_on' => '2026-12-05'], [1]);
t_eq('notice form: http link refused', 1, count($err));

// ── pages ──
[$s, $p, $ps, $t] = rt_page(range(1, 23), '10', 3);
t_eq('page 3 of 3', [[21, 22, 23], 3, 3, 23], [$s, $p, $ps, $t]);
t_eq('page past the end = last page', 3, rt_page(range(1, 23), '10', 9)[1]);
t_eq('all', 23, count(rt_page(range(1, 23), 'all', 1)[0]));
t_eq('unknown size = 10', 10, count(rt_page(range(1, 23), '7', 1)[0]));

// ── email: every hotel value escaped ──
$m = rt_report_mail(['id' => 7, 'subject' => '<script>x</script>', 'message' => "a & b\n<img src=x>", 'reporter_name' => 'Ann "A"', 'reporter_username' => 'ann',
    'reporter_role' => 'manager', 'reporter_email' => 'ann@example.com', 'page' => '/x?a=<b>', 'browser' => 'Firefox', 'version' => '2026.12.1',
    'created_at' => '2026-12-04 10:00:00', 'errors_json' => json_encode(['<b>err</b>'])], 'Liwonde <Sun>', em_company([]));
t_eq('subject line', 'Problem report #7 from Liwonde <Sun>: <script>x</script>', $m['subject']);
t_ok('no raw script tag in HTML', strpos($m['html'], '<script>') === false && strpos($m['html'], '&lt;script&gt;') !== false);
t_ok('no raw img tag in HTML', strpos($m['html'], '<img src=x>') === false);
t_ok('business name escaped', strpos($m['html'], 'Liwonde <Sun>') === false);
t_ok('errors escaped', strpos($m['html'], '<b>err</b>') === false && strpos($m['html'], '&lt;b&gt;err') !== false);
t_ok('text part carries the message', strpos($m['text'], "a & b\n<img src=x>") !== false);

// ── delete a report (owner 2026-12-03) ──
$dNow = strtotime('2026-12-03 12:00:00');
$dRep = ['id' => 5, 'tenant_id' => 2, 'mail_status' => 'sending', 'created_at' => '2026-12-03 11:55:00'];
t_ok('report delete: missing refused', rt_report_delete_error(null, $dNow) !== '');
t_ok('report delete: email being sent refused', str_contains(rt_report_delete_error($dRep, $dNow), 'being sent right now'));
t_eq('report delete: send stuck over 10 minutes may go', '', rt_report_delete_error(['created_at' => '2026-12-03 11:49:59'] + $dRep, $dNow));
t_ok('report delete: 1 second inside the window still refused', rt_report_delete_error(['created_at' => '2026-12-03 11:50:01'] + $dRep, $dNow) !== '');
t_ok('report delete: sending with an unreadable time refused', rt_report_delete_error(['created_at' => ''] + $dRep, $dNow) !== '');
foreach (['pending', 'sent', 'test', 'failed', 'no_address'] as $ms) {
    t_eq("report delete: mail $ms may go", '', rt_report_delete_error(['mail_status' => $ms] + $dRep, $dNow));
}
$dSrc = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../../app/report_terms.php')); // CRLF on a Windows checkout
$dFn = substr($dSrc, (int)strpos($dSrc, 'function rt_report_delete(PDO'));
$dFn = substr($dFn, 0, (int)strpos($dFn, "\n}\n") + 2);
t_ok('report delete: row locked', str_contains($dFn, 'FROM cp_problem_reports WHERE id = ? FOR UPDATE'));
t_ok('report delete: DELETE guarded in SQL', str_contains($dFn, "DELETE FROM cp_problem_reports WHERE id = ? AND NOT (mail_status = 'sending' AND COALESCE(mail_started_at, created_at) > ?)")
    && str_contains($dFn, 'rowCount() !== 1'));
t_ok('report delete: audited with the row', str_contains($dFn, "'problem_report_deleted'") && str_contains($dFn, '$r, null'));

// LATER lines closed 2026-12-04.
$tFn = substr($dSrc, (int)strpos($dSrc, 'function rt_terms_answer(PDO'));
$tFn = substr($tFn, 0, (int)strpos($tFn, "\n}\n") + 2);
t_ok('terms: flag cleared when the version is already accepted, conditionally and audited',
    str_contains($tFn, '} elseif ($accepted && (int)($tenant[\'terms_auto_accept\'] ?? 0) === 1) {')
    && substr_count($tFn, 'UPDATE cp_tenants SET terms_auto_accept = 0 WHERE id = ? AND terms_auto_accept = 1') === 2
    && str_contains($tFn, "'terms_auto_accept_cleared'"));
t_ok('terms: nothing published leaves the flag alone (returns first)',
    strpos($tFn, 'return null;') < strpos($tFn, 'terms_auto_accept'));
$sFn = substr($dSrc, (int)strpos($dSrc, 'function rt_report_send_mail(PDO'));
$sFn = substr($sFn, 0, (int)strpos($sFn, "\n}\n") + 2);
t_ok('report send: a Send from the panel is audited, the automatic one is not', str_contains($sFn, "if (\$adminId > 0) {")
    && str_contains($sFn, "'problem_report_emailed'"));
$lSrc = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../../public/api/licence.php'));
t_ok('licence: rt_fit_answer guarded, a fault drops the optional fields',
    (bool)preg_match('/try \{\s*\$payload = rt_fit_answer\(\$payload\);\s*\} catch \(Throwable \$e\) \{[^}]*unset\(\$payload\[\'whats_new\'\], \$payload\[\'terms\'\], \$payload\[\'notices\'\]\);/', $lSrc));

// Migration 019 + cron (owner 2026-12-04): the send window counts from when the send started.
t_eq('report delete: an old report whose send started 2 minutes ago is refused', true,
    rt_report_delete_error(['created_at' => '2026-12-01 09:00:00', 'mail_started_at' => '2026-12-03 11:58:00'] + $dRep, $dNow) !== '');
t_eq('report delete: a send started over 10 minutes ago may go', '',
    rt_report_delete_error(['created_at' => '2026-12-03 11:59:00', 'mail_started_at' => '2026-12-03 11:49:59'] + $dRep, $dNow));
$sFn2 = substr($dSrc, (int)strpos($dSrc, 'function rt_report_send_mail(PDO'));
$sFn2 = substr($sFn2, 0, (int)strpos($sFn2, "\n}\n") + 2);
t_ok('report send: stuck counted from mail_started_at', str_contains($sFn2, 'AND COALESCE(mail_started_at, created_at) < ?'));
t_ok('report send: the claim stamps mail_started_at with PHP time', str_contains($sFn2, "SET mail_status = 'sending', mail_started_at = ? WHERE id = ?")
    && str_contains($sFn2, 'execute([date(\'Y-m-d H:i:s\'), $id])'));
$cNow = strtotime('2026-12-04 12:00:00');
$cr = static fn(array $x): array => $x + ['mail_status' => 'pending', 'created_at' => '2026-12-04 11:00:00', 'mail_started_at' => null];
t_ok('cron: pending is due', rt_report_cron_due($cr([]), 0, $cNow));
t_ok('cron: no_address is due (only called once an address is set)', rt_report_cron_due($cr(['mail_status' => 'no_address']), 0, $cNow));
foreach (['sent', 'test', 'sending', ''] as $ms) {
    t_ok("cron: $ms is not due", !rt_report_cron_due($cr(['mail_status' => $ms]), 0, $cNow));
}
t_ok('cron: older than 7 days is not due', !rt_report_cron_due($cr(['created_at' => '2026-11-27 11:59:59']), 0, $cNow));
t_ok('cron: exactly 7 days old is due', rt_report_cron_due($cr(['created_at' => '2026-11-27 12:00:00']), 0, $cNow));
t_ok('cron: unreadable created_at is not due', !rt_report_cron_due($cr(['created_at' => '']), 0, $cNow));
$cf = $cr(['mail_status' => 'failed', 'created_at' => '2026-12-04 08:00:00', 'mail_started_at' => '2026-12-04 11:00:00']);
t_ok('cron: failed, tried an hour ago, 2 failed sends: due', rt_report_cron_due($cf, 2, $cNow));
t_ok('cron: failed with 3 failed sends logged: never again by itself', !rt_report_cron_due($cf, 3, $cNow));
t_ok('cron: failed, tried 59 minutes ago: not yet', !rt_report_cron_due(['mail_started_at' => '2026-12-04 11:01:00'] + $cf, 0, $cNow));
t_ok('cron: failed before 019 (no start time) spaces from created_at', rt_report_cron_due(['mail_started_at' => null] + $cf, 0, $cNow)
    && !rt_report_cron_due(['mail_started_at' => null, 'created_at' => '2026-12-04 11:30:00'] + $cf, 0, $cNow));
$cFn = substr($dSrc, (int)strpos($dSrc, 'function rt_report_cron_run(PDO'));
$cFn = substr($cFn, 0, (int)strpos($cFn, "\n}\n") + 2);
t_ok('cron run: no support address = return before anything is claimed', strpos($cFn, 'vendor_valid_email(') < strpos($cFn, 'GET_LOCK')
    && strpos($cFn, 'nothing sent') < strpos($cFn, 'rt_report_send_mail('));
t_ok('cron run: one run at a time, lock released in finally', str_contains($cFn, "'cp_report_mail_cron'") && (bool)preg_match('/finally \{\s*try \{\s*\$pdo->prepare\(' . preg_quote("'SELECT RELEASE_LOCK(?)'", '/') . '/', $cFn));
t_ok('cron run: dry run returns before the stuck UPDATE and before sending', str_contains($cFn, 'if (!$dry) {')
    && strpos($cFn, 'if ($dry) {') < strpos($cFn, 'rt_report_send_mail('));
t_ok('cron run: sends through rt_report_send_mail with no admin (not audited per send)', str_contains($cFn, 'rt_report_send_mail($pdo, $id, 0)'));
t_ok('cron run: failed sends counted from the email log by kind and report', str_contains($cFn, "WHERE kind = 'problem_report' AND attachment = ? AND status = 'failed'")
    && str_contains($cFn, '\'problem report #\' . (int)$r[\'id\']'));
t_ok('cron run: at most RT_CRON_BATCH per run', str_contains($cFn, 'count($ids) >= RT_CRON_BATCH'));
$scr = (string)file_get_contents(__DIR__ . '/../../scripts/report-mail.php');
t_ok('cron script: CLI only, dry-run flag, exit code', str_contains($scr, "PHP_SAPI !== 'cli'") && str_contains($scr, "'--dry-run'") && str_contains($scr, 'exit($r['));
$mig = (string)file_get_contents(__DIR__ . '/../../migrations/019_report_mail_started.sql');
$migSql = preg_replace('/^\s*--.*$/m', '', str_replace("\r\n", "\n", $mig));
t_eq('migration 019: one additive statement', ["ALTER TABLE cp_problem_reports\n  ADD COLUMN mail_started_at DATETIME NULL DEFAULT NULL AFTER mail_status"],
    array_values(array_filter(array_map('trim', explode(';', $migSql)))));

t_done('report_terms');
