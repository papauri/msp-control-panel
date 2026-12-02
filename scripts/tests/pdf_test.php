<?php
// Builds sample billing PDFs from fixed arrays (no database) into storage/tmp/ and checks them.
// Run: php scripts/tests/pdf_test.php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/pdf.php';
require_once __DIR__ . '/../../app/domain.php';
require_once __DIR__ . '/../../app/status.php';
require_once __DIR__ . '/../../app/catalog.php';
require_once __DIR__ . '/../../app/tenants.php';
require_once __DIR__ . '/../../app/billing.php'; // billing_setting_defaults() only (pure): the default Terms texts

$root = dirname(__DIR__, 2);
$out = $root . '/storage/tmp';
if (!is_dir($out)) {
    mkdir($out, 0700, true);
}

$company = [
    'name' => 'ProManaged IT',
    'address_lines' => ['Offaly,', 'Ireland'],
    'emails' => ['info@promanaged-it.com', 'sales@promanaged-it.com'],
    'phone' => '',
    'website' => 'https://promanaged-it.com',
    'payment_details' => "Eur/\$ Account\n-----------------\nBank Name: Permanent TSB\nAccount Name: PROMANAGED IT\n"
        . "IBAN: IE04IPBS99072135995698\nBIC: IPBSIE2D\nBank account number: 35995698\nBranch code: 990721\n"
        . "Bank Code: IPBS\nBranch Address: Address: 56-59 ST. STEPHEN'S GREEN, DUBLIN, D02 H489\n\nMWK Account\n"
        . "-----------------\nStandard Bank\nBranch: CAPITAL CITY\nAccount Name: JOHN PAUL CHIRWA\n"
        . "Account Numbers: 9100006400512\n----------------------------------\n"
        . "Please contact us for more information about payment options.",
    'thank_you' => 'Thank you for your business.',
    'salesperson' => 'John Paul',
    'brand_color' => '#D40000',
    'brand_navy' => '#1B3A5C',
    'logo_path' => $root . '/public/assets/logo.png',
    // Owner 2026-12-03: the default Terms, so the page counts below include them.
    'quote_terms' => billing_setting_defaults()['quote_terms'],
    'invoice_terms' => billing_setting_defaults()['invoice_terms'],
];

function item(int $sort, $qty, string $item, string $desc, float $price): array
{
    return ['sort' => $sort, 'qty' => $qty, 'item' => $item, 'description' => $desc,
        'unit_price' => $price, 'line_total' => round($qty * $price, 2)];
}

// The owner's invoice 170133, line for line.
$invoice = [
    'id' => 1, 'kind' => 'invoice', 'number' => '170133', 'tenant_id' => null,
    'customer_name' => 'Liwonde Sun Hotel', 'customer_contact' => 'Yusuf', 'customer_email' => '', 'customer_address' => '',
    'status' => 'sent', 'issue_date' => '2026-01-17', 'due_date' => '2026-01-24', 'currency' => 'MWK',
    'salesperson' => 'John Paul', 'notes' => '', 'subtotal' => 602000.00, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0,
    'total' => 602000.00, 'amount_paid' => 0, 'balance' => 602000.00, 'tenant' => null,
    'items' => [
        item(1, 1, 'Web Hosting | Billed Monthly', 'Web Hosting for X3 sites | Liwonde Sun Hotel | Zest Garden Lodge | Kanga Resort', 100000),
        item(2, 1, '.com Domain Registration (2 Years)', 'Domain Registration (Client renews after 2 Years) for http://zestgardenlodge.com/', 134000),
        item(3, 1, '.com Domain Registration (2 Years)', 'Domain Registration (Client renews after 2 Years) for http://kangaresort.com/', 134000),
        item(4, 1, '.com Domain Registration (2 Years)', 'Domain Registration (Client renews after 2 Years) for http://airlinkmw.com/', 134000),
        item(5, 1, 'Service Fee', '1 Time Service Fee', 100000),
    ],
];

// 30 lines, with a discount, VAT and a part payment.
$long = $invoice;
$long['number'] = '170200';
$long['items'] = [];
$sub = 0.0;
for ($i = 1; $i <= 30; $i++) {
    $it = item($i, $i % 3 + 1, 'Line ' . $i, 'Monthly licence and support, line ' . $i . ($i % 4 === 0 ? ' (includes on-site visit and training for front-office staff)' : ''), 25000 + $i * 1000);
    $long['items'][] = $it;
    $sub += $it['line_total'];
}
$long['subtotal'] = round($sub, 2);
$long['discount'] = 10000.00;
$long['tax_rate'] = 16.5;
$long['tax'] = round(($sub - 10000) * 16.5 / 100, 2);
$long['total'] = round($sub - 10000 + $long['tax'], 2);
$long['amount_paid'] = 50000.00;
$long['balance'] = round($long['total'] - 50000, 2);

$quote = $invoice;
$quote['kind'] = 'quote';
$quote['number'] = 'Q-1001';
$quote['status'] = 'sent';
$quote['issue_date'] = '2026-11-09';
$quote['due_date'] = '2026-12-09';
$quote['notes'] = 'Prices include set-up. Hosting is billed monthly from the go-live date.';

$statement = [
    'tenant' => ['id' => 7, 'name' => 'Liwonde Sun Hotel', 'contact_name' => 'Yusuf', 'billing_address' => "P.O. Box 12\nLiwonde, Malawi", 'currency' => 'MWK'],
    'from' => '2026-01-01', 'to' => '2026-11-09', 'currency' => 'MWK', 'opening' => 0.0, 'closing' => 402000.00,
    'lines' => [
        ['date' => '2026-01-17', 'type' => 'invoice', 'ref' => '170133', 'description' => 'Invoice 170133', 'debit' => 602000.00, 'credit' => 0, 'balance' => 602000.00],
        ['date' => '2026-02-03', 'type' => 'payment', 'ref' => 'FT26034XK', 'description' => 'Payment, bank transfer', 'debit' => 0, 'credit' => 200000.00, 'balance' => 402000.00],
    ],
    'open_invoices' => [],
];

$payment = ['id' => 42, 'tenant_id' => 7, 'document_id' => 1, 'amount' => 200000.00, 'currency' => 'MWK', 'months' => 0,
    'reference' => 'FT26034XK', 'method' => 'bank_transfer', 'created_at' => '2026-02-03 10:15:00'];
$paidDoc = $invoice;
$paidDoc['amount_paid'] = 200000.00;
$paidDoc['balance'] = 402000.00;

// Helpers.
t_eq('money', 'MWK602,000.00', pdf_money(602000, 'MWK'));
t_eq('money negative', '-MWK1,000.50', pdf_money(-1000.5, 'MWK'));
t_eq('money zero', 'MWK0.00', pdf_money(0, 'mwk'));
t_eq('date', '17/01/2026', pdf_date('2026-01-17'));
t_eq('date time', '03/02/2026', pdf_date('2026-02-03 10:15:00'));
t_eq('date empty', '', pdf_date(null));
t_eq('qty whole', '10', pdf_qty('10.00'));
t_eq('qty part', '1.5', pdf_qty('1.50'));
t_eq('filename', 'ProManaged IT Invoice 170133.pdf', pdf_filename('Invoice', '170133'));
t_eq('filename clean', 'ProManaged IT Statement Liwonde Sun Hotel 2026-11-09.pdf', pdf_filename('Statement', 'Liwonde/Sun: Hotel 2026-11-09'));

function pages(string $pdf): int
{
    return preg_match_all('#/Type\s*/Page(?!s)#', $pdf);
}

// 170133 with VAT and a one-line note must still fit on one page.
$vat = $invoice;
$vat['tax_rate'] = 16.5;
$vat['tax'] = round(602000 * 0.165, 2);
$vat['total'] = round(602000 + $vat['tax'], 2);
$vat['balance'] = $vat['total'];
$vat['notes'] = 'Hosting renews monthly; domains renew every two years.';

// Lifetime licence (LIFETIME_PLAN.md task 8): the real saved item 1 from migrations/016_lifetime.sql (1881 characters).
$sql016 = (string)file_get_contents($root . '/migrations/016_lifetime.sql');
t_ok('016 item 1 description found', (bool)preg_match("/'Hotel Management System - Full system, lifetime licence \\(once-off\\)',\\s*'([^']*)'/", $sql016, $m016));
$fullDesc = str_replace("\r\n", "\n", $m016[1] ?? '');
t_ok('item 1 description is the long one', mb_strlen($fullDesc) > 1800);
$lifeQuote = $quote;
$lifeQuote['number'] = 'Q-1002';
$lifeQuote['lifetime'] = 1;
$lifeQuote['notes'] = '';
$lifeQuote['items'] = [item(1, 1, 'Hotel Management System - Full system, lifetime licence (once-off)', $fullDesc, 4000000)];
$lifeQuote['subtotal'] = $lifeQuote['total'] = $lifeQuote['balance'] = 4000000.00;

// pdf__fit_text: the part that fits + the rest is the whole text; the part is never taller than the room.
$fp = pdf__new('Quotation', 'T-1', $company);
$fp->SetFont('helvetica', '', 9.5);
$fp->setCellPaddings(1.6, 1.4, 1.6, 1.0);
[$fit, $rest] = pdf__fit_text($fp, 68.5, $fullDesc, 100.0);
t_ok('fit + rest = the text', $fit . $rest === $fullDesc);
t_ok('fit is not empty and not all of it', $fit !== '' && $rest !== '');
t_ok('fit height <= the room', $fp->getStringHeight(68.5, ltrim($fit)) <= 100.0);
t_ok('fit cut between words (rest starts with a space or line break)', (bool)preg_match('/^\s/', $rest));
t_eq('a short text fits whole', ['Short', ''], pdf__fit_text($fp, 68.5, 'Short', 50.0));
t_eq('nothing fits in 1 mm', ['', 'Two words'], pdf__fit_text($fp, 68.5, 'Two words', 1.0));
$huge = $fullDesc . "\n\n" . $fullDesc . "\n\n" . $fullDesc; // taller than two pages
$parts = [];
$left = $huge;
for ($guard = 0; $left !== '' && $guard < 20; $guard++) {
    [$f, $left] = pdf__fit_text($fp, 68.5, $left, 250.0);
    $parts[] = $f;
}
t_ok('a text taller than two pages splits into 3+ parts', count($parts) >= 3);
t_eq('the parts joined are the text', $huge, implode('', $parts));
t_ok('each part <= the room', !array_filter($parts, static fn($pt) => $fp->getStringHeight(68.5, ltrim($pt)) > 250.0));
t_eq('lifetime line: invoice', 'When this invoice is paid in full, the licence becomes a lifetime licence (software only).', pdf_lifetime_line(['kind' => 'invoice', 'lifetime' => 1]));
t_ok('lifetime line: quote says the resulting invoice', strpos(pdf_lifetime_line(['kind' => 'quote', 'lifetime' => '1']), 'resulting invoice') !== false);
t_eq('lifetime line: none for other documents', '', pdf_lifetime_line(['kind' => 'invoice', 'lifetime' => 0]));
$lifeBytes = pdf_document($lifeQuote, $company);
$hugeQuote = $lifeQuote;
$hugeQuote['number'] = 'Q-1003';
$hugeQuote['items'] = [item(1, 1, 'Hotel Management System - Full system, lifetime licence (once-off)', $huge, 4000000)];

// 2026-12-03 layout: an item's description reads as a list under the item; qty and money only on the item's own row.
$ir = pdf__item_rows(3, '2', 'HMS licence', "Covers the software as sold.

Modules included:
- Bookings
* Housekeeping


Not included: hosting.", ['MWK10.00', 'MWK20.00']);
t_eq('item rows: kinds', ['name', 'text', 'gap', 'sub', 'bullet', 'bullet', 'gap', 'text'], array_column($ir, 'kind'));
t_eq('item rows: name row cells', ['3', 'HMS licence', '2', 'MWK10.00', 'MWK20.00'], $ir[0]['cells']);
t_ok('item rows: no qty or money on detail rows', !array_filter(array_slice($ir, 1), static fn($r) => $r['cells'][2] . $r['cells'][3] . $r['cells'][4] !== ''));
t_eq('item rows: bullet marks dropped', 'Housekeeping', $ir[5]['cells'][1]);
t_ok('item rows: one group, last row closes it', count(array_unique(array_column($ir, 'group'))) === 1 && !empty($ir[count($ir) - 1]['last']));
t_eq('item rows: plain lines read as a list', ['name', 'bullet', 'bullet'], array_column(pdf__item_rows(1, '1', 'Training', "Front office
Housekeeping", ['a', 'b']), 'kind'));
t_eq('item rows: one sentence stays text', ['name', 'text'], array_column(pdf__item_rows(1, '1', 'Fee', '1 Time Service Fee', ['a', 'b']), 'kind'));
t_eq('item rows: no description = one row', 1, count(pdf__item_rows(1, '1', 'Fee', "  
", ['a', 'b'])));
t_eq('item rows: no name = first line heads it', 'Only text', pdf__item_rows(1, '1', '', 'Only text', ['a', 'b'])[0]['cells'][1]);
t_eq('currency name', 'MWK (Malawian kwacha)', pdf__currency_name('mwk'));
t_eq('currency name unknown', 'XYZ', pdf__currency_name('XYZ'));
t_ok('default terms set and within the 4000 limit', strlen($company['quote_terms']) > 200 && mb_strlen($company['quote_terms']) <= 4000 && mb_strlen($company['invoice_terms']) <= 4000);
$noTerms = $company;
$noTerms['invoice_terms'] = '';
t_eq('170133 still one page without terms', 1, pages(pdf_document($vat, $noTerms)));
// A 4000-character Terms text of one long line flows over the page bottom instead of running off it.
$longTerms = $company;
$longTerms['quote_terms'] = trim(str_repeat('Everything listed is delivered as described and agreed. ', 70));
t_ok('very long terms: still a PDF', strncmp(pdf_document($lifeQuote, $longTerms), '%PDF', 4) === 0);

// Follow-ups 2026-12-03. The printed text of a PDF (page streams inflated, shown strings joined by spaces), lower case.
function pdf_text(string $pdf): string
{
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
    $out = [];
    foreach ($m[1] as $s) {
        $u = @gzuncompress($s);
        if ($u !== false && preg_match_all('/\((.*?)(?<!\\\\)\)/s', $u, $t)) {
            $out = array_merge($out, $t[1]);
        }
    }
    return strtolower(preg_replace('/\s+/', ' ', implode(' ', $out)));
}
// The 170133-style invoice with VAT, a note, a part payment and the default Terms stays one page.
$partPaid = $vat;
$partPaid['amount_paid'] = 300000.00;
$partPaid['balance'] = round($vat['total'] - 300000, 2);
t_eq('170133 with VAT, note, part-paid and default terms is one page', 1, pages(pdf_document($partPaid, $company)));
// An open quote asks to be accepted; one already answered prints where it stands, never "To accept".
t_ok('sent quote: has the acceptance call', str_contains(pdf_text(pdf_document($quote, $company)), 'to accept this quotation'));
t_ok('sent quote with terms: confirms the terms above', str_contains(pdf_text(pdf_document($quote, $company)), 'and the terms above'));
$noQuoteTerms = $company;
$noQuoteTerms['quote_terms'] = '';
$tq = pdf_text(pdf_document($quote, $noQuoteTerms));
t_ok('quote without terms: no "terms above"', str_contains($tq, 'to accept this quotation') && !str_contains($tq, 'terms above'));
foreach (['accepted' => 'has been accepted', 'converted' => 'accepted and invoiced', 'declined' => 'was declined', 'expired' => 'has expired'] as $qs => $words) {
    $tq = pdf_text(pdf_document(['status' => $qs] + $quote, $company));
    t_ok("$qs quote: no acceptance call, plain status line", !str_contains($tq, 'to accept') && !str_contains($tq, 'acceptance') && str_contains($tq, $words));
}
t_ok('draft quote: still has the acceptance call', str_contains(pdf_text(pdf_document(['status' => 'draft'] + $quote, $company)), 'to accept this quotation'));
// The statement names its currency once (the summary card), not twice.
t_eq('statement: Currency shown once', 1, substr_count(pdf_text(pdf_statement($statement, $company)), 'currency'));
// A long quote never ends on a page holding only the payment details: the Acceptance block goes over with them.
// The quote with the five HMS saved items + training (before the fix its 3rd page held only the payment details).
function pdf_page_text(string $pdf, int $page): string   // the text of the page whose footer says "Page N of M"
{
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
    foreach ($m[1] as $s) {
        $u = @gzuncompress($s);
        if ($u !== false && preg_match_all('/\((.*?)(?<!\\\\)\)/s', $u, $t)) {
            $txt = strtolower(preg_replace('/\s+/', ' ', implode(' ', $t[1])));
            if (preg_match('/page ' . $page . ' of \d+/', $txt)) {
                return $txt;
            }
        }
    }
    return '';
}
preg_match_all("/SELECT '[a-z_]+', '([^']*)',\s*'([^']*)'/", str_replace("\r\n", "\n", $sql016), $m016all, PREG_SET_ORDER);
$lq = $quote;
$lq['number'] = 'Q-1042';
$lq['items'] = [];
foreach (array_slice($m016all, 0, 5) as $i => $x) {
    $lq['items'][] = item($i + 1, 1, $x[1], $x[2], [4000000, 350000, 250000, 180000, 120000][$i]);
}
$lq['items'][] = item(6, 3, 'On-site training day', "Front office\nHousekeeping\nRestaurant and bar", 85000);
$lqBytes = pdf_document($lq, $company);
$lqLast = pdf_page_text($lqBytes, pages($lqBytes));
t_ok('long quote: fixture is 3+ pages', count($lq['items']) === 6 && pages($lqBytes) >= 3);
t_ok('long quote: the last page has the payment details and the acceptance block, not the details alone',
    str_contains($lqLast, 'payment details') && str_contains($lqLast, 'acceptance'));

$files = [
    'sample-quote-lifetime.pdf' => [$lifeBytes, 2],
    'sample-quote-lifetime-3x.pdf' => [pdf_document($hugeQuote, $company), 3], // 2026-12-03 layout: description over 2+ pages, then totals, terms, acceptance
    'sample-invoice.pdf' => [pdf_document($invoice, $company), 1],
    'sample-invoice-vat.pdf' => [pdf_document($vat, $company), 1],
    'sample-invoice-long.pdf' => [pdf_document($long, $company), 3], // 2026-12-03 layout: each line shows its name and description on separate rows
    'sample-quote.pdf' => [pdf_document($quote, $company), 2], // 2026-12-03 layout: Terms and the Acceptance block follow the totals
    'sample-statement.pdf' => [pdf_statement($statement, $company), 1],
    'sample-receipt.pdf' => [pdf_receipt($payment, $paidDoc, $company), 1],
];
foreach ($files as $name => [$bytes, $wantPages]) {
    file_put_contents($out . '/' . $name, $bytes);
    t_ok("$name starts with %PDF", strncmp($bytes, '%PDF', 4) === 0);
    t_ok("$name > 5 KB", strlen($bytes) > 5120);
    t_eq("$name pages", $wantPages, pages($bytes));
    t_ok("$name title metadata", strpos($bytes, 'ProManaged IT') !== false);
}
echo "Wrote: " . implode(', ', array_map(function ($n) use ($out) { return $out . '/' . $n; }, array_keys($files))) . "\n";
t_done('pdf');
