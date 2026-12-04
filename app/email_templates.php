<?php
// Branded billing emails (BILLING.md "Email"): the same look as the ProManaged IT invoice PDF. Pure: no DB, no network.
// Table-based HTML with inline CSS (email clients ignore <style>), max-width 640px, plus a plain-text alternative.
// The logo is referenced as cid:MAIL_LOGO_CID; app/mailer.php embeds public/assets/logo.png under that id.
//
// email_render(string $kind, array $data, array $company): ['subject','html','text']
//   Every kind: $data['message'] = optional personal note (shown on top, escaped).
//   invoice | quote : $data['doc']      = billing_doc() row (number, issue_date, due_date, currency, total, amount_paid,
//                                          balance, customer_name, customer_contact, status)
//   reminder        : $data['doc'] + $data['days'] = today minus the due date, as billing_due_reminders(): -3 => "due in 3 days",
//                                          0 => "due today", 7 => "7 days overdue" (billing_send computes it from due_date)
//   payment_request : $data['tenant'] (cp_tenants row), $data['open'] (open invoice docs), $data['owed'], $data['overdue'],
//                     $data['currency']
//   statement       : $data['statement'] = billing_statement() result
//   receipt         : $data['payment'] (cp_payments row: id, amount, currency, method, reference, created_at; optional
//                     method_label, receipt_no), $data['doc'] (amount_paid / balance as they stood right after THIS payment)
//   thank_you_payment : as receipt (warm thank-you wording; the receipt PDF is attached)
//   thank_you_business: $data['doc'] = the invoice, now paid in full (the PDF attached shows PAID)
//   welcome         : $data['client'] (cp_clients row: name, contact_name, email, currency), $data['due_days'] (invoice terms)
//   quote_accepted  : $data['doc'] = the accepted quotation
//   recurring_invoice : $data['doc'] = the invoice, $data['title'] = the schedule title ("your regular invoice for <title>")
//   test            : nothing required ($data['sent_at'] optional)
//   trial_started | trial_ending | trial_ended | trial_converted (Part 3; trial_mail_data() in app/trials.php):
//                     $data['tenant'] (cp_tenants row), $data['client'] (optional), $data['type'] (business type label),
//                     $data['modules'] (labels), $data['trial'] = [started, until, days_left, length, read_only_from, locked_from],
//                     $data['offer'] = [[label, amount words]] (ending / ended), $data['plan'] = [title, every, amount, first_invoice]
//                     (converted)
//   go_live         : $data['tenant'], $data['client'] (optional), $data['type'], $data['modules'] ([[label, what it does]]),
//                     $data['module_keys'], $data['site_url'], $data['staff_url'], $data['trial_until'] ('' when not on a trial)
// Statement / payment request: $data['client'] (when known) is preferred over the tenant for names.
// $company = billing_company() (email_company_defaults() is used for anything missing; 'email_signature' optional).

if (!defined('MAIL_LOGO_CID')) {
    define('MAIL_LOGO_CID', 'pmit-logo');
}

/** The contract defaults, used for any key billing_company() does not supply. */
function email_company_defaults(): array
{
    return [
        'name' => 'ProManaged IT',
        'address_lines' => ['Offaly,', 'Ireland'],
        'emails' => ['info@promanaged-it.com', 'sales@promanaged-it.com'],
        'phone' => '',
        'website' => 'https://promanaged-it.com',
        'payment_details' => '',
        'thank_you' => 'Thank you for your business.',
        'salesperson' => 'John Paul',
        'brand_color' => '#D40000',
        'brand_navy' => '#1B3A5C',
        'email_signature' => "Accounts Department\nProManaged IT\nbilling@promanaged-it.com",
    ];
}

function em_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function em_money($amount, string $currency): string
{
    if (function_exists('billing_money')) {
        return billing_money((float)$amount, $currency);
    }
    $a = round((float)$amount, 2);
    return ($a < 0 ? '-' : '') . strtoupper($currency) . number_format(abs($a), 2, '.', ',');
}

function em_date($ymd): string
{
    if (function_exists('billing_date')) {
        return billing_date($ymd === null ? null : (string)$ymd);
    }
    $ymd = (string)$ymd;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) || $ymd === '0000-00-00') {
        return '';
    }
    return $m[3] . '/' . $m[2] . '/' . $m[1];
}

/** "due in 3 days" / "due tomorrow" / "due today" / "1 day overdue" / "7 days overdue". */
function em_due_words(int $days): string
{
    if ($days === 0) {
        return 'due today';
    }
    if ($days === 1) {
        return 'due tomorrow';
    }
    if ($days > 1) {
        return 'due in ' . $days . ' days';
    }
    $n = -$days;
    return $n . ' day' . ($n === 1 ? '' : 's') . ' overdue';
}

function em_color(string $c, string $fallback): string
{
    return preg_match('/^#[0-9A-Fa-f]{6}$/', $c) ? $c : $fallback;
}

function em_company(array $company): array
{
    $c = array_merge(email_company_defaults(), array_filter($company, function ($v) {
        return $v !== null;
    }));
    if (!isset($company['email_signature']) && function_exists('billing_setting')) {
        $sig = trim((string)billing_setting('email_signature'));
        if ($sig !== '') {
            $c['email_signature'] = $sig;
        }
    }
    foreach (['address_lines', 'emails'] as $k) {
        if (!is_array($c[$k])) {
            $c[$k] = preg_split('/\r\n|\r|\n/', (string)$c[$k]) ?: [];
        }
        $c[$k] = array_values(array_filter(array_map('trim', $c[$k]), 'strlen'));
    }
    $c['brand_color'] = em_color((string)$c['brand_color'], '#D40000');
    $c['brand_navy'] = em_color((string)$c['brand_navy'], '#1B3A5C');
    return $c;
}

function em_lines(string $s): array
{
    return preg_split('/\r\n|\r|\n/', trim($s)) ?: [];
}

function em_nl2br(string $s): string
{
    return implode('<br>', array_map('em_e', em_lines($s)));
}

/** The day before a Y-m-d date ('' when not a date). Pure. */
function em_prev_day($ymd): string
{
    $ymd = substr((string)$ymd, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return '';
    }
    return gmdate('Y-m-d', (int)gmmktime(0, 0, 0, (int)substr($ymd, 5, 2), (int)substr($ymd, 8, 2) - 1, (int)substr($ymd, 0, 4)));
}

/** The lifetime sentence of a lifetime invoice / quotation, the same words as the PDF (pdf_lifetime_line); '' otherwise. */
function em_lifetime_line(array $doc): string
{
    if ((int)($doc['lifetime'] ?? 0) !== 1) {
        return '';
    }
    return ($doc['kind'] ?? '') === 'quote'
        ? 'When the resulting invoice is paid in full, the licence becomes a lifetime licence (software only).'
        : 'When this invoice is paid in full, the licence becomes a lifetime licence (software only).';
}

function em_doc_balance(array $doc): float
{
    if (isset($doc['balance'])) {
        return round((float)$doc['balance'], 2);
    }
    return round((float)($doc['total'] ?? 0) - (float)($doc['amount_paid'] ?? 0), 2);
}

function em_greeting_name(array $doc, ?array $tenant = null, ?array $client = null): string
{
    foreach ([$doc['customer_contact'] ?? '', $client['contact_name'] ?? '', $tenant['contact_name'] ?? '', $doc['customer_name'] ?? '',
        $client['name'] ?? '', $tenant['name'] ?? ''] as $n) {
        $n = trim((string)$n);
        if ($n !== '') {
            return $n;
        }
    }
    return 'Sir or Madam';
}

/** "Bank transfer" for "bank_transfer": the label from billing_payment_methods() when loaded, else the key in plain words. */
function em_method_label(array $p): string
{
    if (trim((string)($p['method_label'] ?? '')) !== '') {
        return trim((string)$p['method_label']);
    }
    $m = trim((string)($p['method'] ?? ''));
    if ($m === '') {
        return '';
    }
    if (function_exists('billing_payment_methods')) {
        $labels = billing_payment_methods();
        if (isset($labels[$m])) {
            return (string)$labels[$m];
        }
    }
    return ucfirst(str_replace('_', ' ', $m));
}

/** Receipt number, the same as the PDF's: "<invoice no>-<payment id>" (or just the payment id when not against an invoice). */
function em_receipt_no(array $p, string $docNo): string
{
    if (trim((string)($p['receipt_no'] ?? '')) !== '') {
        return (string)$p['receipt_no'];
    }
    return trim($docNo . '-' . (string)($p['id'] ?? ''), '-');
}

/** Summary rows shared by the receipt and the thank-you-for-your-payment email. */
function em_receipt_rows(array $p, string $num, float $balance, string $cur): array
{
    $pc = (string)($p['currency'] ?? $cur);
    $rows = [['Receipt No.', em_receipt_no($p, $num)], ['Date', em_date($p['created_at'] ?? '')]];
    if ($num !== '') {
        $rows[] = ['Invoice No.', $num];
    }
    $rows[] = ['Amount Received', em_money($p['amount'] ?? 0, $pc), true];
    if (em_method_label($p) !== '') {
        $rows[] = ['Method', em_method_label($p)];
    }
    if (trim((string)($p['reference'] ?? '')) !== '') {
        $rows[] = ['Reference', (string)$p['reference']];
    }
    if ($num !== '') {
        $rows[] = ['Balance Remaining', em_money($balance, $cur)];
    }
    return $rows;
}

// ---------------------------------------------------------------- HTML building blocks

// Layout (owner 2026-12-04): a modern system font, one left edge, 8px-based spacing. Body text is flush with the card's
// 32px padding; every box (summary card, note, payment details) puts its text 24px in from its own outer edge
// (border + padding), so the contents of all boxes line up with each other. Outlook desktop gets Segoe UI (head style).
const EM_FONT = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;";
const EM_TEXT = '#1F2328';
const EM_MUTED = '#656D76';
const EM_LINE = '#E3E5E8';

function em_p(string $html, string $extra = ''): string
{
    return '<p style="margin:0 0 16px 0;' . EM_FONT . 'font-size:15px;line-height:1.6;color:' . EM_TEXT . ';' . $extra . '">' . $html . '</p>';
}

/**
 * A value as HTML, escaped. Only when the template asks for a link ($link) and the value is a whole http(s) address does
 * it become a link; a typed value that happens to be an address (a payment reference, a name) stays plain text.
 */
function em_value(string $v, array $c, bool $link = false): string
{
    $v = trim($v);
    if ($link && preg_match('#^https?://[^\s"<>]+$#i', $v)) {
        return '<a href="' . em_e($v) . '" style="color:' . $c['brand_navy'] . ';text-decoration:underline;">' . em_e($v) . '</a>';
    }
    return em_e($v);
}

/**
 * The summary card. $rows: [[label, value, bold?, link?]] (link: the value is an address to make clickable). The first bold row is the key figure: shown large at the top of the
 * card; the other rows follow in order as label / value lines. Without a bold row every row is a plain line.
 */
function em_summary(array $rows, array $c): string
{
    $key = null;
    foreach ($rows as $i => $r) {
        if (!empty($r[2])) {
            $key = $i;
            break;
        }
    }
    // One cell holds everything, so the key figure and the rows share the same 24px inset (1px border + 23px padding).
    $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F7F8FA" style="background:#F7F8FA;border:1px solid ' . EM_LINE . ';margin:8px 0 24px 0;">'
        . '<tr><td style="padding:' . ($key !== null ? '20px 23px 8px 23px' : '8px 23px') . ';' . EM_FONT . '">';
    if ($key !== null) {
        $h .= '<div style="' . EM_FONT . 'font-size:13px;line-height:1.5;color:' . EM_MUTED . ';">' . em_e($rows[$key][0]) . '</div>'
            . '<div style="' . EM_FONT . 'font-size:28px;line-height:1.25;font-weight:bold;color:' . EM_TEXT . ';padding:4px 0 12px 0;">' . em_value((string)$rows[$key][1], $c, !empty($rows[$key][3])) . '</div>';
    }
    $rest = [];
    foreach ($rows as $i => $r) {
        if ($i !== $key) {
            $rest[] = $r;
        }
    }
    if ($rest) {
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">';
        foreach ($rest as $n => $r) {
            $top = ($n > 0 || $key !== null) ? 'border-top:1px solid ' . EM_LINE . ';' : '';
            $h .= '<tr><td style="' . EM_FONT . 'font-size:14px;line-height:1.5;color:' . EM_MUTED . ';padding:12px 16px 12px 0;' . $top . 'width:45%;vertical-align:top;">' . em_e($r[0]) . '</td>'
                . '<td style="' . EM_FONT . 'font-size:14px;line-height:1.5;color:' . EM_TEXT . ';font-weight:bold;padding:12px 0;' . $top . 'text-align:right;vertical-align:top;">' . em_value((string)$r[1], $c, !empty($r[3])) . '</td></tr>';
        }
        $h .= '</table>';
    }
    return $h . '</td></tr></table>';
}

/** A table with a brand-coloured header row (white bold text). $align: 'l'|'r' per column. $footer: [label, value] total row. */
function em_grid(array $head, array $align, array $rows, array $c, ?array $footer = null): string
{
    $th = EM_FONT . 'font-size:12px;font-weight:bold;letter-spacing:0.3px;color:#FFFFFF;background:' . $c['brand_color'] . ';padding:8px 12px;white-space:nowrap;';
    $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;border:1px solid ' . EM_LINE . ';margin:0 0 24px 0;"><tr>';
    foreach ($head as $i => $t) {
        $h .= '<td bgcolor="' . $c['brand_color'] . '" style="' . $th . 'text-align:' . ($align[$i] === 'r' ? 'right' : 'left') . ';">' . em_e($t) . '</td>';
    }
    $h .= '</tr>';
    foreach ($rows as $n => $row) {
        $bg = $n % 2 ? '#F7F7F8' : '#FFFFFF';
        $h .= '<tr>';
        foreach ($row as $i => $v) {
            $h .= '<td bgcolor="' . $bg . '" style="' . EM_FONT . 'font-size:13px;line-height:1.5;color:' . EM_TEXT . ';padding:8px 12px;border-top:1px solid ' . EM_LINE . ';background:'
                . $bg . ';text-align:' . ($align[$i] === 'r' ? 'right;white-space:nowrap' : 'left') . ';vertical-align:top;">' . em_e($v) . '</td>';
        }
        $h .= '</tr>';
    }
    if ($footer !== null) {
        $span = count($head) - 1;
        $h .= '<tr><td colspan="' . $span . '" bgcolor="' . $c['brand_navy'] . '" style="' . EM_FONT . 'font-size:14px;font-weight:bold;color:#FFFFFF;background:' . $c['brand_navy'] . ';padding:12px;text-align:right;">'
            . em_e($footer[0]) . '</td><td bgcolor="' . $c['brand_navy'] . '" style="' . EM_FONT . 'font-size:14px;font-weight:bold;color:#FFFFFF;background:' . $c['brand_navy'] . ';padding:12px;text-align:right;white-space:nowrap;">'
            . em_e($footer[1]) . '</td></tr>';
    }
    return $h . '</table>';
}

function em_note(string $message, array $c): string
{
    $message = trim($message);
    if ($message === '') {
        return '';
    }
    // 4px bar + 20px padding = the same 24px inset as the summary card and the payment box.
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px 0;"><tr>'
        . '<td bgcolor="#F4F6F9" style="border-left:4px solid ' . $c['brand_navy'] . ';background:#F4F6F9;padding:16px 20px;' . EM_FONT
        . 'font-size:15px;line-height:1.6;color:' . EM_TEXT . ';">' . em_nl2br($message) . '</td></tr></table>';
}

/** "How to pay": the payment details in a bordered box; the first line of each block (blank-line separated) is bold, lines of dashes are left out. */
function em_payment_details(array $c): string
{
    $pd = trim((string)$c['payment_details']);
    if ($pd === '') {
        return '';
    }
    $html = '';
    $first = true;
    foreach (em_lines($pd) as $l) {
        $l = trim($l);
        if ($l === '') {
            $html .= '<br>';
            $first = true;
            continue;
        }
        if (preg_match('/^[-=_\s]{3,}$/', $l)) {
            continue;
        }
        $html .= $first ? '<strong style="color:' . EM_TEXT . ';">' . em_e($l) . '</strong><br>' : em_e($l) . '<br>';
        $first = false;
    }
    // The heading sits on the body's left edge; the box text is 24px in (1px border + 23px), like the summary card.
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 24px 0;"><tr>'
        . '<td style="' . EM_FONT . 'font-size:15px;line-height:1.5;font-weight:bold;color:' . EM_TEXT . ';padding:0 0 8px 0;">How to pay</td></tr>'
        . '<tr><td bgcolor="#FFFFFF" style="' . EM_FONT . 'font-size:14px;line-height:1.6;color:#3D434B;padding:16px 23px;background:#FFFFFF;border:1px solid ' . EM_LINE . ';">'
        . preg_replace('#(<br>)+$#', '', $html) . '</td></tr></table>';
}

/** The whole email around $body: light grey page, white card with a brand bar, logo + title, body, signature, footer. */
function em_layout(string $title, string $preheader, string $body, array $c, bool $payDetails): string
{
    $red = $c['brand_color'];
    $navy = $c['brand_navy'];
    // Signature (owner 2026-12-04): set apart under "Kind regards,"; the first line (the name) bold, the rest muted.
    $sigLines = array_values(array_filter(array_map('trim', em_lines((string)$c['email_signature'])), 'strlen'));
    $sig = '';
    if ($sigLines) {
        $sig = '<p style="margin:0 0 16px 0;' . EM_FONT . 'font-size:14px;line-height:1.6;color:' . EM_MUTED . ';">'
            . '<strong style="font-size:15px;color:' . EM_TEXT . ';">' . em_e($sigLines[0]) . '</strong>'
            . (count($sigLines) > 1 ? '<br>' . implode('<br>', array_map('em_e', array_slice($sigLines, 1))) : '') . '</p>';
    }
    $foot = [];
    foreach ($c['emails'] as $em) {
        $foot[] = '<a href="mailto:' . em_e($em) . '" style="color:' . $navy . ';text-decoration:none;">' . em_e($em) . '</a>';
    }
    if (trim((string)$c['phone']) !== '') {
        $foot[] = em_e($c['phone']);
    }
    $web = trim((string)$c['website']);
    if ($web !== '' && preg_match('#^https?://#i', $web)) {
        $foot[] = '<a href="' . em_e($web) . '" style="color:' . $navy . ';text-decoration:none;">' . em_e(preg_replace('#^https?://#i', '', rtrim($web, '/'))) . '</a>';
    }
    $address = implode(', ', array_map(static function ($l) {
        return em_e(rtrim((string)$l, ','));
    }, $c['address_lines']));

    return '<!DOCTYPE html><html lang="en" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="x-apple-disable-message-reformatting">'
        . '<!--[if mso]><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml>'
        . '<style>body,table,td,p,div,span,a,strong{font-family:\'Segoe UI\',Arial,sans-serif !important;}</style><![endif]-->'
        . '<title>' . em_e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F2F3F5;-webkit-text-size-adjust:100%;" bgcolor="#F2F3F5">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#F2F3F5;">' . em_e($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F2F3F5" style="background:#F2F3F5;"><tr><td align="center" style="padding:24px 16px;">'
        . '<!--[if mso]><table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="max-width:640px;width:100%;background:#FFFFFF;border:1px solid ' . EM_LINE . ';">'
        // Brand bar (thin, solid)
        . '<tr><td bgcolor="' . $red . '" style="background:' . $red . ';height:4px;font-size:0;line-height:0;">&nbsp;</td></tr>'
        // Logo + title (sentence case, navy)
        . '<tr><td style="padding:24px 32px;border-bottom:1px solid #EDEEF0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td valign="middle" align="left" width="96"><img src="cid:' . MAIL_LOGO_CID . '" width="80" alt="' . em_e($c['name']) . '" style="display:block;border:0;width:80px;height:auto;"></td>'
        . '<td valign="middle" align="right" style="' . EM_FONT . '">'
        . '<div style="' . EM_FONT . 'font-size:18px;line-height:1.3;font-weight:bold;color:' . $navy . ';">' . em_e($title) . '</div>'
        . '<div style="' . EM_FONT . 'font-size:13px;line-height:1.5;color:' . EM_MUTED . ';padding-top:4px;">' . em_e($c['name']) . '</div>'
        . '</td></tr></table></td></tr>'
        // Body: every paragraph, box and the signature start on this cell's 32px left edge
        . '<tr><td style="padding:32px 32px 16px 32px;">' . $body
        . ($payDetails ? em_payment_details($c) : '')
        . em_p(em_e($c['thank_you']))
        . em_p('Kind regards,', 'margin-bottom:8px;')
        . $sig
        . '</td></tr>'
        . '</table>'
        . '<!--[if mso]></td></tr></table><![endif]-->'
        // Footer, under the card
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:640px;width:100%;"><tr>'
        . '<td align="center" style="padding:24px 16px 8px 16px;' . EM_FONT . 'font-size:12px;line-height:1.7;color:' . EM_MUTED . ';">'
        . '<strong style="color:' . $navy . ';">' . em_e($c['name']) . '</strong>' . ($address !== '' ? '<br>' . $address : '')
        . ($foot ? '<br>' . implode(' &nbsp;|&nbsp; ', $foot) : '') . '</td></tr></table>'
        . '</td></tr></table></body></html>';
}

/** Plain-text alternative. $rows: [[label, value]]. */
function em_text(string $title, string $greeting, string $message, array $paras, array $rows, array $c, bool $payDetails, string $extra = ''): string
{
    $t = strtoupper($title) . ' - ' . $c['name'] . "\n\n";
    if (trim($message) !== '') {
        $t .= trim($message) . "\n\n";
    }
    $t .= $greeting . "\n\n";
    foreach ($paras as $p) {
        $t .= $p . "\n\n";
    }
    foreach ($rows as $r) {
        $t .= str_pad($r[0] . ':', 22) . $r[1] . "\n";
    }
    if ($rows) {
        $t .= "\n";
    }
    if ($extra !== '') {
        $t .= $extra . "\n\n";
    }
    if ($payDetails && trim((string)$c['payment_details']) !== '') {
        $t .= "HOW TO PAY\n" . trim((string)$c['payment_details']) . "\n\n";
    }
    $t .= $c['thank_you'] . "\n\nKind regards,\n" . trim((string)$c['email_signature']) . "\n\n--\n" . $c['name'] . "\n"
        . implode(' | ', array_merge($c['emails'], array_filter([trim((string)$c['phone']), trim((string)$c['website'])], 'strlen'))) . "\n";
    return $t;
}

// ---------------------------------------------------------------- the kinds

/** Every kind email_render() knows. */
function email_kinds(): array
{
    return ['invoice', 'quote', 'reminder', 'payment_request', 'statement', 'receipt', 'thank_you_payment', 'thank_you_business',
        'welcome', 'quote_accepted', 'recurring_invoice', 'test', 'trial_started', 'trial_ending', 'trial_ended', 'trial_converted', 'go_live'];
}

/** Plain words for what each licensed module does (go_live email). Keys as app/catalog.php catalog_modules(). */
function em_module_intro(): array
{
    return [
        'bookings' => 'Take and manage room bookings, check guests in and out, and see every room on one calendar.',
        'housekeeping' => 'Cleaning and maintenance tasks for each room, so the front desk always knows which rooms are ready.',
        'pos' => 'The restaurant and bar till: orders, open tabs, payments, and charges to a guest\'s room.',
        'stock' => 'Ingredients and goods: deliveries from suppliers, stock counts, and what each sale uses up.',
        'conference' => 'Conference and event enquiries, bookings and their invoices.',
        'gym' => 'Gym packages, memberships, classes and check-ins.',
        'finance' => 'Payments, invoices, receipts, refunds, shift close and the daily reports.',
        'website_cms' => 'Your public website with online booking, kept up to date from the staff area.',
        'station_kds' => 'A kitchen screen that shows each food order the moment it is placed.',
        'station_bds' => 'A bar screen that shows each drinks order the moment it is placed.',
        'station_cds' => 'A coffee bar screen for coffee and hot drink orders.',
        'station_room_service' => 'Room service orders, sent to the kitchen and charged to the guest\'s room.',
        'ai_assistant' => 'The Assistant: ask in plain words, such as "who arrives today?", and get the answer from your own records.',
    ];
}

/** Who to call about a trial: the company phone, then its first email. Pure. */
function em_trial_contact(array $c): string
{
    $parts = [];
    if (trim((string)$c['phone']) !== '') {
        $parts[] = trim((string)$c['phone']);
    }
    if (!empty($c['emails'])) {
        $parts[] = (string)$c['emails'][0];
    }
    return $parts ? implode(' or ', $parts) : 'simply reply to this email';
}

function email_render(string $kind, array $data, array $company): array
{
    $c = em_company($company);
    $msg = (string)($data['message'] ?? '');
    $doc = isset($data['doc']) && is_array($data['doc']) ? $data['doc'] : [];
    $client = isset($data['client']) && is_array($data['client']) ? $data['client']
        : (isset($doc['client']) && is_array($doc['client']) ? $doc['client'] : null);
    $docTenant = isset($doc['tenant']) && is_array($doc['tenant']) ? $doc['tenant'] : null;
    $cur = (string)($doc['currency'] ?? ($data['currency'] ?? 'MWK'));
    $num = (string)($doc['number'] ?? '');
    $balance = em_doc_balance($doc);
    $due = em_date($doc['due_date'] ?? '');
    $pay = true;
    $extraHtml = '';
    $extraText = '';

    switch ($kind) {
        case 'invoice':
        case 'recurring_invoice':
            $title = 'Invoice';
            $name = em_greeting_name($doc, $docTenant, $client);
            $what = trim((string)($data['title'] ?? ''));
            if ($kind === 'recurring_invoice') {
                $subject = 'Your regular invoice ' . $num . ($what !== '' ? ' for ' . $what : '') . ' from ' . $c['name'];
                $paras = [
                    'Please find attached your regular invoice ' . $num . ($what !== '' ? ' for ' . $what : '') . ', for '
                        . em_money($doc['total'] ?? 0, $cur) . ($due !== '' ? ', due on ' . $due : '') . '.',
                    'Thank you for continuing to work with us. The invoice is attached as a PDF and the payment details are below. '
                        . 'If you have any questions about it, simply reply to this email.',
                ];
            } else {
                $subject = 'Invoice ' . $num . ' from ' . $c['name'];
                $paras = [
                    'Please find attached invoice ' . $num . ' for ' . em_money($doc['total'] ?? 0, $cur) . ($due !== '' ? ', due on ' . $due : '') . '.',
                    'The invoice is attached as a PDF. If you have any questions about it, simply reply to this email.',
                ];
            }
            if (em_lifetime_line($doc) !== '') {
                $paras[] = em_lifetime_line($doc);
            }
            $rows = [['Invoice No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Due Date', $due],
                ['Total', em_money($doc['total'] ?? 0, $cur)]];
            if ((float)($doc['amount_paid'] ?? 0) > 0.005) {
                $rows[] = ['Amount Paid', em_money($doc['amount_paid'], $cur)];
            }
            $rows[] = ['Balance Due', em_money($balance, $cur), true];
            break;

        case 'quote':
            $title = 'Quotation';
            $pay = false;
            $name = em_greeting_name($doc, $docTenant, $client);
            $subject = 'Quotation ' . $num . ' from ' . $c['name'];
            // Owner 2026-12-04: a quotation email never states the amount; the attached PDF carries the items and prices.
            $paras = [
                'Thank you for your interest. Please find attached our quotation ' . $num . ($due !== '' ? ', valid until ' . $due : '')
                    . ', with the items and prices.',
                'To go ahead, or if you would like anything changed, simply reply to this email.',
            ];
            if (em_lifetime_line($doc) !== '') {
                $paras[] = em_lifetime_line($doc);
            }
            $rows = [['Quotation No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Valid Until', $due]];
            break;

        case 'quote_accepted':
            $title = 'Thank you';
            $pay = false;
            $name = em_greeting_name($doc, $docTenant, $client);
            $subject = 'Thank you for accepting quotation ' . $num;
            $paras = [
                'Thank you for accepting our quotation ' . $num
                    . '. We are delighted to confirm your order and look forward to working with you on it.',
                'We will be in touch shortly to arrange the next steps, and the invoice will follow separately. A copy of the accepted '
                    . 'quotation is attached for your records. If anything has changed in the meantime, simply reply to this email.',
            ];
            $rows = [['Quotation No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Status', 'Accepted']]; // no amount (owner 2026-12-04)
            break;

        case 'reminder':
            $title = 'Reminder';
            $name = em_greeting_name($doc, $docTenant, $client);
            if ($due === '') {
                // No due date (a manual reminder): a plain payment reminder, without any "due today" wording.
                $subject = 'Payment reminder: invoice ' . $num;
                $paras = [
                    'This is a friendly reminder that invoice ' . $num . ' for ' . em_money($balance, $cur) . ' is still open on your account.',
                    'If you have already arranged payment, thank you, and please ignore this reminder. A copy of the invoice is attached.',
                ];
                $rows = [['Invoice No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Balance Due', em_money($balance, $cur), true]];
                break;
            }
            $days = -(int)($data['days'] ?? 0); // days until due
            $words = em_due_words($days);
            if ($days < 0) {
                $subject = 'Overdue: invoice ' . $num . ' is ' . $words;
                $paras = [
                    'Our records show that invoice ' . $num . ' for ' . em_money($balance, $cur) . ' was due on ' . $due
                        . ' and is now ' . $words . '.',
                    'We would be grateful if you could arrange payment at your earliest convenience. If you have already paid, thank you, and please '
                        . 'reply with the payment reference so we can match it. A copy of the invoice is attached.',
                ];
            } else {
                $subject = 'Reminder: invoice ' . $num . ' is ' . $words;
                $paras = [
                    'This is a friendly reminder that invoice ' . $num . ' for ' . em_money($balance, $cur) . ' is ' . $words
                        . ($days > 0 ? ' (' . $due . ')' : '') . '.',
                    'If you have already arranged payment, thank you, and please ignore this reminder. A copy of the invoice is attached.',
                ];
            }
            $rows = [['Invoice No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Due Date', $due],
                ['Status', ucfirst($words)], ['Balance Due', em_money($balance, $cur), true]];
            break;

        case 'payment_request':
            $title = 'Payment request';
            $tenant = (array)($data['tenant'] ?? []);
            if ($client && trim((string)($client['name'] ?? '')) !== '') {
                $tenant['name'] = (string)$client['name'];
            }
            $open = (array)($data['open'] ?? []);
            $cur = (string)($data['currency'] ?? ($tenant['currency'] ?? ($open[0]['currency'] ?? 'MWK')));
            $owed = isset($data['owed']) ? (float)$data['owed'] : array_sum(array_map('em_doc_balance', $open));
            $overdue = (float)($data['overdue'] ?? 0);
            $name = em_greeting_name([], $tenant, $client);
            $subject = 'Payment request from ' . $c['name'] . ': ' . em_money($owed, $cur) . ' outstanding';
            $paras = [
                'Below is a summary of the invoices currently open on the account of ' . ($tenant['name'] ?? 'your business') . ', with a total of '
                    . em_money($owed, $cur) . ' outstanding' . ($overdue > 0.005 ? ', of which ' . em_money($overdue, $cur) . ' is overdue' : '') . '.',
                'We would be grateful if you could arrange payment. Each invoice and an up-to-date statement are attached. If you have already '
                    . 'paid, thank you, and please reply with the payment reference.',
            ];
            $grid = [];
            $textRows = [];
            foreach ($open as $d) {
                $dc = (string)($d['currency'] ?? $cur);
                $late = !empty($d['is_overdue']) ? ' (overdue)' : '';
                $grid[] = [(string)($d['number'] ?? ''), em_date($d['issue_date'] ?? ''), em_date($d['due_date'] ?? '') . $late,
                    em_money($d['total'] ?? 0, $dc), em_money(em_doc_balance($d), $dc)];
                $textRows[] = '  ' . ($d['number'] ?? '') . '  ' . em_date($d['issue_date'] ?? '') . '  due ' . em_date($d['due_date'] ?? '') . $late
                    . '  ' . em_money(em_doc_balance($d), $dc);
            }
            $extraHtml = em_grid(['Invoice No.', 'Date', 'Due Date', 'Total', 'Balance'], ['l', 'l', 'l', 'r', 'r'], $grid, $c,
                ['Total owed', em_money($owed, $cur)]);
            $extraText = "OPEN INVOICES\n" . implode("\n", $textRows) . "\n  Total owed: " . em_money($owed, $cur);
            $rows = [];
            break;

        case 'statement':
            $title = 'Statement';
            $st = (array)($data['statement'] ?? []);
            $tenant = (array)($st['tenant'] ?? []);
            $sc = isset($st['client']) && is_array($st['client']) ? $st['client'] : $client;
            if ($sc && trim((string)($sc['name'] ?? '')) !== '') {
                $tenant['name'] = (string)$sc['name'];
            }
            $cur = (string)($st['currency'] ?? ($tenant['currency'] ?? 'MWK'));
            $name = em_greeting_name([], $tenant, $sc);
            $period = em_date($st['from'] ?? '') . ' - ' . em_date($st['to'] ?? '');
            $subject = 'Statement of account from ' . $c['name'] . ' (' . $period . ')';
            $closing = (float)($st['closing'] ?? 0);
            $paras = [
                'Please find attached the statement of account for ' . ($tenant['name'] ?? 'your business') . ' for ' . $period . '.',
                $closing > 0.005
                    ? 'The amount owed at the end of the period is ' . em_money($closing, $cur) . '. If anything does not match your records, simply reply to this email.'
                    : 'Your account is fully paid up at the end of the period. Thank you.',
            ];
            $rows = [['Account', (string)($tenant['name'] ?? '')], ['Period', $period], ['Opening balance', em_money($st['opening'] ?? 0, $cur)],
                ['Amount owed', em_money($closing, $cur), true]];
            $pay = $closing > 0.005;
            break;

        case 'receipt':
        case 'thank_you_payment':
            $p = (array)($data['payment'] ?? []);
            $pc = (string)($p['currency'] ?? $cur);
            $amount = em_money($p['amount'] ?? 0, $pc);
            $name = em_greeting_name($doc, $docTenant, $client);
            $against = $num !== '' ? ' against invoice ' . $num : '';
            if ($kind === 'receipt') {
                $title = 'Receipt';
                $pay = false;
                $subject = 'Receipt for your payment of ' . $amount . ($num !== '' ? ' (invoice ' . $num . ')' : '');
                $paras = [
                    'Thank you. We have received your payment of ' . $amount . $against . '.',
                    $num === '' ? 'Your receipt is attached.'
                        : ($balance > 0.005 ? 'A balance of ' . em_money($balance, $cur) . ' remained on this invoice after this payment. Your receipt is attached.'
                            : 'This invoice is now paid in full. Your receipt is attached.'),
                ];
            } else {
                $title = 'Thank you';
                $pay = $num !== '' && $balance > 0.005;
                $subject = 'Thank you for your payment of ' . $amount;
                $paras = [
                    'Thank you very much for your payment of ' . $amount . $against . '. It has been received and recorded on your account, '
                        . 'and we truly appreciate it.',
                    $num === '' ? 'Your receipt is attached for your records.'
                        : ($balance > 0.005
                            ? 'A balance of ' . em_money($balance, $cur) . ' remains on this invoice; the payment details are below for when you are ready. '
                                . 'Your receipt is attached for your records.'
                            : 'Invoice ' . $num . ' is now paid in full. Your receipt is attached for your records.'),
                ];
            }
            $rows = em_receipt_rows($p, $num, $balance, $cur);
            break;

        case 'thank_you_business':
            $title = 'Thank you';
            $pay = false;
            $name = em_greeting_name($doc, $docTenant, $client);
            $subject = 'Thank you for your business: invoice ' . $num . ' is paid in full';
            $paras = [
                'Thank you. Invoice ' . $num . ' for ' . em_money($doc['total'] ?? 0, $cur) . ' is now paid in full, and we are very grateful '
                    . 'for your business.',
                'It is a pleasure working with you. A copy of the invoice marked as paid is attached for your records. Whenever you need '
                    . 'anything else, simply reply to this email and we will be glad to help.',
            ];
            $rows = [['Invoice No.', $num], ['Date', em_date($doc['issue_date'] ?? '')], ['Total', em_money($doc['total'] ?? 0, $cur)],
                ['Amount Paid', em_money($doc['amount_paid'] ?? ($doc['total'] ?? 0), $cur)], ['Balance Due', em_money(max(0.0, $balance), $cur), true]];
            break;

        case 'welcome':
            $title = 'Welcome';
            $cl = (array)($client ?? []);
            $cur = (string)($data['currency'] ?? ($cl['currency'] ?? $cur));
            $name = em_greeting_name([], null, $cl);
            $dueDays = max(0, (int)($data['due_days'] ?? 7));
            $dayWords = $dueDays . ' day' . ($dueDays === 1 ? '' : 's');
            $isCompany = ($cl['kind'] ?? 'company') !== 'individual' && trim((string)($cl['name'] ?? '')) !== '';
            $subject = 'Welcome to ' . $c['name'];
            $paras = [
                'Welcome to ' . $c['name'] . ', and thank you for choosing us. We are delighted to be working with '
                    . ($isCompany ? (string)$cl['name'] : 'you') . '.',
                'Here is how billing works with us. Every invoice is emailed to you as a PDF, showing what it is for, the amount, the due date '
                    . 'and how to pay. Invoices are due within ' . $dayWords . ' of their date unless we have agreed otherwise.',
                'As a courtesy we send a short reminder before an invoice falls due, and again if it becomes overdue. Every payment you make '
                    . 'is confirmed with a receipt, and you can ask us for a statement of your account at any time.',
                'Our payment details are below. Please quote the invoice number as the payment reference so we can match your payment quickly. '
                    . 'If anything is unclear, or you would like invoices sent to a different address, simply reply to this email.',
            ];
            $rows = [['Account', (string)($cl['name'] ?? '')]];
            if (trim((string)($cl['email'] ?? '')) !== '') {
                $rows[] = ['Invoices sent to', (string)$cl['email']];
            }
            $rows[] = ['Currency', strtoupper($cur)];
            $rows[] = ['Payment terms', $dayWords . ' from the invoice date'];
            break;

        case 'trial_started':
        case 'trial_ending':
        case 'trial_ended':
        case 'trial_converted':
            $tn = (array)($data['tenant'] ?? []);
            $tr = (array)($data['trial'] ?? []);
            $bn = trim((string)($tn['name'] ?? '')) !== '' ? (string)$tn['name'] : 'your business';
            $name = em_greeting_name([], $tn, $client);
            $until = em_date($tr['until'] ?? '');
            $left = isset($tr['days_left']) ? (int)$tr['days_left'] : 0;
            $leftWords = $left <= 0 ? 'today is the last day' : ($left === 1 ? '1 day is left' : $left . ' days are left');
            $who = em_trial_contact($c);
            $mods = array_values(array_filter(array_map('strval', (array)($data['modules'] ?? [])), 'strlen'));
            $offer = (array)($data['offer'] ?? []);
            $roFrom = em_date($tr['read_only_from'] ?? '');
            $lockFrom = em_date($tr['locked_from'] ?? '');
            $offerText = '';
            if ($offer) {
                $grid = [];
                foreach ($offer as $o) {
                    $grid[] = [(string)($o[0] ?? ''), (string)($o[1] ?? '')];
                    $offerText .= '  ' . ($o[0] ?? '') . ': ' . ($o[1] ?? '') . "\n";
                }
                $extraHtml = em_grid(['To continue', 'Price'], ['l', 'r'], $grid, $c);
                $extraText = "TO CONTINUE\n" . rtrim($offerText);
            }
            $pay = false;
            if ($kind === 'trial_started') {
                $title = 'Free trial';
                $len = isset($tr['length']) ? (int)$tr['length'] : 0;
                $subject = 'Your free trial has started' . ($until !== '' ? ': it runs until ' . $until : '');
                $paras = [
                    'Welcome, and thank you for trying our system at ' . $bn . '. Your free trial has started'
                        . ($len > 0 ? ' and runs for ' . $len . ' day' . ($len === 1 ? '' : 's') : '') . ($until !== '' ? ', until ' . $until : '') . '.',
                    $mods ? 'Everything in your package is switched on for the trial: ' . implode(', ', $mods) . '. Use it with your real work: '
                        . 'everything you enter is kept when you continue.'
                        : 'Everything in your package is switched on for the trial. Use it with your real work: everything you enter is kept when you continue.',
                    'If you have any questions, or would like a hand setting anything up, call or write to us: ' . $who . '. We will remind you before the trial ends.',
                ];
                $rows = [['Business', $bn]];
                if (trim((string)($data['type'] ?? '')) !== '') {
                    $rows[] = ['Package', (string)$data['type']];
                }
                $rows[] = ['Trial starts', em_date($tr['started'] ?? '')];
                $rows[] = ['Trial ends', $until, true];
                $extraHtml = '';
                $extraText = '';
            } elseif ($kind === 'trial_ending') {
                $title = 'Free trial';
                $subject = $left <= 0 ? 'Your free trial ends today' : 'Your free trial ends in ' . $left . ' day' . ($left === 1 ? '' : 's');
                $paras = [
                    'This is a friendly note that the free trial at ' . $bn . ' ends on ' . $until . ' (' . $leftWords . ').',
                    'To keep using the system without a break, simply reply to this email or contact us (' . $who . ') and we will set up your subscription. '
                        . 'Everything you have entered during the trial stays exactly as it is.',
                    'If you do nothing, after the trial the system becomes view-only' . ($roFrom !== '' ? ' from ' . $roFrom : '')
                        . ' and the staff area pauses' . ($lockFrom !== '' ? ' from ' . $lockFrom : '') . '. Your data is never deleted.',
                ];
                if (!$offer) {
                    $paras[] = 'Reply to this email and we will send you a quotation for continuing.';
                }
                $rows = [['Business', $bn], ['Trial ends', $until, true]];
            } elseif ($kind === 'trial_ended') {
                $title = 'Free trial ended';
                $pay = true;
                $subject = 'Your free trial has ended';
                $paras = [
                    'Thank you for trying our system at ' . $bn . '. The free trial ended on ' . $until . '.',
                    'What happens now: the staff area is view-only' . ($lockFrom !== '' ? ' until ' . em_date(em_prev_day($tr['locked_from'] ?? '')) : '')
                        . ' (you can still look things up and export your data), then it pauses. Your data is safe and is never deleted, and your website stays open for guests.',
                    'To continue, reply to this email or contact us (' . $who . '). Once your subscription is set up and paid, everything switches back on '
                        . 'by itself, with all your data as you left it. The payment details are below.',
                ];
                $rows = [['Business', $bn], ['Trial ended', $until]];
                if ($lockFrom !== '') {
                    $rows[] = ['Staff area pauses', $lockFrom, true];
                }
            } else {
                $title = 'Thank you';
                $pl = (array)($data['plan'] ?? []);
                $subject = 'Thank you for choosing ' . $c['name'];
                $paras = [
                    'Thank you for choosing ' . $c['name'] . ' for ' . $bn . '. We are delighted that you are staying with us after the free trial.',
                    !empty($pl['title'])
                        ? 'Your subscription is ' . $pl['title'] . ', billed ' . ($pl['every'] ?? 'every month') . '. '
                            . (!empty($pl['first_invoice']) ? 'Your first invoice (' . $pl['first_invoice'] . ') will reach you separately. ' : 'Your first invoice will reach you separately. ')
                            . 'Your system keeps running as it is, with all your data.'
                        : 'Your first invoice will reach you separately. Your system keeps running as it is, with all your data.',
                    'Whenever you need anything, simply reply to this email or contact us: ' . $who . '.',
                ];
                $rows = [['Business', $bn]];
                if (!empty($pl['title'])) {
                    $rows[] = ['Plan', (string)$pl['title']];
                    $rows[] = ['Billed', ucfirst((string)($pl['every'] ?? ''))];
                    $rows[] = ['Amount', (string)($pl['amount'] ?? ''), true];
                }
                $extraHtml = '';
                $extraText = '';
            }
            break;

        case 'go_live':
            // Sent by hand from the business page when it is ready to go live. Never carries passwords or login details.
            $tn = (array)($data['tenant'] ?? []);
            $bn = trim((string)($tn['name'] ?? '')) !== '' ? (string)$tn['name'] : 'your business';
            $name = em_greeting_name([], $tn, $client);
            $who = em_trial_contact($c);
            $mods = [];
            foreach ((array)($data['modules'] ?? []) as $m) {
                if (is_array($m) && trim((string)($m[0] ?? '')) !== '') {
                    $mods[] = [(string)$m[0], (string)($m[1] ?? '')];
                }
            }
            $keys = array_map('strval', (array)($data['module_keys'] ?? []));
            $siteUrl = (string)($data['site_url'] ?? '');
            $staffUrl = (string)($data['staff_url'] ?? '');
            $trialUntil = em_date($data['trial_until'] ?? '');
            $pay = false;
            $title = 'Welcome';
            $subject = 'Your new system at ' . $bn . ' is ready: how to get started';
            $paras = [
                'Your new system for ' . $bn . ' is ready to use. This email introduces it and explains how to get started.',
                'Everything runs in one place, in a web browser on a computer, tablet or phone, with nothing to install.'
                    . (in_array('website_cms', $keys, true) && in_array('bookings', $keys, true)
                        ? ' Your website and the staff area share the same information, so a booking made online appears at the front desk straight away.' : ''),
                'Signing in: the staff area is at ' . ($staffUrl !== '' ? $staffUrl : 'your website address followed by /admin/') . '. Each person has their own '
                    . 'login, so every action is recorded under their name. Login details are given to you separately and are never sent in emails like this one. '
                    . 'Please change your password the first time you sign in.',
                'To get started: sign in and change your password; check your rooms, rates and policies'
                    . (in_array('pos', $keys, true) ? '; check the menu and prices on the till' : '')
                    . '; add each member of staff with their own login and the right role; then make one practice booking from start to finish.',
                'Every screen has a step-by-step guide in plain words' . (in_array('ai_assistant', $keys, true) ? ', and the Assistant can answer questions about your own records' : '')
                    . '. Your data belongs to you: it is backed up every day and is never deleted.',
                ($trialUntil !== '' ? 'You are on a free trial until ' . $trialUntil . ', and we will remind you before it ends. ' : '')
                    . 'If you have any questions, or would like us to walk your team through the system, call or write to us: ' . $who . '.',
            ];
            $rows = [['Business', $bn]];
            if ($siteUrl !== '') {
                $rows[] = ['Website', $siteUrl, false, true];
            }
            if ($staffUrl !== '') {
                $rows[] = ['Staff area', $staffUrl, true, true];
            }
            if (trim((string)($data['type'] ?? '')) !== '') {
                $rows[] = ['Package', (string)$data['type']];
            }
            if ($trialUntil !== '') {
                $rows[] = ['Free trial until', $trialUntil];
            }
            if ($mods) {
                $extraHtml = em_grid(['What is included', 'What it does'], ['l', 'l'], $mods, $c);
                $extraText = "WHAT IS INCLUDED\n";
                foreach ($mods as $m) {
                    $extraText .= '  ' . $m[0] . ($m[1] !== '' ? ': ' . $m[1] : '') . "\n";
                }
                $extraText = rtrim($extraText);
            }
            break;

        case 'test':
            $title = 'Test email';
            $pay = false;
            $name = 'there';
            $subject = 'Test email from ' . $c['name'];
            $paras = [
                'This is a test email from the ' . $c['name'] . ' licence panel.',
                'If you can read this, sending email is working and the branding below is how invoices, quotations and reminders will look.',
            ];
            $rows = [['Sent', (string)($data['sent_at'] ?? date('d/m/Y H:i'))]];
            break;

        default:
            throw new InvalidArgumentException('Unknown email kind: ' . $kind);
    }

    $greeting = 'Dear ' . $name . ',';
    $body = em_note($msg, $c) . em_p(em_e($greeting));
    foreach ($paras as $para) {
        $body .= em_p(em_e($para));
    }
    if ($rows) {
        $body .= em_summary($rows, $c);
    }
    $body .= $extraHtml;

    return [
        'subject' => trim(preg_replace('/[\r\n\t]+/', ' ', $subject)),
        'html' => em_layout($title, $paras[0], $body, $c, $pay),
        'text' => em_text($title, $greeting, $msg, $paras, $rows, $c, $pay, $extraText),
    ];
}
