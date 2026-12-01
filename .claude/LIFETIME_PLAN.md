# Plan: lifetime licence type + HMS saved items (2026-12-01, revised 2026-12-02)

FEATURE (owner's words, STATUS.md "In progress 2026-12-01 (ClaudeWorkOne)"). LIVE panel: pushing `main` deploys; the
DB is live: the panel's OWN database `p601229_msp_control_panel` (moved off the Liwonde hotel DB 2026-12-01, STATUS.md:11
and :340; migrations 001-015 applied there; cp_* tables). No agent touches the DB, runs `--db` suites or edits any hotel
repo for this plan. Flow: planner -> spec-check -> db-builder (016 file only) -> OWNER OK + apply -> builders
-> reviewer-critical -> push.

GOAL: Any hosted business (cp_tenants) can hold a software-only lifetime licence, granted by paying an invoice/quote
flagged "lifetime" or set by hand, shown as "Lifetime licence" everywhere, reversible by void/refund/End lifetime; plus
the detailed MWK 4,000,000 full-system saved item and nine switched-off saved items for the owner to price.

MECHANISM (fixed): lifetime = `paid_until` set to the constant `BILLING_LIFETIME_UNTIL = '2100-12-31'` (new const in
`app/billing.php` next to line 5) + `cp_tenants.lifetime_at` set. Hotels need no change: their verifier only checks
that paid_until is a real date (`Rosalyns-hotel-2026/includes/licence-verify.php:56` lv_valid_date, no upper bound;
same at `Liwonde_Sun_Hotel_2026/includes/licence-verify.php:56`); the panel's own `tenant_valid_date`
(`app/tenants.php:12-17`) allows up to year 2100, so 2100-12-31 passes and any date past it fails (so nothing may ever
add months to it).

## Findings that shape the plan (checked in code)
- `scripts/migrate.php:32-33` strips lines starting with `--` and splits on `;`. Every string in 016 must contain no
  `;`, no line starting with `--`; avoid `'` (none in the drafts below). There is no "down" runner and every `*.sql`
  in migrations/ is applied, so the rollback SQL goes in 016 as comments only (never a second .sql file).
- Description limits: `billing_lines_validate` (`app/billing.php:643`) and `billing_catalog_validate` (1907) cut at
  2000 chars silently; UI textareas maxlength 2000 (`public/document.php:477`, `public/settings.php:149`,
  `public/recurring.php:198`). The full-system description below is 1881 characters: it fits, NO limit change.
- `billing_catalog_validate` (1900-1949) accepts price 0 and inactive items (unit_price '' -> '0', regex allows 0).
  No change needed there except the new flag.
- `billing_seed_catalog` (1857) only seeds an empty table, so the new items come from 016 INSERTs guarded by NOT EXISTS.
- PDF: `pdf__table` (`app/pdf.php:265-342`) moves a whole row to the next page when it does not fit (line 314) and
  `SetAutoPageBreak(false)` (`app/pdf.php:166`): a row taller than the room on a fresh page runs off the bottom. The
  1881-char description in the 68.5 mm column (line 536) is about 60+ lines (~250 mm): it would leave an empty table
  on page 1 and may overflow page 2. A continuation page has only ~263 mm of room (PDF_LIMIT 288, `app/pdf.php:11`,
  minus the continued label and table header), so even the leftover part may not fit: the plan splits tall rows in a
  loop (task 8).
- Automation: no licence-renewal email exists. `automation_catalog` (`app/automation.php:36-66`) has payment,
  thank-you, welcome, quote, invoice reminders and trial kinds only; reminders are per sent invoice
  (`billing_due_reminders`, `app/billing.php:1799-1806`, every sent invoice with a balance); trial emails need
  `trial_is_on`. A lifetime business is nagged only if a licence schedule keeps making invoices (task 5) or an open
  month invoice keeps getting reminders (R9). No automation code change.
- Open month invoices: an invoice with extend_months > 0 that is still draft/sent when the business becomes lifetime
  keeps getting reminders (`app/billing.php:1799`) and paying it later takes money and grants nothing (R2).
  `billing_open_extending_invoice` (`app/billing.php:2040-2050`) finds one (LIMIT 1). Covered by R9.
- Take-back gap: `billing_licence_back_until` (`app/billing.php:1268-1285`) and its caller
  `billing_take_back_licence` (1302-1320, call at 1311) work on the payment's paid_until_before/after. If an older month
  payment is voided while the business is lifetime and R5 only kept 2100-12-31 without licence_back_at, a later R4
  take-back would restore a paid_until_before that still includes the voided months, and that month payment could
  never be taken back again (free months). Covered by the R4/R5 wording below (both work on tenant.lifetime_before).
- Licence answer `public/api/licence.php:141` sends `paid_until` unchanged (2100-12-31). The hotel verifier ignores
  unknown keys (`Rosalyns-hotel-2026/includes/licence-verify.php:113-147` checks only the required ones), so
  `lifetime: true` would be safe, but nothing reads it yet: LEFT OUT (LATER with the hotel Licence-page wording).
- `trial_start_error` (`app/trials.php:102-117`) already refuses a trial when paid_until > today + 31 days: covers
  lifetime, no change. `trial_restart_error` (124-127) does NOT: task 5 adds the refusal.
- Lifetime payments have `months = 0`; paths keyed on `months > 0` would silently skip them: hotel nudge
  (`public/client.php:83-84`, `public/document.php:216-219`), tenant audit (`app/billing.php:1176`), take-back
  (1304, 1333-1334), receipt/mail wording (`app/billing_mail.php:273`), tables (`public/client.php:380`,
  `public/tenant.php:765-790`). Each is in a task below.
- No staff-user cap exists in the hotel (grep for max_users/user_limit in Liwonde admin/includes/config: none), so
  "no limit on the number of staff users" is a true claim.
- Recurring "licence schedule" = `extend_months > 0` OR any line with follow = 'monthly_fee' (RECURRING_FOLLOW,
  `app/recurring.php:34-38`; lines from `recurring_items`, 253-257, parsed from items_json). A licence-category plan
  subscribes with extend_months > 0 via `plan_extend_months` (`app/trials.php:346-349`), so monthly_fee alone is too
  narrow, and the trial-restart pause (`app/trials.php:475`, `extend_months > 0` only) is too narrow too: the lifetime
  pause uses the full test. Support/hosting/Assistant items are NOT category licence, so their schedules stay allowed.
  cp_recurring carries tenant_id (`app/recurring.php:289`, 303); `app/billing.php:2083` already loads recurring.php.

## Rules the build must keep (decisions in this plan)
R1 Grant: an invoice with `lifetime = 1` and a hosted business, on reaching paid in full, sets paid_until = 2100-12-31,
   lifetime_at = now, lifetime_before = old paid_until, lifetime_payment_id = the new payment id, ends a trial exactly as
   `app/billing.php:1043-1047`, pauses the licence schedules (R10), and records the payment with `lifetime = 1`,
   paid_until_before/after. Audited (`payment_recorded` on the tenant must fire for a lifetime grant too, not only
   months > 0).
R2 Never add months to a lifetime business: `billing_apply_paid_in_full` gives months 0 and no date change when the
   tenant already has lifetime_at (safety net: R9 refuses such a payment before it gets there). A lifetime invoice for
   an already-lifetime business pays normally but grants nothing (payment lifetime = 0).
R3 `billing_settle_zero` never grants: passes `['extend_months' => 0, 'lifetime' => 0] + $doc` (line 1080).
R4 Take-back of a lifetime payment (void, refund, reduce paid below total): only when payment.lifetime = 1, not
   licence_back_at, tenant.lifetime_payment_id = payment.id and paid_until = 2100-12-31: paid_until back to
   tenant.lifetime_before (NOT payment.paid_until_before: R5 may have lowered lifetime_before since), lifetime_at/
   lifetime_before/lifetime_payment_id cleared, licence_back_at set, audited `licence_taken_back`. Schedules paused by
   R10 stay paused; the words say so ("Licence schedules paused when it became lifetime stay paused."). Otherwise
   (lifetime ended or re-granted by hand) nothing changes and the words say so.
R5 Months take-back on a lifetime business (an older month payment voided/refunded/reduced while lifetime_at is set):
   paid_until stays 2100-12-31; `billing_licence_back_until(tenant.lifetime_before, p.paid_until_before,
   p.paid_until_after, p.months)` gives the new lifetime_before, stored on the tenant; payment.licence_back_at IS set
   (the months are taken back once, from the date lifetime would end on); audited `licence_taken_back`. Words:
   "This business has a lifetime licence, so paid until was not changed. If lifetime ends, paid until goes back to
   <new lifetime_before> (was <old>)." lifetime_before NULL (should not happen): nothing changes, licence_back_at not
   set, words say "check the business page".
R6 On a lifetime business: Record payment (months) on the business page is refused ("This business has a lifetime
   licence. End lifetime first if it should pay by the month."); a hand-edited paid_until in Details is refused unless
   equal to the stored value (field shown read-only with "Lifetime licence"); new/edited documents with extend_months > 0
   or lifetime = 1 are refused; active licence schedules are refused on save (a paused one, is_active 0, may still be
   edited) and make no invoice when run; trial restart/convert/extend are refused.
R7 Manual "Make lifetime" (reason 5-255, CSRF, one-time token, audited `licence_lifetime_set`): for deals paid
   outside the panel; records no money; refused when already lifetime or while `billing_open_extending_invoice` finds an
   open invoice (R9 messages). Same effects as R1 (licence schedules paused, R10) except lifetime_payment_id NULL and no
   payment row.
   Manual "End lifetime" (date required, prefilled with lifetime_before or today; reason 5-255; CSRF; audited
   `licence_lifetime_ended`): paid_until = the date (must pass `tenant_valid_date` and be < 2100-12-31), lifetime
   fields cleared. End lifetime does NOT resume paused schedules (owner 2026-12-01).
R8 Validation (`billing_doc_validate`): lifetime = 1 with extend_months > 0 -> "Choose one: lifetime licence or extend
   by months."; lifetime without a business -> "A lifetime licence needs a hosted business."; invoice with lifetime and
   total <= tolerance -> refused (owner rule 2026-11-10, same as `app/billing.php:776-779`). Editability unchanged
   (`billing_editable`, 607).
R9 Open month invoices (extend_months > 0) of a lifetime business (decided):
   a) `billing_record_payment` (`app/billing.php:1109`, the only path for invoice payments: callers
      `public/client.php:74`, `public/document.php:209`) refuses, inside its transaction with the invoice and the
      business locked, before any write: "This business has a lifetime licence, so this invoice's months would add
      nothing. Void the invoice, or End lifetime first if the business should pay by the month." via the pure
      `billing_payment_lifetime_error(array $doc, ?array $tenant): string`.
   b) Make lifetime by hand is refused while `billing_open_extending_invoice` finds one: open month invoice -> "Invoice
      <number> would extend this licence by months. Void it first, then make the business lifetime."; open lifetime
      invoice -> "Invoice <number> grants a lifetime licence when paid. Record its payment instead."
   c) A lifetime invoice paid in full still pays and grants; its result (new `words` key of `billing_record_payment`)
      names every open month invoice: "Open month invoices for this business: <numbers>. Paying them would add
      nothing: void them." The business page status card lists the same while the business is lifetime. Both read the
      new `billing_open_month_invoices(PDO $pdo, int $tenantId): array` (same filter as 2044-2045 with
      `extend_months > 0` only, no LIMIT).
   d) `billing_due_reminders` (1799-1806) skips an invoice with extend_months > 0 whose business has lifetime_at (it
      could not be paid under a), via the pure `billing_reminder_skips_lifetime(array $doc): bool` on a row carrying
      the joined `tenant_lifetime_at`.
R10 Pause on grant (owner 2026-12-01): when a business becomes lifetime (R1 paid in full, or R7 Make lifetime) its
   ACTIVE licence schedules (pure `recurring_is_licence(array $r): bool` = extend_months > 0 OR any
   `recurring_items($r)` line with follow = 'monthly_fee'; the SAME test `recurring_lifetime_problem` uses) are set
   is_active = 0 in the same transaction (`SELECT ... FROM cp_recurring WHERE tenant_id = ? AND is_active = 1 FOR
   UPDATE`, filter in PHP, modelled on `app/trials.php:475-484`), each audited `recurring_saved` with `_why` "paused: the
   business became lifetime", the count + titles also in the grant's tenant audit, the result words and the business
   page ("Paused licence schedules: <titles>"). Support/hosting schedules carry on. End
   lifetime (R7) and a take-back (R4) do NOT resume them. `recurring_lifetime_problem` stays as the safety net (R6).

## Migration 016 (exact SQL for the owner; db-builder writes it as the NEW file migrations/016_lifetime.sql)
```
ALTER TABLE cp_documents ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER extend_months
ALTER TABLE cp_catalog_items ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER billing_interval
ALTER TABLE cp_tenants ADD COLUMN lifetime_at DATETIME NULL AFTER paid_until,
  ADD COLUMN lifetime_before DATE NULL AFTER lifetime_at, ADD COLUMN lifetime_payment_id INT UNSIGNED NULL AFTER lifetime_before
ALTER TABLE cp_payments ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER months
INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT <values> FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = <same item name>)   -- x10
```
Rollback (comments in 016 only, owner runs it, only before any lifetime was granted): DELETE FROM cp_catalog_items
WHERE item IN (<10 names>) AND id NOT IN (SELECT catalog_item_id FROM cp_document_items WHERE catalog_item_id IS NOT
NULL); ALTER TABLE ... DROP COLUMN for the 6 columns. Inserts are not audited (owner-approved migration).

Saved items (all currency MWK, cost_price NULL, sku NULL):
| # | item | category | price | unit | interval | active | lifetime |
|---|------|----------|-------|------|----------|--------|----------|
| 1 | Hotel Management System - Full system, lifetime licence (once-off) | licence | 4000000.00 | NULL | NULL | 1 | 1 |
| 2 | Set-up and installation | service | 0.00 | NULL | NULL | 0 | 0 |
| 3 | Data import | service | 0.00 | NULL | NULL | 0 | 0 |
| 4 | Staff training (per day) | service | 0.00 | day | NULL | 0 | 0 |
| 5 | HMS support and updates plan (monthly) | service | 0.00 | month | 1 | 0 | 0 |
| 6 | HMS hosting (monthly) | hosting | 0.00 | month | 1 | 0 | 0 |
| 7 | Assistant add-on (monthly) | software | 0.00 | month | 1 | 0 | 0 |
| 8 | Extra display station (kitchen, bar or coffee) | hardware | 0.00 | NULL | NULL | 0 | 0 |
| 9 | Tablet bundle | hardware | 0.00 | NULL | NULL | 0 | 0 |
| 10 | Receipt printer bundle | hardware | 0.00 | NULL | NULL | 0 | 0 |

Descriptions (plain text, newlines kept, no `;`, no apostrophes). Item 1 (1881 chars, wording tied to the hotel's
`Liwonde_Sun_Hotel_2026/.claude/CORE_SYSTEM_BRIEF.md:31-43` domain table and module keys at
`Liwonde_Sun_Hotel_2026/includes/licence.php:313-314`; builder re-reads those rows, read-only, and keeps every claim
inside them):
```
A permanent licence to the full hotel management system, paid once. It never expires and has no monthly licence fee. It covers the software exactly as it is on the day of purchase. Updates, support, hosting, set-up, data import and training are separate paid items.

Modules included:
- Bookings & Reservations: availability, rates, packages and discounts, the room calendar, room assignment, check-in and check-out.
- Housekeeping: the cleaning status of every room, kept up to date by the team.
- Point of Sale (till): restaurant and bar orders, tables, open tabs, charges to a room and receipts.
- Stock & Inventory: stock received and used (first in, first out), recipes, wastage, suppliers, purchase orders and reorder levels.
- Conference & Events: venue enquiries and bookings with their payments, guarded against double booking.
- Gym & Fitness: membership packages with fees and expiry dates, member check-in and classes.
- Finance & Payments: invoices, receipts, quotations, credit notes, payments, refunds, shift close and end-of-day reports, with VAT.
- Website & CMS: change the pages, photos, deals and reviews of the guest website without a developer.
- Kitchen Display: food orders appear on a kitchen screen as they are placed.
- Bar Display: drinks orders appear on a bar screen.
- Coffee Bar Display: coffee orders appear on a counter screen.
- Room Service Station: room service orders on their own station screen.

Also included: the guest website with its online booking engine (live room availability and booking confirmation), guest emails (booking confirmation, before arrival, review request after the stay), staff accounts with roles and page permissions (no limit on the number of staff users), activity logs and database backups.

Not included: the Assistant add-on, hardware (screens, tablets, printers), hosting, the domain name, updates and support.
```
Items 2-10 (drafts; the owner edits them on Settings > Saved items):
2. Setting up the hotel management system for your business: installing it on your hosting and domain, entering your company details, taxes and payment methods, creating the staff accounts with their roles, and a final check that bookings, the till and the reports work. Hosting and the domain name are separate items.
3. Bringing your existing records into the system from Excel or CSV files: rooms and rates, menu items and prices, stock items with opening quantities, suppliers and upcoming bookings. Every import is checked with you before it goes in. Staff accounts are set up by hand, not imported.
4. One day of on-site training for your team, by department: front desk (bookings, check-in and check-out), restaurant and bar (till, tables and order screens), stores (stock and purchase orders) and managers (payments, reports and end of day). Includes the manager guides as PDF.
5. Monthly support and updates for the hotel management system: help by phone and email during working hours, fixes for faults in the system, and the new versions we release while the plan runs. Hosting, hardware and new custom features are not included.
6. Monthly hosting for the hotel management system and the guest website: secure (https) web hosting, the database and regular backups. The domain name is a separate item.
7. Monthly add-on: the Assistant inside the hotel management system. Staff ask questions in plain words and get answers from the hotel data they are allowed to see, for example arrivals for today, sales or stock running low.
8. One more order display screen for the kitchen, bar or coffee counter: the screen, set-up on your network and connection to the system so orders from the till appear on it. The matching display module (Kitchen, Bar or Coffee Bar Display) must be on your licence.
9. A tablet set up for staff with the system installed as an app on the home screen, for taking orders at the table, housekeeping room updates or the front desk. Includes set-up.
10. A receipt printer connected to the till for printing customer receipts, with set-up.

DONE WHEN:
- [ ] 016 written, parsed by a pure test exactly as `scripts/migrate.php:31-33` does, owner OK'd the exact SQL and it is applied to p601229_msp_control_panel after an export (export-db + `database/README.txt` refreshed); nothing reading the new columns is pushed before that.
- [ ] A paid-in-full lifetime invoice sets paid_until 2100-12-31 + lifetime_at + lifetime_before, payment.lifetime = 1, trial ended; a zero-total invoice never grants.
- [ ] Void / refund / reduce-paid of the granting payment restores tenant.lifetime_before and clears lifetime; a months payment voided on a lifetime business leaves 2100-12-31, lowers lifetime_before and sets licence_back_at, and a later take-back of the granting payment restores that lowered date.
- [ ] Quote -> invoice copies the flag; validation refuses lifetime + extend, lifetime without a business, free lifetime invoice.
- [ ] Business page: "Lifetime licence" status, Make lifetime / End lifetime work (CSRF, audited); Record payment and paid_until hand edit refused on a lifetime business; business list shows "Lifetime".
- [ ] Becoming lifetime (paid invoice or Make lifetime) pauses the active licence schedules (extend_months > 0 or a monthly_fee line) in the same transaction, audited, listed on the business page; End lifetime and take-back leave them paused; support/hosting schedules carry on; an active licence schedule is still refused/flagged/not run while lifetime (safety net); trial restart/convert refused.
- [ ] Open month invoices of a lifetime business: payment refused (R9a message), no reminders, named after a lifetime grant and on the business page; Make lifetime refused while an open month or lifetime invoice exists.
- [ ] Document editor checkbox + saved-item auto-tick; document page, PDF and invoice/quote emails say what happens; Settings saved items carry the flag.
- [ ] The full-system quote PDF renders with the tall row split across pages (as many as needed), nothing past the page bottom.
- [ ] All pure suites pass: billing, catalog, trials (no --db), pdf, email, automation, clients (no --db), status, security.

TASKS:
| # | What | Files (exact) | Risk | Owner | Depends | Proof (command -> expected) |
|---|------|---------------|------|-------|---------|-----------------------------|
| 0 | Spec-check this plan (money + migration + licence state): rules R1-R10, 016 SQL, take-back R4/R5 | `.claude/LIFETIME_PLAN.md` | CRITICAL (money, data, time, live) | spec-check | - | report PASS or blockers |
| 1 | First list migrations/ again: if a 016 already exists (another profile), take the next free number. Write NEW migrations/016_lifetime.sql (4 ALTERs, 10 guarded INSERTs from the tables above, rollback as comments). Add to catalog_test: read 016, strip/split exactly like `scripts/migrate.php:32-33`, assert 14 statements, each INSERT has NOT EXISTS, item 1 description mb_strlen <= 2000 and equals the text above, no description contains `;`, the 9 others is_active 0 / price 0.00, categories as in the table (none of 5-7 is licence) | migrations/016_lifetime.sql (NEW), `scripts/tests/catalog_test.php` | CRITICAL (data, live DB schema) | db-builder | 0 | `php scripts/tests/catalog_test.php` -> "0 failed" |
| 2 | OWNER GATE: owner reads and OKs the exact 016 SQL. Then, in this order, stopping at the first surprise: (a) `php scripts/export-db.php` -> writes database/cp-export-<date>.sql (read-only on the DB; `scripts/backup-all.php` is NOT used here: it also asks every hotel to back up, `scripts/backup-all.php:15`); (b) read-only check from the repo root `php -r "require 'app/bootstrap.php'; echo db()->query('SELECT DATABASE()')->fetchColumn(), ' ', db()->query('SELECT COUNT(*) FROM cp_schema_migrations')->fetchColumn(), ' ', db()->query('SELECT MAX(filename) FROM cp_schema_migrations')->fetchColumn(), PHP_EOL;"` -> `p601229_msp_control_panel 15 015_deploy.sql` (anything else: stop, tell the owner; `scripts/migrate.php` applies EVERY pending file, `scripts/migrate.php:25-47`); (c) `php scripts/migrate.php`; (d) `php scripts/export-db.php` again and update `database/README.txt`. `--db` suites only with the owner's separate OK. No code from tasks 3-9 is pushed before this is done (they read/write the new columns) | `scripts/export-db.php`, `scripts/migrate.php`, `app/db.php` | CRITICAL (live DB) | owner, then db-builder | 1 | (b) -> `p601229_msp_control_panel 15 015_deploy.sql`; (c) prints "Skipped" for 001-015 and "Applied 016_lifetime.sql" |
| 3 | Core grant. Const BILLING_LIFETIME_UNTIL. `billing_doc_validate` (693-785): `lifetime` field ('1' -> 1), R8 errors. `billing_doc_save` (917-1025): add `lifetime` to `$cols` (925-926) and `$vals` (959-974) in the same position (so lines-mode keeps it, 937-942); refuse extend_months > 0 or lifetime on a tenant with lifetime_at for a NEW document or edit mode 'all' only (load the tenant after line 949; a sent invoice in 'lines' mode or an older quote being converted is not refused here: R9a refuses its payment and R2 stays the safety net), refuse lifetime with no tenant (like 950-952). `billing_quote_to_invoice` (1633-1641): `'lifetime' => $q['tenant_id'] !== null ? (int)$q['lifetime'] : 0`. Pure helper `billing_lifetime_on_paid(?array $tenant, array $doc, bool $full): array` (grant / months / no-op per R1-R2) used by `billing_apply_paid_in_full` (1033-1050), which returns a 5th value `lifetime` (bool), sets the tenant fields (incl. lifetime_before) and ends the trial. `billing_settle_zero` 1080 per R3. `billing_record_payment` (1109-1194): R9a refusal before any write (tenant locked), insert `lifetime` on cp_payments (1166-1170), then set tenant.lifetime_payment_id; audit `payment_recorded` when months > 0 OR lifetime (1176); return a `words` key (R9c open month invoices + R10 paused titles, filled by task 5's helper once it exists). `billing_open_extending_invoice` (2040-2050): also match `lifetime = 1`. NEW `billing_open_month_invoices` (R9c). `billing_due_reminders` (1799-1806): select `d.*, t.lifetime_at AS tenant_lifetime_at FROM cp_documents d LEFT JOIN cp_tenants t ON t.id = d.tenant_id` (never a bare `SELECT *` over the join: tenant id/status/paid_until would overwrite the document columns), skip per R9d. Pure helpers `billing_payment_lifetime_error`, `billing_reminder_skips_lifetime`, `billing_paid_until_words(array $tenant): string` ("Lifetime licence" or the date). Update the Money rules in `BILLING.md:28-38` with R1-R10 | `app/billing.php`, `BILLING.md`, `scripts/tests/billing_test.php` | CRITICAL (money, time, decision, data, outbound messages) | builder-critical | 0 (push after 2) | `php scripts/tests/billing_test.php` -> "0 failed"; new cases: validate lifetime+extend refused, no business refused, free lifetime invoice refused, lifetime quote total 0 allowed, lifetime_on_paid grant (sets lifetime_before = old paid_until) / already-lifetime no-op / extend on lifetime tenant no-op / not full no-op / no tenant no-op, payment_lifetime_error: month invoice + lifetime tenant -> the R9a text, lifetime invoice + lifetime tenant -> '', month invoice + normal tenant -> '', reminder_skips_lifetime true only for extend_months > 0 with tenant_lifetime_at, const passes tenant_valid_date and +1 day fails it, paid_until_words |
| 4 | Take-back. Pure helper `billing_lifetime_back(array $tenant, array $p): array` ['paid_until' => ?string, 'lifetime_before' => ?string, 'clear' => bool, 'back' => bool (set licence_back_at), 'words' => string] per R4/R5: R4 restores tenant.lifetime_before; R5 runs `billing_licence_back_until` (`app/billing.php:1268`) on tenant.lifetime_before and sets licence_back_at. `billing_take_back_licence` (1302-1320): handle payment.lifetime before the `months <= 0` early return (1304); on a lifetime tenant with a months payment apply R5 instead of the call at 1311. `billing_reduce_paid` (1326-1343): condition `extend_months > 0 OR lifetime = 1`, query picks `months > 0 OR lifetime = 1` (1334). `billing_void_payment` (1349) / `billing_refund_payment` (1414) need no own change beyond these; check refund row (1487-1490) keeps `lifetime` 0. Nudge the hotel after a lifetime take-back like after months (`public/document.php` void/refund handlers, `public/client.php`) | `app/billing.php`, `public/document.php`, `public/client.php`, `scripts/tests/trials_test.php` | CRITICAL (money, time, data) | builder-critical | 3 | `php scripts/tests/trials_test.php` (no --db) -> "0 failed"; new cases next to line 246: granting payment restores tenant.lifetime_before + clears + words mention paused schedules stay paused; lifetime ended by hand -> no change + words; re-granted by another payment -> no change; months payment on lifetime tenant -> paid_until 2100-12-31 kept, lifetime_before lowered by its months, back = true; PAIR: void a 3-month payment while lifetime (before 2027-06-30 -> after 2027-09-30, lifetime_before 2027-09-30 -> 2027-06-30), then take back the granting payment -> paid_until 2027-06-30; lifetime_before NULL -> no change, back = false |
| 5 | Recurring + trials. Pure `recurring_is_licence(array $r): bool` (extend_months > 0 or a `recurring_items` line with follow monthly_fee) and `recurring_lifetime_problem(array $r, ?array $tenant): string` built on it. `recurring_save` (`app/recurring.php:277`) refuses it when the schedule is active (is_active 1; covers `plan_subscribe`, `app/trials.php:729`); `recurring_run_one` (363, next to 392) fails with "This business has a lifetime licence: this licence schedule makes no invoice. Pause it." `recurring_list` (260) LEFT JOINs cp_tenants.lifetime_at; `public/recurring.php:126-145` and `public/client.php` schedules table (~408) flag active licence rows "Lifetime licence: licence fee not billed" and paused ones "Paused (lifetime licence)". R10: NEW `recurring_pause_licence(PDO $pdo, int $tenantId, int $adminId, string $why): array` (titles paused; inside the caller's transaction, modelled on `app/trials.php:475-484` but filtered with `recurring_is_licence`), called from `billing_apply_paid_in_full` on a grant (task 3 code; titles go into the tenant audit and the `words`). `trial_restart_error` (`app/trials.php:124`) and `trial_change_error` (130) return "This business has a lifetime licence." when lifetime_at is set | `app/recurring.php`, `app/trials.php`, `app/billing.php`, `public/recurring.php`, `public/client.php`, `scripts/tests/trials_test.php` | CRITICAL (money, time, decision, state) | builder-critical | 3 | `php scripts/tests/trials_test.php` -> "0 failed"; cases: recurring_is_licence true for extend 1 + fixed line, true for extend 0 + monthly_fee line, false for support/hosting (extend 0, fixed/plan lines), false for bad items_json; lifetime_problem: active extend schedule refused, active monthly_fee schedule refused, paused one allowed, non-lifetime tenant allowed; restart/convert/extend errors on lifetime |
| 6 | Business page. `public/tenant.php`: status card (429-444) shows "Lifetime licence since <date>" instead of "Active until 2100-12-31...", plus (lifetime only) the open month invoices (R9c) and "Paused licence schedules" (R10, no claim about why: this tenant's is_active 0 rows passing `recurring_is_licence`); new POST actions `lifetime_set` / `lifetime_end` (next to 212, CSRF via `csrf_require` line 32, `billing_once_consume`, reason 5-255) calling new `billing_lifetime_set` (calls `recurring_pause_licence`, words name the paused titles) / `billing_lifetime_end` (no resume) in `app/billing.php` (one transaction, tenant locked, audited, nudge after); Record payment (135-211) refused on lifetime (R6), card (633-648) shows the reason instead of the form, message at 175 says "grants a lifetime licence" for a lifetime invoice; Details save (89-107) refuses a changed paid_until on lifetime, input at 704 read-only with hint "Lifetime licence: use End lifetime to change it"; payments table (740-795) shows "Lifetime" for payment.lifetime and the void/refund text says the lifetime is taken back. Pure `billing_lifetime_set_error(array $tenant, ?array $openInvoice, string $reason)` (R9b: the two messages, by the open invoice's lifetime flag) and `billing_lifetime_end_error(array $tenant, string $until, string $reason)` | `public/tenant.php`, `app/billing.php`, `scripts/tests/billing_test.php` | CRITICAL (time, access, money, live) | builder-critical | 3, 4, 5 | `php scripts/tests/billing_test.php` -> "0 failed" (set/end error cases: already lifetime, open lifetime invoice -> "Record its payment instead" text, open month invoice -> "Void it first" text, short reason, date invalid, date >= 2100-12-31) and `php -l public/tenant.php` -> "No syntax errors" |
| 7 | Editor + Settings. `public/document.php`: lifetime checkbox "Lifetime licence when paid in full" next to extend_months (581-582), shown only for hosted clients, disabled like `$dis`; add `lifetime` to the lines-mode copy list (97-98) and the new-doc defaults (332); catalog options carry `data-lifetime` (564); page note (411-413), Record payment note (638), void note (669), payment flash (216-219, also `public/client.php:83-84`: also prints the R9c/R10 `words`) and the client payments table (`public/client.php:380`: "Licence, lifetime") say "becomes a lifetime licence" / nudge when payment.lifetime. `public/assets/billing.js`: picking a lifetime saved item (187-206) ticks the box and sets extend_months to 0; ticking the box sets extend_months 0, typing months unticks it; "Add licence subscription" (235-236) unticks it. `public/settings.php`: "Grants a lifetime licence" checkbox (149-158), list column (175), and `billing_catalog_validate` (1900) / `billing_catalog_save` (1952) store `lifetime` only when the form sends it (like billing_interval 1911/1966), error when lifetime with a billing_interval | `public/document.php`, `public/assets/billing.js`, `public/settings.php`, `public/client.php`, `app/billing.php`, `scripts/tests/billing_test.php` | CRITICAL (money UI, map card lists billing.js) | builder-critical | 3 | `php scripts/tests/billing_test.php` -> "0 failed" (catalog validate: lifetime flag kept, lifetime + plan refused, price 0 inactive allowed) and `php -l public/document.php public/settings.php` -> no errors |
| 8 | PDF + emails. `pdf__table` (`app/pdf.php:304-331`): a row that does not fit splits its text at line breaks/words in a LOOP: the part that fits stays on this page, the rest goes to the next page (other cells blank) and is split again until every part fits (a fresh page always takes at least one line, so the loop ends), via a pure-ish helper `pdf__fit_text(TCPDF $pdf, float $w, string $text, float $maxH): array [fit, rest]`; short rows keep today's move-whole-row behaviour. `pdf_document` closing `line` (575-576): add "When this invoice is paid in full, the licence becomes a lifetime licence (software only)." for lifetime docs (quotes: "...when the resulting invoice is paid in full"). `app/email_templates.php` invoice (426) and quote (454) cases add the same sentence; `app/billing_mail.php:273` wording for payment.lifetime. pdf_test: new sample "sample-quote-lifetime.pdf" with item 1 at MWK4,000,000.00 | `app/pdf.php`, `app/email_templates.php`, `app/billing_mail.php`, `scripts/tests/pdf_test.php`, `scripts/tests/email_test.php` | CRITICAL (money docs, outbound messages) | builder-critical | 3 | `php scripts/tests/pdf_test.php` -> "0 failed": fit+rest equals the input text, height(fit) <= maxH; a text taller than two pages splits into 3+ parts, each <= maxH, joined = the input; lifetime sample page count as measured and stated (expect 2), existing samples keep their counts (1,1,2,1,1,1); `php scripts/tests/email_test.php` -> "0 failed" with the lifetime sentence present for a lifetime invoice and absent otherwise |
| 9 | Lists. `public/index.php:114` prints `billing_paid_until_words` ("Lifetime") and the `?` helper at 95 mentions lifetime | `public/index.php` | NORMAL (display only) | ui-builder | 3 | `php -l public/index.php` -> "No syntax errors" |
| 10 | Review the whole diff (risk-route on the real diff), then commit by name and push only after task 2 is applied; update STATUS.md | all files above | CRITICAL | reviewer-critical | 1-9 | all pure suites: `php scripts/tests/billing_test.php`, `php scripts/tests/catalog_test.php`, `php scripts/tests/trials_test.php`, `php scripts/tests/pdf_test.php`, `php scripts/tests/email_test.php`, `php scripts/tests/automation_test.php`, `php scripts/tests/clients_test.php`, `php scripts/tests/status_test.php`, `php scripts/tests/security_test.php` -> each "0 failed" |

ORDER: tasks 3-8 run one after another with ONE builder-critical reused via SendMessage (3, 4, 5, 6, 7 all edit
`app/billing.php`; the coord hooks refuse parallel edits). Task 9 may follow task 3.

LATER (not in this build): `lifetime: true` in the licence answer + hotel Licence page wording ("Paid until 31/12/2100");
hide lifetime saved items from the recurring editor picker (`public/recurring.php:286`); a grant leaves
`cp_tenants.modules` (`migrations/002_business_type.sql:6`) unchanged and an empty/NULL module list allows every module
including the Assistant (`Liwonde_Sun_Hotel_2026/includes/licence.php:321`), so a lifetime sale does not switch the
Assistant off by itself: set modules by hand or add a module step; check the "charges to a room" claim (item 1, Point
of Sale line) against the hotel code before keeping it; catalog_test should assert each 016 statement's kind (4 ALTER
then 10 INSERT, in order); the 016 rollback DELETE checks only cp_document_items and ignores cp_recurring.items_json,
which also stores catalog_item_id (`app/recurring.php:240`, 421).

OPEN QUESTIONS FOR THE OWNER:
1. OK the exact 016 SQL (above; db-builder will show the final file) before it is applied to the live DB.
