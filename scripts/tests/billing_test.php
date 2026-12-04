<?php
// Pure billing logic (no database): money maths, totals, numbering, formats, reminder days, subscription lines, validation.
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/domain.php';
require __DIR__ . '/../../app/status.php';
require __DIR__ . '/../../app/catalog.php';
require __DIR__ . '/../../app/tenants.php';
require __DIR__ . '/../../app/billing.php';

// Formats
t_eq('money owner example', 'MWK602,000.00', billing_money(602000, 'MWK'));
t_eq('money small', 'MWK0.50', billing_money(0.5, 'MWK'));
t_eq('money zero', 'MWK0.00', billing_money(0, 'MWK'));
t_eq('money tiny negative is zero', 'MWK0.00', billing_money(-0.001, 'MWK'));
t_eq('money negative', '-EUR1,234.57', billing_money(-1234.567, 'eur'));
t_eq('money millions', 'MWK1,234,567.89', billing_money(1234567.891, 'MWK'));
t_eq('date', '17/01/2026', billing_date('2026-01-17'));
t_eq('date from datetime', '09/11/2026', billing_date('2026-11-09 14:22:01'));
t_eq('date null', '', billing_date(null));
t_eq('date empty', '', billing_date(''));
t_eq('date invalid', '', billing_date('2026-02-30'));

// Line and document totals
t_eq('line total rounds', 33.33, billing_line_total(3, 11.111));
t_eq('line total float trap', 0.3, billing_line_total(3, 0.1));
$t = billing_calc_totals([
    ['qty' => 1, 'unit_price' => 100000],
    ['qty' => 2, 'unit_price' => 134000],
    ['qty' => 1, 'unit_price' => 234000],
], 0, 0);
t_eq('owner invoice subtotal', 602000.0, $t['subtotal']);
t_eq('owner invoice total', 602000.0, $t['total']);
t_eq('line totals set', [100000.0, 268000.0, 234000.0], array_column($t['items'], 'line_total'));
$t = billing_calc_totals([['qty' => 3, 'unit_price' => 0.1], ['qty' => 1, 'unit_price' => 0.2]], 0.05, 16.5);
t_eq('subtotal 0.3+0.2', 0.5, $t['subtotal']);
t_eq('tax on (sub - discount)', 0.07, $t['tax']); // (0.5 - 0.05) * 16.5% = 0.07425
t_eq('total = sub - disc + tax', 0.52, $t['total']);
$t = billing_calc_totals([['qty' => 1.5, 'unit_price' => 99999.99]], 1000, 17.5);
t_eq('qty decimal line', 149999.99, $t['items'][0]['line_total']);
t_eq('tax 17.5%', 26075.0, $t['tax']);
t_eq('total with discount and tax', 175074.99, $t['total']);
t_ok('total within tolerance', abs($t['total'] - (149999.99 - 1000 + 26075.0)) < BILLING_TOLERANCE);
t_eq('empty doc', 0.0, billing_calc_totals([], 0, 0)['total']);
t_eq('balance', 100.01, billing_balance(['total' => '200.01', 'amount_paid' => '100.00']));
t_eq('balance zero', 0.0, billing_balance(['total' => '0.30', 'amount_paid' => '0.30']));

// Numbering
t_eq('plain number', '170135', billing_number_increment('170134'));
t_eq('quote number', 'Q-1002', billing_number_increment('Q-1001'));
t_eq('keeps zero padding', 'INV-0100', billing_number_increment('INV-0099'));
t_eq('grows past width', 'Q-10000', billing_number_increment('Q-9999'));
t_eq('all zeros', 'A-001', billing_number_increment('A-000'));
t_eq('no digits', 'ABC1', billing_number_increment('ABC'));
t_eq('digits inside', '2026/INV/8', billing_number_increment('2026/INV/7'));

// Reminder days: values before the 0 are days before due, after it days after due.
t_eq('offsets default', [-3, 0, 7, 14], billing_reminder_offsets('3,0,7,14'));
t_eq('offsets no zero = after due', [7, 14], billing_reminder_offsets('7,14'));
t_eq('offsets several before', [-7, -1, 0, 3], billing_reminder_offsets('7,1,0,3'));
t_eq('offsets empty', [], billing_reminder_offsets(''));
t_eq('offsets junk ignored', [-3, 0, 7], billing_reminder_offsets('3, 0, x, 7'));
t_eq('3 days before', -3, billing_reminder_match('2026-11-12', '2026-11-09', '3,0,7,14'));
t_eq('on due date', 0, billing_reminder_match('2026-11-09', '2026-11-09', '3,0,7,14'));
t_eq('7 after', 7, billing_reminder_match('2026-11-02', '2026-11-09', '3,0,7,14'));
t_eq('14 after across month', 14, billing_reminder_match('2026-10-26', '2026-11-09', '3,0,7,14'));
t_eq('not a reminder day', null, billing_reminder_match('2026-11-10', '2026-11-09', '3,0,7,14'));
t_eq('3 after is not 3 before', null, billing_reminder_match('2026-11-06', '2026-11-09', '3,0,7,14'));
t_eq('already reminded today', null, billing_reminder_match('2026-11-09', '2026-11-09', '3,0,7,14', '2026-11-09 08:00:00'));
t_eq('reminded yesterday is fine', 0, billing_reminder_match('2026-11-09', '2026-11-09', '3,0,7,14', '2026-11-08 08:00:00'));
t_eq('days between negative', -3, billing_days_between('2026-11-12', '2026-11-09'));
t_eq('days between leap', 2, billing_days_between('2028-02-28', '2028-03-01'));

// Subscription lines
$tenant = ['plan' => 'Standard', 'business_type' => 'retail_shop', 'modules' => '["pos","stock","finance"]', 'domain' => 'shop.example.com',
    'monthly_fee' => '150000.00'];
$l = billing_subscription_lines($tenant, 3);
t_eq('one line', 1, count($l));
t_eq('sub item', 'Standard licence', $l[0]['item']);
t_eq('sub qty = months', 3.0, $l[0]['qty']);
t_eq('sub unit price = monthly fee', 150000.0, $l[0]['unit_price']);
t_eq('sub line total', 450000.0, $l[0]['line_total']);
t_ok('sub description has type label', strpos($l[0]['description'], 'Retail / Shop') !== false);
t_ok('sub description has module labels', strpos($l[0]['description'], 'Point of Sale (till), Stock & Inventory, Finance & Payments') !== false);
t_ok('sub description has months', strpos($l[0]['description'], '3 months') !== false);
$l = billing_subscription_lines(['plan' => '', 'business_type' => 'custom', 'modules' => '[]', 'monthly_fee' => '0'], 0);
t_eq('no plan gives Licence', 'Licence', $l[0]['item']);
t_eq('months at least 1', 1.0, $l[0]['qty']);
t_ok('no modules says none', strpos($l[0]['description'], 'Modules: none') !== false);

// Editable rules
t_eq('draft invoice editable', 'all', billing_editable(['kind' => 'invoice', 'status' => 'draft', 'amount_paid' => '0.00']));
t_eq('sent unpaid lines only', 'lines', billing_editable(['kind' => 'invoice', 'status' => 'sent', 'amount_paid' => '0.00']));
t_eq('sent part paid locked', 'none', billing_editable(['kind' => 'invoice', 'status' => 'sent', 'amount_paid' => '10.00']));
t_eq('paid locked', 'none', billing_editable(['kind' => 'invoice', 'status' => 'paid', 'amount_paid' => '10.00']));
t_eq('void locked', 'none', billing_editable(['kind' => 'invoice', 'status' => 'void', 'amount_paid' => '0.00']));
t_eq('quote sent editable', 'all', billing_editable(['kind' => 'quote', 'status' => 'sent']));
t_eq('quote converted locked', 'none', billing_editable(['kind' => 'quote', 'status' => 'converted']));

// Document validation
$base = ['kind' => 'invoice', 'tenant_id' => '', 'customer_name' => 'Prospect Ltd', 'issue_date' => '2026-11-09', 'due_date' => '2026-11-16',
    'currency' => 'mwk', 'discount' => '', 'tax_rate' => '', 'extend_months' => ''];
[$err, $doc, $items] = billing_doc_validate($base, [['qty' => '2', 'item' => 'Service Fee', 'description' => '', 'unit_price' => '100000'],
    ['qty' => '1', 'item' => '', 'description' => '', 'unit_price' => '']]);
t_eq('valid doc no errors', [], $err);
t_eq('blank line dropped', 1, count($items));
t_eq('currency upper', 'MWK', $doc['currency']);
t_eq('prospect tenant null', null, $doc['tenant_id']);
t_eq('validated line total', 200000.0, $items[0]['line_total']);
[$err] = billing_doc_validate($base, []);
t_ok('needs a line', in_array('Add at least one line.', $err, true));
[$err] = billing_doc_validate(array_merge($base, ['due_date' => '2026-11-01']), [['qty' => '1', 'item' => 'X', 'unit_price' => '1']]);
t_eq('due before date rejected', 1, count($err));
[$err] = billing_doc_validate(array_merge($base, ['extend_months' => '3']), [['qty' => '1', 'item' => 'X', 'unit_price' => '1']]);
t_eq('extend needs a business', 1, count($err));
[$err] = billing_doc_validate(array_merge($base, ['discount' => '5']), [['qty' => '1', 'item' => 'X', 'unit_price' => '1']]);
t_ok('discount over subtotal rejected', in_array('The discount cannot be more than the subtotal.', $err, true));
[$err] = billing_doc_validate($base, [['qty' => '0', 'item' => 'X', 'unit_price' => '1']]);
t_eq('zero qty rejected', 1, count($err));
[$err] = billing_doc_validate(array_merge($base, ['customer_name' => '', 'customer_email' => 'nope']), [['qty' => '1', 'item' => 'X', 'unit_price' => '1']]);
t_eq('name and email errors', 2, count($err));

// Settings and emails
[$err, $c] = billing_settings_validate(['invoice_next_number' => '170134', 'quote_next_number' => 'Q-1001', 'tax_rate' => '17.5',
    'reminder_days' => '3, 0, 7,14', 'brand_color' => '#d40000', 'company_name' => 'ProManaged IT', 'auto_reminders' => 'yes']);
t_eq('settings ok', [], $err);
t_eq('reminder days spaces removed', '3,0,7,14', $c['reminder_days']);
t_eq('colour upper', '#D40000', $c['brand_color']);
t_eq('auto reminders only 1', '0', $c['auto_reminders']);
[$err] = billing_settings_validate(['invoice_next_number' => 'ABC', 'reminder_days' => '3;x', 'tax_rate' => '150']);
t_eq('settings errors', 3, count($err));
t_eq('parse emails', ['a@b.com', 'c@d.org'], billing_parse_emails("a@b.com, c@d.org;A@B.com\n"));
t_eq('bad emails', ['nope'], billing_parse_emails('a@b.com nope', true));
t_eq('lines', ['Offaly,', 'Ireland'], billing_lines("Offaly,\r\n\r\nIreland\n"));
t_eq('defaults complete (Part 3 adds 6 trial and plan keys, 2026-12-01 always_cc, 2026-12-03 quote_terms + invoice_terms, 2026-12-04 billing_from_email)', 30, count(billing_setting_defaults()));
// Billing emails come from (owner 2026-12-04): one valid address, or empty (= MAIL_FROM_EMAIL).
t_eq('billing from: default billing@', 'billing@promanaged-it.com', billing_setting_defaults()['billing_from_email']);
t_eq('billing from: signature default', "Accounts Department\nProManaged IT\nbilling@promanaged-it.com", billing_setting_defaults()['email_signature']);
t_eq('billing from: valid address kept', [[], 'billing@promanaged-it.com'], (static function () {
    [$e, $c] = billing_settings_validate(['billing_from_email' => ' billing@promanaged-it.com ']);
    return [$e, $c['billing_from_email']];
})());
t_eq('billing from: empty allowed', [[], ''], (static function () {
    [$e, $c] = billing_settings_validate(['billing_from_email' => '  ']);
    return [$e, $c['billing_from_email']];
})());
t_eq('billing from: invalid refused', ['Billing emails come from: not a valid email address: billing@'], billing_settings_validate(['billing_from_email' => 'billing@'])[0]);
t_eq('billing from: two addresses refused', ['Billing emails come from: one address only.'], billing_settings_validate(['billing_from_email' => 'a@x.com, b@x.com'])[0]);
// Terms (owner 2026-12-03): plain text, line breaks kept, cut at 4000 characters, empty allowed (no Terms section).
[$err, $c] = billing_settings_validate(['quote_terms' => "Validity: 30 days.\r\nPayment: on invoice.", 'invoice_terms' => str_repeat('é', 4100)]);
t_eq('terms: no errors', [], $err);
t_eq('terms: CRLF becomes LF', "Validity: 30 days.\nPayment: on invoice.", $c['quote_terms']);
t_eq('terms: cut at 4000 characters (multibyte safe)', 4000, mb_strlen($c['invoice_terms']));
t_eq('terms: empty allowed', '', billing_settings_validate(['quote_terms' => '  '])[1]['quote_terms']);
[$err, $c] = billing_settings_validate(['always_cc' => " me@pm.test;Me@PM.test\nboss@pm.test "]);
t_eq('always cc: valid list tidied', [[], 'me@pm.test, boss@pm.test'], [$err, $c['always_cc']]);
[$err] = billing_settings_validate(['always_cc' => 'me@pm.test, nope']);
t_eq('always cc: invalid address refused', ['Always copy to: not a valid email address: nope'], $err);
[$err] = billing_settings_validate(['always_cc' => implode(',', array_map(static fn($i) => "a$i@x.com", range(1, 11)))]);
t_eq('always cc: at most 10', ['Always copy to: at most 10 addresses.'], $err);
[$err, $c] = billing_settings_validate(['always_cc' => '']);
t_eq('always cc: empty allowed', [[], ''], [$err, $c['always_cc']]);
t_eq('cc merge: order kept, case-insensitive, never a To address', ['a@x.com', 'm@y.com'],
    billing_cc_merge(['a@x.com', 'A@X.com'], ['t@x.com'], ['T@x.com', 'm@y.com']));

// Lifetime licence (LIFETIME_PLAN.md R1-R3, R8, R9)
t_ok('lifetime date passes tenant_valid_date', tenant_valid_date(BILLING_LIFETIME_UNTIL));
t_ok('one day past it fails', !tenant_valid_date(status_add_days(BILLING_LIFETIME_UNTIL, 1)));
$lv = static fn(array $over, string $price = '4000000') => billing_doc_validate($over + ['kind' => 'invoice', 'customer_name' => 'Demo Lodge',
    'issue_date' => '2026-12-02', 'currency' => 'MWK', 'tenant_id' => '5'], [['qty' => '1', 'item' => 'HMS lifetime', 'unit_price' => $price]]);
[$e, $d] = $lv(['lifetime' => '1']);
t_eq('lifetime invoice for a business is fine', [], $e);
t_eq('lifetime flag kept', 1, $d['lifetime']);
t_eq('no flag = 0', 0, $lv([])[1]['lifetime']);
t_eq('only "1" ticks it', 0, $lv(['lifetime' => 'yes'])[1]['lifetime']);
t_ok('lifetime + extend months refused', in_array('Choose one: lifetime licence or extend by months.', $lv(['lifetime' => '1', 'extend_months' => '12'])[0], true));
t_ok('lifetime without a business refused', in_array('A lifetime licence needs a hosted business.', $lv(['lifetime' => '1', 'tenant_id' => ''])[0], true));
t_eq('lifetime with a client chosen: billing_doc_save checks the business', [], $lv(['lifetime' => '1', 'tenant_id' => '', 'client_id' => '9'])[0]);
t_ok('free lifetime invoice refused', (bool)array_filter($lv(['lifetime' => '1'], '0')[0], static fn($m) => strpos($m, 'grants a lifetime licence must cost something') !== false));
t_eq('lifetime quote at 0 is allowed (only an invoice grants)', [], $lv(['lifetime' => '1', 'kind' => 'quote'], '0')[0]);
t_ok('a tiny total within the tolerance is still free', (bool)$lv(['lifetime' => '1'], '0.00')[0]);

$tn = ['id' => 5, 'paid_until' => '2026-11-30', 'lifetime_at' => null];
$life = ['lifetime' => 1, 'extend_months' => 0];
t_eq('grant on full payment', ['grant' => true, 'months' => 0, 'paid_until' => '2100-12-31', 'lifetime_before' => '2026-11-30'],
    billing_lifetime_on_paid($tn, $life, true, '2026-12-02'));
t_eq('a part payment grants nothing', ['grant' => false, 'months' => 0, 'paid_until' => '2026-11-30', 'lifetime_before' => null],
    billing_lifetime_on_paid($tn, $life, false, '2026-12-02'));
$lifeT = ['paid_until' => '2100-12-31', 'lifetime_at' => '2026-12-01 10:00:00'] + $tn;
t_eq('already lifetime: a second lifetime invoice grants nothing', ['grant' => false, 'months' => 0, 'paid_until' => '2100-12-31', 'lifetime_before' => null],
    billing_lifetime_on_paid($lifeT, $life, true, '2026-12-02'));
t_eq('R2: months never added to a lifetime business', ['grant' => false, 'months' => 0, 'paid_until' => '2100-12-31', 'lifetime_before' => null],
    billing_lifetime_on_paid($lifeT, ['lifetime' => 0, 'extend_months' => 3], true, '2026-12-02'));
t_eq('no hosted business: nothing', ['grant' => false, 'months' => 0, 'paid_until' => '', 'lifetime_before' => null],
    billing_lifetime_on_paid(null, $life, true, '2026-12-02'));
t_eq('R3: zero-settle override never grants', false, billing_lifetime_on_paid($tn, ['extend_months' => 0, 'lifetime' => 0] + $life, true, '2026-12-02')['grant']);
t_eq('months still from the later of today and paid until', ['grant' => false, 'months' => 1, 'paid_until' => '2027-01-02', 'lifetime_before' => null],
    billing_lifetime_on_paid($tn, ['extend_months' => 1], true, '2026-12-02'));
t_eq('a document without the lifetime key (older callers) extends as before', 3, billing_lifetime_on_paid($tn, ['extend_months' => 3], true, '2026-12-02')['months']);

$r9a = 'This business has a lifetime licence, so this invoice\'s months would add nothing. Void the invoice, or End lifetime first if the business should pay by the month.';
t_eq('R9a: month invoice of a lifetime business refused', $r9a, billing_payment_lifetime_error(['extend_months' => 1, 'lifetime' => 0], $lifeT));
t_eq('R9a: lifetime invoice of a lifetime business pays', '', billing_payment_lifetime_error(['extend_months' => 0, 'lifetime' => 1], $lifeT));
t_eq('R9a: month invoice of a normal business pays', '', billing_payment_lifetime_error(['extend_months' => 1, 'lifetime' => 0], $tn));
t_eq('R9a: no business', '', billing_payment_lifetime_error(['extend_months' => 1], null));
t_eq('R9d: reminders skip only month invoices of a lifetime business',
    [true, false, false, false],
    [billing_reminder_skips_lifetime(['extend_months' => '2', 'tenant_lifetime_at' => '2026-12-01 10:00:00']),
     billing_reminder_skips_lifetime(['extend_months' => '0', 'tenant_lifetime_at' => '2026-12-01 10:00:00']),
     billing_reminder_skips_lifetime(['extend_months' => '2', 'tenant_lifetime_at' => null]),
     billing_reminder_skips_lifetime(['extend_months' => '2'])]);
t_eq('paid until words', ['Lifetime licence', '2026-11-30'], [billing_paid_until_words($lifeT), billing_paid_until_words($tn)]);

// R4 entry points: lowering amount paid takes the licence back only when the invoice stops being paid in full
$paidLife = ['status' => 'paid', 'total' => '4000000.00', 'amount_paid' => '4000000.00', 'extend_months' => 0, 'lifetime' => 1];
t_ok('full void of a lifetime invoice takes back', billing_reduce_takes_back($paidLife, 4000000.0));
t_ok('partial refund of a lifetime invoice takes back', billing_reduce_takes_back($paidLife, 1000.0));
t_ok('a refund within the tolerance does not', !billing_reduce_takes_back($paidLife, 0.004));
t_ok('a months invoice still takes back', billing_reduce_takes_back(['lifetime' => 0, 'extend_months' => 1] + $paidLife, 10.0));
t_ok('an invoice that gives no licence does not', !billing_reduce_takes_back(['lifetime' => 0] + $paidLife, 10.0));
t_ok('a sent (part-paid) invoice does not', !billing_reduce_takes_back(['status' => 'sent', 'amount_paid' => '1000.00'] + $paidLife, 500.0));

// R7 / R9b: Make lifetime and End lifetime by hand
t_eq('make lifetime: allowed', '', billing_lifetime_set_error($tn, null, 'paid in cash, receipt 123'));
t_eq('make lifetime: already lifetime', 'This business already has a lifetime licence.', billing_lifetime_set_error($lifeT, null, 'paid in cash'));
t_eq('make lifetime: open lifetime invoice', 'Invoice INV-9 grants a lifetime licence when paid. Record its payment instead.',
    billing_lifetime_set_error($tn, ['number' => 'INV-9', 'lifetime' => '1', 'extend_months' => '0'], 'paid in cash'));
t_eq('make lifetime: open month invoice', 'Invoice INV-8 would extend this licence by months. Void it first, then make the business lifetime.',
    billing_lifetime_set_error($tn, ['number' => 'INV-8', 'lifetime' => '0', 'extend_months' => '3'], 'paid in cash'));
t_ok('make lifetime: short reason', strpos(billing_lifetime_set_error($tn, null, ' abc '), '5 to 255') !== false);
t_ok('make lifetime: reason too long', billing_lifetime_set_error($tn, null, str_repeat('x', 256)) !== '');
t_eq('end lifetime: allowed', '', billing_lifetime_end_error($lifeT, '2027-01-31', 'refunded outside'));
t_eq('end lifetime: not lifetime', 'This business does not have a lifetime licence.', billing_lifetime_end_error($tn, '2027-01-31', 'refunded outside'));
t_eq('end lifetime: date invalid', 'Choose the new paid-until date.', billing_lifetime_end_error($lifeT, '2027-02-30', 'refunded outside'));
t_ok('end lifetime: date = 2100-12-31 refused', strpos(billing_lifetime_end_error($lifeT, '2100-12-31', 'refunded outside'), 'before 31/12/2100') !== false);
t_eq('end lifetime: the day before is fine', '', billing_lifetime_end_error($lifeT, '2100-12-30', 'refunded outside'));
t_ok('end lifetime: short reason', strpos(billing_lifetime_end_error($lifeT, '2027-01-31', 'no'), '5 to 255') !== false);

// Saved items carry the lifetime flag (only when the form sends it)
$ci = ['item' => 'HMS lifetime', 'unit_price' => '0', 'currency' => 'MWK', 'category' => 'licence'];
[$e, $c] = billing_catalog_validate($ci + ['lifetime' => '1']);
t_eq('catalog: lifetime flag kept', [[], 1], [$e, $c['lifetime']]);
t_eq('catalog: unticked (hidden 0)', 0, billing_catalog_validate($ci + ['lifetime' => '0'])[1]['lifetime']);
t_ok('catalog: not sent = not touched', !array_key_exists('lifetime', billing_catalog_validate($ci)[1]));
t_ok('catalog: lifetime + plan refused', (bool)billing_catalog_validate($ci + ['lifetime' => '1', 'billing_interval' => '1'])[0]);
[$e, $c] = billing_catalog_validate($ci + ['lifetime' => '0']);
t_eq('catalog: price 0 and inactive allowed', [[], '0', 0], [$e, $c['unit_price'], $c['is_active']]);

// Quote -> invoice copies the flag (a database function: its source is checked here, the --db suite runs it)
$qi = new ReflectionFunction('billing_quote_to_invoice');
$qiSrc = implode('', array_slice(file($qi->getFileName()), $qi->getStartLine() - 1, $qi->getEndLine() - $qi->getStartLine() + 1));
t_ok('quote -> invoice copies lifetime when it has a business', strpos($qiSrc, "'lifetime' => \$q['tenant_id'] !== null ? (int)\$q['lifetime'] : 0") !== false);
$sz = new ReflectionFunction('billing_settle_zero');
$szSrc = implode('', array_slice(file($sz->getFileName()), $sz->getStartLine() - 1, $sz->getEndLine() - $sz->getStartLine() + 1));
t_ok('settle zero passes lifetime 0 (R3)', strpos($szSrc, "['extend_months' => 0, 'lifetime' => 0] + \$doc") !== false);

// Delete a draft quotation (owner 2026-12-03): only a never-sent draft quote with nothing pointing at it.
$dq = ['kind' => 'quote', 'status' => 'draft', 'sent_at' => null];
$none = ['emails' => 0, 'outbox' => 0, 'payments' => 0, 'invoices' => 0];
t_eq('quote delete: clean draft quote may go', '', billing_quote_delete_error($dq, $none));
t_ok('quote delete: missing document refused', billing_quote_delete_error(null, $none) !== '');
t_ok('quote delete: invoice refused', billing_quote_delete_error(['kind' => 'invoice'] + $dq, $none) !== '');
foreach (['sent', 'accepted', 'declined', 'expired', 'converted'] as $stt) {
    t_ok("quote delete: status $stt refused", billing_quote_delete_error(['status' => $stt] + $dq, $none) !== '');
}
t_ok('quote delete: draft with sent_at refused', billing_quote_delete_error(['sent_at' => '2026-12-01 10:00:00'] + $dq, $none) !== '');
foreach (array_keys($none) as $k) {
    t_ok("quote delete: $k reference refused", billing_quote_delete_error($dq, [$k => 1] + $none) !== '');
}
$src = (string)file_get_contents(__DIR__ . '/../../app/billing.php');
$fn = substr($src, (int)strpos($src, 'function billing_quote_delete(PDO'));
$fn = substr($fn, 0, (int)strpos($fn, "\n}\n") + 2);
t_ok('quote delete: row locked before checking', str_contains($fn, 'billing_doc_row($pdo, $docId, true)'));
t_ok('quote delete: delete is guarded in SQL too', str_contains($fn, "WHERE id = ? AND kind = \\'quote\\' AND status = \\'draft\\' AND sent_at IS NULL")
    && str_contains($fn, 'rowCount() !== 1') && strpos($fn, 'DELETE FROM cp_documents') < strpos($fn, 'DELETE FROM cp_document_items'));
t_ok('quote delete: audited with lines', str_contains($fn, "'quote_deleted'") && str_contains($fn, "\$before['items']"));
t_ok('quote delete: every DELETE has a WHERE', preg_match_all('/DELETE FROM \w+ WHERE/', $fn) === preg_match_all('/DELETE FROM/', $fn));
// Follow-up 2026-12-03: only emails that really went out, and Outbox rows waiting, sent or held mid-send, block it;
// the refusal names the real reason.
t_ok('quote delete: email log counts sent rows only', str_contains($fn, "FROM cp_email_log WHERE document_id = ? AND status = 'sent'"));
t_ok('quote delete: outbox counts pending, sent and mid-send rows only',
    str_contains($fn, "FROM cp_outbox WHERE document_id = ? AND (status IN ('pending', 'sent') OR (status = 'failed' AND error = ?))")
    && str_contains($fn, 'OUTBOX_SENDING_NOTE'));
t_ok('quote delete: emailed reason names the email', str_contains(billing_quote_delete_error($dq, ['emails' => 1] + $none), 'it has been emailed'));
t_ok('quote delete: outbox reason names the Outbox, not "emailed"',
    str_contains(billing_quote_delete_error($dq, ['outbox' => 1] + $none), 'waiting in the Outbox or was sent from there')
    && !str_contains(billing_quote_delete_error($dq, ['outbox' => 1] + $none), 'emailed'));
t_eq('quote delete: zero counts (failed/test emails, skipped outbox) may go', '', billing_quote_delete_error($dq, ['emails' => 0, 'outbox' => 0] + $none));

// Delete a draft invoice (owner 2026-12-03): only a never-sent draft, not from a quotation, nothing pointing at it.
$di = ['kind' => 'invoice', 'status' => 'draft', 'sent_at' => null, 'source_id' => null, 'amount_paid' => '0.00'];
$inone = ['emails' => 0, 'outbox' => 0, 'payments' => 0, 'recurring' => 0];
t_eq('invoice delete: clean draft invoice may go', '', billing_invoice_delete_error($di, $inone));
t_ok('invoice delete: missing document refused', billing_invoice_delete_error(null, $inone) !== '');
t_ok('invoice delete: quotation refused', billing_invoice_delete_error(['kind' => 'quote'] + $di, $inone) !== '');
foreach (['sent', 'paid', 'void'] as $stt) {
    t_ok("invoice delete: status $stt refused", billing_invoice_delete_error(['status' => $stt] + $di, $inone) !== '');
}
t_ok('invoice delete: draft with sent_at refused', billing_invoice_delete_error(['sent_at' => '2026-12-01 10:00:00'] + $di, $inone) !== '');
foreach (array_keys($inone) as $k) {
    t_ok("invoice delete: $k reference refused, says void", str_contains(billing_invoice_delete_error($di, [$k => 1] + $inone), 'Void it instead'));
}
$fromQuote = billing_invoice_delete_error(['source_id' => 12] + $di, $inone);
t_ok('invoice delete: made from a quotation refused, says void', str_contains($fromQuote, 'quotation') && str_contains($fromQuote, 'Void it instead'));
t_ok('invoice delete: money on the row refused even with no payment rows counted',
    str_contains(billing_invoice_delete_error(['amount_paid' => '0.02'] + $di, $inone), 'payment'));
t_eq('invoice delete: amount_paid within tolerance is not money', '', billing_invoice_delete_error(['amount_paid' => '0.001'] + $di, $inone));
t_ok('invoice delete: latest of a recurring schedule refused', str_contains(billing_invoice_delete_error($di, ['recurring' => 1] + $inone), 'recurring schedule'));
t_ok('quote delete unchanged: a draft invoice is still refused by the quote check', billing_quote_delete_error($di, $none) === 'Only a quotation can be deleted.');
$ifn = substr($src, (int)strpos($src, 'function billing_invoice_delete(PDO'));
$ifn = substr($ifn, 0, (int)strpos($ifn, "\n}\n") + 2);
t_ok('invoice delete: row locked before checking', str_contains($ifn, 'billing_doc_row($pdo, $docId, true)'));
t_ok('invoice delete: delete is guarded in SQL too', str_contains($ifn, "WHERE id = ? AND kind = \\'invoice\\' AND status = \\'draft\\' AND sent_at IS NULL AND source_id IS NULL")
    && str_contains($ifn, 'rowCount() !== 1') && strpos($ifn, 'DELETE FROM cp_documents') < strpos($ifn, 'DELETE FROM cp_document_items'));
t_ok('invoice delete: every payment row counts (voided too)', str_contains($ifn, "'SELECT COUNT(*) FROM cp_payments WHERE document_id = ?'"));
t_ok('invoice delete: recurring pointer counted', str_contains($ifn, 'FROM cp_recurring WHERE last_document_id = ?'));
t_ok('invoice delete: outbox and email tests same as quotes',
    str_contains($ifn, "FROM cp_outbox WHERE document_id = ? AND (status IN ('pending', 'sent') OR (status = 'failed' AND error = ?))")
    && str_contains($ifn, "FROM cp_email_log WHERE document_id = ? AND status = 'sent'"));
t_ok('invoice delete: audited with lines', str_contains($ifn, "'invoice_deleted'") && str_contains($ifn, "\$before['items']"));
t_ok('invoice delete: number counter left alone (gap)', !str_contains($ifn, 'next_number') && !str_contains($ifn, 'cp_settings'));
t_ok('invoice delete: every DELETE has a WHERE', preg_match_all('/DELETE FROM \w+ WHERE/', $ifn) === preg_match_all('/DELETE FROM/', $ifn));

// LATER closed 2026-12-04: a draft cannot be deleted while billing_send is emailing it (named lock per document).
foreach (['quote' => $fn, 'invoice' => $ifn] as $lk => $body) {
    $lockAt = strpos($body, 'billing_doc_mail_lock($pdo, $docId, 0)');
    t_ok("$lk delete: asks for the document's send lock without waiting, before the row lock",
        $lockAt !== false && $lockAt < strpos($body, 'billing_doc_row($pdo, $docId, true)') && $lockAt < strpos($body, 'beginTransaction'));
    t_ok("$lk delete: refuses with the being-emailed words", str_contains($body, 'BILLING_DELETE_SENDING'));
    t_ok("$lk delete: lock released in finally", (bool)preg_match('/finally \{\s*billing_doc_mail_unlock\(\$pdo, \$docId\);/', $body));
}
$msrc = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../../app/billing_mail.php'));
$sfn = substr($msrc, (int)strpos($msrc, 'function billing_send(PDO'));
$sfn = substr($sfn, 0, (int)strpos($sfn, "\n}\n") + 2);
t_ok('billing_send: takes the document lock before building the email', str_contains($sfn, 'billing_doc_mail_lock($pdo, $id, 10)')
    && strpos($sfn, 'billing_doc_mail_lock') < strpos($sfn, 'billing_send_now('));
t_ok('billing_send: lock covers every document kind', str_contains($sfn, "['invoice', 'quote', 'reminder', 'recurring_invoice', 'quote_accepted', 'thank_you_business']"));
t_ok('billing_send: lock released in finally', (bool)preg_match('/finally \{\s*if \(\$lockId > 0\) \{\s*billing_doc_mail_unlock\(\$pdo, \$lockId\);/', $sfn));
t_ok('billing_send: the work moved to billing_send_now unchanged in shape', str_contains($msrc, 'function billing_send_now(PDO $pdo, string $kind, int $id, array $opts, int $adminId): array'));

// Delete a recurring schedule (owner 2026-12-03): the schedule only, row locked, audited (database function: source checked).
$rsrc = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../../app/recurring.php')); // CRLF on a Windows checkout
$rfn = substr($rsrc, (int)strpos($rsrc, 'function recurring_delete(PDO'));
$rfn = substr($rfn, 0, (int)strpos($rfn, "\n}\n") + 2);
t_ok('recurring delete: exists', str_contains($rfn, 'function recurring_delete(PDO'));
t_ok('recurring delete: row locked first', str_contains($rfn, 'recurring_find($pdo, $id, true)') && strpos($rfn, 'recurring_find($pdo, $id, true)') < strpos($rfn, 'DELETE FROM'));
t_ok('recurring delete: only the schedule row', preg_match_all('/DELETE FROM/', $rfn) === 1 && str_contains($rfn, 'DELETE FROM cp_recurring WHERE id = ?')
    && !str_contains($rfn, 'cp_documents'));
t_ok('recurring delete: rowCount checked and audited', str_contains($rfn, 'rowCount() !== 1') && str_contains($rfn, "'recurring_deleted'"));

// Saved items with no price (owner 2026-12-04: "Blank allowed, keep prices"; 0 = no price, typed on the document).
$np = ['id' => 9, 'item' => 'Website design', 'unit_price' => '0.00', 'currency' => 'MWK', 'is_active' => 1];
$wp = ['id' => 8, 'item' => 'Hosting', 'unit_price' => '150000.00', 'currency' => 'MWK', 'is_active' => 1];
[$e, $c] = billing_catalog_validate(['item' => 'Website design', 'unit_price' => '', 'currency' => 'MWK']);
t_eq('no price: a blank unit price saves (as 0 = no price)', [[], '0'], [$e, $c['unit_price']]);
[$e, $c] = billing_catalog_validate(['item' => 'Hosting', 'unit_price' => '150000', 'currency' => 'MWK']);
t_eq('no price: a priced item still saves its price', [[], '150000'], [$e, $c['unit_price']]);
t_ok('no price: a bad price is still refused', billing_catalog_validate(['item' => 'X', 'unit_price' => 'abc', 'currency' => 'MWK'])[0] !== []);
t_eq('no price: has_price', [false, true, false, false], [billing_catalog_has_price($np), billing_catalog_has_price($wp),
    billing_catalog_has_price(['unit_price' => '0.004']), billing_catalog_has_price([])]);
t_eq('no price: picker price empty, priced item 2 dp', ['', '150000.00'], [billing_catalog_pick_price($np), billing_catalog_pick_price($wp)]);
t_eq('no price: list words, priced item the amount', ['No price (typed on the document)', 'MWK150,000.00'], [billing_catalog_price_label($np), billing_catalog_price_label($wp)]);
[$e, $it] = billing_lines_validate([['qty' => '1', 'item' => 'Website design', 'unit_price' => '', 'catalog_item_id' => '9']]);
t_ok('no price: a line left with an empty unit price is refused (no silent 0)', (bool)array_filter($e, static fn($m) => strpos($m, 'type the unit price') !== false));
[$e, $it] = billing_lines_validate([['qty' => '1', 'item' => 'Website design', 'unit_price' => '0', 'catalog_item_id' => '9']]);
t_eq('no price: a typed 0 is still a free line', [[], 0.0], [$e, $it[0]['unit_price']]);
if (!defined('RECURRING_FOLLOW')) { require_once __DIR__ . '/../../app/recurring.php'; }
[$e, $it] = billing_lines_validate([['qty' => '1', 'item' => 'PMS licence', 'unit_price' => '', 'follow' => 'monthly_fee']]);
t_eq('no price: a recurring line that follows the monthly fee may leave the price empty', [[], 'monthly_fee'], [$e, $it[0]['follow'] ?? null]);
[$e, $it] = billing_lines_validate([['qty' => '1', 'item' => 'PMS licence', 'unit_price' => '', 'follow' => 'bogus']]);
t_ok('no price: an unknown follow value does not excuse an empty price', (bool)array_filter($e, static fn($m) => strpos($m, 'type the unit price') !== false));
[$e, $it] = billing_lines_validate([['qty' => '1', 'item' => '', 'description' => '', 'unit_price' => ''], ['qty' => '2', 'item' => 'Website design', 'unit_price' => '250000']]);
t_eq('no price: a blank line is still dropped, the typed price kept', [[], 1, 250000.0], [$e, count($it), $it[0]['unit_price']]);
[$e] = billing_doc_validate(['kind' => 'invoice', 'customer_name' => 'A', 'issue_date' => '2026-12-04', 'currency' => 'MWK'],
    [['qty' => '1', 'item' => 'Website design', 'unit_price' => '']]);
t_ok('no price: the document save refuses the empty price', (bool)array_filter($e, static fn($m) => strpos($m, 'type the unit price') !== false));
$plan = [['qty' => 1.0, 'item' => 'Website design', 'unit_price' => 0.0, 'cost_price' => null, 'catalog_item_id' => 9, 'follow' => 'plan']];
t_ok('no price: a schedule line cannot follow it', strpos(recurring_no_price_problem($plan, [9 => $np]), 'Set a price on the saved item first') !== false);
t_eq('no price: following a priced item is fine', '', recurring_no_price_problem([['follow' => 'plan', 'catalog_item_id' => 8]], [8 => $wp]));
t_eq('no price: a fixed line from it is fine', '', recurring_no_price_problem([['follow' => '', 'catalog_item_id' => 9]], [9 => $np]));
t_eq('no price: a switched-off item keeps the price last stored', '', recurring_no_price_problem($plan, [9 => ['is_active' => 0] + $np]));
$pr = recurring_price_items([['qty' => 1.0, 'item' => 'Website design', 'unit_price' => 90000.0, 'cost_price' => null, 'catalog_item_id' => 9, 'follow' => 'plan']], 'MWK', [9 => $np], null, 0);
t_ok('no price: a run following it makes no invoice (error), never a 0.00 line', $pr['error'] !== '' && $pr['items'][0]['unit_price'] === 90000.0);
$pr = recurring_price_items([['qty' => 1.0, 'item' => 'Hosting', 'unit_price' => 1.0, 'cost_price' => null, 'catalog_item_id' => 8, 'follow' => 'plan']], 'MWK', [8 => $wp], null, 0);
t_eq('no price: a priced item is still followed', ['', 150000.0], [$pr['error'], $pr['items'][0]['unit_price']]);
t_ok('no price: a plan at 0 still cannot be subscribed', plan_price_problem(['item' => 'P', 'unit_price' => '0.00']) !== '');
$sv = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../../app/recurring.php'));
$sv = substr($sv, (int)strpos($sv, 'function recurring_save(PDO'));
$sv = substr($sv, 0, (int)strpos($sv, "\n}\n") + 2);
t_ok('no price: recurring_save refuses a line following it (inside its transaction, before the write)', str_contains($sv, 'recurring_no_price_problem($items, $cat)')
    && strpos($sv, 'recurring_no_price_problem') > strpos($sv, 'beginTransaction') && strpos($sv, 'recurring_no_price_problem') < strpos($sv, 'INSERT INTO cp_recurring'));
foreach (['document.php', 'recurring.php'] as $pg) {
    $ps = (string)file_get_contents(__DIR__ . '/../../public/' . $pg);
    t_ok('no price: ' . $pg . ' picker uses the empty price', str_contains($ps, 'data-price="\' . e(billing_catalog_pick_price($c))'));
}
$js = (string)file_get_contents(__DIR__ . '/../../public/assets/billing.js');
t_ok('no price: billing.js adds it as a fixed line with an empty price', str_contains($js, "noPrice ? '' : price") && str_contains($js, "noPrice ? '' : 'plan'"));
t_ok('no price: billing.js refuses a licence line at a 0 monthly fee', str_contains($js, "!(num(opt.getAttribute('data-sub-price')) > 0)"));

t_done('billing_test');
