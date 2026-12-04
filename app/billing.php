<?php
// Billing (owner 2026-11-09): invoices, quotations, payments against invoices, statements, reminders, company settings.
// Contract: BILLING.md. Nothing runs at include time. Money is rounded to 2 dp and compared with BILLING_TOLERANCE.

const BILLING_TOLERANCE = 0.005;
// A lifetime licence (owner 2026-12-01): paid_until is this date and cp_tenants.lifetime_at is set. tenant_valid_date
// allows up to the year 2100, so nothing may ever add months to it (BILLING.md, Money rules: lifetime).
const BILLING_LIFETIME_UNTIL = '2100-12-31';
// The largest amount any invoice, line or total may reach: payments are stored in DECIMAL(12,2), and the database does
// not refuse a bigger number (no strict mode), it would cut it short and the books would no longer add up.
const BILLING_MAX_AMOUNT = 9999999999.99;

/** Pure. '' when every amount of these totals (billing_calc_totals) fits, else the problem in words. */
function billing_amount_problem(array $t): string
{
    $big = abs((float)($t['subtotal'] ?? 0)) > BILLING_MAX_AMOUNT || abs((float)($t['total'] ?? 0)) > BILLING_MAX_AMOUNT;
    foreach ((array)($t['items'] ?? []) as $it) {
        $big = $big || abs((float)($it['line_total'] ?? 0)) > BILLING_MAX_AMOUNT;
    }
    return $big ? 'That amount is too large: no line or total may be more than ' . number_format(BILLING_MAX_AMOUNT, 2) . '.' : '';
}

// ---------------------------------------------------------------------------------------------------------------
// Automation hooks (Part 2). Events are queued and fired only after the transaction that caused them has committed:
// a function that opened its own transaction flushes after its commit; inside a caller's transaction the event waits
// until that caller calls billing_events_flush() (or is dropped by billing_events_clear() on rollback).
// automation_event() lives in app/automation.php (agent AUTOMATION); it is loaded only when an event fires.
// ---------------------------------------------------------------------------------------------------------------

// Master switch (tests turn it off so nothing can ever be sent).
function billing_automation_enabled(?bool $set = null): bool
{
    static $on = true;
    if ($set !== null) {
        $on = $set;
    }
    return $on;
}

function billing_events_queue(?array $add = null, bool $take = false): array
{
    static $q = [];
    if ($add !== null) {
        $q[] = $add;
    }
    if ($take) {
        $out = $q;
        $q = [];
        return $out;
    }
    return $q;
}

function billing_event(string $event, array $data): void
{
    billing_events_queue([$event, $data]);
}

function billing_events_clear(): void
{
    billing_events_queue(null, true);
}

function billing_events_flush(PDO $pdo): void
{
    $events = billing_events_queue(null, true);
    if (!$events || !billing_automation_enabled() || $pdo->inTransaction()) {
        return;
    }
    if (!function_exists('automation_event') && is_file(__DIR__ . '/automation.php')) {
        require_once __DIR__ . '/automation.php';
    }
    if (!function_exists('automation_event')) {
        return;
    }
    foreach ($events as [$event, $data]) {
        try {
            automation_event($pdo, $event, $data);
        } catch (Throwable $e) {
            error_log('automation_event ' . $event . ': ' . $e->getMessage());
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------
// One-time form tokens (a double click on "Record payment" must not record it twice). Kept in the session.
// ---------------------------------------------------------------------------------------------------------------

function billing_once_issue(string $scope): string
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = [];
    }
    $tok = bin2hex(random_bytes(16));
    $list = isset($_SESSION['once'][$scope]) && is_array($_SESSION['once'][$scope]) ? $_SESSION['once'][$scope] : [];
    $now = time();
    foreach ($list as $k => $t) {
        if ($now - (int)$t > 86400) {
            unset($list[$k]);
        }
    }
    $list[$tok] = $now;
    if (count($list) > 50) {
        $list = array_slice($list, -50, null, true);
    }
    $_SESSION['once'][$scope] = $list;
    return $tok;
}

// True once per issued token; a repeat (double click, back + resubmit) returns false.
function billing_once_consume(string $scope, string $token): bool
{
    if ($token === '' || !isset($_SESSION['once'][$scope][$token])) {
        return false;
    }
    unset($_SESSION['once'][$scope][$token]);
    return true;
}

// ---------------------------------------------------------------------------------------------------------------
// Settings
// ---------------------------------------------------------------------------------------------------------------

function billing_setting_defaults(): array
{
    return [
        'company_name' => 'ProManaged IT',
        'company_address' => "Offaly,\nIreland",
        'company_emails' => "info@promanaged-it.com\nsales@promanaged-it.com",
        'company_phone' => '',
        'company_website' => 'https://promanaged-it.com',
        'salesperson' => 'John Paul',
        'default_currency' => 'MWK',
        'invoice_next_number' => '170134',
        'quote_next_number' => 'Q-1001',
        'invoice_due_days' => '7',
        'quote_valid_days' => '30',
        'tax_rate' => '0',
        'tax_label' => 'VAT',
        'thank_you' => 'Thank you for your business.',
        'payment_details' => "Eur/\$ Account\n-----------------\nBank Name: Permanent TSB\nAccount Name: PROMANAGED IT\n"
            . "IBAN: IE04IPBS99072135995698\nBIC: IPBSIE2D\nBank account number: 35995698\nBranch code: 990721\n"
            . "Bank Code: IPBS\nBranch Address: Address: 56-59 ST. STEPHEN'S GREEN, DUBLIN, D02 H489\n\n"
            . "MWK Account\n-----------------\nStandard Bank\nBranch: CAPITAL CITY\nAccount Name: JOHN PAUL CHIRWA\n"
            . "Account Numbers: 9100006400512\n----------------------------------\n"
            . 'Please contact us for more information about payment options.',
        'email_signature' => "Accounts Department\nProManaged IT\nbilling@promanaged-it.com",
        // Owner 2026-12-03: the Terms printed on every quotation / invoice PDF (plain text; empty = no Terms section).
        'quote_terms' => "Validity: this quotation is valid until the date shown above. After that date the prices and availability may change.\n"
            . "What the price covers: exactly the items, quantities and descriptions listed above. Anything not listed, such as extra work, "
            . "hardware, travel or third-party fees, is quoted separately before any work on it starts.\n"
            . "Payment: when you accept this quotation we send an invoice for the total shown. Payment is due by the due date on that invoice "
            . "unless we agree otherwise in writing.\n"
            . "Delivery: we agree the start date and timetable with you once the quotation is accepted.\n"
            . "Support and updates: included only where they are listed above. Any other support is available at our usual rates.\n"
            . "Ownership: goods become yours, and licences are granted in full, once the invoice for them is paid in full.\n"
            . "Prices are in the currency shown. Tax is included only where a tax line is shown.",
        'invoice_terms' => "Payment is due by the due date shown above. Please use the invoice number as your payment reference.\n"
            . "Goods on this invoice become yours, and licences on it are granted in full, once it is paid in full.\n"
            . "If anything on this invoice does not match what was agreed, please tell us before the due date and we will put it right.",
        // Owner 2026-12-01: addresses copied (CC) on every email the panel sends to a client (billing_always_cc).
        'always_cc' => '',
        // Owner 2026-12-04: the From (and Reply-To) of billing emails (billing_mail_from_for); empty = MAIL_FROM_EMAIL.
        'billing_from_email' => 'billing@promanaged-it.com',
        'reminder_days' => '3,0,7,14',
        'auto_reminders' => '1',
        'brand_color' => '#D40000',
        'brand_navy' => '#1B3A5C',
        // Free trials and plans (Part 3).
        'trial_grace_days' => '0',
        'trial_readonly_days' => '3',
        'trial_reminder_days' => '7,3,1',
        'default_grace_days' => '14',
        'default_readonly_days' => '14',
        'annual_discount_pct' => '0',
    ];
}

// Static cache of the stored settings. $reset drops it (after a save, or inside a rolled-back test).
function billing_settings_cache(?PDO $pdo = null, bool $reset = false): array
{
    static $cache = null;
    if ($reset) {
        $cache = null;
        return [];
    }
    if ($cache === null) {
        $cache = [];
        $pdo = $pdo ?? db();
        foreach ($pdo->query('SELECT setting_key, setting_value FROM cp_settings') as $r) {
            $cache[(string)$r['setting_key']] = (string)$r['setting_value'];
        }
    }
    return $cache;
}

function billing_setting(string $key): string
{
    $stored = billing_settings_cache();
    if (array_key_exists($key, $stored)) {
        return $stored[$key];
    }
    $d = billing_setting_defaults();
    return $d[$key] ?? '';
}

function billing_settings_all(): array
{
    $out = billing_setting_defaults();
    foreach (billing_settings_cache() as $k => $v) {
        if (array_key_exists($k, $out)) {
            $out[$k] = $v;
        }
    }
    return $out;
}

// Pure. Returns [errors, clean] for the settings form. Only known keys are kept.
function billing_settings_validate(array $in): array
{
    $err = [];
    $clean = [];
    $defaults = billing_setting_defaults();
    $limits = ['payment_details' => 4000, 'company_address' => 1000, 'company_emails' => 1000, 'email_signature' => 1000, 'thank_you' => 500,
        'always_cc' => 1000, 'quote_terms' => 4000, 'invoice_terms' => 4000];
    foreach ($defaults as $k => $d) {
        if (!array_key_exists($k, $in)) {
            continue;
        }
        $v = is_string($in[$k]) ? str_replace("\r\n", "\n", $in[$k]) : '';
        $v = mb_substr(trim($v, " \t\n\r\0\x0B"), 0, $limits[$k] ?? 190);
        $clean[$k] = $v;
    }
    if (isset($clean['company_name']) && $clean['company_name'] === '') {
        $err[] = 'Company name is required.';
    }
    if (isset($clean['company_emails'])) {
        foreach (billing_parse_emails($clean['company_emails'], true) as $bad) {
            $err[] = 'Not a valid email address: ' . $bad;
        }
    }
    if (isset($clean['always_cc'])) {
        $bad = billing_parse_emails($clean['always_cc'], true);
        foreach ($bad as $b) {
            $err[] = 'Always copy to: not a valid email address: ' . $b;
        }
        $good = billing_parse_emails($clean['always_cc']);
        if (!$bad && count($good) > 10) {
            $err[] = 'Always copy to: at most 10 addresses.';
        }
        $clean['always_cc'] = implode(', ', $good); // one tidy list: "a@x.com, b@y.com"
    }
    if (isset($clean['billing_from_email']) && $clean['billing_from_email'] !== '') {
        $bad = billing_parse_emails($clean['billing_from_email'], true);
        $good = billing_parse_emails($clean['billing_from_email']);
        if ($bad) {
            $err[] = 'Billing emails come from: not a valid email address: ' . $bad[0];
        } elseif (count($good) !== 1) {
            $err[] = 'Billing emails come from: one address only.';
        } else {
            $clean['billing_from_email'] = $good[0];
        }
    }
    if (isset($clean['company_website']) && $clean['company_website'] !== ''
        && !preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', $clean['company_website'])) {
        $err[] = 'Website must start with http:// or https://';
    }
    if (isset($clean['default_currency'])) {
        $clean['default_currency'] = strtoupper($clean['default_currency']);
        if (!preg_match('/^[A-Z]{3}$/', $clean['default_currency'])) {
            $err[] = 'Default currency must be a 3-letter code such as MWK.';
        }
    }
    foreach (['invoice_next_number' => 'Next invoice number', 'quote_next_number' => 'Next quotation number'] as $k => $label) {
        if (isset($clean[$k]) && !preg_match('/^[A-Za-z0-9\/_-]{0,30}[0-9]{1,9}$/', $clean[$k])) {
            $err[] = $label . ' must end in digits (for example 170134 or Q-1001), letters, digits, - / _ only.';
        }
    }
    foreach (['invoice_due_days' => 'Invoice due days', 'quote_valid_days' => 'Quotation valid days'] as $k => $label) {
        if (isset($clean[$k]) && (!preg_match('/^\d{1,3}$/', $clean[$k]) || (int)$clean[$k] > 365)) {
            $err[] = $label . ' must be a whole number from 0 to 365.';
        }
    }
    if (isset($clean['tax_rate'])) {
        if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $clean['tax_rate'])) {
            $err[] = 'Tax rate must be a percentage from 0 to 99.99, for example 16.5.';
        }
    }
    if (isset($clean['reminder_days'])) {
        $clean['reminder_days'] = preg_replace('/\s+/', '', $clean['reminder_days']);
        if ($clean['reminder_days'] !== '' && !preg_match('/^\d{1,3}(,\d{1,3})*$/', $clean['reminder_days'])) {
            $err[] = 'Reminder days must be whole numbers separated by commas, for example 3,0,7,14.';
        }
    }
    foreach (['trial_grace_days' => 'Grace days after a trial', 'trial_readonly_days' => 'Read-only days after a trial',
        'default_grace_days' => 'Normal grace days', 'default_readonly_days' => 'Normal read-only days'] as $k => $label) {
        if (isset($clean[$k]) && (!preg_match('/^\d{1,3}$/', $clean[$k]) || (int)$clean[$k] > 365)) {
            $err[] = $label . ' must be a whole number from 0 to 365.';
        }
    }
    if (isset($clean['trial_reminder_days'])) {
        $clean['trial_reminder_days'] = preg_replace('/\s+/', '', $clean['trial_reminder_days']);
        if ($clean['trial_reminder_days'] !== '' && (!preg_match('/^\d{1,2}(,\d{1,2})*$/', $clean['trial_reminder_days'])
            || min(array_map('intval', explode(',', $clean['trial_reminder_days']))) < 1 || max(array_map('intval', explode(',', $clean['trial_reminder_days']))) > 90)) {
            $err[] = 'Trial reminder days must be whole numbers from 1 to 90 separated by commas, for example 7,3,1.';
        }
    }
    if (isset($clean['annual_discount_pct']) && !preg_match('/^\d{1,2}(\.\d{1,2})?$/', $clean['annual_discount_pct'])) {
        $err[] = 'Annual discount must be a percentage from 0 to 99.99, for example 10.';
    }
    if (array_key_exists('auto_reminders', $clean)) {
        $clean['auto_reminders'] = $clean['auto_reminders'] === '1' ? '1' : '0';
    }
    foreach (['brand_color', 'brand_navy'] as $k) {
        if (isset($clean[$k])) {
            $clean[$k] = strtoupper($clean[$k]);
            if (!preg_match('/^#[0-9A-F]{6}$/', $clean[$k])) {
                $err[] = 'Colours must be written like #D40000.';
            }
        }
    }
    return [$err, $clean];
}

function billing_settings_save(PDO $pdo, array $kv, int $adminId): void
{
    $defaults = billing_setting_defaults();
    $before = billing_settings_all();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('INSERT INTO cp_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $changedBefore = [];
        $changedAfter = [];
        foreach ($kv as $k => $v) {
            if (!is_string($k) || !array_key_exists($k, $defaults)) {
                continue;
            }
            $v = (string)$v;
            $st->execute([$k, $v]);
            if (($before[$k] ?? null) !== $v) {
                $changedBefore[$k] = $before[$k] ?? null;
                $changedAfter[$k] = $v;
            }
        }
        if ($changedAfter) {
            audit_log($pdo, $adminId, 'billing_settings_saved', null, $changedBefore, $changedAfter);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        billing_settings_cache(null, true);
    }
}

// Lines of text, trimmed, empty lines dropped.
function billing_lines(string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $l) {
        $l = trim($l);
        if ($l !== '') {
            $out[] = $l;
        }
    }
    return $out;
}

// Splits on commas, semicolons, spaces and new lines. $invalidOnly returns the entries that are not valid emails.
function billing_parse_emails(string $text, bool $invalidOnly = false): array
{
    $ok = [];
    $bad = [];
    foreach (preg_split('/[\s,;]+/', $text) as $p) {
        $p = trim($p);
        if ($p === '') {
            continue;
        }
        if (filter_var($p, FILTER_VALIDATE_EMAIL) && strlen($p) <= 190) {
            $ok[strtolower($p)] = $ok[strtolower($p)] ?? $p;
        } else {
            $bad[] = $p;
        }
    }
    return $invalidOnly ? $bad : array_values($ok);
}

/** The "Always copy to" addresses from Settings (owner 2026-12-01), as a list. */
function billing_always_cc(): array
{
    return array_values(billing_parse_emails(billing_setting('always_cc')));
}

/**
 * Pure. $cc plus $extra, without duplicates (case-insensitive) and without any address already in $to.
 * Keeps the order: the existing copy-to addresses first, then the extra ones.
 */
function billing_cc_merge(array $cc, array $to, array $extra): array
{
    $skip = array_map('strtolower', array_map('trim', $to));
    $out = [];
    foreach (array_merge($cc, $extra) as $a) {
        $a = trim((string)$a);
        $k = strtolower($a);
        if ($a === '' || in_array($k, $skip, true) || isset($out[$k])) {
            continue;
        }
        $out[$k] = $a;
    }
    return array_values($out);
}

function billing_company(): array
{
    $s = billing_settings_all();
    return [
        'name' => $s['company_name'],
        'address_lines' => billing_lines($s['company_address']),
        'emails' => billing_parse_emails($s['company_emails']),
        'phone' => $s['company_phone'],
        'website' => $s['company_website'],
        'payment_details' => $s['payment_details'],
        'thank_you' => $s['thank_you'],
        'salesperson' => $s['salesperson'],
        'brand_color' => $s['brand_color'],
        'brand_navy' => $s['brand_navy'],
        'logo_path' => APP_ROOT . '/public/assets/logo.png',
        // Extra keys (not in the contract list, harmless to ignore):
        'tax_label' => $s['tax_label'],
        'email_signature' => $s['email_signature'],
        'quote_terms' => $s['quote_terms'],
        'invoice_terms' => $s['invoice_terms'],
    ];
}

// ---------------------------------------------------------------------------------------------------------------
// Pure formatting and maths
// ---------------------------------------------------------------------------------------------------------------

function billing_money(float $amount, string $currency): string
{
    $a = round($amount, 2);
    if (abs($a) < BILLING_TOLERANCE) {
        $a = 0.0;
    }
    return ($a < 0 ? '-' : '') . strtoupper($currency) . number_format(abs($a), 2, '.', ',');
}

function billing_date(?string $ymd): string
{
    if ($ymd === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $m[3] . '/' . $m[2] . '/' . $m[1];
}

function billing_line_total(float $qty, float $unitPrice): float
{
    return round($qty * $unitPrice, 2);
}

/**
 * Pure. $items: rows with qty, unit_price (others kept). Returns items with line_total set, and the totals:
 * subtotal = sum of line totals; tax = (subtotal - discount) * rate / 100; total = subtotal - discount + tax.
 */
function billing_calc_totals(array $items, float $discount, float $taxRate): array
{
    $sub = 0.0;
    $out = [];
    foreach ($items as $it) {
        $it['qty'] = round((float)($it['qty'] ?? 0), 2);
        $it['unit_price'] = round((float)($it['unit_price'] ?? 0), 2);
        $it['line_total'] = billing_line_total($it['qty'], $it['unit_price']);
        $sub = round($sub + $it['line_total'], 2);
        $out[] = $it;
    }
    $discount = round($discount, 2);
    $taxRate = round($taxRate, 2);
    $tax = round(($sub - $discount) * $taxRate / 100, 2);
    $total = round($sub - $discount + $tax, 2);
    return ['items' => $out, 'subtotal' => $sub, 'discount' => $discount, 'tax_rate' => $taxRate, 'tax' => $tax, 'total' => $total];
}

function billing_balance(array $doc): float
{
    return round((float)($doc['total'] ?? 0) - (float)($doc['amount_paid'] ?? 0), 2);
}

/**
 * Pure. Profit on a document's lines (owner only; never printed). A line's cost = qty x cost_price; lines without a cost
 * price are unknown. complete = every line has a cost: profit = subtotal - discount - cost. Otherwise profit covers only
 * the lines with a cost (line totals - their cost), discount ignored, and 'partial' is true.
 * Returns ['cost','profit','margin' (% of the revenue it is measured against, null when 0),'complete','partial','unknown_lines'].
 */
function billing_profit(array $items, float $discount = 0.0): array
{
    $cost = 0.0;
    $revKnown = 0.0;
    $sub = 0.0;
    $unknown = 0;
    $known = 0;
    foreach ($items as $it) {
        $lt = isset($it['line_total']) ? round((float)$it['line_total'], 2) : billing_line_total((float)($it['qty'] ?? 0), (float)($it['unit_price'] ?? 0));
        $sub = round($sub + $lt, 2);
        $cp = $it['cost_price'] ?? null;
        if ($cp === null || $cp === '') {
            $unknown++;
            continue;
        }
        $known++;
        $cost = round($cost + billing_line_total((float)($it['qty'] ?? 0), (float)$cp), 2);
        $revKnown = round($revKnown + $lt, 2);
    }
    $complete = $known > 0 && $unknown === 0;
    $revenue = $complete ? round($sub - round($discount, 2), 2) : $revKnown;
    $profit = round($revenue - $cost, 2);
    return ['cost' => $cost, 'profit' => $profit, 'margin' => abs($revenue) > BILLING_TOLERANCE ? round($profit / $revenue * 100, 1) : null,
        'complete' => $complete, 'partial' => $known > 0 && $unknown > 0, 'unknown_lines' => $unknown];
}

/**
 * Pure. Amounts per currency, never added across currencies. $rows: each with 'currency' and the numeric $fields.
 * Returns [currency => [field => sum]], sorted by currency code.
 */
function billing_sum_by_currency(array $rows, array $fields): array
{
    $out = [];
    foreach ($rows as $r) {
        $c = strtoupper((string)($r['currency'] ?? ''));
        if (!isset($out[$c])) {
            $out[$c] = array_fill_keys($fields, 0.0);
        }
        foreach ($fields as $f) {
            $out[$c][$f] = round($out[$c][$f] + (float)($r[$f] ?? 0), 2);
        }
    }
    ksort($out);
    return $out;
}

/**
 * Pure. Splits per-currency totals into the main one (the $home currency when present, else the first) and the others.
 * Returns [currency, main totals (or zeros), others]. $zero: the field names for an empty main.
 */
function billing_pick_currency(array $byCurrency, string $home, array $zero): array
{
    $currency = isset($byCurrency[$home]) || !$byCurrency ? $home : (string)array_key_first($byCurrency);
    $main = $byCurrency[$currency] ?? array_fill_keys($zero, 0.0);
    unset($byCurrency[$currency]);
    return [$currency, $main, $byCurrency];
}

// Pure. "170134" -> "170135", "Q-1001" -> "Q-1002", "INV-0099" -> "INV-0100", "Q-9999" -> "Q-10000", "ABC" -> "ABC1".
function billing_number_increment(string $n): string
{
    if (!preg_match('/^(.*?)(\d+)$/', $n, $m)) {
        return $n . '1';
    }
    $digits = $m[2];
    $next = (string)((int)ltrim($digits, '0') + 1);
    if ($digits !== '' && ltrim($digits, '0') === '') {
        $next = '1';
    }
    return $m[1] . str_pad($next, strlen($digits), '0', STR_PAD_LEFT);
}

// Whole days from $from to $to (Y-m-d), negative when $to is earlier.
function billing_days_between(string $from, string $to): int
{
    $a = new DateTimeImmutable(substr($from, 0, 10), new DateTimeZone('UTC'));
    $b = new DateTimeImmutable(substr($to, 0, 10), new DateTimeZone('UTC'));
    return (int)$a->diff($b)->format('%r%a');
}

/**
 * Pure. Reads the reminder_days setting. The values listed BEFORE the 0 are days before the due date, the 0 is the due
 * date itself, the values AFTER the 0 are days after it ("3,0,7,14" = 3 days before, on the day, 7 and 14 days after).
 * With no 0 in the list every value counts as days after the due date.
 * Returns signed offsets (today minus due date): [-3, 0, 7, 14].
 */
function billing_reminder_offsets(string $setting): array
{
    $vals = [];
    foreach (explode(',', $setting) as $p) {
        $p = trim($p);
        if ($p !== '' && ctype_digit($p)) {
            $vals[] = (int)$p;
        }
    }
    $zero = array_search(0, $vals, true);
    $out = [];
    foreach ($vals as $i => $v) {
        if ($v === 0) {
            $out[0] = 0;
        } elseif ($zero !== false && $i < $zero) {
            $out[-$v] = -$v;
        } else {
            $out[$v] = $v;
        }
    }
    ksort($out);
    return array_values($out);
}

/**
 * Pure. If a reminder is due today for an invoice due on $dueDate, returns the signed day offset (today minus due:
 * negative = before due, 0 = on the due date, positive = days overdue); otherwise null. $lastReminder (Y-m-d or datetime)
 * on the same day as $today means it has already been reminded today.
 */
function billing_reminder_match(string $dueDate, string $today, string $setting, ?string $lastReminder = null): ?int
{
    if ($lastReminder !== null && $lastReminder !== '' && substr($lastReminder, 0, 10) === $today) {
        return null;
    }
    $days = billing_days_between($dueDate, $today);
    return in_array($days, billing_reminder_offsets($setting), true) ? $days : null;
}

/**
 * Pure. Invoice lines for a business's licence: one line, qty = months, unit price = monthly fee.
 */
function billing_subscription_lines(array $tenant, int $months): array
{
    $months = max(1, $months);
    $plan = trim((string)($tenant['plan'] ?? ''));
    $item = $plan !== '' ? $plan . ' licence' : 'Licence';
    $mods = [];
    $labels = catalog_modules();
    foreach (catalog_tenant_modules($tenant) as $k) {
        $mods[] = $labels[$k] ?? $k;
    }
    $type = catalog_type_label((string)($tenant['business_type'] ?? 'custom'));
    $desc = 'Hotel management system licence: ' . $type;
    if (!empty($tenant['domain'])) {
        $desc .= ' (' . $tenant['domain'] . ')';
    }
    $desc .= ".\nModules: " . ($mods ? implode(', ', $mods) : 'none') . '.'
        . "\n" . $months . ' month' . ($months === 1 ? '' : 's') . ' at the monthly fee.';
    $price = round((float)($tenant['monthly_fee'] ?? 0), 2);
    return [[
        'qty' => (float)$months,
        'item' => $item,
        'description' => $desc,
        'unit_price' => $price,
        'line_total' => billing_line_total((float)$months, $price),
    ]];
}

function billing_kind_label(string $kind): string
{
    return $kind === 'quote' ? 'Quotation' : 'Invoice';
}

function billing_statuses(string $kind): array
{
    return $kind === 'quote'
        ? ['draft' => 'Draft', 'sent' => 'Sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired', 'converted' => 'Converted']
        : ['draft' => 'Draft', 'sent' => 'Sent', 'paid' => 'Paid', 'void' => 'Void'];
}

function billing_payment_methods(): array
{
    return ['bank_transfer' => 'Bank transfer', 'mobile_money' => 'Mobile money', 'cash' => 'Cash', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other'];
}

/**
 * Pure. What may still change on a document: 'all', 'lines' (sent unpaid invoice) or 'none'.
 */
function billing_editable(array $doc): string
{
    $kind = (string)($doc['kind'] ?? 'invoice');
    $status = (string)($doc['status'] ?? 'draft');
    if ($kind === 'quote') {
        return $status === 'converted' ? 'none' : 'all';
    }
    if ($status === 'draft' && (float)($doc['amount_paid'] ?? 0) <= BILLING_TOLERANCE) {
        return 'all';
    }
    if ($status === 'sent' && (float)($doc['amount_paid'] ?? 0) <= BILLING_TOLERANCE) {
        return 'lines';
    }
    return 'none';
}

/**
 * Pure. Validates invoice lines (documents and recurring schedules). Blank lines are dropped. Each line keeps
 * qty, item, description, unit_price, cost_price (amount or null = unknown) and catalog_item_id (int or null).
 * Returns [errors, items].
 */
function billing_lines_validate(array $lines): array
{
    $err = [];
    $items = [];
    $n = 0;
    foreach ($lines as $l) {
        $n++;
        if (!is_array($l)) {
            continue;
        }
        $g = static function ($k, int $max) use ($l): string {
            $v = isset($l[$k]) && (is_string($l[$k]) || is_numeric($l[$k])) ? trim((string)$l[$k]) : '';
            return mb_substr(str_replace("\r\n", "\n", $v), 0, $max);
        };
        $item = $g('item', 190);
        $desc = $g('description', 2000);
        $qty = $g('qty', 12);
        $price = $g('unit_price', 20);
        $cost = $g('cost_price', 20);
        $catId = $g('catalog_item_id', 10);
        if ($item === '' && $desc === '' && ($price === '' || (float)$price == 0.0)) {
            continue; // blank line
        }
        if ($item === '') {
            $err[] = 'Line ' . $n . ': the item name is required.';
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $qty) || (float)$qty <= 0) {
            $err[] = 'Line ' . $n . ': quantity must be a number above 0, for example 1 or 2.5.';
            $qty = '1';
        }
        $followsPrice = array_key_exists('follow', $l) && $g('follow', 20) !== '' && isset(RECURRING_FOLLOW[$g('follow', 20)]);
        if ($price === '' && $followsPrice) {
            $price = '0'; // recurring line whose price is worked out at each run (read-only, empty box on screen)
        } elseif ($price === '') {
            // owner 2026-12-04: a saved item may have no price; the line then waits for one, never a silent 0
            $err[] = 'Line ' . $n . ($item !== '' ? ' (' . $item . ')' : '') . ': type the unit price (0 for a free line).';
            $price = '0';
        } elseif (!preg_match('/^-?\d{1,11}(\.\d{1,2})?$/', $price)) {
            $err[] = 'Line ' . $n . ': unit price must be an amount, for example 100000.';
            $price = '0';
        }
        if ($cost !== '' && !preg_match('/^\d{1,11}(\.\d{1,2})?$/', $cost)) {
            $err[] = 'Line ' . $n . ': cost price must be an amount, for example 75000, or left empty.';
            $cost = '';
        }
        $one = ['qty' => (float)$qty, 'item' => $item, 'description' => $desc, 'unit_price' => (float)$price,
            'cost_price' => $cost === '' ? null : round((float)$cost, 2),
            'catalog_item_id' => ctype_digit($catId) && (int)$catId > 0 ? (int)$catId : null];
        if (array_key_exists('follow', $l)) {
            // recurring schedules only: where the price comes from when each invoice is made (recurring_price_items)
            $f = $g('follow', 20);
            $one['follow'] = isset(RECURRING_FOLLOW[$f]) ? $f : '';
        }
        $items[] = $one;
    }
    if (!$items) {
        $err[] = 'Add at least one line.';
    }
    if (count($items) > 100) {
        $err[] = 'At most 100 lines.';
    }
    return [$err, $items];
}

/**
 * Pure. Validates a posted document and its lines. Returns [errors, doc, items]. Blank lines are dropped.
 * $doc keys: kind, tenant_id, customer_name, customer_contact, customer_email, customer_address, issue_date, due_date,
 * currency, salesperson, notes, discount, tax_rate, extend_months, lifetime (0|1).
 */
function billing_doc_validate(array $in, array $lines): array
{
    $err = [];
    $s = static function ($k, int $max) use ($in): string {
        $v = isset($in[$k]) && (is_string($in[$k]) || is_numeric($in[$k])) ? trim((string)$in[$k]) : '';
        return mb_substr(str_replace("\r\n", "\n", $v), 0, $max);
    };
    $kind = ($in['kind'] ?? '') === 'quote' ? 'quote' : 'invoice';
    $tid = $s('tenant_id', 10);
    $doc = [
        'kind' => $kind,
        'tenant_id' => ctype_digit($tid) && (int)$tid > 0 ? (int)$tid : null,
        'customer_name' => $s('customer_name', 190),
        'customer_contact' => $s('customer_contact', 120),
        'customer_email' => $s('customer_email', 190),
        'customer_address' => $s('customer_address', 1000),
        'issue_date' => $s('issue_date', 10),
        'due_date' => $s('due_date', 10),
        'currency' => strtoupper($s('currency', 3)),
        'salesperson' => $s('salesperson', 120),
        'notes' => $s('notes', 2000),
    ];
    if ($doc['customer_name'] === '') {
        $err[] = 'Customer (business) name is required.';
    }
    if ($doc['customer_email'] !== '' && !filter_var($doc['customer_email'], FILTER_VALIDATE_EMAIL)) {
        $err[] = 'Customer email is not a valid email address.';
    }
    if (!tenant_valid_date($doc['issue_date'])) {
        $err[] = 'Date must be a valid date.';
    }
    if ($doc['due_date'] === '') {
        $doc['due_date'] = null;
    } elseif (!tenant_valid_date($doc['due_date'])) {
        $err[] = ($kind === 'quote' ? 'Valid until' : 'Due date') . ' must be a valid date.';
    } elseif (tenant_valid_date($doc['issue_date']) && $doc['due_date'] < $doc['issue_date']) {
        $err[] = ($kind === 'quote' ? 'Valid until' : 'Due date') . ' cannot be before the date of the ' . strtolower(billing_kind_label($kind)) . '.';
    }
    if (!preg_match('/^[A-Z]{3}$/', $doc['currency'])) {
        $err[] = 'Currency must be a 3-letter code such as MWK.';
    }
    $disc = $s('discount', 20);
    if ($disc === '') {
        $disc = '0';
    }
    if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $disc)) {
        $err[] = 'Discount must be an amount, for example 5000 or 0.';
        $disc = '0';
    }
    $doc['discount'] = round((float)$disc, 2);
    $rate = $s('tax_rate', 10);
    if ($rate === '') {
        $rate = '0';
    }
    if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $rate)) {
        $err[] = 'Tax rate must be a percentage from 0 to 99.99.';
        $rate = '0';
    }
    $doc['tax_rate'] = round((float)$rate, 2);
    $ext = $s('extend_months', 3);
    if ($ext === '') {
        $ext = '0';
    }
    if (!ctype_digit($ext) || (int)$ext > 60) {
        $err[] = 'Extend licence by must be a whole number of months from 0 to 60.';
        $ext = '0';
    }
    $doc['extend_months'] = (int)$ext;
    $cid = $s('client_id', 10);
    $doc['client_id'] = ctype_digit($cid) && (int)$cid > 0 ? (int)$cid : null;
    // With a client chosen, billing_doc_save checks that the client is a hosted business (it knows the client's tenant).
    if ($doc['extend_months'] > 0 && $doc['tenant_id'] === null && $doc['client_id'] === null) {
        $err[] = 'Extending a licence needs a business: choose the business or set the months to 0.';
    }
    $doc['lifetime'] = $s('lifetime', 1) === '1' ? 1 : 0;
    if ($doc['lifetime'] === 1 && $doc['extend_months'] > 0) {
        $err[] = 'Choose one: lifetime licence or extend by months.';
    }
    if ($doc['lifetime'] === 1 && $doc['tenant_id'] === null && $doc['client_id'] === null) {
        $err[] = 'A lifetime licence needs a hosted business.';
    }

    [$lineErr, $items] = billing_lines_validate($lines);
    $err = array_merge($err, $lineErr);
    $t = billing_calc_totals($items, $doc['discount'], $doc['tax_rate']);
    if ($t['subtotal'] > 0 && $doc['discount'] - $t['subtotal'] > BILLING_TOLERANCE) {
        $err[] = 'The discount cannot be more than the subtotal.';
    }
    if ($t['total'] < -BILLING_TOLERANCE) {
        $err[] = 'The total cannot be below zero.';
    } elseif ($kind === 'invoice' && $doc['extend_months'] > 0 && $items && $t['total'] <= BILLING_TOLERANCE) {
        // owner 2026-11-10: free time is only for a free trial, given on the business page; a free invoice never extends
        $err[] = 'An invoice that extends a licence must cost something: this one totals 0. To give free months during a free trial, '
            . 'record 0 under Record payment on the business page; otherwise set Extend licence by to 0.';
    } elseif ($kind === 'invoice' && $doc['lifetime'] === 1 && $items && $t['total'] <= BILLING_TOLERANCE) {
        // same owner rule (2026-11-10): a free invoice never grants licence time, a lifetime least of all
        $err[] = 'An invoice that grants a lifetime licence must cost something: this one totals 0. Set the prices, or untick Lifetime licence.';
    }
    if (($big = billing_amount_problem($t)) !== '') {
        $err[] = $big;
    }
    return [$err, $doc, $t['items']];
}

// ---------------------------------------------------------------------------------------------------------------
// Database
// ---------------------------------------------------------------------------------------------------------------

/**
 * Reserves and returns the next number for $kind ('invoice' | 'quote'): the stored "next number" is returned and its
 * increment stored, under a row lock. Numbers already used are skipped. Joins the caller's transaction if one is open.
 */
function billing_next_number(PDO $pdo, string $kind): string
{
    $kind = $kind === 'quote' ? 'quote' : 'invoice';
    $key = $kind . '_next_number';
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('INSERT IGNORE INTO cp_settings (setting_key, setting_value) VALUES (?, ?)')
            ->execute([$key, billing_setting_defaults()[$key]]);
        $st = $pdo->prepare('SELECT setting_value FROM cp_settings WHERE setting_key = ? FOR UPDATE');
        $st->execute([$key]);
        $num = trim((string)$st->fetchColumn());
        if ($num === '') {
            $num = billing_setting_defaults()[$key];
        }
        $used = $pdo->prepare('SELECT 1 FROM cp_documents WHERE kind = ? AND number = ?');
        for ($i = 0; $i < 1000; $i++) {
            $used->execute([$kind, $num]);
            if (!$used->fetchColumn()) {
                break;
            }
            $num = billing_number_increment($num);
        }
        $pdo->prepare('UPDATE cp_settings SET setting_value = ? WHERE setting_key = ?')
            ->execute([billing_number_increment($num), $key]);
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        billing_settings_cache(null, true);
    }
    return $num;
}

function billing_doc_row(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM cp_documents WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function billing_doc_items(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM cp_document_items WHERE document_id = ? ORDER BY sort, id');
    $st->execute([$id]);
    return $st->fetchAll();
}

// Adds balance and is_overdue to a document row.
function billing_doc_decorate(array $d, ?string $today = null): array
{
    $today = $today ?? status_today();
    $d['balance'] = billing_balance($d);
    $d['is_overdue'] = $d['kind'] === 'invoice' && $d['status'] === 'sent' && !empty($d['due_date'])
        && $d['due_date'] < $today && $d['balance'] > BILLING_TOLERANCE;
    return $d;
}

function billing_doc(PDO $pdo, int $id): ?array
{
    $d = billing_doc_row($pdo, $id);
    if (!$d) {
        return null;
    }
    $d = billing_doc_decorate($d);
    $d['items'] = billing_doc_items($pdo, $id);
    $d['tenant'] = $d['tenant_id'] !== null ? tenant_find($pdo, (int)$d['tenant_id']) : null;
    $d['client'] = billing_doc_client($pdo, $d);
    return $d;
}

// The client a document belongs to. Older documents without client_id map to their business's client.
function billing_doc_client(PDO $pdo, array $d): ?array
{
    if (!empty($d['client_id'])) {
        return client_find($pdo, (int)$d['client_id']);
    }
    return !empty($d['tenant_id']) ? client_for_tenant($pdo, (int)$d['tenant_id']) : null;
}

/**
 * Resolves the client for a document being saved or paid: the chosen client, else the business's client, else a
 * client made from the printed customer fields (a prospect). Must run inside a transaction. Returns the client row.
 */
function billing_resolve_client(PDO $pdo, array $doc, int $adminId): array
{
    if (!empty($doc['client_id'])) {
        $c = client_find($pdo, (int)$doc['client_id']);
        if (!$c) {
            throw new InvalidArgumentException('That client no longer exists.');
        }
        return $c;
    }
    if (!empty($doc['tenant_id'])) {
        $c = client_for_tenant($pdo, (int)$doc['tenant_id']);
        if (!$c) {
            throw new InvalidArgumentException('That business no longer exists.');
        }
        return $c;
    }
    $cid = client_save($pdo, [
        'kind' => 'company', 'name' => (string)($doc['customer_name'] ?? ''), 'contact_name' => (string)($doc['customer_contact'] ?? ''),
        'email' => (string)($doc['customer_email'] ?? ''), 'address' => (string)($doc['customer_address'] ?? ''),
        'currency' => (string)($doc['currency'] ?? billing_setting('default_currency')), 'source' => 'document', 'is_active' => 1,
    ], $adminId);
    return client_find($pdo, $cid);
}

/**
 * Insert ($doc['id'] empty) or update a document and replace its lines; totals are recalculated here.
 * $doc as billing_doc_validate returns it (plus 'id' and, for new ones, 'kind'). $items: qty, item, description, unit_price.
 * Rules: paid / void invoices and converted quotes cannot change; a sent unpaid invoice may change its lines only;
 * the total may not fall below what has been paid. Throws InvalidArgumentException with a message for the owner.
 */
function billing_doc_save(PDO $pdo, array $doc, array $items, int $adminId): int
{
    $id = isset($doc['id']) ? (int)$doc['id'] : 0;
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $cols = ['client_id', 'tenant_id', 'customer_name', 'customer_contact', 'customer_email', 'customer_address', 'issue_date', 'due_date',
            'currency', 'salesperson', 'notes', 'discount', 'tax_rate', 'extend_months', 'lifetime'];
        $before = null;
        $mode = 'all'; // a new document
        if ($id > 0) {
            $before = billing_doc_row($pdo, $id, true);
            if (!$before) {
                throw new InvalidArgumentException('That document no longer exists.');
            }
            $mode = billing_editable($before);
            if ($mode === 'none') {
                throw new InvalidArgumentException('This ' . strtolower(billing_kind_label($before['kind'])) . ' is ' . $before['status'] . ' and can no longer be changed.');
            }
            if ($mode === 'lines') {
                // Only the lines change; everything else stays as it was sent.
                foreach ($cols as $c) {
                    $doc[$c] = $before[$c];
                }
            }
            $doc['kind'] = $before['kind'];
            $before['items'] = billing_doc_items($pdo, $id);
        }
        // The client owns the document; the business (tenant) follows from the client and is only for the licence.
        $client = billing_resolve_client($pdo, $doc, $adminId);
        $doc['client_id'] = (int)$client['id'];
        $doc['tenant_id'] = $client['tenant_id'] !== null ? (int)$client['tenant_id'] : null;
        if ((int)($doc['extend_months'] ?? 0) > 0 && $doc['tenant_id'] === null) {
            throw new InvalidArgumentException('Extending a licence needs a hosted business: ' . $client['name'] . ' has no licence here. Set the months to 0.');
        }
        $doc['lifetime'] = (int)($doc['lifetime'] ?? 0) === 1 ? 1 : 0;
        if ($doc['lifetime'] === 1 && $doc['tenant_id'] === null) {
            throw new InvalidArgumentException('A lifetime licence needs a hosted business: ' . $client['name'] . ' has no licence here. Untick Lifetime licence.');
        }
        // A business with a lifetime licence takes no new licence time (R6). Only a new document (not a quote being
        // converted) or a full edit is refused here; a sent invoice's payment is refused by billing_record_payment (R9a).
        if ($mode === 'all' && empty($doc['source_id']) && $doc['tenant_id'] !== null
            && ((int)($doc['extend_months'] ?? 0) > 0 || $doc['lifetime'] === 1)) {
            $lt = tenant_find($pdo, (int)$doc['tenant_id']);
            if ($lt && !empty($lt['lifetime_at'])) {
                throw new InvalidArgumentException('This business has a lifetime licence: set Extend licence by to 0 and untick Lifetime licence.');
            }
        }
        $kind = ($doc['kind'] ?? '') === 'quote' ? 'quote' : 'invoice';
        $t = billing_calc_totals($items, (float)($doc['discount'] ?? 0), (float)($doc['tax_rate'] ?? 0));
        $paid = $before ? (float)$before['amount_paid'] : 0.0;
        if ($paid - $t['total'] > BILLING_TOLERANCE) {
            throw new InvalidArgumentException('The total cannot be less than the amount already paid.');
        }
        $vals = [
            (int)$doc['client_id'],
            !empty($doc['tenant_id']) ? (int)$doc['tenant_id'] : null,
            (string)($doc['customer_name'] ?? ''),
            ($doc['customer_contact'] ?? '') !== '' ? (string)$doc['customer_contact'] : null,
            ($doc['customer_email'] ?? '') !== '' ? (string)$doc['customer_email'] : null,
            ($doc['customer_address'] ?? '') !== '' ? (string)$doc['customer_address'] : null,
            (string)$doc['issue_date'],
            ($doc['due_date'] ?? '') !== '' ? (string)$doc['due_date'] : null,
            strtoupper((string)($doc['currency'] ?? 'MWK')),
            ($doc['salesperson'] ?? '') !== '' ? (string)$doc['salesperson'] : null,
            ($doc['notes'] ?? '') !== '' ? (string)$doc['notes'] : null,
            number_format($t['discount'], 2, '.', ''),
            number_format($t['tax_rate'], 2, '.', ''),
            (int)($doc['extend_months'] ?? 0),
            $doc['lifetime'],
        ];
        $money = [
            number_format($t['subtotal'], 2, '.', ''),
            number_format($t['tax'], 2, '.', ''),
            number_format($t['total'], 2, '.', ''),
        ];
        if ($id === 0) {
            $number = billing_next_number($pdo, $kind);
            $st = $pdo->prepare(
                'INSERT INTO cp_documents (kind, number, ' . implode(', ', $cols) . ', subtotal, tax, total, source_id, created_by, status)
                 VALUES (?, ?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?, ?, ?, ?, \'draft\')'
            );
            $st->execute(array_merge([$kind, $number], $vals, $money, [!empty($doc['source_id']) ? (int)$doc['source_id'] : null, $adminId ?: null]));
            $id = (int)$pdo->lastInsertId();
        } else {
            $set = implode(', ', array_map(static fn($c) => $c . ' = ?', $cols));
            $pdo->prepare('UPDATE cp_documents SET ' . $set . ', subtotal = ?, tax = ?, total = ? WHERE id = ?')
                ->execute(array_merge($vals, $money, [$id]));
            $pdo->prepare('DELETE FROM cp_document_items WHERE document_id = ?')->execute([$id]);
        }
        $ins = $pdo->prepare('INSERT INTO cp_document_items (document_id, catalog_item_id, sort, qty, item, description, unit_price, cost_price, line_total)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($t['items'] as $i => $it) {
            $cp = $it['cost_price'] ?? null;
            $ins->execute([
                $id, !empty($it['catalog_item_id']) ? (int)$it['catalog_item_id'] : null, $i + 1,
                number_format($it['qty'], 2, '.', ''), mb_substr((string)$it['item'], 0, 190),
                ($it['description'] ?? '') !== '' ? (string)$it['description'] : null,
                number_format($it['unit_price'], 2, '.', ''), $cp === null || $cp === '' ? null : number_format((float)$cp, 2, '.', ''),
                number_format($it['line_total'], 2, '.', ''),
            ]);
        }
        $after = billing_doc_row($pdo, $id);
        $after['items'] = billing_doc_items($pdo, $id);
        audit_log($pdo, $adminId, $kind === 'quote' ? 'quote_saved' : 'invoice_saved',
            $after['tenant_id'] !== null ? (int)$after['tenant_id'] : null, $before, $after);
        if ($before && $after['kind'] === 'invoice' && $after['status'] === 'sent') {
            billing_settle_zero($pdo, $id, $adminId); // a sent invoice edited down to nothing is paid
        }
        if ($own) {
            $pdo->commit();
            billing_events_flush($pdo);
        }
        return $id;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
            billing_events_clear();
        }
        throw $e;
    }
}

/**
 * Pure. What paying invoice $doc does to the licence of business $tenant (null = no hosted business).
 * Returns ['grant' => bool (becomes lifetime), 'months' => int, 'paid_until' => the new paid until (unchanged when nothing
 * happens), 'lifetime_before' => the paid until a take-back restores (grant only, else null)]. Rules R1/R2: only when paid in full; a business that already has a lifetime licence never gets months or a
 * second grant; a lifetime invoice grants (months 0); otherwise extend_months moves paid_until on from the later of today
 * and the current paid until.
 */
function billing_lifetime_on_paid(?array $tenant, array $doc, bool $full, ?string $today = null): array
{
    $current = $tenant ? substr((string)$tenant['paid_until'], 0, 10) : '';
    $none = ['grant' => false, 'months' => 0, 'paid_until' => $current, 'lifetime_before' => null];
    if (!$full || !$tenant || !empty($tenant['lifetime_at'])) {
        return $none;
    }
    if ((int)($doc['lifetime'] ?? 0) === 1) {
        return ['grant' => true, 'months' => 0, 'paid_until' => BILLING_LIFETIME_UNTIL, 'lifetime_before' => $current !== '' ? $current : null];
    }
    $months = (int)($doc['extend_months'] ?? 0);
    if ($months <= 0) {
        return $none;
    }
    return ['grant' => false, 'months' => $months, 'paid_until' => status_add_months(max($today ?? status_today(), $current), $months), 'lifetime_before' => null];
}

/**
 * Pure. R9a: '' when a payment may be recorded against invoice $doc, else why not: a month invoice (extend_months > 0)
 * of a business that has a lifetime licence would take money and add nothing.
 */
function billing_payment_lifetime_error(array $doc, ?array $tenant): string
{
    if ($tenant && !empty($tenant['lifetime_at']) && (int)($doc['extend_months'] ?? 0) > 0) {
        return 'This business has a lifetime licence, so this invoice\'s months would add nothing. Void the invoice, or End lifetime first if the business should pay by the month.';
    }
    return '';
}

/** Pure. R9d: no reminder for a month invoice of a lifetime business ($doc carries the joined tenant_lifetime_at). */
function billing_reminder_skips_lifetime(array $doc): bool
{
    return (int)($doc['extend_months'] ?? 0) > 0 && !empty($doc['tenant_lifetime_at']);
}

/** Pure. A business's paid until for lists and pages: "Lifetime licence", or the date as stored. */
function billing_paid_until_words(array $tenant): string
{
    return !empty($tenant['lifetime_at']) ? 'Lifetime licence' : substr((string)($tenant['paid_until'] ?? ''), 0, 10);
}

/**
 * Inside a transaction, with the invoice row locked: the invoice has just been paid in full. When it carries
 * extend_months and a business, that business's paid_until moves on exactly as "Record payment" on the business page
 * does (from the later of today and the current paid_until). A lifetime invoice makes the business lifetime instead
 * (billing_lifetime_on_paid): paid_until BILLING_LIFETIME_UNTIL, lifetime_at now, lifetime_before the old paid until,
 * its active licence schedules paused (R10, audited as $adminId); the caller sets lifetime_payment_id. Returns
 * [months, paid_until_before, paid_until_after, tenant row before or null, lifetime granted (bool), titles of the
 * schedules paused]. Without a business the dates are today's (cp_payments needs them) and nothing changes.
 */
function billing_apply_paid_in_full(PDO $pdo, array $doc, bool $full, int $adminId = 0): array
{
    $tenant = !empty($doc['tenant_id']) ? tenant_find($pdo, (int)$doc['tenant_id'], true) : null;
    $before = $tenant ? (string)$tenant['paid_until'] : status_today();
    $on = billing_lifetime_on_paid($tenant, $doc, $full);
    $months = $on['months'];
    $after = $tenant ? $on['paid_until'] : $before;
    $paused = [];
    if ($tenant && ($months > 0 || $on['grant'])) {
        if ($on['grant']) {
            $pdo->prepare('UPDATE cp_tenants SET paid_until = ?, lifetime_at = ?, lifetime_before = ?, lifetime_payment_id = NULL WHERE id = ?')
                ->execute([$after, date('Y-m-d H:i:s'), $on['lifetime_before'], (int)$tenant['id']]);
        } else {
            $pdo->prepare('UPDATE cp_tenants SET paid_until = ? WHERE id = ?')->execute([$after, (int)$tenant['id']]);
        }
        if (function_exists('trial_is_on') && trial_is_on($tenant)) {
            // a paid licence invoice ends a free trial: no more trial emails or wording, and the normal step-down days
            $pdo->prepare('UPDATE cp_tenants SET trial_converted_at = COALESCE(trial_converted_at, ?), grace_days = ?, readonly_days = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), trial_setting_int('default_grace_days', 14), trial_setting_int('default_readonly_days', 14), (int)$tenant['id']]);
        }
        if ($on['grant']) {
            // R10 (owner 2026-12-01): its licence fee schedules stop; support and hosting schedules carry on
            $paused = recurring_pause_licence($pdo, (int)$tenant['id'], $adminId, 'paused: the business became lifetime');
        }
    }
    return [$months, $before, $after, $tenant, $on['grant'], $paused];
}

/**
 * Pure. A sent invoice whose total is zero (and nothing paid) can never receive a payment, so it counts as paid in full.
 */
function billing_is_zero_settle(array $doc): bool
{
    return ($doc['kind'] ?? '') === 'invoice' && ($doc['status'] ?? '') === 'sent'
        && abs((float)($doc['total'] ?? 0)) <= BILLING_TOLERANCE && (float)($doc['amount_paid'] ?? 0) <= BILLING_TOLERANCE;
}

/**
 * A sent invoice with a zero total becomes paid; its licence extension (if any) is applied once (the status moves from
 * sent to paid only once). Audited. Returns true when it settled the invoice. Call after an invoice becomes sent.
 */
function billing_settle_zero(PDO $pdo, int $docId, int $adminId): bool
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        if (!$doc || !billing_is_zero_settle($doc)) {
            if ($own) {
                $pdo->rollBack();
            }
            return false;
        }
        // a free invoice is settled but never extends a licence (free time is only for a free trial, owner 2026-11-10)
        // R3: nor does it ever grant a lifetime licence
        [$months, $pBefore, $pAfter, $tenant] = billing_apply_paid_in_full($pdo, ['extend_months' => 0, 'lifetime' => 0] + $doc, true, $adminId);
        $pdo->prepare('UPDATE cp_documents SET status = \'paid\' WHERE id = ?')->execute([$docId]);
        $docAfter = billing_doc_row($pdo, $docId);
        $docAfter['_zero_total'] = ['months' => $months, 'paid_until_before' => $pBefore, 'paid_until_after' => $pAfter];
        audit_log($pdo, $adminId ?: null, 'invoice_paid_zero_total', $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null, $doc, $docAfter);
        if ($months > 0 && $tenant) {
            $tAfter = tenant_find($pdo, (int)$tenant['id']);
            $tAfter['_zero_total_invoice'] = $doc['number'];
            audit_log($pdo, $adminId ?: null, 'licence_extended', (int)$tenant['id'], $tenant, $tAfter);
        }
        if ($own) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Records money received against an invoice. When it brings the balance to zero the invoice becomes paid and, if it
 * carries extend_months and a business, that business's paid_until moves on exactly as "Record payment" does on the
 * business page (from the later of today and the current paid_until). One transaction, audited.
 * Any client may pay (a company or an individual, hosted or not); tenant_id is set only for a hosted business.
 * After its own commit it fires automation_event('payment_recorded') (see billing_events_flush).
 */
function billing_record_payment(PDO $pdo, int $docId, float $amount, string $reference, string $method, int $adminId): array
{
    $res = ['ok' => false, 'error' => '', 'payment_id' => 0, 'paid_in_full' => false, 'words' => ''];
    $amount = round($amount, 2);
    $reference = trim($reference);
    $methods = billing_payment_methods();
    if (!isset($methods[$method])) {
        $res['error'] = 'Choose how the money was paid.';
        return $res;
    }
    if ($amount <= BILLING_TOLERANCE) {
        $res['error'] = 'Enter the amount received.';
        return $res;
    }
    if (mb_strlen($reference) < 3 || mb_strlen($reference) > 190) {
        $res['error'] = 'A payment reference of 3 to 190 characters is required (receipt, transfer or cheque number).';
        return $res;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        $fail = '';
        if (!$doc || $doc['kind'] !== 'invoice') {
            $fail = 'That invoice no longer exists.';
        } elseif (!in_array($doc['status'], ['draft', 'sent'], true)) {
            $fail = 'This invoice is ' . $doc['status'] . '; no payment can be recorded against it.';
        }
        $balance = $doc ? billing_balance($doc) : 0.0;
        if ($fail === '' && $amount - $balance > BILLING_TOLERANCE) {
            $fail = 'The amount is more than the balance due (' . billing_money($balance, (string)$doc['currency']) . ').';
        }
        if ($fail === '' && !empty($doc['tenant_id'])) {
            // R9a: the business locked (after the invoice, as billing_apply_paid_in_full does), before any write
            $fail = billing_payment_lifetime_error($doc, tenant_find($pdo, (int)$doc['tenant_id'], true));
        }
        if ($fail !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            $res['error'] = $fail;
            return $res;
        }
        // Any client may pay; older invoices without a client get theirs now (the business's, or one from the customer fields).
        $client = billing_resolve_client($pdo, $doc, $adminId);
        if ((int)($doc['client_id'] ?? 0) !== (int)$client['id']) {
            $pdo->prepare('UPDATE cp_documents SET client_id = ? WHERE id = ?')->execute([(int)$client['id'], $docId]);
            $doc['client_id'] = (int)$client['id'];
        }
        $newPaid = round((float)$doc['amount_paid'] + $amount, 2);
        $left = round((float)$doc['total'] - $newPaid, 2);
        $full = $left <= BILLING_TOLERANCE;
        $status = $full ? 'paid' : 'sent';
        [$months, $pBefore, $pAfter, $tenant, $lifetime, $paused] = billing_apply_paid_in_full($pdo, $doc, $full, $adminId);
        $tenantId = $tenant ? (int)$tenant['id'] : null;
        // Times from the PHP clock (the database clock differs on the host). A draft that takes money counts as sent.
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE cp_documents SET amount_paid = ?, status = ?, sent_at = COALESCE(sent_at, ?) WHERE id = ?')
            ->execute([number_format($newPaid, 2, '.', ''), $status, $now, $docId]);
        $pdo->prepare(
            'INSERT INTO cp_payments (tenant_id, client_id, document_id, admin_id, amount, currency, months, lifetime, reference, method, paid_until_before, paid_until_after, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, (int)$client['id'], $docId, $adminId ?: null, number_format($amount, 2, '.', ''), $doc['currency'], $months, $lifetime ? 1 : 0,
            $reference, $method, $pBefore, $pAfter, $now]);
        $pid = (int)$pdo->lastInsertId();
        $words = [];
        if ($lifetime && $tenant) {
            // R1: the payment that granted it (a take-back works only on this payment, R4)
            $pdo->prepare('UPDATE cp_tenants SET lifetime_payment_id = ? WHERE id = ?')->execute([$pid, (int)$tenant['id']]);
            $words[] = 'This business now has a lifetime licence.';
            if ($paused) {
                $words[] = 'Paused licence schedules: ' . implode(', ', $paused) . '.';
            }
            $open = array_map(static fn($d) => (string)$d['number'], billing_open_month_invoices($pdo, (int)$tenant['id']));
            if ($open) {
                $words[] = 'Open month invoices for this business: ' . implode(', ', $open) . '. Paying them would add nothing: void them.';
            }
        }
        $docAfter = billing_doc_row($pdo, $docId);
        $docAfter['_payment'] = ['id' => $pid, 'client_id' => (int)$client['id'], 'amount' => number_format($amount, 2, '.', ''), 'currency' => $doc['currency'],
            'method' => $method, 'reference' => $reference, 'months' => $months, 'lifetime' => $lifetime ? 1 : 0, 'paid_until_before' => $pBefore, 'paid_until_after' => $pAfter];
        audit_log($pdo, $adminId, 'invoice_payment', $tenantId, $doc, $docAfter);
        if (($months > 0 || $lifetime) && $tenant) {
            $tAfter = tenant_find($pdo, (int)$tenant['id']);
            $tAfter['_payment'] = $docAfter['_payment'] + ['invoice' => $doc['number']];
            if ($lifetime) {
                $tAfter['_lifetime'] = ['schedules_paused' => count($paused), 'titles' => $paused];
            }
            audit_log($pdo, $adminId, 'payment_recorded', (int)$tenant['id'], $tenant, $tAfter);
        }
        billing_event('payment_recorded', ['payment_id' => $pid, 'document_id' => $docId, 'paid_in_full' => $full]);
        if ($own) {
            $pdo->commit();
            billing_events_flush($pdo);
        }
        return ['ok' => true, 'error' => '', 'payment_id' => $pid, 'paid_in_full' => $full, 'words' => implode(' ', $words)];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
            billing_events_clear();
        }
        throw $e;
    }
}

function billing_payment(PDO $pdo, int $paymentId): ?array
{
    $st = $pdo->prepare('SELECT * FROM cp_payments WHERE id = ?');
    $st->execute([$paymentId]);
    $r = $st->fetch();
    return $r ?: null;
}

function billing_doc_payments(PDO $pdo, int $docId): array
{
    $st = $pdo->prepare('SELECT * FROM cp_payments WHERE document_id = ? ORDER BY id');
    $st->execute([$docId]);
    return $st->fetchAll();
}

// ---------------------------------------------------------------------------------------------------------------
// Void and refund (owner 2026-11-10, migration 008). A payment row is never deleted.
//   Void   = entered by mistake: voided_at is set and the row stops counting anywhere (totals, statements, reports).
//   Refund = money given back: a new row with a negative amount and refund_of = the payment it returns; it counts on
//            the day it is entered (Collected goes down then), and shows on statements.
// Either way the invoice's amount paid goes down. An invoice that was paid in full and is not any more is "sent" again
// (it has a balance), and the licence time its payment added is taken back (billing_licence_back_until), once.
// ---------------------------------------------------------------------------------------------------------------

/** Pure. A row that counts as money: not voided. */
function billing_payment_live(array $p): bool
{
    return empty($p['voided_at']);
}

/** Pure. A refund row (money given back). */
function billing_payment_is_refund(array $p): bool
{
    return !empty($p['refund_of']) || (float)($p['amount'] ?? 0) < -BILLING_TOLERANCE;
}

/** Pure. What can still be refunded of payment $p: its amount less its live refunds ($rows may hold any payments). */
function billing_payment_refundable(array $p, array $rows): float
{
    if (!billing_payment_live($p) || billing_payment_is_refund($p)) {
        return 0.0;
    }
    $left = round((float)$p['amount'], 2);
    foreach ($rows as $r) {
        if ((int)($r['refund_of'] ?? 0) === (int)$p['id'] && billing_payment_live($r)) {
            $left = round($left + (float)$r['amount'], 2); // refunds are negative
        }
    }
    return max(0.0, $left);
}

/** Pure. '' when payment $p may be voided, else why not. $rows: the other payments (its refunds among them). */
function billing_void_payment_error(array $p, array $rows): string
{
    if (!billing_payment_live($p)) {
        return 'This payment is already void.';
    }
    if (billing_payment_is_refund($p)) {
        return 'A refund cannot be voided. If it was entered by mistake, record the money again as a payment.';
    }
    if (billing_payment_refundable($p, $rows) < round((float)$p['amount'], 2) - BILLING_TOLERANCE) {
        return 'Part of this payment was refunded, so it cannot be voided. Refund the rest instead.';
    }
    return '';
}

/**
 * Pure. Paid until after taking back the licence time a payment added (it moved paid_until from $before to $after).
 * Nothing moved it since: back to $before exactly. Moved on since (a later payment): $months off today's date, never
 * earlier than $before. Moved back by hand since (earlier than $after): left as it is (the time was already taken off).
 * Returns [new paid until, words for the owner].
 */
function billing_licence_back_until(string $current, string $before, string $after, int $months): array
{
    $current = substr($current, 0, 10);
    $before = substr($before, 0, 10);
    $after = substr($after, 0, 10);
    if ($months <= 0 || $after <= $before) {
        return [$current, ''];
    }
    if ($current === $after) {
        return [$before, 'Licence time taken back: paid until is ' . billing_date($before) . ' again (it was ' . billing_date($current) . ').'];
    }
    if ($current > $after) {
        $back = max($before, status_add_months($current, -$months));
        return [$back, 'Licence time taken back: ' . $months . ' month' . ($months === 1 ? '' : 's') . ' off, paid until is now ' . billing_date($back)
            . ' (it was ' . billing_date($current) . '; a later payment had moved it on).'];
    }
    return [$current, 'Paid until (' . billing_date($current) . ') was already moved back by hand, so it was left as it is. Check it on the business page.'];
}

/**
 * Pure. Taking back payment $p on business $tenant when the payment granted a lifetime licence (p.lifetime = 1) or the
 * business has one (R4/R5). Returns ['paid_until' => new paid until or null (unchanged), 'lifetime_before' => new
 * lifetime_before or null (unchanged), 'clear' => clear lifetime_at / lifetime_before / lifetime_payment_id,
 * 'back' => set the payment's licence_back_at, 'words' => for the owner].
 * R4: the granting payment, lifetime still from it: paid until goes back to tenant.lifetime_before (R5 may have lowered
 * it since). R5: a months payment while lifetime: paid until stays, lifetime_before loses those months, once.
 */
function billing_lifetime_back(array $tenant, array $p): array
{
    $none = ['paid_until' => null, 'lifetime_before' => null, 'clear' => false, 'back' => false, 'words' => ''];
    if (!empty($p['licence_back_at'])) {
        return $none; // taken back once already
    }
    $isLifetime = !empty($tenant['lifetime_at']);
    $lb = !empty($tenant['lifetime_before']) ? substr((string)$tenant['lifetime_before'], 0, 10) : '';
    if ((int)($p['lifetime'] ?? 0) === 1) {
        if ($isLifetime && (int)($tenant['lifetime_payment_id'] ?? 0) === (int)($p['id'] ?? -1)
            && substr((string)$tenant['paid_until'], 0, 10) === BILLING_LIFETIME_UNTIL) {
            if ($lb === '') {
                // should not happen (a grant always stores it); never guess the date (R4: not the payment's own)
                return ['words' => 'This payment granted the lifetime licence, but the date paid until goes back to is missing, so nothing was changed: check the business page.'] + $none;
            }
            $back = $lb;
            return ['paid_until' => $back, 'lifetime_before' => null, 'clear' => true, 'back' => true,
                'words' => 'Lifetime licence taken back: paid until is ' . billing_date($back) . ' again. Licence schedules paused when it became lifetime stay paused.'];
        }
        // lifetime ended by hand, or granted again since (by hand or another payment): this payment's lifetime is gone
        return ['words' => 'The lifetime licence this payment granted was already ended or replaced, so paid until was not changed. Check the business page.'] + $none;
    }
    if (!$isLifetime || (int)($p['months'] ?? 0) <= 0) {
        return $none;
    }
    if ($lb === '') {
        return ['words' => 'This business has a lifetime licence, so paid until was not changed. The date it goes back to when lifetime ends is missing: check the business page.'] + $none;
    }
    [$newLb] = billing_licence_back_until($lb, (string)$p['paid_until_before'], (string)$p['paid_until_after'], (int)$p['months']);
    return ['paid_until' => null, 'lifetime_before' => $newLb, 'clear' => false, 'back' => true,
        'words' => 'This business has a lifetime licence, so paid until was not changed. If lifetime ends, paid until goes back to ' . billing_date($newLb)
            . ' (was ' . billing_date($lb) . ').'];
}

/** Live refunds (and any other rows) of a payment's invoice or of the payment itself, for the checks above. */
function billing_payment_family(PDO $pdo, array $p): array
{
    if (!empty($p['document_id'])) {
        return billing_doc_payments($pdo, (int)$p['document_id']);
    }
    $st = $pdo->prepare('SELECT * FROM cp_payments WHERE id = ? OR refund_of = ? ORDER BY id');
    $st->execute([(int)$p['id'], (int)$p['id']]);
    return $st->fetchAll();
}

/**
 * Inside a transaction: takes back the licence time payment $p added (months > 0, or the lifetime it granted; not taken
 * back before), with the business locked. Sets licence_back_at; audited (licence_taken_back). Returns the words for the
 * owner ('' = nothing). A lifetime payment, or any payment while the business is lifetime: billing_lifetime_back (R4/R5).
 */
function billing_take_back_licence(PDO $pdo, array $p, int $adminId, string $why): string
{
    $isLifetimePay = (int)($p['lifetime'] ?? 0) === 1;
    if ((!$isLifetimePay && (int)($p['months'] ?? 0) <= 0) || !empty($p['licence_back_at']) || empty($p['tenant_id'])) {
        return '';
    }
    $tenant = tenant_find($pdo, (int)$p['tenant_id'], true);
    if (!$tenant) {
        return '';
    }
    if ($isLifetimePay || !empty($tenant['lifetime_at'])) {
        $b = billing_lifetime_back($tenant, $p);
        if ($b['clear']) {
            $pdo->prepare('UPDATE cp_tenants SET paid_until = ?, lifetime_at = NULL, lifetime_before = NULL, lifetime_payment_id = NULL WHERE id = ?')
                ->execute([$b['paid_until'], (int)$tenant['id']]);
        } elseif ($b['lifetime_before'] !== null) {
            $pdo->prepare('UPDATE cp_tenants SET lifetime_before = ? WHERE id = ?')->execute([$b['lifetime_before'], (int)$tenant['id']]);
        }
        if ($b['back']) {
            $pdo->prepare('UPDATE cp_payments SET licence_back_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int)$p['id']]);
            $after = tenant_find($pdo, (int)$tenant['id']);
            $after['_licence_back'] = ['payment_id' => (int)$p['id'], 'months' => (int)$p['months'], 'lifetime' => $isLifetimePay ? 1 : 0, 'why' => $why];
            audit_log($pdo, $adminId ?: null, 'licence_taken_back', (int)$tenant['id'], $tenant, $after);
        }
        return $b['words'];
    }
    [$until, $words] = billing_licence_back_until((string)$tenant['paid_until'], (string)$p['paid_until_before'], (string)$p['paid_until_after'], (int)$p['months']);
    if ($until !== substr((string)$tenant['paid_until'], 0, 10)) {
        $pdo->prepare('UPDATE cp_tenants SET paid_until = ? WHERE id = ?')->execute([$until, (int)$tenant['id']]);
    }
    $pdo->prepare('UPDATE cp_payments SET licence_back_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int)$p['id']]);
    $after = tenant_find($pdo, (int)$tenant['id']);
    $after['_licence_back'] = ['payment_id' => (int)$p['id'], 'months' => (int)$p['months'], 'why' => $why];
    audit_log($pdo, $adminId ?: null, 'licence_taken_back', (int)$tenant['id'], $tenant, $after);
    return $words;
}

/**
 * Pure. Whether lowering invoice $doc's amount paid by $amount takes back the licence its payment added: it was paid in
 * full, is not any more, and it extended a licence by months or granted a lifetime licence.
 */
function billing_reduce_takes_back(array $doc, float $amount): bool
{
    $newPaid = max(0.0, round((float)$doc['amount_paid'] - $amount, 2));
    $full = round((float)$doc['total'] - $newPaid, 2) <= BILLING_TOLERANCE;
    return ($doc['status'] ?? '') === 'paid' && !$full && ((int)($doc['extend_months'] ?? 0) > 0 || (int)($doc['lifetime'] ?? 0) === 1);
}

/**
 * Inside a transaction, with the invoice locked: its amount paid goes down by $amount. A paid invoice with a balance again
 * is "sent"; if it extended a licence, the time is taken back (from the payment that added it). Returns the words.
 */
function billing_reduce_paid(PDO $pdo, array $doc, float $amount, int $adminId, string $why): string
{
    $newPaid = max(0.0, round((float)$doc['amount_paid'] - $amount, 2));
    $full = round((float)$doc['total'] - $newPaid, 2) <= BILLING_TOLERANCE;
    $status = $doc['status'] === 'paid' && !$full ? 'sent' : (string)$doc['status'];
    $pdo->prepare('UPDATE cp_documents SET amount_paid = ?, status = ? WHERE id = ?')->execute([number_format($newPaid, 2, '.', ''), $status, (int)$doc['id']]);
    $words = '';
    if (billing_reduce_takes_back($doc, $amount)) {
        $st = $pdo->prepare('SELECT * FROM cp_payments WHERE document_id = ? AND (months > 0 OR lifetime = 1) AND voided_at IS NULL AND licence_back_at IS NULL
            AND refund_of IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $st->execute([(int)$doc['id']]);
        $q = $st->fetch();
        if ($q) {
            $words = billing_take_back_licence($pdo, $q, $adminId, $why . ' (invoice ' . $doc['number'] . ' no longer paid in full)');
        }
    }
    return $words;
}

/**
 * Voids a payment entered by mistake. $reason 5..255 characters. One transaction, audited (payment_voided). Returns
 * ['ok','error','words'] (words: what happened to the invoice and the licence).
 */
function billing_void_payment(PDO $pdo, int $paymentId, string $reason, int $adminId): array
{
    $res = ['ok' => false, 'error' => '', 'words' => ''];
    $reason = trim($reason);
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
        $res['error'] = 'Say why it is void (5 to 255 characters), for example "entered twice".';
        return $res;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $p0 = billing_payment($pdo, $paymentId);
        $doc = $p0 && !empty($p0['document_id']) ? billing_doc_row($pdo, (int)$p0['document_id'], true) : null; // invoice first, then the payment
        $st = $pdo->prepare('SELECT * FROM cp_payments WHERE id = ? FOR UPDATE');
        $st->execute([$paymentId]);
        $p = $st->fetch();
        $fail = !$p ? 'That payment no longer exists.' : billing_void_payment_error($p, billing_payment_family($pdo, $p));
        if ($fail === '' && !empty($p['document_id']) && !$doc) {
            $fail = 'The invoice of this payment no longer exists.';
        }
        if ($fail !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            $res['error'] = $fail;
            return $res;
        }
        $words = [];
        if ($doc) {
            $w = billing_reduce_paid($pdo, $doc, (float)$p['amount'], $adminId, 'payment ' . $paymentId . ' voided');
            $after = billing_doc_row($pdo, (int)$doc['id']);
            $words[] = 'Invoice ' . $doc['number'] . ': ' . ($after['status'] === 'paid' ? 'still paid.' : 'balance due ' . billing_money(billing_balance($after), (string)$after['currency']) . '.');
            if ($w !== '') {
                $words[] = $w;
            }
        } else {
            $w = billing_take_back_licence($pdo, $p, $adminId, 'payment ' . $paymentId . ' voided');
            if ($w !== '') {
                $words[] = $w;
            }
        }
        $pdo->prepare('UPDATE cp_payments SET voided_at = ?, voided_by = ?, void_reason = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s'), $adminId ?: null, mb_substr($reason, 0, 255), $paymentId]);
        audit_log($pdo, $adminId ?: null, 'payment_voided', !empty($p['tenant_id']) ? (int)$p['tenant_id'] : ($doc && $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null),
            $p, billing_payment($pdo, $paymentId));
        if ($own) {
            $pdo->commit();
        }
        return ['ok' => true, 'error' => '', 'words' => implode(' ', $words)];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Records money given back for a payment: a new row of -$amount (up to what is left of it). Against an invoice, its
 * amount paid goes down (a balance is due again unless $voidInvoice and nothing is left paid, then the invoice is void: the
 * sale is cancelled). A licence payment from the business page: $takeBack takes back the months it added. One transaction,
 * audited (payment_refunded). Returns ['ok','error','refund_id','words'].
 */
function billing_refund_payment(PDO $pdo, int $paymentId, float $amount, string $method, string $reference, bool $takeBack, bool $voidInvoice, int $adminId): array
{
    $res = ['ok' => false, 'error' => '', 'refund_id' => 0, 'words' => ''];
    $amount = round($amount, 2);
    $reference = trim($reference);
    if (!isset(billing_payment_methods()[$method])) {
        $res['error'] = 'Choose how the money was given back.';
        return $res;
    }
    if ($amount <= BILLING_TOLERANCE) {
        $res['error'] = 'Enter the amount given back.';
        return $res;
    }
    if (mb_strlen($reference) < 3 || mb_strlen($reference) > 190) {
        $res['error'] = 'A reference of 3 to 190 characters is required (transfer or cheque number, or a note).';
        return $res;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $p0 = billing_payment($pdo, $paymentId);
        $doc = $p0 && !empty($p0['document_id']) ? billing_doc_row($pdo, (int)$p0['document_id'], true) : null;
        $st = $pdo->prepare('SELECT * FROM cp_payments WHERE id = ? FOR UPDATE');
        $st->execute([$paymentId]);
        $p = $st->fetch();
        $fail = '';
        if (!$p) {
            $fail = 'That payment no longer exists.';
        } elseif (!billing_payment_live($p)) {
            $fail = 'This payment is void; there is nothing to refund.';
        } elseif (billing_payment_is_refund($p)) {
            $fail = 'This is a refund already.';
        } elseif (!empty($p['document_id']) && !$doc) {
            $fail = 'The invoice of this payment no longer exists.';
        } else {
            $left = billing_payment_refundable($p, billing_payment_family($pdo, $p));
            if ($amount - $left > BILLING_TOLERANCE) {
                $fail = $left <= BILLING_TOLERANCE ? 'This payment was refunded in full already.'
                    : 'At most ' . billing_money($left, (string)$p['currency']) . ' of this payment can still be refunded.';
            }
        }
        if ($fail !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            $res['error'] = $fail;
            return $res;
        }
        $words = [];
        if ($doc) {
            $w = billing_reduce_paid($pdo, $doc, $amount, $adminId, 'refund of payment ' . $paymentId);
            $after = billing_doc_row($pdo, (int)$doc['id']);
            if ($voidInvoice && (float)$after['amount_paid'] <= BILLING_TOLERANCE && $after['status'] !== 'void') {
                $pdo->prepare('UPDATE cp_documents SET status = \'void\' WHERE id = ?')->execute([(int)$doc['id']]);
                audit_log($pdo, $adminId ?: null, 'invoice_void', $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null, $after, billing_doc_row($pdo, (int)$doc['id']));
                $words[] = 'Invoice ' . $doc['number'] . ' is now void (the sale is cancelled).';
            } else {
                $words[] = 'Invoice ' . $doc['number'] . ': ' . ($after['status'] === 'paid' ? 'still paid.' : 'balance due ' . billing_money(billing_balance($after), (string)$after['currency']) . ' again.');
            }
            if ($w !== '') {
                $words[] = $w;
            }
        } elseif ($takeBack) {
            $w = billing_take_back_licence($pdo, $p, $adminId, 'refund of payment ' . $paymentId);
            if ($w !== '') {
                $words[] = $w;
            }
        }
        $tenant = !empty($p['tenant_id']) ? tenant_find($pdo, (int)$p['tenant_id']) : null;
        $pu = $tenant ? (string)$tenant['paid_until'] : status_today();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO cp_payments (tenant_id, client_id, document_id, refund_of, admin_id, amount, currency, months, reference, method,
            paid_until_before, paid_until_after, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)')
            ->execute([$p['tenant_id'], $p['client_id'], $p['document_id'], $paymentId, $adminId ?: null, number_format(-$amount, 2, '.', ''),
                $p['currency'], $reference, $method, $pu, $pu, $now]);
        $rid = (int)$pdo->lastInsertId();
        audit_log($pdo, $adminId ?: null, 'payment_refunded', !empty($p['tenant_id']) ? (int)$p['tenant_id'] : ($doc && $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null),
            $p, billing_payment($pdo, $rid));
        if ($own) {
            $pdo->commit();
        }
        return ['ok' => true, 'error' => '', 'refund_id' => $rid, 'words' => implode(' ', $words)];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Pure. A payment row's state in words for tables: '' (counts), 'Void: reason', 'Refund', with a note when refunded. */
function billing_payment_state(array $p, array $rows): string
{
    if (!billing_payment_live($p)) {
        return 'Void' . (($p['void_reason'] ?? '') !== '' ? ': ' . (string)$p['void_reason'] : '');
    }
    if (billing_payment_is_refund($p)) {
        return 'Refund' . (!empty($p['refund_of']) ? ' of payment #' . (int)$p['refund_of'] : '');
    }
    $left = billing_payment_refundable($p, $rows);
    if ($left < round((float)$p['amount'], 2) - BILLING_TOLERANCE) {
        return $left <= BILLING_TOLERANCE ? 'Refunded in full' : 'Partly refunded (' . billing_money((float)$p['amount'] - $left, (string)$p['currency']) . ')';
    }
    return '';
}

// Only an unpaid invoice (nothing received) that is not already void. Returns '' or an error.
function billing_void(PDO $pdo, int $docId, int $adminId): string
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        $err = '';
        if (!$doc || $doc['kind'] !== 'invoice') {
            $err = 'That invoice no longer exists.';
        } elseif ($doc['status'] === 'void') {
            $err = 'This invoice is already void.';
        } elseif ($doc['status'] === 'paid' || (float)$doc['amount_paid'] > BILLING_TOLERANCE) {
            $err = 'An invoice with money received against it cannot be voided.';
        }
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return $err;
        }
        $pdo->prepare('UPDATE cp_documents SET status = \'void\' WHERE id = ?')->execute([$docId]);
        audit_log($pdo, $adminId, 'invoice_void', $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null, $doc, billing_doc_row($pdo, $docId));
        if ($own) {
            $pdo->commit();
        }
        return '';
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * A named MySQL lock per document, held by billing_send while it emails that document (from reading it until sent_at is
 * set) and by the draft delete while it deletes. So a draft cannot be deleted while it is being emailed: the delete asks
 * with $wait = 0 and refuses; a send waits a few seconds for a delete or another send of the same document. A lock that
 * cannot be asked for (an error) counts as not held. It ends with the connection anyway.
 */
function billing_doc_mail_lock(PDO $pdo, int $docId, int $wait): bool
{
    try {
        $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute(['cp_docmail_' . $docId, $wait]);
        return (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        error_log('billing doc lock: ' . get_class($e));
        return false;
    }
}

function billing_doc_mail_unlock(PDO $pdo, int $docId): void
{
    try {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['cp_docmail_' . $docId]);
    } catch (Throwable $e) {
        error_log('billing doc unlock: ' . get_class($e));
    }
}

/** The words a draft delete gives while the document is being emailed. */
const BILLING_DELETE_SENDING = 'it is being emailed right now. Refresh the page in a minute and look again.';

/**
 * Pure. Why a document may NOT be deleted ('' = it may). Owner 2026-12-03: "be able to get rid of draft quotations".
 * Only a quotation that is still a draft and never left the panel: never sent or emailed, nothing waiting in the
 * Outbox, no payment, no invoice made from it. Invoices: billing_invoice_delete_error (draft invoices only, owner 2026-12-03).
 * $refs: counts of rows pointing at it: emails, outbox, payments, invoices (documents with source_id = it).
 */
function billing_quote_delete_error(?array $doc, array $refs): string
{
    if (!$doc || ($doc['kind'] ?? '') !== 'quote') {
        return 'Only a quotation can be deleted.';
    }
    if (($doc['status'] ?? '') !== 'draft' || !empty($doc['sent_at'])) {
        return 'Only a draft quotation that was never sent can be deleted. Mark it declined instead.';
    }
    $why = ['emails' => 'it has been emailed', 'outbox' => 'an email for it is waiting in the Outbox or was sent from there', 'payments' => 'a payment is recorded against it',
        'invoices' => 'an invoice was made from it'];
    foreach ($why as $k => $words) {
        if ((int)($refs[$k] ?? 0) > 0) {
            return 'This quotation cannot be deleted: ' . $words . '. Mark it declined instead.';
        }
    }
    return '';
}

// Deletes a draft quotation and its lines (billing_quote_delete_error decides). One transaction, row locked, audited
// with the full document and its lines. Returns '' when deleted, else the reason it was not.
function billing_quote_delete(PDO $pdo, int $docId, int $adminId): string
{
    if (!billing_doc_mail_lock($pdo, $docId, 0)) {
        return 'This quotation cannot be deleted: ' . BILLING_DELETE_SENDING;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        $refs = [];
        if ($doc) {
            $count = static function (string $sql, array $more = []) use ($pdo, $docId): int {
                $st = $pdo->prepare($sql);
                $st->execute(array_merge([$docId], $more));
                return (int)$st->fetchColumn();
            };
            // Only what really reached someone (or may have) blocks it: a failed or test-address email does not, nor a
            // failed or skipped Outbox row, except one held mid-send (it may have gone out). Sending a skipped/failed row
            // later finds no quotation and sends nothing (billing_mail.php "Quotation not found.").
            $sendingNote = defined('OUTBOX_SENDING_NOTE') ? OUTBOX_SENDING_NOTE : '';
            $refs = [
                'emails' => $count("SELECT COUNT(*) FROM cp_email_log WHERE document_id = ? AND status = 'sent'"),
                'outbox' => $count("SELECT COUNT(*) FROM cp_outbox WHERE document_id = ? AND (status IN ('pending', 'sent') OR (status = 'failed' AND error = ?))", [$sendingNote]),
                'payments' => $count('SELECT COUNT(*) FROM cp_payments WHERE document_id = ?'),
                'invoices' => $count('SELECT COUNT(*) FROM cp_documents WHERE source_id = ?'),
            ];
        }
        $err = billing_quote_delete_error($doc, $refs);
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return $err;
        }
        $before = $doc;
        $before['items'] = billing_doc_items($pdo, $docId);
        $del = $pdo->prepare('DELETE FROM cp_documents WHERE id = ? AND kind = \'quote\' AND status = \'draft\' AND sent_at IS NULL');
        $del->execute([$docId]);
        if ($del->rowCount() !== 1) {
            if ($own) {
                $pdo->rollBack();
            }
            return 'This quotation changed while it was being deleted. Nothing was deleted; open it again.';
        }
        $pdo->prepare('DELETE FROM cp_document_items WHERE document_id = ?')->execute([$docId]);
        audit_log($pdo, $adminId, 'quote_deleted', $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null, $before, null);
        if ($own) {
            $pdo->commit();
        }
        return '';
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        billing_doc_mail_unlock($pdo, $docId);
    }
}

/**
 * Pure. Why an invoice may NOT be deleted ('' = it may). Owner 2026-12-03: draft invoices may be deleted. Only a draft
 * that never left the panel: never sent or emailed, nothing waiting in or sent from the Outbox, no payment of any kind
 * (a voided or refund row counts too), not made from a quotation (the quotation would stay "converted" pointing at
 * nothing), and not the latest invoice of a recurring schedule (its "Last made" link, the recurring email's title and the
 * trial-converted email's first invoice number read it; the schedule has already moved on, so that period would go
 * unbilled). Its number is not given back: the counter is left alone, so there is a gap.
 * $refs: counts of rows pointing at it: emails, outbox, payments, recurring (schedules whose last_document_id = it).
 */
function billing_invoice_delete_error(?array $doc, array $refs): string
{
    if (!$doc) {
        return 'That invoice no longer exists.';
    }
    if (($doc['kind'] ?? '') !== 'invoice') {
        return 'Only an invoice can be deleted here.';
    }
    if (($doc['status'] ?? '') !== 'draft' || !empty($doc['sent_at'])) {
        return 'Only a draft invoice that was never sent can be deleted. Void it instead.';
    }
    if (!empty($doc['source_id'])) {
        return 'This invoice cannot be deleted: it was made from a quotation. Void it instead.';
    }
    if ((float)($doc['amount_paid'] ?? 0) > BILLING_TOLERANCE) {
        $refs['payments'] = max(1, (int)($refs['payments'] ?? 0));
    }
    $why = ['emails' => 'it has been emailed', 'outbox' => 'an email for it is waiting in the Outbox or was sent from there',
        'payments' => 'a payment is recorded against it (a voided or refunded one counts too)',
        'recurring' => 'it is the latest invoice a recurring schedule made'];
    foreach ($why as $k => $words) {
        if ((int)($refs[$k] ?? 0) > 0) {
            return 'This invoice cannot be deleted: ' . $words . '. Void it instead.';
        }
    }
    return '';
}

// Deletes a draft invoice and its lines (billing_invoice_delete_error decides). One transaction, row locked (a payment
// locks the same row, so none can land mid-delete), audited with the full document and its lines. The number counter is
// not touched. Returns '' when deleted, else the reason it was not.
function billing_invoice_delete(PDO $pdo, int $docId, int $adminId): string
{
    if (!billing_doc_mail_lock($pdo, $docId, 0)) {
        return 'This invoice cannot be deleted: ' . BILLING_DELETE_SENDING;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        $refs = [];
        if ($doc) {
            $count = static function (string $sql, array $more = []) use ($pdo, $docId): int {
                $st = $pdo->prepare($sql);
                $st->execute(array_merge([$docId], $more));
                return (int)$st->fetchColumn();
            };
            // Same Outbox/email test as a draft quotation (billing_quote_delete); every payment row counts.
            $sendingNote = defined('OUTBOX_SENDING_NOTE') ? OUTBOX_SENDING_NOTE : '';
            $refs = [
                'emails' => $count("SELECT COUNT(*) FROM cp_email_log WHERE document_id = ? AND status = 'sent'"),
                'outbox' => $count("SELECT COUNT(*) FROM cp_outbox WHERE document_id = ? AND (status IN ('pending', 'sent') OR (status = 'failed' AND error = ?))", [$sendingNote]),
                'payments' => $count('SELECT COUNT(*) FROM cp_payments WHERE document_id = ?'),
                'recurring' => $count('SELECT COUNT(*) FROM cp_recurring WHERE last_document_id = ?'),
            ];
        }
        $err = billing_invoice_delete_error($doc, $refs);
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return $err;
        }
        $before = $doc;
        $before['items'] = billing_doc_items($pdo, $docId);
        $del = $pdo->prepare('DELETE FROM cp_documents WHERE id = ? AND kind = \'invoice\' AND status = \'draft\' AND sent_at IS NULL AND source_id IS NULL');
        $del->execute([$docId]);
        if ($del->rowCount() !== 1) {
            if ($own) {
                $pdo->rollBack();
            }
            return 'This invoice changed while it was being deleted. Nothing was deleted; open it again.';
        }
        $pdo->prepare('DELETE FROM cp_document_items WHERE document_id = ?')->execute([$docId]);
        audit_log($pdo, $adminId, 'invoice_deleted', $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null, $before, null);
        if ($own) {
            $pdo->commit();
        }
        return '';
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        billing_doc_mail_unlock($pdo, $docId);
    }
}

/**
 * Manual status changes that send nothing: quote accepted / declined / expired / back to sent, and "marked as sent"
 * for an invoice or quote handed over outside this panel. Returns '' or an error.
 */
function billing_set_status(PDO $pdo, int $docId, string $status, int $adminId): string
{
    $allowed = [
        'invoice' => ['sent' => ['draft']],
        'quote' => ['sent' => ['draft'], 'accepted' => ['draft', 'sent', 'declined', 'expired'],
            'declined' => ['draft', 'sent', 'accepted', 'expired'], 'expired' => ['draft', 'sent']],
    ];
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $doc = billing_doc_row($pdo, $docId, true);
        $err = '';
        if (!$doc) {
            $err = 'That document no longer exists.';
        } elseif (!in_array($doc['status'], $allowed[$doc['kind']][$status] ?? [], true)) {
            $err = 'A ' . strtolower(billing_kind_label($doc['kind'])) . ' that is ' . $doc['status'] . ' cannot be marked ' . $status . '.';
        }
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return $err;
        }
        // PHP clock, not the database clock (they differ on the host).
        $pdo->prepare('UPDATE cp_documents SET status = ?, sent_at = COALESCE(sent_at, ?) WHERE id = ?')
            ->execute([$status, $status === 'sent' ? date('Y-m-d H:i:s') : null, $docId]);
        audit_log($pdo, $adminId, $doc['kind'] . '_marked_' . $status, $doc['tenant_id'] !== null ? (int)$doc['tenant_id'] : null,
            $doc, billing_doc_row($pdo, $docId));
        if ($doc['kind'] === 'invoice' && $status === 'sent') {
            billing_settle_zero($pdo, $docId, $adminId); // nothing to pay: paid in full now
        }
        if ($doc['kind'] === 'quote' && $status === 'accepted') {
            billing_event('quote_accepted', ['document_id' => $docId]);
        }
        if ($own) {
            $pdo->commit();
            billing_events_flush($pdo);
        }
        return '';
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
            billing_events_clear();
        }
        throw $e;
    }
}

/**
 * Copies a quote's customer and lines into a new draft invoice; the quote becomes converted. Returns the invoice id.
 * Throws InvalidArgumentException if the quote cannot be converted.
 */
function billing_quote_to_invoice(PDO $pdo, int $quoteId, int $adminId): int
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $q = billing_doc_row($pdo, $quoteId, true);
        if (!$q || $q['kind'] !== 'quote') {
            throw new InvalidArgumentException('That quotation no longer exists.');
        }
        if ($q['status'] === 'converted') {
            throw new InvalidArgumentException('This quotation has already been turned into an invoice.');
        }
        $today = status_today();
        $dueDays = (int)billing_setting('invoice_due_days');
        $doc = [
            'id' => 0, 'kind' => 'invoice', 'client_id' => $q['client_id'], 'tenant_id' => $q['tenant_id'], 'customer_name' => $q['customer_name'],
            'customer_contact' => (string)$q['customer_contact'], 'customer_email' => (string)$q['customer_email'],
            'customer_address' => (string)$q['customer_address'], 'issue_date' => $today,
            'due_date' => status_add_days($today, $dueDays), 'currency' => $q['currency'],
            'salesperson' => (string)$q['salesperson'], 'notes' => (string)$q['notes'], 'discount' => (float)$q['discount'],
            'tax_rate' => (float)$q['tax_rate'], 'extend_months' => $q['tenant_id'] !== null ? (int)$q['extend_months'] : 0,
            'lifetime' => $q['tenant_id'] !== null ? (int)$q['lifetime'] : 0,
            'source_id' => $quoteId,
        ];
        $items = [];
        foreach (billing_doc_items($pdo, $quoteId) as $it) {
            $items[] = ['qty' => (float)$it['qty'], 'item' => $it['item'], 'description' => (string)$it['description'], 'unit_price' => (float)$it['unit_price'],
                'cost_price' => $it['cost_price'] !== null ? (float)$it['cost_price'] : null,
                'catalog_item_id' => $it['catalog_item_id'] !== null ? (int)$it['catalog_item_id'] : null];
        }
        $newId = billing_doc_save($pdo, $doc, $items, $adminId);
        $pdo->prepare('UPDATE cp_documents SET status = \'converted\' WHERE id = ?')->execute([$quoteId]);
        audit_log($pdo, $adminId, 'quote_converted', $q['tenant_id'] !== null ? (int)$q['tenant_id'] : null, $q,
            billing_doc_row($pdo, $quoteId) + ['_invoice_id' => $newId]);
        if ($own) {
            $pdo->commit();
            billing_events_flush($pdo);
        }
        return $newId;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
            billing_events_clear();
        }
        throw $e;
    }
}

// Sent invoices of a business with something still to pay (draft, paid and void never count), oldest due first.
// Kept for callers keyed by business; the business's client owns the documents (client_open_invoices).
function billing_open_invoices(PDO $pdo, int $tenantId, ?string $today = null): array
{
    $c = client_for_tenant($pdo, $tenantId);
    return $c ? client_open_invoices($pdo, $c, $today) : [];
}

// What a business owes: the summary of its client (contract shape kept: owed, overdue, currency, other, open, last_payment).
function billing_tenant_summary(PDO $pdo, int $tenantId): array
{
    $c = client_for_tenant($pdo, $tenantId);
    if (!$c) {
        return ['owed' => 0.0, 'overdue' => 0.0, 'currency' => billing_setting('default_currency'), 'other' => [], 'open' => [], 'last_payment' => null];
    }
    return client_summary($pdo, (int)$c['id']);
}

/**
 * Every client that owes something on sent invoices, one row per client and currency (currencies are never added
 * together), most overdue first. 'id' and 'client_id' = the client; 'tenant_id' = its hosted business or null;
 * 'billing_email' = the client's email. Older documents without a client count for their business's client.
 */
function billing_owed_all(PDO $pdo): array
{
    $today = status_today();
    $st = $pdo->prepare(
        "SELECT c.id, c.name, c.email, c.tenant_id, d.currency,
                SUM(d.total - d.amount_paid) AS owed,
                SUM(CASE WHEN d.due_date IS NOT NULL AND d.due_date < ? THEN d.total - d.amount_paid ELSE 0 END) AS overdue,
                MIN(d.due_date) AS oldest_due
         FROM cp_documents d
         JOIN cp_clients c ON c.id = d.client_id OR (d.client_id IS NULL AND d.tenant_id IS NOT NULL AND c.tenant_id = d.tenant_id)
         WHERE d.kind = 'invoice' AND d.status = 'sent' AND d.total - d.amount_paid > ?
         GROUP BY c.id, c.name, c.email, c.tenant_id, d.currency
         ORDER BY overdue DESC, oldest_due, c.name"
    );
    $st->execute([$today, BILLING_TOLERANCE]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'client_id' => (int)$r['id'], 'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
            'name' => (string)$r['name'], 'currency' => (string)$r['currency'],
            'owed' => round((float)$r['owed'], 2), 'overdue' => round((float)$r['overdue'], 2),
            'oldest_due' => $r['oldest_due'], 'billing_email' => (string)($r['email'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Pure. Builds statement lines from invoices (each with id, number, issue_date, total, and 'description') and payments
 * (id, document_id, created_at, reference, amount, method) of ONE currency. Invoices dated after $to are not on the
 * statement and neither are the payments against them, so debits and credits always match (a payment is only ever a
 * credit for an invoice that is a debit on the same statement). $from null = the first activity.
 * Returns ['from','to','opening','closing','lines'].
 */
function billing_statement_build(array $invoices, array $payments, ?string $from, string $to): array
{
    $byId = [];
    $events = [];
    foreach ($invoices as $d) {
        if ((string)$d['issue_date'] > $to) {
            continue;
        }
        $byId[(int)$d['id']] = $d;
        $events[] = ['date' => (string)$d['issue_date'], 'order' => 0, 'id' => (int)$d['id'], 'type' => 'invoice', 'ref' => (string)$d['number'],
            'description' => (string)($d['description'] ?? ('Invoice ' . $d['number'])), 'debit' => round((float)$d['total'], 2), 'credit' => 0.0];
    }
    $methods = billing_payment_methods();
    foreach ($payments as $p) {
        $inv = $byId[(int)($p['document_id'] ?? 0)] ?? null;
        if (!$inv) {
            continue; // not against an invoice on this statement
        }
        if (!empty($p['voided_at'])) {
            continue; // entered by mistake: never on a statement
        }
        $amt = round((float)$p['amount'], 2);
        $how = isset($methods[(string)($p['method'] ?? '')]) ? ' (' . $methods[(string)$p['method']] . ')' : '';
        // a refund (negative) is money given back: a debit, so the balance shows what is owed again
        $events[] = ['date' => substr((string)$p['created_at'], 0, 10), 'order' => 1, 'id' => (int)$p['id'], 'type' => $amt < 0 ? 'refund' : 'payment',
            'ref' => (string)$p['reference'],
            'description' => ($amt < 0 ? 'Refund for invoice ' : 'Payment for invoice ') . $inv['number'] . $how,
            'debit' => $amt < 0 ? -$amt : 0.0, 'credit' => $amt < 0 ? 0.0 : $amt];
    }
    usort($events, static function ($a, $b) {
        return [$a['date'], $a['order'], $a['id']] <=> [$b['date'], $b['order'], $b['id']];
    });
    if ($from === null || !tenant_valid_date($from)) {
        $from = $events ? min($events[0]['date'], $to) : $to;
    }
    $opening = 0.0;
    $bal = 0.0;
    $lines = [];
    foreach ($events as $ev) {
        if ($ev['date'] > $to) {
            continue; // a payment entered after the statement date
        }
        if ($ev['date'] < $from) {
            $opening = round($opening + $ev['debit'] - $ev['credit'], 2);
            $bal = $opening;
            continue;
        }
        $bal = round($bal + $ev['debit'] - $ev['credit'], 2);
        $lines[] = ['date' => $ev['date'], 'type' => $ev['type'], 'ref' => $ev['ref'], 'description' => $ev['description'],
            'debit' => $ev['debit'], 'credit' => $ev['credit'], 'balance' => $bal];
    }
    return ['from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $bal, 'lines' => $lines];
}

/**
 * Account statement for a business = the statement of its client (client_statement), plus 'tenant'. Invoices (sent or
 * paid; drafts and void never count) are debits on their date, payments against them are credits on the day they were
 * entered. Licence payments recorded on the business page without an invoice are not part of the statement.
 */
function billing_statement(PDO $pdo, int $tenantId, ?string $from = null, ?string $to = null, ?string $currency = null): array
{
    $tenant = tenant_find($pdo, $tenantId);
    $c = $tenant ? client_for_tenant($pdo, $tenantId) : null;
    if (!$c) {
        $to = ($to !== null && tenant_valid_date($to)) ? $to : status_today();
        return ['tenant' => $tenant, 'client' => null, 'from' => $from ?? $to, 'to' => $to, 'lines' => [], 'opening' => 0.0, 'closing' => 0.0,
            'currency' => billing_setting('default_currency'), 'currencies' => [], 'open_invoices' => []];
    }
    return client_statement($pdo, (int)$c['id'], $from, $to, $currency);
}

/**
 * Sent invoices with a balance that are due a reminder today under reminder_days, not already reminded today and not
 * first sent today. Each row is the decorated document plus 'days' = today minus due date (negative = before due,
 * 0 = on the due date, positive = days overdue).
 */
function billing_due_reminders(PDO $pdo, string $today): array
{
    $setting = billing_setting('reminder_days');
    if (!billing_reminder_offsets($setting)) {
        return [];
    }
    // only the document's columns plus the business's lifetime_at (a bare * over the join would mix in the tenant's id and status)
    $st = $pdo->prepare(
        "SELECT d.*, t.lifetime_at AS tenant_lifetime_at FROM cp_documents d LEFT JOIN cp_tenants t ON t.id = d.tenant_id
         WHERE d.kind = 'invoice' AND d.status = 'sent' AND d.due_date IS NOT NULL AND d.total - d.amount_paid > ?
         ORDER BY d.due_date, d.id"
    );
    $st->execute([BILLING_TOLERANCE]);
    $out = [];
    foreach ($st->fetchAll() as $d) {
        if (!empty($d['sent_at']) && substr((string)$d['sent_at'], 0, 10) === $today) {
            continue;
        }
        if (billing_reminder_skips_lifetime($d)) {
            continue; // R9d: it cannot be paid (billing_payment_lifetime_error), so no reminder
        }
        $days = billing_reminder_match((string)$d['due_date'], $today, $setting, $d['last_reminder_at'] !== null ? (string)$d['last_reminder_at'] : null);
        if ($days === null) {
            continue;
        }
        $d = billing_doc_decorate($d, $today);
        $d['days'] = $days;
        $out[] = $d;
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------
// Saved items
// ---------------------------------------------------------------------------------------------------------------

function billing_catalog_categories(): array
{
    return ['service' => 'Service', 'hardware' => 'Hardware', 'software' => 'Software', 'licence' => 'Licence', 'hosting' => 'Hosting',
        'domain' => 'Domain', 'other' => 'Other'];
}

function billing_catalog(PDO $pdo, bool $activeOnly = true): array
{
    return $pdo->query('SELECT * FROM cp_catalog_items' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY is_active DESC, category, sort, item')->fetchAll();
}

// Pure. Saved items grouped by category in the categories' order (unknown categories last, under "other").
function billing_catalog_grouped(array $items): array
{
    $cats = billing_catalog_categories();
    $out = array_fill_keys(array_keys($cats), []);
    foreach ($items as $it) {
        $c = (string)($it['category'] ?? 'service');
        $out[isset($cats[$c]) ? $c : 'other'][] = $it;
    }
    return array_filter($out);
}

/**
 * First use: fills the saved items with the owner's usual lines, once. A lock on the cp_settings row 'catalog_seeded'
 * makes two first page loads at the same moment seed only once; the seeding is audited.
 */
function billing_seed_catalog(PDO $pdo, int $adminId = 0): void
{
    if ((billing_settings_cache()['catalog_seeded'] ?? '') === '1') {
        return;
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('INSERT IGNORE INTO cp_settings (setting_key, setting_value) VALUES (\'catalog_seeded\', \'0\')')->execute();
        $flag = (string)$pdo->query('SELECT setting_value FROM cp_settings WHERE setting_key = \'catalog_seeded\' FOR UPDATE')->fetchColumn();
        if ($flag !== '1') {
            $rows = [];
            if ((int)$pdo->query('SELECT COUNT(*) FROM cp_catalog_items')->fetchColumn() === 0) {
                $rows = [
                    ['hosting', 'Web Hosting | Billed Monthly', 'Web Hosting for sites', '100000.00', 'month', 1],
                    ['domain', '.com Domain Registration (2 Years)', 'Domain Registration (Client renews after 2 Years) for <domain>', '134000.00', null, 2],
                    ['service', 'Service Fee', '1 Time Service Fee', '100000.00', null, 3],
                    ['licence', 'PMS licence | Monthly', 'Hotel management system licence', '0.00', 'month', 4],
                ];
                $st = $pdo->prepare('INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort) VALUES (?, ?, ?, ?, ?, \'MWK\', 1, ?)');
                foreach ($rows as $r) {
                    $st->execute($r);
                }
            }
            $pdo->prepare('UPDATE cp_settings SET setting_value = \'1\' WHERE setting_key = \'catalog_seeded\'')->execute();
            audit_log($pdo, $adminId ?: null, 'catalog_seeded', null, null, ['items_added' => count($rows)]);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        billing_settings_cache(null, true);
    }
}

/**
 * Pure. A saved item has a price unless it is 0 (owner 2026-12-04: "Blank allowed, keep prices"; the column is NOT NULL,
 * so 0 means no price). A no-price item fills a document line with an empty unit price for the owner to type, and is
 * never followed by a schedule or billed as a plan.
 */
function billing_catalog_has_price(array $c): bool
{
    return round((float)($c['unit_price'] ?? 0), 2) > BILLING_TOLERANCE;
}

/** Pure. A saved item's price for lists and pickers: the amount, or the plain words for no price. */
function billing_catalog_price_label(array $c): string
{
    return billing_catalog_has_price($c) ? billing_money((float)$c['unit_price'], (string)($c['currency'] ?? '')) : 'No price (typed on the document)';
}

/** Pure. The price a picker puts on a new line: '' for a no-price item (the owner types it), else the amount, 2 dp. */
function billing_catalog_pick_price(array $c): string
{
    return billing_catalog_has_price($c) ? number_format(round((float)$c['unit_price'], 2), 2, '.', '') : '';
}

// Pure. Returns [errors, clean] for a saved item.
function billing_catalog_validate(array $in): array
{
    $err = [];
    $g = static function ($k, int $max) use ($in): string {
        $v = isset($in[$k]) && is_string($in[$k]) ? trim(str_replace("\r\n", "\n", $in[$k])) : '';
        return mb_substr($v, 0, $max);
    };
    $c = ['item' => $g('item', 190), 'description' => $g('description', 2000), 'unit_price' => $g('unit_price', 20),
        'currency' => strtoupper($g('currency', 3)), 'sort' => $g('sort', 5), 'is_active' => ($in['is_active'] ?? '') === '1' ? 1 : 0,
        'category' => $g('category', 40), 'sku' => $g('sku', 60), 'unit' => $g('unit', 20), 'cost_price' => $g('cost_price', 20)];
    // Part 3: a plan is an item billed every N months ('' = a one-off item). Only when the form sends the field.
    if (array_key_exists('billing_interval', $in)) {
        $bi = $g('billing_interval', 3);
        if ($bi === '' || $bi === '0') {
            $c['billing_interval'] = null;
        } elseif (ctype_digit($bi) && in_array((int)$bi, [1, 3, 12], true)) {
            $c['billing_interval'] = (int)$bi;
        } else {
            $err[] = 'A plan is billed every 1, 3 or 12 months.';
            $c['billing_interval'] = null;
        }
    }
    // Lifetime licence (migration 016): picking this item ticks the document's lifetime box. Only when the form sends it.
    if (array_key_exists('lifetime', $in)) {
        $c['lifetime'] = ($in['lifetime'] ?? '') === '1' ? 1 : 0;
        if ($c['lifetime'] === 1 && !empty($c['billing_interval'])) {
            $err[] = 'A lifetime licence is paid once, so it cannot also be a plan billed every few months.';
        }
    }
    if ($c['item'] === '') {
        $err[] = 'The item name is required.';
    }
    if ($c['unit_price'] === '') {
        $c['unit_price'] = '0'; // no price (owner 2026-12-04): typed on each document, see billing_catalog_has_price
    }
    if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $c['unit_price'])) {
        $err[] = 'Unit price must be an amount, for example 100000.';
    }
    if ($c['cost_price'] !== '' && !preg_match('/^\d{1,11}(\.\d{1,2})?$/', $c['cost_price'])) {
        $err[] = 'Cost price must be an amount, for example 75000, or left empty when unknown.';
    }
    if (!preg_match('/^[A-Z]{3}$/', $c['currency'])) {
        $err[] = 'Currency must be a 3-letter code such as MWK.';
    }
    if ($c['category'] === '') {
        $c['category'] = 'service';
    }
    if (!isset(billing_catalog_categories()[$c['category']])) {
        $err[] = 'Choose a category from the list.';
        $c['category'] = 'other';
    }
    if ($c['sku'] !== '' && !preg_match('/^[A-Za-z0-9._\/-]{1,60}$/', $c['sku'])) {
        $err[] = 'SKU may use letters, digits and . _ / - only.';
    }
    $c['sort'] = ctype_digit($c['sort']) ? min(9999, (int)$c['sort']) : 0;
    return [$err, $c];
}

// Inserts ($id 0) or updates a saved item. Returns the id.
function billing_catalog_save(PDO $pdo, int $id, array $c, int $adminId): int
{
    $nul = static fn($v) => ($v ?? '') === '' ? null : $v;
    $vals = [$c['category'] ?? 'service', $nul($c['sku'] ?? ''), $c['item'], $nul($c['description']), $c['unit_price'], $nul($c['unit'] ?? ''),
        $nul($c['cost_price'] ?? ''), $c['currency'], $c['is_active'], $c['sort']];
    if ($id > 0) {
        $b = $pdo->prepare('SELECT * FROM cp_catalog_items WHERE id = ?');
        $b->execute([$id]);
        $before = $b->fetch() ?: null;
        if (!$before) {
            return 0;
        }
        $pdo->prepare('UPDATE cp_catalog_items SET category = ?, sku = ?, item = ?, description = ?, unit_price = ?, unit = ?, cost_price = ?, currency = ?, is_active = ?, sort = ? WHERE id = ?')
            ->execute(array_merge($vals, [$id]));
        if (array_key_exists('billing_interval', $c)) { // Part 3: only when the form carried it (other callers keep the stored value)
            $pdo->prepare('UPDATE cp_catalog_items SET billing_interval = ? WHERE id = ?')->execute([$c['billing_interval'] !== null ? (int)$c['billing_interval'] : null, $id]);
        }
        if (array_key_exists('lifetime', $c)) { // only when the form carried it
            $pdo->prepare('UPDATE cp_catalog_items SET lifetime = ? WHERE id = ?')->execute([(int)$c['lifetime'] === 1 ? 1 : 0, $id]);
        }
    } else {
        $before = null;
        $pdo->prepare('INSERT INTO cp_catalog_items (category, sku, item, description, unit_price, unit, cost_price, currency, is_active, sort, billing_interval, lifetime) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array_merge($vals, [isset($c['billing_interval']) && $c['billing_interval'] !== null ? (int)$c['billing_interval'] : null,
                (int)($c['lifetime'] ?? 0) === 1 ? 1 : 0]));
        $id = (int)$pdo->lastInsertId();
    }
    $a = $pdo->prepare('SELECT * FROM cp_catalog_items WHERE id = ?');
    $a->execute([$id]);
    audit_log($pdo, $adminId, 'catalog_item_saved', null, $before, $a->fetch() ?: null);
    return $id;
}

/**
 * Email history: of one document ($docId), else of one client ($clientId: its own emails and, for a hosted business,
 * older ones logged against the business only), else of one business ($tenantId).
 */
function billing_email_log(PDO $pdo, ?int $docId, ?int $tenantId = null, int $limit = 50, ?int $clientId = null): array
{
    $lim = ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit));
    if ($docId !== null) {
        $st = $pdo->prepare('SELECT * FROM cp_email_log WHERE document_id = ?' . $lim);
        $st->execute([$docId]);
    } elseif ($clientId !== null) {
        $c = client_find($pdo, $clientId);
        $tid = $c && $c['tenant_id'] !== null ? (int)$c['tenant_id'] : 0;
        $st = $pdo->prepare('SELECT * FROM cp_email_log WHERE client_id = ? OR (client_id IS NULL AND tenant_id = ?)' . $lim);
        $st->execute([$clientId, $tid]);
    } else {
        $st = $pdo->prepare('SELECT * FROM cp_email_log WHERE tenant_id = ?' . $lim);
        $st->execute([(int)$tenantId]);
    }
    return $st->fetchAll();
}

/**
 * The invoice a receipt is printed against. For a payment against an invoice: that invoice (billing_doc). For a licence
 * payment recorded on the business page (no invoice): a stand-in built from the client, so every payment has a receipt
 * (no number, total = amount = paid, balance 0). Null if the payment is unknown.
 */
function billing_receipt_doc(PDO $pdo, array $payment): ?array
{
    if (!empty($payment['document_id'])) {
        return billing_doc($pdo, (int)$payment['document_id']);
    }
    $client = !empty($payment['client_id']) ? client_find($pdo, (int)$payment['client_id'])
        : (!empty($payment['tenant_id']) ? client_for_tenant($pdo, (int)$payment['tenant_id']) : null);
    $amt = round((float)$payment['amount'], 2);
    $months = (int)($payment['months'] ?? 0);
    return [
        'id' => 0, 'kind' => 'invoice', 'number' => '', 'status' => 'paid', 'client_id' => $client['id'] ?? null,
        'tenant_id' => $payment['tenant_id'] ?? null, 'customer_name' => (string)($client['name'] ?? ''),
        'customer_contact' => (string)($client['contact_name'] ?? ''), 'customer_email' => (string)($client['email'] ?? ''),
        'customer_address' => (string)($client['address'] ?? ''), 'issue_date' => substr((string)$payment['created_at'], 0, 10),
        'due_date' => null, 'currency' => (string)$payment['currency'], 'salesperson' => billing_setting('salesperson'),
        'notes' => $months > 0 ? 'Licence: ' . $months . ' month' . ($months === 1 ? '' : 's') . ', paid until ' . billing_date((string)$payment['paid_until_after']) . '.' : '',
        'subtotal' => $amt, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => $amt, 'amount_paid' => $amt, 'balance' => 0.0,
        'is_overdue' => false, 'items' => [], 'tenant' => !empty($payment['tenant_id']) ? tenant_find($pdo, (int)$payment['tenant_id']) : null,
        'client' => $client,
    ];
}

// Receipt PDF file name for a payment: "<invoice no>-<payment id>", or "P<payment id>" for a licence payment.
function billing_receipt_number(array $payment, array $doc): string
{
    return ($doc['number'] ?? '') !== '' ? $doc['number'] . '-' . (int)$payment['id'] : 'P' . (int)$payment['id'];
}

/**
 * An open invoice (draft, or sent with a balance) of a business that will extend its licence, or make it lifetime, when
 * paid. Recording a licence payment on the business page while one exists would extend the licence twice. Null when
 * there is none.
 */
function billing_open_extending_invoice(PDO $pdo, int $tenantId): ?array
{
    $c = client_for_tenant($pdo, $tenantId);
    $st = $pdo->prepare(
        "SELECT * FROM cp_documents WHERE kind = 'invoice' AND (extend_months > 0 OR lifetime = 1) AND status IN ('draft','sent') AND total - amount_paid > ?
           AND (tenant_id = ? OR client_id = ?) ORDER BY id LIMIT 1"
    );
    $st->execute([BILLING_TOLERANCE, $tenantId, $c ? (int)$c['id'] : 0]);
    $r = $st->fetch();
    return $r ?: null;
}

/** R9c: every open invoice (draft, or sent with a balance) of a business that extends its licence by months, oldest first. */
function billing_open_month_invoices(PDO $pdo, int $tenantId): array
{
    $c = client_for_tenant($pdo, $tenantId);
    $st = $pdo->prepare(
        "SELECT * FROM cp_documents WHERE kind = 'invoice' AND extend_months > 0 AND status IN ('draft','sent') AND total - amount_paid > ?
           AND (tenant_id = ? OR client_id = ?) ORDER BY id"
    );
    $st->execute([BILLING_TOLERANCE, $tenantId, $c ? (int)$c['id'] : 0]);
    return $st->fetchAll();
}

/**
 * Pure. R7/R9b: '' when business $tenant may be made lifetime by hand, else why not. $openInvoice: what
 * billing_open_extending_invoice found (null = none).
 */
function billing_lifetime_set_error(array $tenant, ?array $openInvoice, string $reason): string
{
    if (!empty($tenant['lifetime_at'])) {
        return 'This business already has a lifetime licence.';
    }
    if ($openInvoice) {
        return (int)($openInvoice['lifetime'] ?? 0) === 1
            ? 'Invoice ' . $openInvoice['number'] . ' grants a lifetime licence when paid. Record its payment instead.'
            : 'Invoice ' . $openInvoice['number'] . ' would extend this licence by months. Void it first, then make the business lifetime.';
    }
    $n = mb_strlen(trim($reason));
    if ($n < 5 || $n > 255) {
        return 'Say why it becomes lifetime (5 to 255 characters), for example: paid in cash, receipt 123.';
    }
    return '';
}

/** Pure. R7: '' when the lifetime licence of $tenant may end with paid until $until, else why not. */
function billing_lifetime_end_error(array $tenant, string $until, string $reason): string
{
    if (empty($tenant['lifetime_at'])) {
        return 'This business does not have a lifetime licence.';
    }
    if (!tenant_valid_date($until)) {
        return 'Choose the new paid-until date.';
    }
    if ($until >= BILLING_LIFETIME_UNTIL) {
        return 'The new paid-until date must be before ' . billing_date(BILLING_LIFETIME_UNTIL) . '.';
    }
    $n = mb_strlen(trim($reason));
    if ($n < 5 || $n > 255) {
        return 'Say why the lifetime licence ends (5 to 255 characters).';
    }
    return '';
}

/**
 * R7 Make lifetime by hand (a deal paid outside the panel; no money is recorded). One transaction, business locked:
 * paid_until BILLING_LIFETIME_UNTIL, lifetime_at now, lifetime_before the old paid until, lifetime_payment_id NULL, a free
 * trial ends, active licence schedules paused (R10). Audited licence_lifetime_set. Returns ['ok','error','words'].
 */
function billing_lifetime_set(PDO $pdo, int $tenantId, string $reason, int $adminId): array
{
    $reason = trim($reason);
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $before = tenant_find($pdo, $tenantId, true);
        $err = !$before ? 'Business not found.' : billing_lifetime_set_error($before, billing_open_extending_invoice($pdo, $tenantId), $reason);
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $err, 'words' => ''];
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE cp_tenants SET paid_until = ?, lifetime_at = ?, lifetime_before = ?, lifetime_payment_id = NULL WHERE id = ?')
            ->execute([BILLING_LIFETIME_UNTIL, $now, substr((string)$before['paid_until'], 0, 10), $tenantId]);
        if (trial_is_on($before)) {
            // as a paid licence invoice does (billing_apply_paid_in_full): the trial ends, normal step-down days
            $pdo->prepare('UPDATE cp_tenants SET trial_converted_at = COALESCE(trial_converted_at, ?), grace_days = ?, readonly_days = ? WHERE id = ?')
                ->execute([$now, trial_setting_int('default_grace_days', 14), trial_setting_int('default_readonly_days', 14), $tenantId]);
        }
        $paused = recurring_pause_licence($pdo, $tenantId, $adminId, 'paused: the business became lifetime');
        $after = tenant_find($pdo, $tenantId);
        $after['_lifetime'] = ['reason' => mb_substr($reason, 0, 255), 'schedules_paused' => count($paused), 'titles' => $paused];
        audit_log($pdo, $adminId ?: null, 'licence_lifetime_set', $tenantId, $before, $after);
        if ($own) {
            $pdo->commit();
        }
        return ['ok' => true, 'error' => '', 'words' => 'This business now has a lifetime licence (no payment was recorded).'
            . ($paused ? ' Paused licence schedules: ' . implode(', ', $paused) . '.' : '')];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * R7 End lifetime: paid_until = $until (a real date before BILLING_LIFETIME_UNTIL), lifetime fields cleared. Paused
 * schedules are NOT resumed (owner 2026-12-01). One transaction, business locked, audited licence_lifetime_ended.
 * Returns ['ok','error','words'].
 */
function billing_lifetime_end(PDO $pdo, int $tenantId, string $until, string $reason, int $adminId): array
{
    $reason = trim($reason);
    $until = trim($until);
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $before = tenant_find($pdo, $tenantId, true);
        $err = !$before ? 'Business not found.' : billing_lifetime_end_error($before, $until, $reason);
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $err, 'words' => ''];
        }
        $pdo->prepare('UPDATE cp_tenants SET paid_until = ?, lifetime_at = NULL, lifetime_before = NULL, lifetime_payment_id = NULL WHERE id = ?')
            ->execute([$until, $tenantId]);
        $after = tenant_find($pdo, $tenantId);
        $after['_reason'] = mb_substr($reason, 0, 255);
        audit_log($pdo, $adminId ?: null, 'licence_lifetime_ended', $tenantId, $before, $after);
        if ($own) {
            $pdo->commit();
        }
        return ['ok' => true, 'error' => '', 'words' => 'Lifetime licence ended: paid until is now ' . billing_date($until)
            . '. Licence schedules paused when it became lifetime stay paused.'];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** This business's paused licence schedules (is_active 0, recurring_is_licence), for its page while it is lifetime. */
function billing_paused_licence_schedules(PDO $pdo, int $tenantId): array
{
    $st = $pdo->prepare('SELECT * FROM cp_recurring WHERE tenant_id = ? AND is_active = 0 ORDER BY id');
    $st->execute([$tenantId]);
    return array_values(array_filter($st->fetchAll(), 'recurring_is_licence'));
}

// Optional parts built by other agents. Loaded only when present so a page still works without them.
function billing_has_pdf(): bool
{
    if (is_file(APP_ROOT . '/app/pdf.php')) {
        require_once APP_ROOT . '/app/pdf.php';
    }
    return function_exists('pdf_document');
}

function billing_has_mail(): bool
{
    if (is_file(APP_ROOT . '/app/billing_mail.php')) {
        require_once APP_ROOT . '/app/billing_mail.php';
    }
    return function_exists('billing_send');
}

// Streams a PDF download and ends the request.
function billing_stream_pdf(string $bytes, string $filename): void
{
    $safe = preg_replace('/[^A-Za-z0-9 ._-]/', '', $filename);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store, private');
    echo $bytes;
    exit;
}

// Clients and recurring invoices (Part 2). Definitions only; nothing runs at include time.
require_once __DIR__ . '/clients.php';
require_once __DIR__ . '/recurring.php';
require_once __DIR__ . '/trials.php'; // Part 3: free trials and plans
