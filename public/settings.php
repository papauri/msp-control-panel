<?php
// Billing settings (owner 2026-11-09): company profile printed on every invoice, quotation, statement, receipt and email;
// numbering, due days, tax, reminders, signature; saved items; test email and SMTP status. Contract: BILLING.md.
require_once __DIR__ . '/../app/bootstrap.php';
web_boot();
$pdo = db();
$admin = auth_require($pdo);
$adminId = (int)$admin['id'];

$errors = [];
$form = null;
$itemErrors = [];
$vendorErrors = [];
$vendorForm = null;
$bankErrors = [];
$bankForm = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $s = static fn(string $k): string => isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : '';
    $action = $s('action');
    try {
        if ($action === 'save_settings') {
            $in = [];
            foreach (array_keys(billing_setting_defaults()) as $k) {
                if (isset($_POST[$k]) && is_string($_POST[$k])) {
                    $in[$k] = $_POST[$k];
                }
            }
            unset($in['auto_reminders']); // the reminder mode (off / approve / auto) is set on automations.php
            [$errors, $clean] = billing_settings_validate($in);
            if (!$errors) {
                billing_settings_save($pdo, $clean, $adminId);
                flash_set('ok', 'Settings saved.');
                header('Location: settings.php');
                exit;
            }
            $form = $in;
        } elseif ($action === 'save_bank') {
            // Bank details (owner 2026-12-03): own tab and form; only these two keys are sent, so no other setting is touched.
            $in = [];
            foreach (['payment_details', 'thank_you'] as $k) {
                $in[$k] = $s($k);
            }
            [$bankErrors, $clean] = billing_settings_validate($in);
            if (!$bankErrors) {
                billing_settings_save($pdo, $clean, $adminId);
                flash_set('ok', 'Bank details saved.');
                header('Location: settings.php#bank');
                exit;
            }
            $bankForm = $in;
        } elseif ($action === 'save_item') {
            $itemId = ctype_digit($s('item_id')) ? (int)$s('item_id') : 0;
            [$itemErrors, $c] = billing_catalog_validate($_POST);
            if (!$itemErrors) {
                $ok = billing_catalog_save($pdo, $itemId, $c, $adminId);
                flash_set($ok ? 'ok' : 'error', $ok ? ($itemId ? 'Saved item updated.' : 'Saved item added.') : 'That saved item no longer exists.');
                header('Location: settings.php#items');
                exit;
            }
        } elseif ($action === 'test_email') {
            if (!billing_has_mail() || !function_exists('billing_send_test')) {
                flash_set('error', 'Sending email is not available yet.');
            } else {
                $r = billing_send_test($pdo, [$admin['email']], $adminId);
                flash_set(!empty($r['ok']) ? 'ok' : 'error', !empty($r['ok'])
                    ? 'Test email sent to ' . implode(', ', (array)($r['to'] ?? [])) . (!empty($r['test']) ? ' (the test address: MAIL_TEST_TO is set).' : '.')
                    : 'Test email failed: ' . (string)($r['error'] ?? 'unknown error'));
            }
            header('Location: settings.php#email');
            exit;
        } elseif ($action === 'save_vendor') {
            // Supplier and version (2026-12-03, app/vendor.php): sent to every business in its signed licence answer.
            $vin = [];
            foreach (array_keys(vendor_defaults()) as $k) {
                $vin[$k] = $s($k);
            }
            [$vendorErrors, $vclean] = vendor_settings_validate($vin);
            if (!$vendorErrors) {
                $changed = vendor_settings_save($pdo, $vclean, $adminId);
                flash_set('ok', $changed ? 'Supplier and version saved. Each business picks them up at its next check-in.' : 'Nothing to change.');
                header('Location: settings.php#vendor');
                exit;
            }
            $vendorForm = $vin;
        } else {
            http_response_code(400);
            echo 'Invalid request.';
            exit;
        }
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('settings.php: ' . $ex->getMessage());
        $errors[] = 'Could not save. Nothing was changed.';
    }
}

billing_seed_catalog($pdo, $adminId); // first use only: fills the saved items with the usual lines (locked, audited, once)
billing_seed_plans($pdo, $adminId);   // Part 3, first use only: the usual plans at price 0 when no item is a plan yet
$set = billing_settings_all();
$v = static function (string $k) use ($form, $set): string {
    return is_array($form) && array_key_exists($k, $form) ? (string)$form[$k] : (string)($set[$k] ?? '');
};
$text = static fn(string $k, string $label, int $max = 190, string $type = 'text', string $cls = ''): string =>
    '<label' . ($cls !== '' ? ' class="' . e($cls) . '"' : '') . '>' . e($label) . '<input type="' . e($type) . '" name="' . e($k) . '" maxlength="' . $max . '" value="' . e($v($k)) . '"></label>';
$area = static fn(string $k, string $label, int $rows, int $max, string $cls = ''): string =>
    '<label' . ($cls !== '' ? ' class="' . e($cls) . '"' : '') . '>' . e($label) . '<textarea name="' . e($k) . '" rows="' . $rows . '" maxlength="' . $max . '">' . e($v($k)) . '</textarea></label>';

view_head('Settings');
echo view_page_head('Settings', 'These details are printed on every invoice, quotation, statement and receipt, and on the emails that carry them.');
view_flash();
foreach (array_merge($errors, $itemErrors, $vendorErrors, $bankErrors) as $m) {
    echo '<p class="flash flash-error">' . e($m) . '</p>';
}
// Tabs: the one settings form stays whole inside the first tab (a field hidden in another tab would still block its save).
echo '<div data-tabs><div class="tabs" role="tablist" aria-label="Settings">'
    . '<button type="button" role="tab" data-tab="billing">Billing settings</button>'
    . '<button type="button" role="tab" data-tab="bank">Bank details</button>'
    . '<button type="button" role="tab" data-tab="items">Saved items</button>'
    . '<button type="button" role="tab" data-tab="mail">Email delivery</button>'
    . '<button type="button" role="tab" data-tab="vendor">Supplier and version</button></div>';
echo '<section class="tab-panel" data-tab-panel="billing"' . ($errors && ($action ?? '') === 'save_settings' ? ' data-tab-open' : '') . '>';
echo '<nav class="jump" aria-label="On this page"><a href="#company">Company</a><a href="#terms">Terms</a><a href="#numbering">Numbering and tax</a>'
    . '<a href="#reminders">Reminders</a><a href="#trials">Trials and plans</a><a href="#always-cc">Email sender and copies</a><a href="#signature">Signature</a></nav>';

echo '<form method="post" action="settings.php">' . csrf_field() . '<input type="hidden" name="action" value="save_settings">'
    . '<section class="card" id="company"><h2>Company</h2><div class="bill-grid">'
    . $text('company_name', 'Company name')
    . $text('company_phone', 'Phone', 60)
    . $text('company_website', 'Website', 190, 'url')
    . $area('company_address', 'Address (one line per row)', 3, 1000, 'span-2')
    . $area('company_emails', 'Emails (one per row)', 3, 1000, 'span-2')
    . $text('salesperson', 'Salesperson (default on new documents)', 120)
    . $text('brand_color', 'Brand red (titles, table header)', 7)
    . $text('brand_navy', 'Brand navy (logo colour)', 7)
    . '</div></section>'
    . '<section class="card" id="terms"><h2>Terms</h2>'
    . '<p class="muted">Printed under "Terms" on every quotation and invoice PDF. One point per line; a short heading before a colon '
    . '(for example <code>Validity: ...</code>) is printed in bold. Leave a box empty to print no Terms.</p><div class="bill-grid">'
    . $area('quote_terms', 'Quotation terms', 10, 4000, 'span-all')
    . $area('invoice_terms', 'Invoice terms', 5, 4000, 'span-all')
    . '</div></section>'
    . '<section class="card" id="numbering"><h2>Numbering, dates and tax</h2><div class="bill-grid">'
    . $text('invoice_next_number', 'Next invoice number', 40)
    . $text('quote_next_number', 'Next quotation number', 40)
    . $text('invoice_due_days', 'Invoice due after (days)', 3)
    . $text('quote_valid_days', 'Quotation valid for (days)', 3)
    . $text('default_currency', 'Default currency', 3)
    . $text('tax_rate', 'Tax rate on new documents (%)', 6)
    . $text('tax_label', 'Tax name (printed)', 20)
    . '</div><p class="muted">Numbers count up from the trailing digits: 170134, 170135… or Q-1001, Q-1002… A number already used is skipped.</p></section>'
    . '<section class="card" id="reminders"><h2>Reminders</h2><div class="bill-grid">'
    . $text('reminder_days', 'Reminder days', 60)
    . '</div><p class="muted">Days before the due date, then 0 for the due date itself, then days after it. '
    . 'For example <code>3,0,7,14</code> reminds 3 days before, on the day, and 7 and 14 days after. Without a 0, every number counts as days after the due date. '
    . 'Only sent invoices with a balance get reminders, at most one a day.</p>'
    . '<p class="muted">Whether reminders go out automatically, wait in the Outbox, or are off is set on <a href="automations.php">Automations</a>.</p>'
    . '</section>'
    . '<section class="card" id="trials"><h2>Free trials and plans</h2><div class="bill-grid">'
    . $text('trial_grace_days', 'After a trial: grace days (everything works)', 3)
    . $text('trial_readonly_days', 'After a trial: view-only days, then paused', 3)
    . $text('trial_reminder_days', 'Trial reminder days before the end', 30)
    . $text('default_grace_days', 'Normal grace days (after converting)', 3)
    . $text('default_readonly_days', 'Normal read-only days (after converting)', 3)
    . $text('annual_discount_pct', 'Annual discount for yearly billing (%)', 6)
    . '</div><p class="muted">A trial sets paid until to its last day; after it the business gets the grace and view-only days above, then the staff area pauses '
    . '(data is never deleted). Reminder days: for example <code>7,3,1</code> emails 7, 3 and 1 days before the end. Converting a trial restores the normal days. '
    . 'The annual discount is shown as a discount line when a monthly plan is billed once a year. Which trial emails go out is set on <a href="automations.php">Automations</a>.</p></section>'
    . '<section class="card" id="always-cc"><h2>Email sender and copies</h2><div class="bill-grid">'
    . '<label class="span-all">Billing emails come from' . view_q('The From and Reply-To address of quotations, invoices, reminders, receipts, '
        . 'thank-you, statement and payment request emails. Welcome, trial and go-live emails keep the main sender from .env. Empty = the main sender.')
    . '<input type="email" name="billing_from_email" maxlength="190" value="' . e($v('billing_from_email')) . '"></label>'
    . $text('always_cc', 'Always copy to (CC)', 1000, 'text', 'span-all')
    . '</div><p class="muted">These addresses get a copy of every email sent to a client: quotations, invoices, reminders, receipts, statements and the automatic emails. '
    . 'Separate several with commas (at most 10). On each Send form they are already filled in under "Copy to", so you can remove them for that one email. '
    . 'Leave empty for no extra copies.</p></section>'
    . '<section class="card" id="signature"><h2>Email signature</h2><div class="bill-grid">' . $area('email_signature', 'Signature (under every email)', 4, 1000, 'span-all') . '</div></section>'
    . '<div class="actionbar"><button type="submit">' . view_icon('save') . 'Save settings</button>'
    . '<span class="muted">One Save covers every card on this tab.</span></div></form></section>';

// Bank details (owner 2026-12-03): the payment block printed under every invoice and in emails, with its own small form.
$bv = static function (string $k) use ($bankForm, $set): string {
    return is_array($bankForm) && array_key_exists($k, $bankForm) ? (string)$bankForm[$k] : (string)($set[$k] ?? '');
};
echo '<section class="tab-panel" data-tab-panel="bank"' . ($bankErrors ? ' data-tab-open' : '') . '><section class="card" id="bank"><h2>Bank details</h2>'
    . '<p class="muted">Printed under the totals of every invoice and in emails, exactly as you type it. '
    . 'A blank line starts a new account block on the PDF; a line of dashes is kept as a separator.</p>'
    . '<form method="post" action="settings.php#bank">' . csrf_field() . '<input type="hidden" name="action" value="save_bank"><div class="bill-grid">'
    . '<label class="span-all">Bank and payment details' . view_q('Printed under the totals of invoices and quotations and in the emails that carry them. Saved here, used the next time a document is printed or sent.')
    . '<textarea name="payment_details" rows="12" maxlength="4000">' . e($bv('payment_details')) . '</textarea></label>'
    . '<label class="span-all">Thank-you line' . view_q('One line printed near the end of invoices and in their emails.')
    . '<input type="text" name="thank_you" maxlength="500" value="' . e($bv('thank_you')) . '"></label>'
    . '</div><div class="actionbar"><button type="submit">' . view_icon('save') . 'Save bank details</button>'
    . '<span class="muted">Saved here only; nothing else on Settings changes.</span></div></form></section></section>';

// Saved items
$items = billing_catalog($pdo, false);
echo '<section class="tab-panel" data-tab-panel="items"' . ($itemErrors ? ' data-tab-open' : '') . '><section class="card" id="items"><h2>Saved items</h2>'
    . '<p class="muted">Products and services you sell often (hosting, hardware, software…). Pick them on an invoice or quotation with "Saved item". '
    . 'The cost price is what one costs you: it is copied to the invoice line and gives the profit (never printed). Leave the unit price empty when it differs each time: '
    . 'the line then waits for you to type it. Untick Active to hide one without losing it.</p>';
$itemForm = static function (?array $it): string {
    $id = $it ? (int)$it['id'] : 0;
    $cat = (string)($it['category'] ?? 'service');
    $opts = '';
    foreach (billing_catalog_categories() as $k => $l) {
        $opts .= '<option value="' . e($k) . '"' . ($cat === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return '<form method="post" action="settings.php#items" class="bill-item-form">' . csrf_field()
        . '<input type="hidden" name="action" value="save_item"><input type="hidden" name="item_id" value="' . $id . '">'
        . '<div class="bill-grid"><label>Category<select name="category">' . $opts . '</select></label>'
        . '<label>SKU / code<small class="hint hint-tag">Optional</small><input type="text" name="sku" maxlength="60" value="' . e($it['sku'] ?? '') . '"></label>'
        . '<label class="span-2">Item<input type="text" name="item" required maxlength="190" value="' . e($it['item'] ?? '') . '"></label>'
        . '<label class="span-all">Description<textarea name="description" rows="2" maxlength="2000">' . e($it['description'] ?? '') . '</textarea></label>'
        . '<label>Unit price<small class="hint">Empty = no price: typed on each document</small><input type="text" name="unit_price" inputmode="decimal" value="' . e($it ? billing_catalog_pick_price($it) : '') . '"></label>'
        . '<label>Unit<small class="hint">For example month, piece, hour</small><input type="text" name="unit" maxlength="20" value="' . e($it['unit'] ?? '') . '"></label>'
        . '<label>Cost price<small class="hint hint-tag">Yours, optional</small><input type="text" name="cost_price" inputmode="decimal" value="' . e($it && $it['cost_price'] !== null ? number_format((float)$it['cost_price'], 2, '.', '') : '') . '"></label>'
        . '<label>Currency<input type="text" name="currency" required maxlength="3" value="' . e($it['currency'] ?? billing_setting('default_currency')) . '"></label>'
        . '<label>Plan<small class="hint">Bill this every…</small><select name="billing_interval"><option value="">Not a plan (one-off item)</option>'
        . implode('', array_map(static fn($m, $l) => '<option value="' . $m . '"' . ((int)($it['billing_interval'] ?? 0) === $m ? ' selected' : '') . '>' . e($l) . ' (' . e(plan_interval_words($m)) . ')</option>',
            array_keys(PLAN_INTERVALS), PLAN_INTERVALS)) . '</select></label>'
        . '<label>Order<input type="number" name="sort" min="0" max="9999" value="' . e((string)($it['sort'] ?? '0')) . '"></label></div>'
        . '<div class="bill-checks"><label class="check"><input type="checkbox" name="is_active" value="1"' . (!$it || (int)$it['is_active'] === 1 ? ' checked' : '') . '> Active</label>'
        . '<input type="hidden" name="lifetime" value="0"><label class="check"><input type="checkbox" name="lifetime" value="1"' . ((int)($it['lifetime'] ?? 0) === 1 ? ' checked' : '') . '> Grants a lifetime licence'
        . '<small class="hint">Adding this item to an invoice ticks "Lifetime licence when paid in full". Not for a plan.</small></label></div>'
        . '<button type="submit">' . view_icon($it ? 'save' : 'plus') . ($it ? 'Save item' : 'Add item') . '</button></form>';
};
if ($items) {
    $cats = billing_catalog_categories();
    echo '<div class="scroll"><table data-paginate><thead><tr>' . view_th('Category', 'Kind of product or service.') . view_th('Item', 'Name printed in the Item column.')
        . view_th('SKU', 'Your product code.') . view_th('Description', 'Printed beside the item.')
        . view_th('Unit price', 'Price of one. "No price" = left empty: the price is typed on each invoice or quotation line.') . view_th('Cost', 'What one costs you (never printed).')
        . view_th('Plan', 'A plan is billed every 1, 3 or 12 months: pick it with Subscribe on a client page, or when converting a free trial.', 'Billed every')
        . view_th('Lifetime', 'Yes when adding this item to an invoice ticks "Lifetime licence when paid in full" (paid once, never runs out).')
        . view_th('Active', 'Shown in the Saved item list.') . view_th('', 'Change this item.', 'Edit')
        . '</tr></thead><tbody>';
    foreach ($items as $it) {
        echo '<tr><td data-label="Category">' . e($cats[$it['category']] ?? $it['category']) . '</td><td data-label="Item">' . e($it['item']) . '</td>'
            . '<td data-label="SKU" class="nw">' . (($it['sku'] ?? '') !== '' ? e($it['sku']) : view_empty()) . '</td>'
            . '<td data-label="Description">' . (($it['description'] ?? '') !== '' ? view_trunc($it['description']) : view_empty()) . '</td>'
            . '<td data-label="Unit price" class="nw num">' . (billing_catalog_has_price($it)
                ? e(billing_money((float)$it['unit_price'], $it['currency'])) . (($it['unit'] ?? '') !== '' ? ' <span class="muted">/ ' . e($it['unit']) . '</span>' : '')
                : '<span class="muted">' . e(billing_catalog_price_label($it)) . '</span>') . '</td>'
            . '<td data-label="Cost" class="nw num">' . ($it['cost_price'] !== null ? e(billing_money((float)$it['cost_price'], $it['currency'])) : view_empty()) . '</td>'
            . '<td data-label="Plan" class="nw">' . ($it['billing_interval'] !== null ? e(PLAN_INTERVALS[(int)$it['billing_interval']] ?? plan_interval_words((int)$it['billing_interval'])) : view_empty()) . '</td>'
            . '<td data-label="Lifetime">' . ((int)($it['lifetime'] ?? 0) === 1 ? 'Yes' : view_empty()) . '</td>'
            . '<td data-label="Active">' . ((int)$it['is_active'] === 1 ? '<span class="pill pill-active">Active</span>' : '<span class="pill pill-suspended">Hidden</span>') . '</td>'
            . '<td data-label="Edit"><details><summary>Edit</summary>' . $itemForm($it) . '</details></td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '<details class="spaced"><summary>Add a saved item</summary>' . $itemForm(null) . '</details></section></section>';

// Email
echo '<section class="tab-panel" data-tab-panel="mail"><section class="card" id="email"><h2>Email</h2>';
if (billing_has_mail() && function_exists('mail_status')) {
    $ms = mail_status();
    echo '<p>' . (!empty($ms['configured'])
            ? 'Sending through <strong>' . e((string)$ms['host']) . '</strong>' . ((string)($ms['user'] ?? '') !== '' ? ' as <strong>' . e((string)$ms['user']) . '</strong>' : '')
                . ' <span class="muted">(settings from ' . e((string)($ms['source'] ?? '')) . ')</span>'
            : '<span class="pill pill-suspended">Not set up</span> No mail server is configured.') . '</p>';
    if ((string)($ms['from_email'] ?? '') !== '') {
        $billFrom = function_exists('billing_mail_from_for') ? billing_mail_from_for('invoice', (string)($set['billing_from_email'] ?? '')) : '';
        echo '<p class="muted">From: ' . e(trim((string)($ms['from_name'] ?? '') . ' <' . (string)$ms['from_email'] . '>'))
            . ($billFrom !== '' ? '; billing emails from ' . e($billFrom) . ' (Billing settings, "Billing emails come from")' : '') . '</p>';
    }
    $testTo = $ms['test_to'] ?? '';
    $testTo = is_array($testTo) ? implode(', ', $testTo) : (string)$testTo;
    if ($testTo !== '') {
        echo '<p class="flash flash-info">Test mode: every email goes only to ' . e($testTo) . ' (MAIL_TEST_TO), never to customers.</p>';
    }
    $linkBase = pwreset_link_base();
    echo '<p>Links in emails use: ' . ($linkBase !== '' ? '<strong>' . e($linkBase) . '</strong>' : '<strong>none yet</strong>')
        . ' <span class="muted">(the address you last signed in on over https; until then APP_URL in .env. Sign in once on a new address and it follows.)</span></p>';
    $pwOff = pwreset_off_reason();
    echo '<p>"Forgot your password?" emails: ' . ($pwOff === '' ? '<strong>on</strong> <span class="muted">(the link changes the password only; a 6-digit code is still needed)</span>'
            : '<strong>off</strong> <span class="muted">' . e($pwOff) . '</span>') . '</p>';
    if ($pwOff === '' && $testTo !== '') {
        echo '<p class="flash flash-info">While test mode is on, every reset link goes to ' . e($testTo) . ', not to the person who asked. Remove MAIL_TEST_TO before your users rely on it.</p>';
    }
    echo '<form method="post" action="settings.php#email">' . csrf_field() . '<input type="hidden" name="action" value="test_email">'
        . '<button type="submit" class="secondary">' . view_icon('mail') . 'Send a test email</button> <span class="muted">to ' . e($testTo !== '' ? $testTo : $admin['email']) . '</span></form>';
} else {
    echo '<p class="muted">Sending email is not available yet.</p>';
}
$log = $pdo->query('SELECT * FROM cp_email_log ORDER BY id DESC LIMIT 15')->fetchAll();
if ($log) {
    echo '<h3 class="form-sec bill-sub-sec">Recent emails</h3><div class="scroll"><table data-paginate><thead><tr>' . view_th('When', 'Time it was sent.') . view_th('What', 'Kind of email.')
        . view_th('To', 'Who it went to.') . view_th('Subject', 'Email subject.') . view_th('Result', 'Sent, failed, or test.') . '</tr></thead><tbody>';
    foreach ($log as $l) {
        $pill = $l['status'] === 'sent' ? 'active' : ($l['status'] === 'test' ? 'grace' : 'suspended');
        echo '<tr><td data-label="When" class="nw">' . e($l['created_at']) . '</td><td data-label="What">'
            . ($l['document_id'] !== null ? '<a href="document.php?id=' . (int)$l['document_id'] . '">' . e($l['kind']) . '</a>' : e($l['kind'])) . '</td>'
            . '<td data-label="To">' . view_trunc($l['to_email']) . '</td><td data-label="Subject">' . view_trunc($l['subject']) . '</td>'
            . '<td data-label="Result"><span class="pill pill-' . e($pill) . '">' . e($l['status']) . '</span>'
            . (($l['error'] ?? '') !== '' ? ' <span class="muted">' . e($l['error']) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section></section>';

// Supplier and version (2026-12-03, app/vendor.php): its own form, sent in every business's signed licence answer.
$vset = vendor_settings_load($pdo);
$vv = static fn(string $k): string => is_array($vendorForm) && array_key_exists($k, $vendorForm) ? (string)$vendorForm[$k] : (string)($vset[$k] ?? '');
$vOpen = ($action ?? '') === 'save_vendor' && ($vendorErrors || $errors);
echo '<section class="tab-panel" data-tab-panel="vendor"' . ($vOpen ? ' data-tab-open' : '') . '><section class="card" id="vendor"><h2>Supplier and version</h2>'
    . '<p class="muted">Sent to every business in its licence answer and shown in its system: the staff footer, the About part of its Licence page '
    . 'and the "please contact" words of its licence messages. A business picks a change up at its next check-in. No telephone number is ever sent.</p>'
    . '<form method="post" action="settings.php#vendor">' . csrf_field() . '<input type="hidden" name="action" value="save_vendor">'
    . '<h3 class="form-sec">Supplier</h3><div class="bill-grid">'
    . '<label>Supplier name<input type="text" name="vendor_name" required maxlength="80" value="' . e($vv('vendor_name')) . '"></label>'
    . '<label>Website<small class="hint">Starts with https://</small><input type="url" name="vendor_website" required maxlength="200" value="' . e($vv('vendor_website')) . '"></label>'
    . '<label>Support email<input type="email" name="vendor_support_email" required maxlength="120" value="' . e($vv('vendor_support_email')) . '"></label>'
    . '<label>Sales email<input type="email" name="vendor_sales_email" required maxlength="120" value="' . e($vv('vendor_sales_email')) . '"></label>'
    . '<label class="span-2">Support hours<small class="hint">Optional, for example Monday to Friday, 08:00 to 17:00. Leave empty to show none</small>'
    . '<input type="text" name="vendor_support_hours" maxlength="120" value="' . e($vv('vendor_support_hours')) . '"></label>'
    . '</div><h3 class="form-sec">System version</h3><div class="bill-grid">'
    . '<label>Version ' . view_q('The version every business shows in its footer and on its Licence page, unless that business has its own override (Businesses > a business > Details and key). Letters, digits, dots and dashes, at most 20 characters.')
    . '<input type="text" name="system_version" required maxlength="20" pattern="[0-9A-Za-z][0-9A-Za-z.\-]*" value="' . e($vv('system_version')) . '"></label>'
    . '<label>Release date ' . view_q('The day this version was released, shown next to the version on each business\'s Licence page.')
    . '<input type="date" name="system_released" required value="' . e($vv('system_released')) . '"></label>'
    . '</div><div class="actionbar"><button type="submit">' . view_icon('save') . 'Save supplier and version</button>'
    . '<span class="muted">Saved here only; the businesses get it at their next check-in.</span></div></form></section></section></div>';
view_foot();
